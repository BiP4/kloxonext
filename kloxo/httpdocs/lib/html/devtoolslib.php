<?php

// KloxoNext - Node.js and Composer: the server helper (KnDev), the page of the administrator
// (devtools, Admin > Server > Node.js & Composer) and the pages of an account (nodeapp,
// "Node.js Applications", and phpcomposer, "Composer").
//
// The programs, the applications (systemd services of the user, in a sandbox that shows only
// its home folder) and npm / composer started from here are the work of sh /script/kn-dev
// (bin/dev/kn_dev.py), on the web server of the account. The templates of the web servers
// read the applications of a domain through KnDev::webApps().

class KnDev
{
	const BASE = '/opt/kloxo-dev';
	const STATE = '/var/lib/kloxo-dev';
	const SERVERS = '/usr/local/lxlabs/kloxo/etc/conf/devtools-servers.json';

	/** state of an application => [colour of the badge, text] */
	static $states = array(
		'running' => array('good', 'Running'), 'silent' => array('bad', 'Not listening'), 'starting' => array('warn', 'Starting'),
		'crashing' => array('bad', 'Stops after start'), 'failed' => array('bad', 'Failed'), 'stopped' => array('', 'Stopped'),
		'suspended' => array('', 'Account suspended'),
	);

	/** sh /script/kn-dev <args> on this machine: [ok, lines]; $data goes through a file only root reads: it has passwords */
	static function run($args, $data = null)
	{
		$args = (array)$args;

		if ($data !== null) {
			if (!is_dir(self::STATE)) {
				mkdir(self::STATE, 0700, true);
			}

			$f = self::STATE . '/req.' . bin2hex(random_bytes(8));
			$h = fopen($f, 'x');
			chmod($f, 0600);
			fwrite($h, json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
			fclose($h);
			$args[] = "@{$f}";
		}

		$out = kn_script_run('kn-dev', $args, $ok);

		return array($ok, $out);
	}

	static function on($server, $args, $data = null)
	{
		return KnClam::local($server) ? self::run($args, $data) : rl_exec_get(null, $server, array('KnDev', 'run'), array($args, $data));
	}

	/** the JSON answer: [data, null] or [null, error] */
	static function ask($server, $args, $data = null)
	{
		list($ok, $out) = self::on($server, $args, $data);
		$d = json_decode((string)end($out), true);

		return ($ok && is_array($d)) ? array($d, null) : array(null, clamav::error($out));
	}

	// ------------------------------------------------------------------- what a server has

	/** ['node' => [24, 22], 'default' => 24, 'composer' => '2.9.1', 'clients' => true] of this machine, without starting anything */
	static function local()
	{
		static $d = null;

		if ($d === null) {
			$d = array('node' => array(), 'default' => 0, 'composer' => '', 'clients' => true);

			foreach ((array)glob(self::BASE . '/node/[0-9]*') as $p) {
				$d['node'][] = (int)basename($p);
			}

			rsort($d['node']);
			$d['default'] = $d['node'] ? (int)@readlink(self::BASE . '/node/default') : 0;
			$d['composer'] = trim((string)@file_get_contents(self::BASE . '/composer/version'));
			$c = json_decode((string)@file_get_contents(self::STATE . '/conf.json'), true);
			$d['clients'] = !is_array($c) || !isset($c['CLIENTS']) || ($c['CLIENTS'] === 'on');
		}

		return $d;
	}

	/** the same for any server; a slave: as the page of the administrator saw it last */
	static function info($server)
	{
		if (KnClam::local($server)) {
			return self::local();
		}

		$d = json_decode((string)@file_get_contents(self::SERVERS), true);

		return isset($d[$server]) ? $d[$server] : array('node' => array(), 'default' => 0, 'composer' => '', 'clients' => false);
	}

	/** $st: the answer of "kn-dev status" */
	static function remember($server, $st)
	{
		if (KnClam::local($server) || !isset($st['conf'])) {
			return;
		}

		$d = json_decode((string)@file_get_contents(self::SERVERS), true);
		$d = is_array($d) ? $d : array();
		$node = array();

		foreach ($st['node'] as $n) {
			if ($n['installed'] !== '') {
				$node[] = $n['major'];
			}
		}

		$new = array('node' => $node, 'default' => $st['default'], 'composer' => $st['composer'], 'clients' => ($st['conf']['CLIENTS'] === 'on'));

		if (!isset($d[$server]) || ($d[$server] !== $new)) {
			$d[$server] = $new;
			file_put_contents(self::SERVERS, json_encode($d));
		}
	}

	static function serverOf($client)
	{
		return empty($client->websyncserver) ? 'localhost' : $client->websyncserver;
	}

	/** may the pages of this account be used: $what is 'node' or 'composer' */
	static function enabled($client, $what)
	{
		global $login;

		if (!is_object($client) || ($client->getClass() !== 'client') || !$client->username) {
			return false;
		}

		$i = self::info(self::serverOf($client));

		return !empty($i[$what]) && ($i['clients'] || $login->isAdmin());
	}

	// ----------------------------------------------------------------------- applications

	/** applications the plan allows, null: any number */
	static function limit($client)
	{
		$n = isset($client->priv->nodeapp_num) ? $client->priv->nodeapp_num : null;

		return (($n === null) || ($n === '') || is_unlimited($n) || $client->isAdmin()) ? null : (int)$n;
	}

	/** the domains of an account on its web server */
	static function domains($client)
	{
		$db = new Sqlite(null, 'domain');
		$names = array();

		foreach ((array)$db->getRowsWhere("parent_clname = 'client-" . kn_sql_escape($client->nname) . "'", array('nname')) as $r) {
			$names[$r['nname']] = true;
		}

		$db = new Sqlite(null, 'web');
		$out = array();

		foreach ((array)$db->getRowsWhere("syncserver = '" . kn_sql_escape(self::serverOf($client)) . "'", array('nname')) as $r) {
			if (isset($names[$r['nname']])) {
				$out[] = $r['nname'];
			}
		}

		sort($out);

		return $out;
	}

	/** the configuration of the web server for a domain, after its applications changed */
	static function refreshDomain($domain)
	{
		$o = new Domain(null, 'localhost', $domain);
		$o->get();

		if ($o->dbaction === 'add') {
			return;
		}

		$web = $o->getObject('web');
		$web->setUpdateSubaction('create_config');
		$web->was();
	}

	static function count($client)
	{
		global $login;

		list($d) = self::ask(self::serverOf($client), array('apps', $client->username));

		if ($d) {
			$n = (string)count($d['apps']);
			$db = new Sqlite(null, 'client');
			$db->rawQuery("UPDATE client SET used_q_nodeapp_num = '{$n}' WHERE nname = '" . kn_sql_escape($client->nname) . "'");

			// the login is written again at the end of the page
			foreach (array($client, $login) as $o) {
				if (is_object($o) && ($o->nname === $client->nname) && isset($o->used)) {
					$o->used->nodeapp_num = $n;
				}
			}
		}
	}

	/** create or change an application: [answer of kn-dev, error] */
	static function save($client, $d)
	{
		global $gbl;

		$domain = strtolower(trim(isset($d['domain']) ? (string)$d['domain'] : ''));

		if (($domain !== '') && !in_array($domain, self::domains($client), true)) {
			return array(null, "{$domain} is not a domain of this account (on its web server).");
		}

		if (($domain !== '') && (strpos($gbl->getSyncClass(null, self::serverOf($client), 'web'), 'hiawatha') === 0)) {
			return array(null, 'Hiawatha is the web server and cannot serve Node.js applications: nginx, Apache or Lighttpd can.');
		}

		$max = self::limit($client);

		if ($max !== null) {
			$d['max'] = $max;
		}

		list($r, $err) = self::ask(self::serverOf($client), array('app-save', $client->username), $d);

		if (!$r) {
			return array(null, $err);
		}

		$old = isset($r['old']) ? $r['old'] : array('domain' => '', 'path' => '');

		if (($old['domain'] !== $domain) || ($old['path'] !== $r['app']['path'])) {
			foreach (array_unique(array_filter(array($old['domain'], $domain))) as $x) {
				self::refreshDomain($x);
			}
		}

		if (empty($r['old'])) {
			self::count($client);
		}

		return array($r, null);
	}

	/** remove an application, its files stay */
	static function delete($client, $name)
	{
		list($r, $err) = self::ask(self::serverOf($client), array('app-delete', $client->username, $name));

		if (!$r) {
			return array(null, $err);
		}

		if (($r['app']['domain'] !== '') && in_array($r['app']['domain'], self::domains($client), true)) {
			self::refreshDomain($r['app']['domain']);
		}

		self::count($client);

		return array($r, null);
	}

	/** the account is suspended, enabled again or removed (runs on its server) */
	static function suspend($user, $off)
	{
		self::run(array('suspend', $user, $off ? 'on' : 'off'));
	}

	static function forget($user)
	{
		if ((string)$user !== '') {
			self::run(array('forget', $user));
		}
	}

	// ---------------------------------------------------- the PHP versions, for composer in a shell

	private static function phpId($selected)
	{
		return preg_match('/^php\d+m$/D', (string)$selected) ? (string)$selected : 'php';
	}

	/** the configuration of a site was written (runs on its server) */
	static function siteChanged($user, $docroot, $selected)
	{
		$docroot = rtrim($docroot, '/');
		$line = $docroot . "\t" . self::phpId($selected) . "\n";

		if (is_dir(self::BASE . '/composer') && (strpos((string)@file_get_contents(self::BASE . "/accounts/{$user}/sites"), $line) === false)) {
			self::run(array('site', $user, $docroot, self::phpId($selected)));
		}
	}

	/** every site of a server, when Composer is installed on it */
	static function pushSites($server)
	{
		$db = new Sqlite(null, 'web');
		$map = array();

		foreach ((array)$db->getRowsWhere("syncserver = '" . kn_sql_escape($server) . "' AND parent_clname LIKE 'domain-%'",
			array('nname', 'customer_name', 'username', 'docroot', 'php_selected')) as $r) {
			if ($r['username'] && $r['customer_name']) {
				$map[$r['username']]["/home/{$r['customer_name']}/" . trim($r['docroot'] ? $r['docroot'] : $r['nname'], '/')] = self::phpId($r['php_selected']);
			}
		}

		return self::on($server, array('sites'), $map);
	}

	// ---------------------------------------------------------- for the templates of the web servers

	/** [path => port] of the applications of a domain, the longest path first (runs on its server) */
	static function webApps($domain, $user, $disabled = false)
	{
		$out = array();
		$d = $disabled ? null : json_decode((string)@file_get_contents(self::STATE . "/apps/{$user}.json"), true);

		foreach (isset($d['apps']) ? $d['apps'] : array() as $a) {
			if (($a['domain'] === strtolower($domain)) && preg_match('~^/[A-Za-z0-9_./-]*$~D', $a['path'])) {
				$out[$a['path']] = (int)$a['port'];
			}
		}

		uksort($out, function ($a, $b) { return strlen($b) - strlen($a) ?: strcmp($a, $b); });

		return $out;
	}

	/** nginx: the locations of the applications; one on "/" takes the place of the whole site */
	static function nginx($apps, $timeout)
	{
		$out = '';

		foreach ($apps as $path => $port) {
			$body = "\t\tproxy_pass http://127.0.0.1:{$port};\n"
				. "\t\tproxy_http_version 1.1;\n"
				. "\t\tproxy_set_header Upgrade \$http_upgrade;\n"
				. "\t\tproxy_set_header Connection \$kn_connection;\n"
				. "\t\tproxy_set_header Host \$host;\n"
				. "\t\tproxy_set_header X-Real-IP \$remote_addr;\n"
				. "\t\tproxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n"
				. "\t\tproxy_set_header X-Forwarded-Host \$host;\n"
				. "\t\tproxy_set_header X-Forwarded-Proto \$scheme;\n"
				. "\t\tproxy_set_header Proxy \"\";\n"
				. "\t\tproxy_redirect off;\n"
				. "\t\tproxy_buffering off;\n"
				. "\t\tproxy_read_timeout {$timeout}s;\n"
				. "\t\tclient_max_body_size 64M;\n"
				. "\t\tlimit_conn conn_limit_per_ip 200;\n"
				. "\t\tlimit_req zone=req_limit_per_ip burst=250 nodelay;\n";

			if ($path !== '/') {
				$out .= "\n\tlocation = {$path} {\n{$body}\t}\n";
				$path .= '/';
			}

			$out .= "\n\tlocation ^~ {$path} {\n{$body}\t}\n";
		}

		// "Connection: upgrade" only for WebSocket; set here, not with a map: the file of the http level may be the administrator's
		return $out ? "\n\t# Node.js applications\n\tset \$kn_connection \"\";\n\n\tif (\$http_upgrade) {\n\t\tset \$kn_connection upgrade;\n\t}\n{$out}" : '';
	}

	/** Apache, when it answers the visitors itself */
	static function apache($apps, $timeout)
	{
		$out = '';

		// the last matching Location decides: the shortest path first
		foreach (array_reverse($apps, true) as $path => $port) {
			$to = ($path === '/') ? '/' : $path;
			$out .= "\t\t<Location \"{$path}\">\n"
				. "\t\t\tProxyPass \"http://127.0.0.1:{$port}{$to}\" upgrade=websocket timeout={$timeout} retry=0\n"
				. "\t\t\tProxyErrorOverride Off\n"
				. "\t\t\tRequestHeader set X-Forwarded-Proto \"expr=%{REQUEST_SCHEME}\"\n"
				. "\t\t</Location>\n";
		}

		return $out ? "\n\t# Node.js applications\n\t<IfModule mod_proxy_http.c>\n\t\tProxyPreserveHost On\n{$out}"
			// Let's Encrypt, and the error pages of the server (an application that is stopped)
			. "\t\t<Location \"/.well-known/acme-challenge/\">\n\t\t\tProxyPass \"!\"\n\t\t</Location>\n"
			. "\t\t<Location \"/error/\">\n\t\t\tProxyPass \"!\"\n\t\t</Location>\n\t</IfModule>\n" : '';
	}

	static function lighttpd($apps)
	{
		$out = '';

		foreach (array_reverse($apps, true) as $path => $port) {
			$re = ($path === '/') ? '^/(?!\.well-known/acme-challenge/|error/)' : '^' . str_replace('.', '\.', $path) . '(/|$|\?)';
			$out .= "\n\t\$HTTP[\"url\"] =~ \"{$re}\" {\n"
				. "\t\tfastcgi.server = ()\n\t\tcgi.assign = ()\n"
				. "\t\tproxy.server = ( \"\" => (( \"host\" => \"127.0.0.1\", \"port\" => {$port} )) )\n"
				. "\t\tproxy.header = ( \"upgrade\" => \"enable\" )\n\t}\n";
		}

		return $out ? "\n\t# Node.js applications\n{$out}" : '';
	}

	// --------------------------------------------------------------------- shared by the pages

	static function badge($state)
	{
		list($c, $t) = isset(self::$states[$state]) ? self::$states[$state] : array('', $state);

		return "<span class=\"kn-av-badge {$c}\">{$t}</span>";
	}

	static function printMessage($msg)
	{
		if ($msg) {
			echo '<div class="kn-av-msg', $msg[0] ? '' : ' err', '" role="status">', KnClam::h($msg[1]), '</div>';
		}
	}

	/** where an application answers, as a link */
	static function url($a)
	{
		if ($a['domain'] === '') {
			return '<small>No domain: only http://127.0.0.1:' . (int)$a['port'] . ' on the server</small>';
		}

		$u = KnClam::h($a['domain'] . (($a['path'] === '/') ? '' : $a['path']));

		return "<a href=\"http://{$u}/\" target=\"_blank\" rel=\"noopener\">{$u}</a>";
	}

	static function reload($url)
	{
		echo '<script>setTimeout(function () { location.href = ', json_encode($url, JSON_HEX_TAG), '; }, 4000);</script>';
	}

	static function printStyle()
	{
		KnClam::printStyle();
?>
<style>
.kn-av textarea { box-sizing: border-box; width: 100%; padding: 6px 8px; border: 1px solid var(--c-bd); border-radius: 6px; background: var(--c-bg); color: var(--c-tx); font: 12.5px/1.5 var(--kn-mono, monospace); }
.kn-av-form label input[type=text] { width: 100%; }
.kn-av-row { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
.kn-av-row label { flex: 1 1 200px; }
.kn-av td a { color: var(--c-pri); }
.kn-av-acts form { margin: 0; }
.kn-av-acts a { padding: 6px 11px; border-radius: 7px; border: 1px solid var(--c-bd); color: var(--c-tx); text-decoration: none; }
</style>
<?php
	}

	/** npm or composer started from a page: its form was sent */
	static function startTask($client, $tool, $extra = array())
	{
		$cmd = clamav::post('kn_av_cmd');
		$args = trim((($cmd === 'other') ? '' : $cmd) . ' ' . clamav::post('kn_av_args'));

		if ($args === '') {
			return array(false, 'Choose a command.');
		}

		$d = array('tool' => $tool, 'dir' => clamav::post('kn_av_dir'), 'args' => $args) + $extra;
		list($ok, $out) = self::on(self::serverOf($client), array('task', $client->username), $d);

		return array($ok, $ok ? 'The command started; its output is below.' : clamav::error($out));
	}

	static function printTask($client)
	{
		list($t) = self::ask(self::serverOf($client), array('task-status', $client->username));

		if (!$t || (($t['log'] === '') && !$t['running'])) {
			return;
		}

		$state = $t['running'] ? array('warn', 'Running') : (($t['exit'] === 0) ? array('good', 'Finished') : array('bad', ($t['exit'] === null) ? 'Stopped' : "Error, exit {$t['exit']}"));
?>
	<div class="kn-av-card" id="kn-task">
		<div class="kn-av-head"><h3>Last command</h3><span class="kn-av-badge <?= $state[0] ?>"><?= $state[1] ?></span>
		<?php if ($t['running']) { echo clamav::form('task-stop', '', KnClam::url()); ?><button type="submit" class="kn-av-btn">Stop</button></form><?php } ?></div>
		<pre id="kn-task-log"><?= KnClam::h($t['log']) ?></pre>
	</div>
	<script>(function () { var p = document.getElementById('kn-task-log'); p.scrollTop = p.scrollHeight; })();</script>
<?php
		if ($t['running']) {
			self::reload(KnClam::url());
		}
	}

	/** folders with a package.json / composer.json: [dir => project] */
	static function projects($client, $file)
	{
		list($d) = self::ask(self::serverOf($client), array('projects', $client->username));
		$out = array();

		foreach ($d ? $d['projects'] : array() as $p) {
			if (($file === null) || in_array($file, $p['kinds'], true)) {
				$out[$p['dir']] = $p;
			}
		}

		return $out;
	}

	static function printFolderList($id, $dirs)
	{
		echo '<datalist id="', $id, '">';

		foreach ($dirs as $d) {
			echo '<option value="', KnClam::h(($d === '') ? '/' : $d), '"></option>';
		}

		echo '</datalist>';
	}

	static function options($list, $value)
	{
		foreach ($list as $k => $t) {
			echo '<option value="', KnClam::h($k), '"', ((string)$k === (string)$value) ? ' selected' : '', '>', KnClam::h($t), '</option>';
		}
	}
}

// ------------------------------------------------------- Admin > Server > Node.js & Composer

class devtools extends lxclass
{
	static $__desc = array("", "", "devtools");
	static $__desc_nname = array("", "", "devtools");
	static $__acdesc_show = array("", "", "devtools");

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'devtools';
	}

	function handlePost($server)
	{
		$do = clamav::post('kn_av_do');
		$v = clamav::post('kn_av_v');

		if (in_array($do, array('node-install', 'composer-install', 'update'), true)) {
			$args = array('install-bg', $do);

			if ($do === 'node-install') {
				$args[] = $v;
			}

			if ($do === 'composer-install') {
				KnDev::pushSites($server);
			}

			list($ok, $out) = KnDev::on($server, $args);

			return array($ok, $ok ? 'Started; this page shows the progress.' : clamav::error($out));
		}

		$simple = array(
			'node-default' => array(array('node-default', $v), "Node.js {$v} is now the default."),
			'node-remove' => array(array('node-remove', $v), "Node.js {$v} was removed."),
			'composer-remove' => array(array('composer-remove'), 'Composer was removed. The projects of the sites are not touched.'),
		);

		if (isset($simple[$do])) {
			list($ok, $out) = KnDev::on($server, $simple[$do][0]);

			return array($ok, $ok ? $simple[$do][1] : clamav::error($out));
		}

		if ($do === 'settings') {
			$args = array('set');

			foreach (array('CLIENTS', 'AUTO_UPDATE', 'MEM_MB', 'CPU', 'TOTAL_PCT', 'TASK_MEM_MB') as $k) {
				$args[] = "{$k}=" . clamav::post("kn_av_{$k}");
			}

			list($ok, $out) = KnDev::on($server, $args);

			return array($ok, $ok ? 'The settings were saved. A new memory or CPU limit applies when an application starts again.' : clamav::error($out));
		}

		if (($do === 'app') && preg_match('/^(start|stop|restart):([a-z0-9_.-]+):([a-z0-9-]+)$/D', $v, $m)) {
			list($r, $err) = KnDev::ask($server, array('app-do', $m[2], $m[3], $m[1]));

			return array((bool)$r, $r ? "{$m[3]} ({$m[2]}): " . strtolower(KnDev::$states[$r['app']['state']][1]) . '.' : $err);
		}

		return array(false, 'Unknown action.');
	}

	function showRawPrint($subaction = null)
	{
		global $login;

		if (!$login->isAdmin()) {
			print("<p>Available to the administrator only.</p>");

			return;
		}

		$p = $this->getParentO();
		$server = (is_object($p) && ((string)$p->nname !== '')) ? (string)$p->nname : 'localhost';
		$msg = null;

		if (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['kn_av_do'])) {
			$msg = $this->handlePost($server);
		}

		KnDev::printStyle();
		echo '<div class="kn-av">';
		KnDev::printMessage($msg);

		list(, $busy) = KnDev::on($server, array('installing'));

		if (end($busy) === 'yes') {
			list(, $log) = KnDev::on($server, array('log'));
			echo '<div class="kn-av-card"><h3>Installing...</h3><p>This page reloads by itself.</p><pre>', KnClam::h(implode("\n", (array)$log)), '</pre></div></div>';
			KnDev::reload(KnClam::url());

			return;
		}

		list($st, $err) = KnDev::ask($server, array('status'));

		if (!$st) {
			echo '<div class="kn-av-msg err">', KnClam::h($err), '</div></div>';

			return;
		}

		KnDev::remember($server, $st);
		list(, $log) = KnDev::on($server, array('log'));
		$last = (string)end($log);

		if (strpos($last, 'ERROR=') === 0) {
			echo '<div class="kn-av-msg err">The last installation failed: ', KnClam::h(substr($last, 6)), '</div>';
		}

		$tab = KnClam::get('kn_av_tab', array('apps', 'settings'));
?>
	<nav class="kn-av-tabs">
		<a href="<?= KnClam::h(KnClam::url()) ?>" class="<?= ($tab === '') ? 'on' : '' ?>">Versions</a>
		<a href="<?= KnClam::h(KnClam::url(array('tab' => 'apps'))) ?>" class="<?= ($tab === 'apps') ? 'on' : '' ?>">Applications (<?= count($st['apps']) ?>)</a>
		<a href="<?= KnClam::h(KnClam::url(array('tab' => 'settings'))) ?>" class="<?= ($tab === 'settings') ? 'on' : '' ?>">Settings</a>
	</nav>
<?php
		if ($tab === 'apps') {
			$this->printApps($st);
		} elseif ($tab === 'settings') {
			$this->printSettings($st['conf']);
		} else {
			$this->printVersions($st);
		}

		echo '</div>';
	}

