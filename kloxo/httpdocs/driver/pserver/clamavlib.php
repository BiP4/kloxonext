<?php

// KloxoNext - antivirus: the server helper (KnClam), the page of the administrator
// (clamav, Admin > Security > Antivirus) and the page of a client (virusalert).
//
// ClamAV is installed per server (sh /script/kn-clamav); the service kloxo-clamav scans the
// files written below /home and the mail, and keeps the alerts and the quarantine
// (bin/clamav/kn_clamav.py). The pages read them as JSON, on a slave through KnClam::on().
//
// The administrator sees every alert and decides (restore, delete, quarantine, ignore). A
// client sees, without actions, only the alerts about its own files and its own domains.

class KnClam
{
	const CONF = '/usr/local/lxlabs/kloxo/etc/conf';

	static $status = array(
		'alert' => 'Needs a decision', 'failed' => 'Could not be removed', 'quarantined' => 'Quarantined',
		'deleted' => 'Deleted', 'rejected' => 'Rejected', 'restored' => 'Restored', 'released' => 'Delivered (released)',
		'ignored' => 'Allowed', 'gone' => 'Not there any more',
	);

	static $history = array(
		'found' => 'found', 'quarantined' => 'moved to quarantine', 'deleted' => 'deleted', 'restored' => 'restored',
		'released' => 'delivered to the recipients', 'ignored' => 'allowed (not an alert any more)',
		'rejected' => 'refused, the sender was told', 'delivered' => 'delivered with a warning in its headers',
		'failed' => 'could not be moved to quarantine', 'gone' => 'the infected file is not there any more',
	);

	static $source = array('monitor' => 'written on the server', 'scan' => 'full scan', 'mail' => 'mail server');

	/** sh /script/kn-clamav <args> on this machine: [ok, lines] */
	static function run($args)
	{
		$out = kn_script_run('kn-clamav', (array)$args, $ok);

		return array($ok, $out);
	}

	static function local($server)
	{
		return ((string)$server === '') || ($server === 'localhost') || isLocalhost($server);
	}

	static function on($server, $args)
	{
		return self::local($server) ? self::run($args) : rl_exec_get(null, $server, array('KnClam', 'run'), array($args));
	}

	/** the JSON answer of the script, array() when there is none */
	static function json($server, $args)
	{
		list(, $out) = self::on($server, $args);
		$d = json_decode((string)end($out), true);

		return is_array($d) ? $d : array();
	}

	/** the other servers with the antivirus, as the master knows them */
	static function slaves()
	{
		$d = json_decode((string)@file_get_contents(self::CONF . '/clamav-servers.json'), true);

		return is_array($d) ? $d : array();
	}

	static function markServer($server, $enabled)
	{
		if (self::local($server)) {
			return;
		}

		$d = array_values(array_diff(self::slaves(), array($server)));

		if ($enabled) {
			$d[] = $server;
		}

		@file_put_contents(self::CONF . '/clamav-servers.json', json_encode($d));
	}

	static function servers()
	{
		return array_merge(is_file(self::CONF . '/clamav.enabled') ? array('localhost') : array(), self::slaves());
	}

	static function anyEnabled()
	{
		return (bool)self::servers();
	}

	/** what belongs to a client: ['accounts' => home folders, 'domains' => names] */
	static function ownerOf($client)
	{
		$acc = array($client->nname, $client->getPathFromName(), $client->username);
		$dom = array();
		$db = new Sqlite(null, 'domain');

		foreach ((array)$db->getRowsWhere("parent_clname = 'client-" . kn_sql_escape($client->nname) . "'", array('nname')) as $r) {
			$dom[] = strtolower($r['nname']);
		}

		if ($dom) {
			// pointer domains receive mail too
			$db = new Sqlite(null, 'addondomain');
			$in = array();

			foreach ($dom as $d) {
				$in[] = "'domain-" . kn_sql_escape($d) . "'";
			}

			foreach ((array)$db->getRowsWhere('parent_clname IN (' . implode(', ', $in) . ')', array('nname')) as $r) {
				$dom[] = strtolower($r['nname']);
			}
		}

		return array('accounts' => array_values(array_unique(array_filter($acc))), 'domains' => array_values(array_unique($dom)));
	}

	/** an account or a domain is removed (runs on its server) */
	static function forget($type, $name)
	{
		if ((string)$name !== '') {
			kn_script_run('kn-clamav', array('forget', $type, $name));
		}
	}

	// ------------------------------------------------------------ shared by the two pages