	static function button($do, $v, $text, $class = '', $confirm = '')
	{
		$h = array('KnClam', 'h');

		return clamav::form($do) . '<input type="hidden" name="kn_av_v" value="' . $h($v) . '"><button type="submit" class="kn-av-btn ' . $class . '"'
			. (($confirm !== '') ? ' onclick="return confirm(\'' . $h($confirm) . '\');"' : '') . '>' . $h($text) . '</button></form>';
	}

	function printVersions($st)
	{
		$used = array();

		foreach ($st['apps'] as $a) {
			$used[$a['node']] = isset($used[$a['node']]) ? $used[$a['node']] + 1 : 1;
		}
?>
	<p>Several Node.js versions work side by side: every account and every application chooses one. The programs come from nodejs.org and getcomposer.org, checked with the published checksums.</p>
	<?php if ($st['error'] !== '') { ?><div class="kn-av-msg err"><?= KnClam::h($st['error']) ?></div><?php } ?>
	<?php if ($st['commands']) { ?><div class="kn-av-msg err">Not from KloxoNext and kept as they are, the shells use them: <?= KnClam::h(implode(', ', array_map(function ($c) { return "/usr/local/bin/{$c}"; }, $st['commands']))) ?></div><?php } ?>
	<?php if (!$st['nft']) { ?><div class="kn-av-msg err">The program nft (package nftables) is missing: the ports of the applications are not protected from other accounts.</div><?php } ?>
	<div class="kn-av-tablebox"><table>
		<thead><tr><th scope="col">Program</th><th scope="col">Installed</th><th scope="col">Newest release</th><th scope="col">Applications</th><th scope="col">Actions</th></tr></thead>
		<tbody>
		<?php foreach ($st['node'] as $n) { $m = $n['major']; $in = ($n['installed'] !== ''); ?>
		<tr>
			<td><strong>Node.js <?= (int)$m ?></strong><small><?= $n['lts'] ? 'Long-term support' : (($n['date'] !== '') ? 'Current' : 'Not supported any more') ?></small></td>
			<td><?= $in ? KnClam::h($n['installed']) : '-' ?><?= ($in && ($m === $st['default'])) ? ' <span class="kn-av-badge good">Default</span>' : '' ?></td>
			<td><?= KnClam::h($n['version']) ?></td>
			<td><?= isset($used[$m]) ? $used[$m] : 0 ?></td>
			<td><div class="kn-av-acts"><?php
				if (!$in) {
					echo self::button('node-install', $m, 'Install', 'primary');
				} else {
					if ($n['version'] !== $n['installed']) {
						echo self::button('node-install', $m, 'Update', 'primary');
					}

					if ($m !== $st['default']) {
						echo self::button('node-default', $m, 'Make default');
					}

					if (!isset($used[$m])) {
						echo self::button('node-remove', $m, 'Remove', 'danger', "Remove Node.js {$m}?");
					}
				}
			?></div></td>
		</tr>
		<?php } ?>
		<tr>
			<td><strong>Composer</strong><small>PHP packages</small></td>
			<td><?= ($st['composer'] !== '') ? KnClam::h($st['composer']) : '-' ?></td>
			<td>-</td><td>-</td>
			<td><div class="kn-av-acts"><?= self::button('composer-install', '', ($st['composer'] !== '') ? 'Update' : 'Install', 'primary') ?>
				<?= ($st['composer'] !== '') ? self::button('composer-remove', '', 'Remove', 'danger', 'Remove Composer?') : '' ?></div></td>
		</tr>
		</tbody>
	</table></div>
	<?php if ($st['enabled']) { ?>
	<div class="kn-av-head"><?= self::button('update', '', 'Update everything now') ?></div>
	<p>In a shell: <code>node</code>, <code>npm</code>, <code>npx</code>, <code>composer</code> and <code>nodeapp</code>. Another version for one command: <code>KN_NODE=22 npm ci</code>, <code>KN_PHP=8.4 composer install</code>.</p>
	<?php } ?>
<?php
	}

	function printApps($st)
	{
		if (!$st['apps']) {
			echo '<div class="kn-av-tablebox"><div class="kn-av-empty">No account has a Node.js application yet. They are created in Node.js Applications, in the menu of an account.</div></div>';

			return;
		}
?>
	<div class="kn-av-tablebox"><table>
		<thead><tr><th scope="col">Account</th><th scope="col">Application</th><th scope="col">Node.js</th><th scope="col">Memory</th><th scope="col">State</th><th scope="col">Actions</th></tr></thead>
		<tbody>
		<?php foreach ($st['apps'] as $a) { $id = "{$a['user']}:{$a['name']}"; $up = in_array($a['state'], array('running', 'silent', 'starting', 'crashing'), true); ?>
		<tr>
			<td><?= KnClam::h($a['user']) ?></td>
			<td><strong><?= KnClam::h($a['name']) ?></strong><small><?= KnDev::url($a) ?></small></td>
			<td><?= (int)$a['node'] ?></td>
			<td><?= $a['memory'] ? KnClam::size($a['memory']) : '-' ?></td>
			<td><?= KnDev::badge($a['state']) ?></td>
			<td><div class="kn-av-acts"><?php
				if ($a['state'] !== 'suspended') {
					echo self::button('app', ($up ? 'restart:' : 'start:') . $id, $up ? 'Restart' : 'Start');
					echo $up ? self::button('app', "stop:{$id}", 'Stop') : '';
				}
			?></div></td>
		</tr>
		<?php } ?>
		</tbody>
	</table></div>
<?php
	}