	static function h($s)
	{
		return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	static function size($n)
	{
		$n = (float)$n;

		foreach (array('B', 'KB', 'MB', 'GB') as $u) {
			if (($n < 1024) || ($u === 'GB')) {
				return round($n, ($u === 'B') ? 0 : 1) . ' ' . $u;
			}

			$n /= 1024;
		}
	}

	static function date($ts)
	{
		return $ts ? date('Y-m-d H:i', (int)$ts) : '-';
	}

	static function get($k, $allowed = null)
	{
		$v = (isset($_GET[$k]) && is_string($_GET[$k])) ? trim($_GET[$k]) : '';

		return (($allowed === null) || in_array($v, $allowed, true)) ? $v : '';
	}

	/** this page with other kn_av_* parameters */
	static function url($set = array())
	{
		$q = array();
		parse_str((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);

		foreach (array_keys($q) as $k) {
			if (strpos($k, 'kn_av_') === 0) {
				unset($q[$k]);
			}
		}

		foreach ($set as $k => $v) {
			if ((string)$v !== '') {
				$q["kn_av_{$k}"] = $v;
			}
		}

		return '/display.php?' . http_build_query($q);
	}

	/** the filters in the address: [filter for the script, the same for a link] */
	static function filter()
	{
		$link = array(
			'status' => self::get('kn_av_status', array_merge(array('open'), array_keys(self::$status))),
			'kind' => self::get('kn_av_kind', array('file', 'mail')),
			'q' => substr(self::get('kn_av_q'), 0, 100),
		);

		$page = max(1, (int)self::get('kn_av_page'));

		return array(array_filter($link, 'strlen') + array('limit' => 50, 'offset' => ($page - 1) * 50), $link, $page);
	}

	/** hidden fields of a GET form: everything in the address but the kn_av_* parameters */
	static function hiddenQuery()
	{
		parse_str((string)parse_url(self::url(), PHP_URL_QUERY), $q);
		$out = '';

		foreach (explode('&', http_build_query($q)) as $p) {
			if ($p !== '') {
				list($k, $v) = array_pad(explode('=', $p, 2), 2, '');
				$out .= '<input type="hidden" name="' . self::h(urldecode($k)) . '" value="' . self::h(urldecode($v)) . '">';
			}
		}

		return $out;
	}

	static function badge($status)
	{
		$c = array('alert' => 'bad', 'failed' => 'bad', 'quarantined' => 'warn', 'restored' => 'warn', 'released' => 'warn', 'ignored' => 'warn');
		$t = isset(self::$status[$status]) ? self::$status[$status] : $status;

		return '<span class="kn-av-badge ' . (isset($c[$status]) ? $c[$status] : 'good') . '">' . self::h($t) . '</span>';
	}

	static function printFilters($link, $counts, $tab = '')
	{
		$open = (isset($counts['alert']) ? $counts['alert'] : 0) + (isset($counts['failed']) ? $counts['failed'] : 0);
?>
	<form method="get" action="/display.php" class="kn-av-bar">
		<?= self::hiddenQuery() ?>
		<?php if ($tab !== '') { ?><input type="hidden" name="kn_av_tab" value="<?= self::h($tab) ?>"><?php } ?>
		<select name="kn_av_status" aria-label="Status">
			<option value="">All alerts (<?= array_sum($counts) ?>)</option>
			<option value="open"<?= ($link['status'] === 'open') ? ' selected' : '' ?>>Need a decision (<?= $open ?>)</option>
			<?php foreach (self::$status as $k => $t) { if (empty($counts[$k]) || in_array($k, array('alert', 'failed'), true)) { continue; } ?>
			<option value="<?= $k ?>"<?= ($link['status'] === $k) ? ' selected' : '' ?>><?= self::h($t) ?> (<?= (int)$counts[$k] ?>)</option>
			<?php } ?>
		</select>
		<select name="kn_av_kind" aria-label="Type">
			<option value="">Files and mail</option>
			<option value="file"<?= ($link['kind'] === 'file') ? ' selected' : '' ?>>Files</option>
			<option value="mail"<?= ($link['kind'] === 'mail') ? ' selected' : '' ?>>Mail</option>
		</select>
		<input type="search" name="kn_av_q" value="<?= self::h($link['q']) ?>" placeholder="File, virus, domain, address" aria-label="Search">
		<button type="submit" class="kn-av-btn">Show</button>
	</form>
<?php
	}

	/** where: the file, or the message with its addresses */
	static function printWhere($e)
	{
		$to = array();
		$from = $e['sender'];

		foreach ($e['owners'] as $o) {
			if (($o['role'] === 'to') || ($o['role'] === 'mailbox')) {
				$to[] = $o['addr'];
			}
		}

		if ($e['source'] === 'mail') {
			echo '<strong>', self::h(($e['subject'] !== '') ? $e['subject'] : '(no subject)'), '</strong>';
			echo '<small>From: ', self::h(($from !== '') ? $from : '(empty sender)'), '</small>';

			if ($to) {
				echo '<small>To: ', self::h(implode(', ', array_unique($to))), '</small>';
			}
		} else {
			echo '<code>', self::h($e['path']), '</code>';

			if ($to) {
				echo '<small>Mailbox: ', self::h(implode(', ', array_unique($to))), '</small>';
			}
		}
	}

	static function printHistory($e, $who)
	{
		echo '<details><summary>History</summary><ul>';
		echo '<li>Detected: ', self::h(isset(self::$source[$e['source']]) ? self::$source[$e['source']] : $e['source']), '</li>';

		foreach ($e['history'] as $h) {
			$t = isset(self::$history[$h['action']]) ? self::$history[$h['action']] : $h['action'];
			echo '<li>', self::date($h['ts']), ' - ', self::h($t), $who ? ' <em>(' . self::h($h['who']) . ')</em>' : '',
				($h['note'] !== '') ? ': ' . self::h($h['note']) : '', '</li>';
		}

		if ($e['hits'] > 1) {
			echo '<li>', (int)$e['hits'], ' times since ', self::date($e['first_ts']), '</li>';
		}

		echo '</ul></details>';
	}

	static function printPager($total, $page, $link, $more = array())
	{
		$pages = (int)ceil($total / 50);

		if ($pages < 2) {
			return;
		}

		echo '<div class="kn-av-pager">';

		if ($page > 1) {
			echo '<a href="', self::h(self::url($more + $link + array('page' => $page - 1))), '">&laquo; Newer</a>';
		}

		echo '<span>Page ', $page, ' of ', $pages, '</span>';

		if ($page < $pages) {
			echo '<a href="', self::h(self::url($more + $link + array('page' => $page + 1))), '">Older &raquo;</a>';
		}

		echo '</div>';
	}

	static function printStyle()
	{
?>
<style>
.kn-av { --c-bg: var(--kn-surface, #fff); --c-bg2: var(--kn-surface-2, #f8fafc); --c-bd: var(--kn-border, #e3e8f0);
	--c-tx: var(--kn-text, #0f172a); --c-tx2: var(--kn-text-2, #475569); --c-pri: var(--kn-primary, #2563eb);
	--c-on: var(--kn-on-primary, #fff); --c-ok: var(--kn-success, #15803d); --c-oks: var(--kn-success-soft, #e7f6ec);
	--c-err: var(--kn-danger, #c62828); --c-errs: var(--kn-danger-soft, #fdecec); --c-warn: var(--kn-warning, #b45309);
	color: var(--c-tx); font-size: 14px; max-width: 1300px; }
.kn-av h3 { margin: 0 0 8px; font-size: 16px; }
.kn-av p { margin: 0 0 12px; color: var(--c-tx2); }
.kn-av-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--c-bd); margin-bottom: 14px; flex-wrap: wrap; }
.kn-av-tabs a { padding: 8px 14px; text-decoration: none; color: var(--c-tx2); border-bottom: 2px solid transparent; }
.kn-av-tabs a.on { color: var(--c-pri); border-bottom-color: var(--c-pri); font-weight: 600; }
.kn-av-head { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
.kn-av-badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; border: 1px solid var(--c-bd); white-space: nowrap; }
.kn-av-badge.good { color: var(--c-ok); background: var(--c-oks); border-color: transparent; }
.kn-av-badge.bad { color: var(--c-err); background: var(--c-errs); border-color: transparent; }
.kn-av-badge.warn { color: var(--c-warn); }
.kn-av-msg { padding: 10px 12px; border-radius: 8px; margin-bottom: 12px; background: var(--c-oks); color: var(--c-ok); white-space: pre-line; }
.kn-av-msg.err { background: var(--c-errs); color: var(--c-err); }
.kn-av-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
.kn-av-bar input[type=search] { flex: 1 1 220px; }
.kn-av input[type=text], .kn-av input[type=search], .kn-av input[type=number], .kn-av select { box-sizing: border-box; padding: 6px 8px; border: 1px solid var(--c-bd); border-radius: 6px; background: var(--c-bg); color: var(--c-tx); font: inherit; max-width: 100%; }
.kn-av-tablebox { overflow-x: auto; border: 1px solid var(--c-bd); border-radius: 10px; background: var(--c-bg); margin-bottom: 12px; }
.kn-av table { width: 100%; border-collapse: collapse; }
.kn-av th, .kn-av td { padding: 9px 10px; text-align: left; vertical-align: top; border-top: 1px solid var(--c-bd); }
.kn-av thead th { border-top: 0; background: var(--c-bg2); color: var(--c-tx2); font-size: 12.5px; white-space: nowrap; }
.kn-av td code { font-family: var(--kn-mono, monospace); font-size: 12.5px; word-break: break-all; }
.kn-av td small { display: block; color: var(--c-tx2); word-break: break-word; }
.kn-av details { margin-top: 4px; font-size: 12.5px; color: var(--c-tx2); }
.kn-av summary { cursor: pointer; }
.kn-av details ul { margin: 4px 0 0; padding-left: 18px; }
.kn-av-acts { display: flex; flex-wrap: wrap; gap: 6px; }
.kn-av-empty { padding: 26px; text-align: center; color: var(--c-tx2); }
.kn-av-pager { display: flex; gap: 14px; align-items: center; }
.kn-av-card { border: 1px solid var(--c-bd); border-radius: 10px; padding: 14px; background: var(--c-bg); margin-bottom: 14px; }
.kn-av-form { display: grid; gap: 12px; }
.kn-av-form label { display: grid; gap: 4px; max-width: 620px; }
.kn-av-form label span { color: var(--c-tx2); font-size: 12.5px; }
.kn-av dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 16px; margin: 0; }
.kn-av dt { color: var(--c-tx2); }
.kn-av dd { margin: 0; }
.kn-av pre { background: #0b1120; color: #e2e8f0; padding: 12px; border-radius: 8px; max-height: 320px; overflow: auto; white-space: pre-wrap; font: 12px/1.45 var(--kn-mono, monospace); }
/* nexus paints every button (with !important): these keep their own meaning */
.kn-main .kn-av button.kn-av-btn { padding: 6px 11px; border-radius: 7px; border: 1px solid var(--c-bd) !important; background: var(--c-bg) !important; color: var(--c-tx) !important; cursor: pointer; font: inherit; font-weight: 500; box-shadow: none !important; }
.kn-main .kn-av button.kn-av-btn:hover { border-color: var(--c-pri) !important; }
.kn-main .kn-av button.kn-av-btn.primary { background: var(--c-pri) !important; color: var(--c-on) !important; border-color: var(--c-pri) !important; }
.kn-main .kn-av button.kn-av-btn.danger { color: var(--c-err) !important; border-color: var(--c-err) !important; }
</style>
<?php
	}
}

// ---------------------------------------------------------------- Admin > Security > Antivirus

class clamav extends lxclass
{
	static $__desc = array("", "", "antivirus");
	static $__desc_nname = array("", "", "antivirus");
	static $__acdesc_show = array("", "", "antivirus");

	static $actionText = array(
		'quarantine' => 'Quarantine', 'delete' => 'Delete', 'ignore' => 'Allow', 'restore' => 'Restore',
	);

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'clamav';
	}

	function server()
	{
		$p = $this->getParentO();

		return (is_object($p) && ((string)$p->nname !== '')) ? (string)$p->nname : 'localhost';
	}

	/** a form of the page (POST, with the token display.php checks) */
	static function form($action, $class = '', $url = null)
	{
		$h = array('KnClam', 'h');

		return '<form method="post" action="' . $h(($url === null) ? $_SERVER['REQUEST_URI'] : $url) . '" class="' . $h($class) . '">'
			. '<input type="hidden" name="frm_token" value="' . $h(getCSRFToken()) . '">'
			. '<input type="hidden" name="kn_av_do" value="' . $h($action) . '">';
	}

	static function post($k)
	{
		return (isset($_POST[$k]) && is_string($_POST[$k])) ? trim($_POST[$k]) : '';
	}

	/** what a form asked for: [ok, message] */
	function handlePost($server)
	{
		global $login;

		$do = self::post('kn_av_do');
		$simple = array(
			'install' => array('install-bg', 'The installation started. It takes a few minutes; this page shows its progress.'),
			'remove' => array('remove', 'ClamAV was removed. The alerts and the quarantined files are kept.'),
			'update' => array('update', 'The virus signatures are up to date.'),
			'restart' => array('restart', 'The antivirus was restarted.'),
			'scan-stop' => array('scan-stop', 'The scan is stopping.'),
		);

		if (isset($simple[$do])) {
			list($ok, $out) = KnClam::on($server, array($simple[$do][0]));

			return array($ok, $ok ? $simple[$do][1] : self::error($out));
		}

		if ($do === 'scan') {
			$what = self::post('kn_av_path');
			$path = ($what === '') ? '/home' : ((strpos($what, '/') === 0) ? $what : "/home/{$what}");
			list($ok, $out) = KnClam::on($server, array('scan-bg', $path));

			return array($ok, $ok ? "The scan of {$path} started." : self::error($out));
		}

		if ($do === 'settings') {
			return $this->saveSettings($server);
		}

		if ($do === 'act') {
			$act = self::post('kn_av_action');
			$ids = array();

			if (preg_match('/^(\d+):([a-z]+)$/', self::post('kn_av_one'), $m)) {
				$ids[] = $m[1];
				$act = $m[2];
			} else {
				foreach ((array)(isset($_POST['kn_av_id']) ? $_POST['kn_av_id'] : array()) as $i) {
					if (is_string($i) && ctype_digit($i)) {
						$ids[] = $i;
					}
				}
			}

			if (!$ids || !isset(self::$actionText[$act])) {
				return array(false, 'Select at least one alert and an action.');
			}

			$r = KnClam::json($server, array('act', implode(',', array_slice($ids, 0, 200)), $act, $login->nname));
			$err = isset($r['errors']) ? $r['errors'] : array('no answer from the server');

			return array(!$err, trim((int)(isset($r['done']) ? $r['done'] : 0) . ' done: ' . self::$actionText[$act] . ".\n" . implode("\n", $err)));
		}

		return array(false, 'Unknown action.');
	}

	static function error($out)
	{
		foreach (array_reverse((array)$out) as $l) {
			if (strpos($l, 'ERROR=') === 0) {
				return ucfirst(substr($l, 6));
			}
		}

		return implode("\n", array_slice((array)$out, -5));
	}

	function saveSettings($server)
	{
		$args = array('set');

		foreach (array('FILES', 'MAIL', 'FILE_ACTION', 'MAIL_ACTION', 'SCHEDULE', 'SCAN_HOUR', 'KEEP_DAYS', 'MAX_MB') as $k) {
			$args[] = "{$k}=" . self::post("kn_av_{$k}");
		}

		$ex = preg_split('/\s*[,\r\n]\s*/', self::post('kn_av_EXCLUDE'), -1, PREG_SPLIT_NO_EMPTY);
		$args[] = 'EXCLUDE=' . implode(',', $ex);
		list($ok, $out) = KnClam::on($server, $args);

		return array($ok, $ok ? 'The settings were saved and applied.' : self::error($out));
	}

	function showRawPrint($subaction = null)
	{
		global $login;

		if (!$login->isAdmin()) {
			print("<p>Available to the administrator only.</p>");

			return;
		}

		$server = $this->server();
		$msg = null;

		if (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['kn_av_do'])) {
			$msg = $this->handlePost($server);
		}

		$st = KnClam::json($server, array('status'));
		$on = !empty($st['enabled']);
		KnClam::markServer($server, $on);
		$tab = KnClam::get('kn_av_tab', array('scan', 'settings'));

		KnClam::printStyle();
		echo '<div class="kn-av">';

		if ($msg) {
			echo '<div class="kn-av-msg', $msg[0] ? '' : ' err', '" role="status">', KnClam::h($msg[1]), '</div>';
		}

		if (!$on) {
			$this->printInstall($server, $st);
		} else {
			$this->printHead($st);
?>
	<nav class="kn-av-tabs">
		<a href="<?= KnClam::h(KnClam::url()) ?>" class="<?= ($tab === '') ? 'on' : '' ?>">Alerts<?= $st['open'] ? ' (' . (int)$st['open'] . ')' : '' ?></a>
		<a href="<?= KnClam::h(KnClam::url(array('tab' => 'scan'))) ?>" class="<?= ($tab === 'scan') ? 'on' : '' ?>">Scan &amp; status</a>
		<a href="<?= KnClam::h(KnClam::url(array('tab' => 'settings'))) ?>" class="<?= ($tab === 'settings') ? 'on' : '' ?>">Settings</a>
	</nav>
<?php
			if ($tab === 'scan') {
				$this->printScan($st);
			} elseif ($tab === 'settings') {
				$this->printSettings($st['conf']);
			} else {
				$this->printAlerts($server);
			}
		}

		echo '</div>';
	}

	function printInstall($server, $st)
	{
		if (!empty($st['installing'])) {
			list(, $log) = KnClam::on($server, array('log'));
?>
	<div class="kn-av-card">
		<h3>Installing ClamAV...</h3>
		<p>Packages and virus signatures are downloaded. This page reloads by itself.</p>
		<pre><?= KnClam::h(implode("\n", (array)$log)) ?></pre>
	</div>
	<script>setTimeout(function () { location.href = <?= json_encode(KnClam::url(), JSON_HEX_TAG) ?>; }, 6000);</script>
<?php
			return;
		}

		list(, $log) = KnClam::on($server, array('log'));
		$err = self::error($log);
		$mem = isset($st['memory_mb']) ? (int)$st['memory_mb'] : 0;
		$min = isset($st['min_mb']) ? (int)$st['min_mb'] : 0;
?>
	<div class="kn-av-card">
		<h3>Antivirus (ClamAV)</h3>
		<p>Scans every file as soon as it is written in the accounts (FTP, uploads of the sites, File Manager, SSH) and every
		message received or sent. Infected files go to quarantine and are listed here; clients see the alerts about their own files and mail.</p>
		<p>It keeps more than 1 GB of memory in use for the virus signatures. This server has <?= $mem ?> MB (RAM + swap); at least <?= $min ?> MB are required.</p>
		<?php if (preg_grep('/^ERROR=/', (array)$log)) { ?><div class="kn-av-msg err">The last installation did not finish: <?= KnClam::h($err) ?></div><?php } ?>
		<?php if ($mem >= $min) { ?>
		<?= self::form('install', '', KnClam::url()) ?><button type="submit" class="kn-av-btn primary">Install ClamAV</button></form>
		<?php } ?>
	</div>
<?php
	}

	function printHead($st)
	{
		$d = isset($st['daemon']) ? $st['daemon'] : null;
		$b = function ($ok, $t, $bad = 'bad') {
			echo '<span class="kn-av-badge ', $ok ? 'good' : $bad, '">', KnClam::h($t), '</span>';
		};

		echo '<div class="kn-av-head">';
		$b(!empty($st['clamd']), !empty($st['clamd']) ? 'Scanner running' : 'Scanner not running (or loading its signatures)');

		if (!$d) {
			$b(false, 'Service kloxo-clamav not running');
		} else {
			$t = array('live' => 'Files: scanned when written', 'periodic' => 'Files: new ones scanned every 5 minutes', 'off' => 'Files: not monitored');
			$b($d['files'] === 'live', $t[$d['files']], 'warn');
			$b($d['mail'] === 'on', ($d['mail'] === 'on') ? 'Mail: scanned' : 'Mail: not scanned', 'warn');
		}

		if (isset($st['scan']['state']) && ($st['scan']['state'] === 'running')) {
			$b(true, 'Full scan running');
		}

		echo '</div>';
	}

	function printAlerts($server)
	{
		list($filter, $link, $page) = KnClam::filter();
		$d = KnClam::json($server, array('list', json_encode($filter, JSON_INVALID_UTF8_SUBSTITUTE))) + array('rows' => array(), 'counts' => array(), 'total' => 0);
		KnClam::printFilters($link, $d['counts']);

		if (!$d['rows']) {
			echo '<div class="kn-av-tablebox"><div class="kn-av-empty">', array_sum($d['counts']) ? 'No alert matches.' : 'No virus was found so far.', '</div></div>';

			return;
		}

		$clients = $this->clientsOf($d['rows']);
		echo self::form('act');
?>
	<div class="kn-av-tablebox"><table>
		<thead><tr>
			<th scope="col"><input type="checkbox" id="kn-av-all" aria-label="Select all"></th>
			<th scope="col">Date</th><th scope="col">Client</th><th scope="col">File / message</th><th scope="col">Virus</th><th scope="col">Status</th><th scope="col">Action</th>
		</tr></thead>
		<tbody>
		<?php foreach ($d['rows'] as $e) { $id = (int)$e['id']; ?>
		<tr>
			<td><?php if ($e['actions']) { ?><input type="checkbox" name="kn_av_id[]" value="<?= $id ?>" aria-label="Select alert <?= $id ?>"><?php } ?></td>
			<td><?= KnClam::date($e['ts']) ?><small>#<?= $id ?></small></td>
			<td><?= KnClam::h(implode(', ', $clients[$id]) ?: '-') ?></td>
			<td><?php KnClam::printWhere($e); ?><?php if ($e['size']) { ?><small><?= KnClam::size($e['size']) ?></small><?php } ?></td>
			<td><?= KnClam::h($e['signature']) ?></td>
			<td><?= KnClam::badge($e['status']) ?><?php if ($e['note'] !== '') { ?><small><?= KnClam::h($e['note']) ?></small><?php } KnClam::printHistory($e, true); ?></td>
			<td><div class="kn-av-acts"><?php foreach ($e['actions'] as $a) {
				$release = ($a === 'restore') && ($e['source'] === 'mail');
				?><button type="submit" name="kn_av_one" value="<?= $id . ':' . $a ?>" class="kn-av-btn<?= ($a === 'delete') ? ' danger' : '' ?>"<?= in_array($a, array('delete', 'restore'), true) ? ' data-confirm="' . $a . '"' : '' ?>><?= $release ? 'Deliver' : self::$actionText[$a] ?></button><?php } ?></div></td>
		</tr>
		<?php } ?>
		</tbody>
	</table></div>
	<div class="kn-av-bar">
		<select name="kn_av_action" aria-label="Action for the selected alerts">
			<option value="">With the selected alerts...</option>
			<option value="quarantine">Move to quarantine</option>
			<option value="delete">Delete</option>
			<option value="restore">Restore / deliver</option>
			<option value="ignore">Allow (not a virus)</option>
		</select>
		<button type="submit" class="kn-av-btn" id="kn-av-bulk">Apply</button>
	</div>
	</form>
	<p><strong>Restore</strong> puts a file back (or delivers a message) and does not report that content again; <strong>Allow</strong> keeps a file where it is, the same way. <strong>Delete</strong> cannot be undone.</p>
	<script>
	(function () {
		var ask = {
			'delete': 'Delete permanently? This cannot be undone.',
			'restore': 'A virus was found in it. Restore it anyway?'
		};
		var all = document.getElementById('kn-av-all');
		all.addEventListener('change', function () {
			document.querySelectorAll('input[name="kn_av_id[]"]').forEach(function (c) { c.checked = all.checked; });
		});
		document.querySelectorAll('.kn-av button[data-confirm]').forEach(function (b) {
			b.addEventListener('click', function (e) { if (!confirm(ask[b.getAttribute('data-confirm')])) { e.preventDefault(); } });
		});
		document.getElementById('kn-av-bulk').addEventListener('click', function (e) {
			var a = document.querySelector('select[name="kn_av_action"]').value;
			if (ask[a] && !confirm(ask[a])) { e.preventDefault(); }
		});
	})();
	</script>
<?php
		KnClam::printPager($d['total'], $page, $link);
	}

	/** the clients an alert is about: [event id => names] */
	function clientsOf($rows)
	{
		$dom = array();

		foreach ($rows as $e) {
			foreach ($e['owners'] as $o) {
				if ($o['type'] === 'domain') {
					$dom[$o['name']] = "'" . kn_sql_escape($o['name']) . "'";
				}
			}
		}

		$owner = array();

		if ($dom) {
			$db = new Sqlite(null, 'domain');

			foreach ((array)$db->getRowsWhere('nname IN (' . implode(', ', $dom) . ')', array('nname', 'parent_clname')) as $r) {
				$owner[$r['nname']] = preg_replace('/^client-/', '', $r['parent_clname']);
			}
		}

		$out = array();

		foreach ($rows as $e) {
			$out[$e['id']] = array();

			foreach ($e['owners'] as $o) {
				$n = ($o['type'] === 'account') ? $o['name'] : (isset($owner[$o['name']]) ? $owner[$o['name']] : '');

				if (($n !== '') && !in_array($n, $out[$e['id']], true)) {
					$out[$e['id']][] = $n;
				}
			}
		}

		return $out;
	}

	function printScan($st)
	{
		$s = isset($st['scan']) ? $st['scan'] : array();
		$d = isset($st['daemon']) ? $st['daemon'] : array();
		$sig = isset($st['signatures']['daily']) ? $st['signatures']['daily'] : null;
		$running = isset($s['state']) && ($s['state'] === 'running');
		$why = array('schedule' => 'scheduled', 'panel' => 'started from the panel');
?>
	<div class="kn-av-card">
		<h3>Full scan</h3>
		<?php if ($s) { ?>
		<dl>
			<dt><?= $running ? 'Running' : 'Last scan' ?></dt><dd><?= KnClam::h($s['path']) ?> (<?= KnClam::h(isset($why[$s['why']]) ? $why[$s['why']] : $s['why']) ?>)<?= $running ? '' : ', ' . KnClam::h($s['state']) ?></dd>
			<dt>Started</dt><dd><?= KnClam::date($s['started']) ?></dd>
			<?php if (!empty($s['finished'])) { ?><dt>Finished</dt><dd><?= KnClam::date($s['finished']) ?></dd><?php } ?>
			<dt>Files scanned</dt><dd><?= (int)$s['files'] ?></dd>
			<dt>Infected</dt><dd><?= (int)$s['infected'] ?></dd>
			<dt>Too large, not scanned</dt><dd><?= (int)$s['skipped'] ?></dd>
			<?php if ($s['errors']) { ?><dt>Could not be read</dt><dd><?= (int)$s['errors'] ?></dd><?php } ?>
		</dl><br>
		<?php } else { ?><p>No full scan so far.</p><?php } ?>
		<?php if ($running) { ?>
		<?= self::form('scan-stop') ?><button type="submit" class="kn-av-btn danger">Stop the scan</button></form>
		<script>setTimeout(function () { location.href = <?= json_encode(KnClam::url(array('tab' => 'scan')), JSON_HEX_TAG) ?>; }, 8000);</script>
		<?php } else { ?>
		<?= self::form('scan', 'kn-av-bar') ?>
			<input type="text" name="kn_av_path" placeholder="everything (/home), or a client name, or a folder" aria-label="What to scan" style="flex:1 1 320px;max-width:460px">
			<button type="submit" class="kn-av-btn primary">Scan now</button>
		</form>
		<?php } ?>
	</div>
	<div class="kn-av-card">
		<h3>Status</h3>
		<dl>
			<dt>ClamAV</dt><dd><?= KnClam::h($st['version'] ? strtok($st['version'], '/') : '-') ?></dd>
			<dt>Virus signatures</dt><dd><?= $sig ? 'version ' . KnClam::h($sig['version']) . ' of ' . KnClam::h(substr($sig['date'], 0, 11)) : '-' ?></dd>
			<dt>Files scanned when written</dt><dd><?= isset($d['scanned']) ? (int)$d['scanned'] . ' since ' . KnClam::date($d['started']) . ', ' . (int)$d['queue'] . ' waiting' : '-' ?></dd>
			<dt>Messages scanned</dt><dd><?= isset($d['mails']) ? (int)$d['mails'] : '-' ?></dd>
			<dt>Quarantine</dt><dd><?= KnClam::size($st['quarantine_bytes']) ?></dd>
			<?php if (!empty($d['error'])) { ?><dt>File monitor</dt><dd><?= KnClam::h($d['error']) ?></dd><?php } ?>
		</dl><br>
		<div class="kn-av-acts">
			<?= self::form('update') ?><button type="submit" class="kn-av-btn">Update the signatures now</button></form>
			<?= self::form('restart') ?><button type="submit" class="kn-av-btn">Restart the antivirus</button></form>
			<?= self::form('remove', '', KnClam::url()) ?><button type="submit" class="kn-av-btn danger" onclick="return confirm('Remove ClamAV from this server? Files and mail are no longer scanned. The alerts and the quarantined files are kept.')">Remove ClamAV</button></form>
		</div>
	</div>
<?php
	}

	static function select($k, $v, $list)
	{
		$o = "<select id=\"kn_av_{$k}\" name=\"kn_av_{$k}\">";

		foreach ($list as $i => $t) {
			$o .= '<option value="' . $i . '"' . (((string)$i === (string)$v) ? ' selected' : '') . '>' . KnClam::h($t) . '</option>';
		}

		return $o . '</select>';
	}

	function printSettings($c)
	{
		$h = array('KnClam', 'h');
		$onoff = array('on' => 'Yes', 'off' => 'No');
?>
	<?= self::form('settings', 'kn-av-card kn-av-form') ?>
		<label for="kn_av_FILES">Scan files as soon as they are written<?= self::select('FILES', $c['FILES'], $onoff) ?>
			<span>FTP, uploads of the sites, File Manager, SSH, mailboxes.</span></label>
		<label for="kn_av_FILE_ACTION">When a file is infected<?= self::select('FILE_ACTION', $c['FILE_ACTION'], array('quarantine' => 'Move it to quarantine', 'alert' => 'Only alert, I decide')) ?></label>
		<label for="kn_av_MAIL">Scan the mail, received and sent<?= self::select('MAIL', $c['MAIL'], $onoff) ?></label>
		<label for="kn_av_MAIL_ACTION">When a message is infected<?= self::select('MAIL_ACTION', $c['MAIL_ACTION'], array('quarantine' => 'Keep it in quarantine, do not deliver it', 'reject' => 'Refuse it (the sender gets an error)', 'alert' => 'Deliver it and alert, I decide')) ?></label>
		<label for="kn_av_SCHEDULE">Full scan of all accounts<?= self::select('SCHEDULE', $c['SCHEDULE'], array('off' => 'Never', 'daily' => 'Every day', 'weekly' => 'Every Sunday')) ?>
			<span>Finds what newer signatures know about older files.</span></label>
		<label for="kn_av_SCAN_HOUR">Hour of the full scan<input type="number" id="kn_av_SCAN_HOUR" name="kn_av_SCAN_HOUR" min="0" max="23" value="<?= $h($c['SCAN_HOUR']) ?>" required></label>
		<label for="kn_av_KEEP_DAYS">Delete quarantined files after (days)<input type="number" id="kn_av_KEEP_DAYS" name="kn_av_KEEP_DAYS" min="1" max="999" value="<?= $h($c['KEEP_DAYS']) ?>" required></label>
		<label for="kn_av_MAX_MB">Largest file scanned (MB)<input type="number" id="kn_av_MAX_MB" name="kn_av_MAX_MB" min="5" max="1000" value="<?= $h($c['MAX_MB']) ?>" required></label>
		<label for="kn_av_EXCLUDE">Folders not scanned<input type="text" id="kn_av_EXCLUDE" name="kn_av_EXCLUDE" value="<?= $h($c['EXCLUDE']) ?>" placeholder="/home/client/folder, /home/client2/backups">
			<span>Full paths, separated by commas.</span></label>
		<div><button type="submit" class="kn-av-btn primary">Save</button></div>
	</form>
<?php
	}
}

// ---------------------------------------------------------------- Client > Virus Alerts

class virusalert extends lxclass
{
	static $__desc = array("", "", "virus_alerts");
	static $__desc_nname = array("", "", "virus_alerts");
	static $__acdesc_show = array("", "", "virus_alerts");

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'virusalert';
	}

	function showRawPrint($subaction = null)
	{
		$client = $this->getParentO();

		KnClam::printStyle();
		echo '<div class="kn-av">';

		if (!is_object($client) || ($client->getClass() !== 'client') || !KnClam::anyEnabled()) {
			echo '<p>The antivirus is not enabled on this server.</p></div>';

			return;
		}

		list($filter, $link, $page) = KnClam::filter();
		$filter += KnClam::ownerOf($client);
		$rows = array();
		$counts = array();
		$total = 0;
		$failed = false;

		// every server with the antivirus: the sites and the mail may be on different ones
		$need = $filter['offset'] + $filter['limit'];
		$servers = KnClam::servers();
		$many = (count($servers) > 1);

		foreach ($servers as $s) {
			$f = $many ? array('limit' => min($need, 200), 'offset' => 0) + $filter : $filter;

			try {
				$d = KnClam::json($s, array('list', json_encode($f, JSON_INVALID_UTF8_SUBSTITUTE)));
			} catch (Exception $e) {
				$d = array();
			}

			if (!isset($d['rows'])) {
				$failed = true;

				continue;
			}

			$rows = array_merge($rows, $d['rows']);
			$total += $d['total'];

			foreach ($d['counts'] as $k => $n) {
				$counts[$k] = (isset($counts[$k]) ? $counts[$k] : 0) + $n;
			}
		}

		if ($many) {
			usort($rows, function ($a, $b) { return $b['ts'] - $a['ts']; });
			$rows = array_slice($rows, $filter['offset'], $filter['limit']);
		}

		echo '<p>Viruses found in the files and the mail of this account, and what was done with them. '
			. 'If a file or a message was stopped by mistake, ask the administrator to restore it.</p>';

		if ($failed) {
			echo '<div class="kn-av-msg err">The alerts of one server could not be read; try again later.</div>';
		}

		KnClam::printFilters($link, $counts);

		if (!$rows) {
			echo '<div class="kn-av-tablebox"><div class="kn-av-empty">', array_sum($counts) ? 'No alert matches.' : 'No virus was found in this account.', '</div></div></div>';

			return;
		}
?>
	<div class="kn-av-tablebox"><table>
		<thead><tr><th scope="col">Date</th><th scope="col">File / message</th><th scope="col">Virus</th><th scope="col">Status</th></tr></thead>
		<tbody>
		<?php foreach ($rows as $e) { ?>
		<tr>
			<td><?= KnClam::date($e['ts']) ?></td>
			<td><?php KnClam::printWhere($e); ?></td>
			<td><?= KnClam::h($e['signature']) ?></td>
			<td><?= KnClam::badge($e['status']) ?><?php KnClam::printHistory($e, false); ?></td>
		</tr>
		<?php } ?>
		</tbody>
	</table></div>
<?php
		KnClam::printPager($total, $page, $link);
		echo '</div>';
	}
}