	function printSettings($c)
	{
		$h = array('KnClam', 'h');
		$onoff = array('on' => 'Yes', 'off' => 'No');
		$num = function ($k, $min, $max) use ($c, $h) {
			return "<input type=\"number\" id=\"kn_av_{$k}\" name=\"kn_av_{$k}\" min=\"{$min}\" max=\"{$max}\" value=\"" . $h($c[$k]) . '" required>';
		};
?>
	<?= clamav::form('settings', 'kn-av-card kn-av-form') ?>
		<label for="kn_av_CLIENTS">The accounts may use Node.js applications and Composer in the panel<?= clamav::select('CLIENTS', $c['CLIENTS'], $onoff) ?>
			<span>How many applications an account may have is in its plan (Node.js applications). In a shell the programs always work.</span></label>
		<label for="kn_av_AUTO_UPDATE">Install new releases every week<?= clamav::select('AUTO_UPDATE', $c['AUTO_UPDATE'], $onoff) ?>
			<span>Within the installed versions (24.1 to 24.2, never 24 to 26). The applications start again with the new release.</span></label>
		<label for="kn_av_MEM_MB">Memory of one application (MB)<?= $num('MEM_MB', 64, 65536) ?></label>
		<label for="kn_av_CPU">Processor of one application (%)<?= $num('CPU', 10, 6400) ?>
			<span>100 is one whole processor core.</span></label>
		<label for="kn_av_TASK_MEM_MB">Memory of npm and composer started from the panel (MB)<?= $num('TASK_MEM_MB', 256, 65536) ?></label>
		<label for="kn_av_TOTAL_PCT">Memory of all applications together (% of the server)<?= $num('TOTAL_PCT', 5, 95) ?></label>
		<div><button type="submit" class="kn-av-btn primary">Save</button></div>
	</form>
<?php
	}
}

// ------------------------------------------------------------ Account > Node.js Applications

class nodeapp extends lxclass
{
	static $__desc = array("", "", "nodeapp");
	static $__desc_nname = array("", "", "nodeapp");
	static $__acdesc_show = array("", "", "nodeapp");

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'nodeapp';
	}

	/** "KEY=VALUE" lines: [variables, error] */
	static function parseEnv($text)
	{
		$env = array();

		foreach (preg_split('/\r\n|\r|\n/', $text) as $l) {
			$l = trim($l);

			if (($l === '') || ($l[0] === '#')) {
				continue;
			}

			if (!preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/s', $l, $m)) {
				return array(null, "A variable is written KEY=VALUE, one on a line: {$l}");
			}

			$v = $m[2];

			// as in a .env file
			if ((strlen($v) > 1) && (($v[0] === '"') || ($v[0] === "'")) && (substr($v, -1) === $v[0])) {
				$v = substr($v, 1, -1);
			}

			$env[$m[1]] = $v;
		}

		return array($env, null);
	}

	function handlePost($client)
	{
		$do = clamav::post('kn_av_do');
		$name = clamav::post('kn_av_name');
		$server = KnDev::serverOf($client);

		if (($do === 'create') || ($do === 'change')) {
			list($env, $err) = self::parseEnv(clamav::post('kn_av_env'));

			if ($err) {
				return array(false, $err);
			}

			$d = array('new' => ($do === 'create'), 'name' => $name, 'env' => (object)$env);

			foreach (array('dir', 'node', 'start', 'mode', 'domain', 'path') as $k) {
				$d[$k] = clamav::post("kn_av_{$k}");
			}

			list($r, $err) = KnDev::save($client, $d);

			if (!$r) {
				return array(false, $err);
			}

			$t = ($do === 'create') ? "The application {$r['app']['name']} was created." : "The application {$r['app']['name']} was saved.";

			if (!empty($r['sample'])) {
				$t .= ' The folder was empty: it now has a small example, replace it with your files.';
			}

			return array(true, $t);
		}

		if (preg_match('/^(start|stop|restart)$/D', $do)) {
			list($r, $err) = KnDev::ask($server, array('app-do', $client->username, $name, $do));

			if (!$r) {
				return array(false, $err);
			}

			$bad = in_array($r['app']['state'], array('silent', 'crashing', 'failed'), true);

			return array(!$bad, "{$name}: " . strtolower(KnDev::$states[$r['app']['state']][1]) . ($bad ? '. See its log.' : '.'));
		}

		if ($do === 'delete') {
			list($r, $err) = KnDev::delete($client, $name);

			return array((bool)$r, $r ? "The application {$name} was removed. Its files are still in {$r['app']['dir']}." : $err);
		}

		if ($do === 'account') {
			list($ok, $out) = KnDev::on($server, array('account', $client->username, clamav::post('kn_av_node')));

			return array($ok, $ok ? 'Saved. The shell uses it from the next command.' : clamav::error($out));
		}

		if ($do === 'task') {
			return KnDev::startTask($client, 'npm', array('node' => clamav::post('kn_av_node')));
		}

		if ($do === 'task-stop') {
			KnDev::on($server, array('task-stop', $client->username));

			return array(true, 'The command was stopped.');
		}

		return array(false, 'Unknown action.');
	}

	function showRawPrint($subaction = null)
	{
		$client = $this->getParentO();

		KnDev::printStyle();
		echo '<div class="kn-av">';

		if (!KnDev::enabled($client, 'node')) {
			echo '<p>Node.js is not enabled on this server.</p></div>';

			return;
		}

		$tab = KnClam::get('kn_av_tab', array('new', 'edit', 'log', 'npm'));
		$name = KnClam::get('kn_av_name');
		$msg = null;

		if (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['kn_av_do'])) {
			$msg = $this->handlePost($client);

			// the form again only when it was refused
			if ($msg[0] && in_array($tab, array('new', 'edit'), true)) {
				$tab = '';
			}
		}

		KnDev::printMessage($msg);
		$server = KnDev::serverOf($client);
		list($d, $err) = KnDev::ask($server, array('apps', $client->username));
		$apps = $d ? $d['apps'] : array();
		$app = null;

		if (!$d) {
			echo '<div class="kn-av-msg err">', KnClam::h($err), '</div>';
		}

		foreach ($apps as $a) {
			if ($a['name'] === $name) {
				$app = $a;
			}
		}
?>
	<nav class="kn-av-tabs">
		<a href="<?= KnClam::h(KnClam::url()) ?>" class="<?= ($tab === '') ? 'on' : '' ?>">Applications</a>
		<a href="<?= KnClam::h(KnClam::url(array('tab' => 'new'))) ?>" class="<?= ($tab === 'new') ? 'on' : '' ?>">New application</a>
		<a href="<?= KnClam::h(KnClam::url(array('tab' => 'npm'))) ?>" class="<?= ($tab === 'npm') ? 'on' : '' ?>">npm</a>
	</nav>
<?php
		if ($tab === 'npm') {
			$this->printNpm($client, $apps);
		} elseif ($tab === 'new') {
			$this->printForm($client, null, count($apps));
		} elseif ($app && ($tab === 'edit')) {
			$this->printForm($client, $app, count($apps));
		} elseif ($app && ($tab === 'log')) {
			list($l) = KnDev::ask($server, array('app-log', $client->username, $name));
			echo '<div class="kn-av-card"><div class="kn-av-head"><h3>Log of ', KnClam::h($name), '</h3>', KnDev::badge($app['state']), '</div><pre id="kn-app-log">',
				KnClam::h(($l && ($l['log'] !== '')) ? $l['log'] : 'Nothing yet.'), '</pre><p>The whole file: logs/nodeapp-', KnClam::h($name), '.log in your home folder.</p></div>';
			echo '<script>(function () { var p = document.getElementById("kn-app-log"); p.scrollTop = p.scrollHeight; })();</script>';
		} else {
			$this->printList($client, $apps);
		}

		echo '</div>';
	}

	function printList($client, $apps)
	{
		$i = KnDev::info(KnDev::serverOf($client));
		$max = KnDev::limit($client);

		if (!$apps) {
			echo '<div class="kn-av-tablebox"><div class="kn-av-empty">No application yet. Create one under New application: it runs all the time and answers on one of your domains.</div></div>';
		} else {
			$mine = KnDev::domains($client);
?>
	<div class="kn-av-tablebox"><table>
		<thead><tr><th scope="col">Application</th><th scope="col">Folder and start</th><th scope="col">Node.js</th><th scope="col">State</th><th scope="col">Actions</th></tr></thead>
		<tbody>
		<?php foreach ($apps as $a) { $up = in_array($a['state'], array('running', 'silent', 'starting', 'crashing'), true); ?>
		<tr>
			<td><strong><?= KnClam::h($a['name']) ?></strong><small><?= KnDev::url($a) ?></small>
				<?php if (($a['domain'] !== '') && !in_array($a['domain'], $mine, true)) { ?><small>This domain is not in the account any more.</small><?php } ?></td>
			<td><code><?= KnClam::h($a['dir']) ?></code><small><?= KnClam::h($a['start']) ?>, <?= KnClam::h($a['mode']) ?></small></td>
			<td><?= (int)$a['node'] ?></td>
			<td><?= KnDev::badge($a['state']) ?><small><?= $a['since'] ? 'since ' . KnClam::date($a['since']) : '' ?><?= $a['memory'] ? ', ' . KnClam::size($a['memory']) : '' ?></small>
				<?php if ($a['state'] === 'silent') { ?><small>It must listen on the port in the variable PORT (<?= (int)$a['port'] ?>).</small><?php } ?></td>
			<td><div class="kn-av-acts"><?php
				$b = function ($do, $text, $class = '', $confirm = '') use ($a) {
					echo clamav::form($do, '', KnClam::url()), '<input type="hidden" name="kn_av_name" value="', KnClam::h($a['name']), '"><button type="submit" class="kn-av-btn ', $class, '"',
						$confirm ? " onclick=\"return confirm('" . KnClam::h($confirm) . "');\"" : '', '>', $text, '</button></form>';
				};

				if ($a['state'] !== 'suspended') {
					$b($up ? 'restart' : 'start', $up ? 'Restart' : 'Start', $up ? '' : 'primary');

					if ($up) {
						$b('stop', 'Stop');
					}
				}

				foreach (array('log' => 'Log', 'edit' => 'Edit') as $t => $text) {
					echo '<a href="', KnClam::h(KnClam::url(array('tab' => $t, 'name' => $a['name']))), '">', $text, '</a>';
				}

				$b('delete', 'Delete', 'danger', "Delete the application {$a['name']}? Its files are kept.");
			?></div></td>
		</tr>
		<?php } ?>
		</tbody>
	</table></div>
<?php
		}

		list($v) = KnDev::ask(KnDev::serverOf($client), array('versions', $client->username));
		$list = array(0 => "Default of the server ({$i['default']})");

		foreach ($i['node'] as $n) {
			$list[$n] = "Node.js {$n}";
		}
?>
	<?php if ($max !== null) { ?><p>Your plan allows <?= $max ?> Node.js application<?= ($max === 1) ? '' : 's' ?>, <?= count($apps) ?> used.</p><?php } ?>
	<?= clamav::form('account', 'kn-av-card') ?>
		<h3>Node.js in the shell and for new applications</h3>
		<div class="kn-av-head"><select name="kn_av_node" aria-label="Node.js version"><?php KnDev::options($list, $v ? $v['account'] : 0); ?></select><button type="submit" class="kn-av-btn">Save</button></div>
		<p>With shell access: <code>node</code>, <code>npm</code>, <code>npx</code>, and <code>nodeapp</code> for these applications (<code>nodeapp list</code>, <code>nodeapp restart name</code>, <code>nodeapp logs name -f</code>). A file .nvmrc in a project chooses its version.</p>
	</form>
<?php
	}

	function printForm($client, $a, $count)
	{
		$h = array('KnClam', 'h');
		$i = KnDev::info(KnDev::serverOf($client));
		$max = KnDev::limit($client);

		if (!$a && ($max !== null) && ($count >= $max)) {
			echo '<p>Your plan allows ', $max, ' Node.js application', ($max === 1) ? '' : 's', ' and all are used.</p>';

			return;
		}

		$again = (clamav::post('kn_av_do') === ($a ? 'change' : 'create'));
		$val = function ($k, $d) use ($a, $again) { return $again ? clamav::post("kn_av_{$k}") : ($a ? $a[$k] : $d); };
		$env = '';

		foreach ($a ? $a['env'] : array() as $k => $v) {
			$env .= "{$k}={$v}\n";
		}

		$nodes = $a ? array() : array('' => 'Version of the account');

		foreach ($i['node'] as $n) {
			$nodes[$n] = "Node.js {$n}";
		}

		$domains = array('' => 'None: only for programs on this server');

		foreach (KnDev::domains($client) as $n) {
			$domains[$n] = $n;
		}

		$path = ltrim($val('path', ''), '/');
?>
	<?= clamav::form($a ? 'change' : 'create', 'kn-av-card kn-av-form') ?>
		<label for="kn_av_name">Name<input type="text" id="kn_av_name" name="kn_av_name" value="<?= $h($val('name', '')) ?>" maxlength="31" pattern="[a-z0-9][a-z0-9\-]*" required<?= $a ? ' readonly' : '' ?>>
			<span>Small letters, digits and "-".</span></label>
		<label for="kn_av_dir">Folder of the application<input type="text" id="kn_av_dir" name="kn_av_dir" value="<?= $h($val('dir', '')) ?>" list="kn-dirs" placeholder="apps/shop" required>
			<span>In your home folder, best outside the folder of a site. A new folder gets a small example.</span></label>
		<?php KnDev::printFolderList('kn-dirs', array_filter(array_keys(KnDev::projects($client, 'package.json')), 'strlen')); ?>
		<label for="kn_av_start">Start<input type="text" id="kn_av_start" name="kn_av_start" value="<?= $h($val('start', 'app.js')) ?>" list="kn-start" required>
			<span>A file (app.js, dist/server.js), "npm start" or "npm run name".</span></label>
		<datalist id="kn-start"><option value="app.js"></option><option value="server.js"></option><option value="index.js"></option><option value="npm start"></option></datalist>
		<label for="kn_av_node">Version<select id="kn_av_node" name="kn_av_node"><?php KnDev::options($nodes, $val('node', '')); ?></select></label>
		<label for="kn_av_mode">Mode (NODE_ENV)<select id="kn_av_mode" name="kn_av_mode"><?php KnDev::options(array('production' => 'production', 'development' => 'development'), $val('mode', 'production')); ?></select></label>
		<label for="kn_av_domain">Domain<select id="kn_av_domain" name="kn_av_domain"><?php KnDev::options($domains, $val('domain', '')); ?></select></label>
		<label for="kn_av_path">Path on the domain<input type="text" id="kn_av_path" name="kn_av_path" value="<?= $h($path) ?>" maxlength="200" placeholder="empty: the whole domain">
			<span>Empty: the application takes the place of the site. With a path (api), only that part, and the site keeps the rest. The application gets the whole address, path included.</span></label>
		<label for="kn_av_env">Variables<textarea id="kn_av_env" name="kn_av_env" rows="6" spellcheck="false" placeholder="DATABASE_URL=mysql://user:password@127.0.0.1/database"><?= $h($again ? clamav::post('kn_av_env') : $env) ?></textarea>
			<span>KEY=VALUE, one on a line. The server adds PORT, HOST, NODE_ENV and BASE_PATH; the application must listen on process.env.PORT.</span></label>
		<div><button type="submit" class="kn-av-btn primary"><?= $a ? 'Save and restart' : 'Create' ?></button></div>
	</form>
<?php
	}

	function printNpm($client, $apps)
	{
		$h = array('KnClam', 'h');
		$projects = KnDev::projects($client, 'package.json');
		$dirs = array_keys($projects);

		foreach ($apps as $a) {
			$dirs[] = $a['dir'];
		}

		$dirs = array_unique($dirs);
		$cmds = array('install' => 'npm install', 'ci' => 'npm ci (exactly package-lock.json)', 'run build' => 'npm run build', 'update' => 'npm update',
			'outdated' => 'npm outdated', 'audit' => 'npm audit', 'audit fix' => 'npm audit fix', 'ls --depth=0' => 'npm ls');

		foreach ($projects as $p) {
			foreach ($p['scripts'] as $s) {
				$cmds["run {$s}"] = "npm run {$s}";
			}
		}

		$cmds['run'] = 'npm run ...';
		$cmds['other'] = 'npm ... (written below)';
		$nodes = array('' => 'Version of the account or of .nvmrc');

		foreach (KnDev::info(KnDev::serverOf($client))['node'] as $n) {
			$nodes[$n] = "Node.js {$n}";
		}

		$dir = isset($_POST['kn_av_dir']) ? clamav::post('kn_av_dir') : (string)reset($dirs);
?>
	<?= clamav::form('task', 'kn-av-card kn-av-form') ?>
		<h3>Run npm</h3>
		<div class="kn-av-row">
		<label for="kn_npm_dir">Folder<input type="text" id="kn_npm_dir" name="kn_av_dir" value="<?= $h($dir) ?>" list="kn-dirs" required></label>
		<label for="kn_npm_cmd">Command<select id="kn_npm_cmd" name="kn_av_cmd"><?php KnDev::options($cmds, clamav::post('kn_av_cmd')); ?></select></label>
		<label for="kn_npm_args">More arguments<input type="text" id="kn_npm_args" name="kn_av_args" value="<?= $h(clamav::post('kn_av_args')) ?>" maxlength="900" placeholder="express --save"></label>
		<label for="kn_npm_node">Version<select id="kn_npm_node" name="kn_av_node"><?php KnDev::options($nodes, clamav::post('kn_av_node')); ?></select></label>
		</div>
		<?php KnDev::printFolderList('kn-dirs', $dirs); ?>
		<div><button type="submit" class="kn-av-btn primary">Run</button></div>
	</form>
<?php
		KnDev::printTask($client);
	}
}

// ------------------------------------------------------------------------ Account > Composer

class phpcomposer extends lxclass
{
	static $__desc = array("", "", "phpcomposer");
	static $__desc_nname = array("", "", "phpcomposer");
	static $__acdesc_show = array("", "", "phpcomposer");

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'phpcomposer';
	}

	function handlePost($client)
	{
		$do = clamav::post('kn_av_do');

		if ($do === 'task-stop') {
			KnDev::on(KnDev::serverOf($client), array('task-stop', $client->username));

			return array(true, 'The command was stopped.');
		}

		return ($do === 'task') ? KnDev::startTask($client, 'composer', array('php' => clamav::post('kn_av_php'))) : array(false, 'Unknown action.');
	}

	function showRawPrint($subaction = null)
	{
		$client = $this->getParentO();
		$h = array('KnClam', 'h');

		KnDev::printStyle();
		echo '<div class="kn-av">';

		if (!KnDev::enabled($client, 'composer')) {
			echo '<p>Composer is not enabled on this server.</p></div>';

			return;
		}

		if (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['kn_av_do'])) {
			KnDev::printMessage($this->handlePost($client));
		}

		$server = KnDev::serverOf($client);
		$projects = KnDev::projects($client, 'composer.json');
		$dirs = array_keys($projects);
		$db = new Sqlite(null, 'web');
		$home = $client->getPathFromName();

		foreach ((array)$db->getRowsWhere("customer_name = '" . kn_sql_escape($home) . "' AND syncserver = '" . kn_sql_escape($server) . "'", array('docroot')) as $r) {
			if (trim((string)$r['docroot'], '/') !== '') {
				$dirs[] = trim($r['docroot'], '/');
			}
		}

		$dirs = array_values(array_unique($dirs));
		$cmds = array('install' => 'composer install', 'install --no-dev --optimize-autoloader' => 'composer install --no-dev (live site)', 'update' => 'composer update',
			'require' => 'composer require ...', 'remove' => 'composer remove ...', 'dump-autoload --optimize' => 'composer dump-autoload', 'outdated' => 'composer outdated',
			'audit' => 'composer audit', 'validate' => 'composer validate', 'show' => 'composer show', 'run-script' => 'composer run-script ...',
			'create-project' => 'composer create-project ...', 'other' => 'composer ... (written below)');
		$php = array('' => 'Version of the site');

		foreach (KnPhp::choices($server) as $id => $v) {
			if ($id !== 'default') {
				$php[$v] = "PHP {$id}";
			}
		}

		$dir = isset($_POST['kn_av_dir']) ? clamav::post('kn_av_dir') : (string)reset($dirs);
		$i = KnDev::info($server);
?>
	<?= clamav::form('task', 'kn-av-card kn-av-form') ?>
		<h3>Run Composer <?= $h($i['composer']) ?></h3>
		<div class="kn-av-row">
		<label for="kn_composer_dir">Folder<input type="text" id="kn_composer_dir" name="kn_av_dir" value="<?= $h($dir) ?>" list="kn-dirs" required></label>
		<label for="kn_composer_cmd">Command<select id="kn_composer_cmd" name="kn_av_cmd"><?php KnDev::options($cmds, clamav::post('kn_av_cmd')); ?></select></label>
		<label for="kn_composer_args">More arguments<input type="text" id="kn_composer_args" name="kn_av_args" value="<?= $h(clamav::post('kn_av_args')) ?>" maxlength="900" placeholder="monolog/monolog:^3"></label>
		<label for="kn_composer_php">PHP<select id="kn_composer_php" name="kn_av_php"><?php KnDev::options($php, clamav::post('kn_av_php')); ?></select></label>
		</div>
		<?php KnDev::printFolderList('kn-dirs', $dirs); ?>
		<div><button type="submit" class="kn-av-btn primary">Run</button></div>
		<p>With shell access the command <code>composer</code> does the same, with the PHP version of the site whose folder you are in.</p>
	</form>
<?php
		KnDev::printTask($client);

		if ($projects) {
			echo '<div class="kn-av-card"><h3>Projects found</h3><p>', implode('<br>', array_map(function ($d) { return '<code>' . KnClam::h(($d === '') ? '/' : $d) . '</code>'; }, array_keys($projects))), '</p></div>';
		}

		echo '</div>';
	}
}
