<?php

/**
 * KloxoNext - Postfix + Dovecot virtual mail.
 *
 * Instead of incremental per-object changes (the vpopmail way), every mail
 * change regenerates the complete Postfix maps and the Dovecot user file from
 * the Kloxo database. They are small text files, regeneration is cheap and the
 * result is always consistent with what the panel shows.
 *
 *   /etc/postfix/kloxo/virtual_domains     mail domains hosted here
 *   /etc/postfix/kloxo/virtual_mailboxes   user@domain -> local mailbox
 *   /etc/postfix/kloxo/virtual_aliases     forwards, catch-all, alias domains
 *   /etc/dovecot/kloxo/users               passwd-file: password hash + quota
 *   /home/vmail/<domain>/<user>/           Maildir + sieve (autoresponder, spam)
 *   /home/vmail/<domain>/<user>/.kloxo-spam   present: spam filter on (see /script/setup-spam)
 *
 * Delivery: Postfix -> Dovecot LMTP (sieve, quota). Authentication for IMAP,
 * POP3 and SMTP submission (SASL) is done by Dovecot.
 */
final class KnMail
{
	const VMAIL_HOME = '/home/vmail';
	const VMAIL_UID = 5000;
	const VMAIL_GID = 5000;
	const PF_DIR = '/etc/postfix/kloxo';
	const DC_USERS = '/etc/dovecot/kloxo/users';
	const SPAM_CONF = '/etc/dovecot/kloxo/spam/spam.conf';

	private static $scheduled = false;

	/**
	 * Drivers run before Kloxo writes the object to its database, so the maps
	 * are regenerated once, at the end of the request, from the committed data.
	 */
	public static function scheduleRebuild()
	{
		if (self::$scheduled) {
			return;
		}

		self::$scheduled = true;

		kn_register_shutdown(function () {
			try {
				KnMail::rebuild();
			} catch (Throwable $e) {
				@file_put_contents('/usr/local/lxlabs/kloxo/log/php-exceptions.log',
					date('c') . " KnMail::rebuild: " . $e->getMessage() . "\n", FILE_APPEND);
			}
		});
	}

	/** Regenerate every map and reload the daemons. */
	public static function rebuild()
	{
		$domains = self::rows('mmail');
		$accounts = self::rows('mailaccount');
		$forwards = self::rows('mailforward');

		$spamRows = array();

		foreach (self::rows('spam') as $s) {
			$spamRows[strtolower(trim((string)$s['nname']))] = $s;
		}

		$vdomains = array();
		$vmailboxes = array();
		$valiases = array();
		$dcusers = array();
		$aliasDomains = array();

		$local = array();

		foreach ($domains as $d) {
			$name = strtolower(trim($d['nname']));

			if ($name === '') {
				continue;
			}

			// alias ('forward') domains: every address goes to the target domain
			if (($d['ttype'] ?? '') === 'forward' && !empty($d['redirect_domain'])) {
				$aliasDomains[$name] = strtolower(trim($d['redirect_domain']));
				$vdomains[] = $name;

				continue;
			}

			// mail handled by an external server (MX elsewhere)
			if (($d['remotelocalflag'] ?? '') === 'remote') {
				continue;
			}

			$local[$name] = $d;
			$vdomains[] = $name;
		}

		foreach ($accounts as $a) {
			$addr = strtolower(trim($a['nname']));

			if (strpos($addr, '@') === false) {
				continue;
			}

			list($user, $dom) = explode('@', $addr, 2);

			if (!isset($local[$dom])) {
				continue;
			}

			$enabled = (($a['status'] ?? 'on') !== 'off') && (($local[$dom]['status'] ?? 'on') !== 'off');

			self::ensureMailbox($dom, $user);

			if (!$enabled) {
				continue;
			}

			$vmailboxes[] = "{$addr} {$dom}/{$user}/";

			// forwards of the account (+ local copy unless disabled)
			$targets = array();

			if (($a['forward_status'] ?? '') === 'on') {
				foreach (self::forwardList($a['ser_forward_a'] ?? '') as $f) {
					$f = trim($f);

					if ($f === '' || $f[0] === '|') {
						continue;   // pipes are not supported for virtual users
					}

					$targets[] = (strpos($f, '@') === false) ? "{$f}@{$dom}" : $f;
				}

				if (!empty($targets) && (($a['no_local_copy'] ?? '') !== 'on')) {
					array_unshift($targets, $addr);
				}
			}

			// every mailbox is listed in the alias map too (to itself when it has no
			// forward), otherwise a catch-all '@domain' alias would capture it
			if (empty($targets)) {
				$targets = array($addr);
			}

			$valiases[] = $addr . ' ' . implode(',', array_unique($targets));

			$quota = self::quotaMb($a['priv_q_maildisk_usage'] ?? '');
			// quota field name differs between Dovecot 2.3 and 2.4
			if ($quota > 0) {
				$extra = self::dovecot24() ? "userdb_quota_storage_size={$quota}M" : "userdb_quota_rule=*:storage={$quota}M";
			} else {
				$extra = '';
			}

			$hash = (string)($a['password'] ?? '');

			if ($hash === '' || $hash[0] !== '$') {
				$hash = '!';   // no usable hash: account cannot log in
			}

			$dcusers[] = "{$addr}:{CRYPT}{$hash}:" . self::VMAIL_UID . ':' . self::VMAIL_GID
				. '::' . self::VMAIL_HOME . "/{$dom}/{$user}::{$extra}";

			self::writeSieve($dom, $user, $a, $spamRows[$addr] ?? null);
		}

		// standalone forwards (Mail Forwards page)
		foreach ($forwards as $f) {
			$addr = strtolower(trim($f['nname']));
			$to = trim((string)($f['forwardaddress'] ?? ''));

			if ($addr === '' || $to === '' || $to[0] === '|') {
				continue;
			}

			$valiases[] = "{$addr} {$to}";
		}

		// catch-all: '--bounce--' (default), 'Delete' or a local account name
		foreach ($local as $dom => $d) {
			$c = trim((string)($d['catchall'] ?? ''));

			if ($c === '' || $c === '--bounce--') {
				continue;
			}

			$valiases[] = ($c === 'Delete') ? "@{$dom} devnull@localhost" : "@{$dom} {$c}@{$dom}";
		}

		foreach ($aliasDomains as $src => $dst) {
			$valiases[] = "@{$src} @{$dst}";
		}

		self::writeMap('virtual_domains', array_map(function ($d) { return "{$d} OK"; }, array_unique($vdomains)));
		self::writeMap('virtual_mailboxes', $vmailboxes);
		self::writeMap('virtual_aliases', $valiases);

		self::writeFile(self::DC_USERS, implode("\n", $dcusers) . "\n", 0640, 'root', 'dovecot');

		exec("postfix reload >/dev/null 2>&1");
	}

	/** Mailbox directory of an account (created on demand). */
	public static function mailboxDir($domain, $user)
	{
		return self::VMAIL_HOME . "/{$domain}/{$user}";
	}

	public static function ensureMailbox($domain, $user)
	{
		$dir = self::mailboxDir($domain, $user);

		if (!is_dir("{$dir}/Maildir/cur")) {
			foreach (array('cur', 'new', 'tmp') as $s) {
				@mkdir("{$dir}/Maildir/{$s}", 0700, true);
			}

			exec("chown -R " . self::VMAIL_UID . ":" . self::VMAIL_GID . " " . escapeshellarg(self::VMAIL_HOME . "/{$domain}"));
		}

		return $dir;
	}

	public static function removeMailbox($domain, $user = null)
	{
		$path = ($user === null) ? self::VMAIL_HOME . "/{$domain}" : self::mailboxDir($domain, $user);

		// keep the data: move aside instead of deleting (restorable by the admin)
		if (is_dir($path)) {
			@mkdir(self::VMAIL_HOME . "/.deleted", 0700, true);
			rename($path, self::VMAIL_HOME . "/.deleted/" . str_replace('/', '_', trim(substr($path, strlen(self::VMAIL_HOME)), '/')) . '.' . time());
		}
	}

	public static function diskUsage($address)
	{
		list($user, $dom) = array_pad(explode('@', $address, 2), 2, '');

		return lxfile_dirsize(self::mailboxDir($dom, $user));
	}

	// ---------------------------------------------------------------- helpers

	/** Postfix lookup table type: 'hash' (Berkeley DB) or 'lmdb' (EL10 dropped Berkeley DB) */
	public static function dbType()
	{
		static $t = null;

		if ($t === null) {
			$t = trim((string)shell_exec("postconf -h default_database_type 2>/dev/null")) ?: 'hash';
		}

		return $t;
	}

	public static function dovecot24()
	{
		static $v = null;

		if ($v === null) {
			$v = version_compare(trim((string)shell_exec("dovecot --version 2>/dev/null")), '2.4', '>=');
		}

		return $v;
	}

	private static function rows($table)
	{
		$db = new Sqlite(null, $table);
		$rows = $db->getTable();

		return is_array($rows) ? $rows : array();
	}

	private static function forwardList($ser)
	{
		if (!$ser) {
			return array();
		}

		$list = @unserialize(base64_decode($ser));
		$out = array();

		foreach ((array)$list as $o) {
			if (is_object($o) && isset($o->nname)) {
				$out[] = $o->nname;
			} elseif (is_string($o)) {
				$out[] = $o;
			}
		}

		return $out;
	}

	private static function quotaMb($v)
	{
		if ($v === '' || $v === null || is_unlimited($v)) {
			return 0;
		}

		return max(0, (int)$v);
	}

	/** Spam engine in use: spamassassin, bogofilter or none (/script/setup-spam). */
	public static function spamEngine()
	{
		static $e = null;

		if ($e === null) {
			$e = 'none';

			foreach ((array)@file(self::SPAM_CONF, FILE_IGNORE_NEW_LINES) as $l) {
				if (preg_match('/^ENGINE=(spamassassin|bogofilter|none)$/', trim($l), $m)) {
					$e = $m[1];
				}
			}
		}

		return $e;
	}

	/** Addresses / domains of a white or black list (ser_wlist_a / ser_blist_a). */
	public static function spamList($ser)
	{
		$out = array();

		class_exists('Spam');   // defines Wlist_a / Blist_a, needed to unserialize the list

		foreach (self::forwardList($ser) as $v) {
			$v = strtolower(trim($v));

			// user@domain.com, @domain.com or domain.com; '*' and '?' as wildcards
			if ($v !== '' && preg_match('/^[a-z0-9._%+*?@-]+$/', $v)) {
				$out[] = $v;
			}
		}

		return array_values(array_unique($out));
	}

	private static function sieveStrings($list)
	{
		return '["' . implode('", "', $list) . '"]';
	}

	/**
	 * Spam rules of an account. Delivery adds the headers (X-Spam-Level: one star
	 * per point of the SpamAssassin score; X-Bogosity), the account decides here.
	 */
	private static function spamRules($a, $sp, &$req)
	{
		$action = $a['filter_spam_status'] ?? '';

		// not chosen yet: the Junk folder
		if (!in_array($action, array('spambox', 'mailbox', 'delete'), true)) {
			$action = 'spambox';
		}

		if (self::spamEngine() === 'spamassassin') {
			$hit = (int)round((float)($sp['spam_hit'] ?? 5));
			$hit = ($hit < 1) ? 5 : min(30, $hit);
			$isSpam = 'header :contains "X-Spam-Level" "' . str_repeat('*', $hit) . '"';
		} else {
			$isSpam = 'header :matches "X-Bogosity" "Spam,*"';
		}

		$tests = array();

		foreach (array('white' => 'ser_wlist_a', 'black' => 'ser_blist_a') as $k => $field) {
			$addr = array();
			$doms = array();

			foreach (self::spamList($sp[$field] ?? '') as $v) {
				if (strpos($v, '@') === false) {
					$doms[] = $v;
				} elseif ($v[0] === '@') {
					$doms[] = substr($v, 1);
				} else {
					$addr[] = $v;
				}
			}

			$tests[$k] = array();

			if ($addr) {
				$tests[$k][] = 'address :all :matches "from" ' . self::sieveStrings($addr);
			}

			if ($doms) {
				$tests[$k][] = 'address :domain :matches "from" ' . self::sieveStrings($doms);
			}
		}

		$todo = array();
		$tag = trim(str_replace(array('"', '\\', "\r", "\n", '$'), '', (string)($sp['subject_tag'] ?? '')));

		if ($tag !== '' && $action !== 'delete') {
			$req[] = 'editheader';
			$req[] = 'variables';
			$todo[] = '  if header :matches "Subject" "*" {' . "\n"
				. '    set "subject" "${1}";' . "\n"
				. '  }' . "\n"
				. '  deleteheader "Subject";' . "\n"
				. '  addheader :last "Subject" "' . $tag . ' ${subject}";';
		}

		if ($action === 'spambox') {
			$todo[] = "  fileinto \"Junk\";\n  stop;";
		} elseif ($action === 'delete') {
			$todo[] = "  discard;\n  stop;";
		}

		if (!$todo) {
			$todo[] = '  keep;';
		}

		$cond = $tests['black'] ? 'anyof (' . $isSpam . ', ' . implode(', ', $tests['black']) . ')' : $isSpam;
		$rule = "if {$cond} {\n" . implode("\n", $todo) . "\n}";

		if ($tests['white']) {
			$w = (count($tests['white']) > 1) ? 'anyof (' . implode(', ', $tests['white']) . ')' : $tests['white'][0];
			$rule = "if not {$w} {\n" . preg_replace('/^/m', '  ', $rule) . "\n}";
		}

		return '# spam filter (' . self::spamEngine() . ", spam: {$action})\n" . $rule;
	}

	/** Sieve script: autoresponder (vacation) and spam filing. */
	private static function writeSieve($dom, $user, $a, $sp = null)
	{
		$home = self::mailboxDir($dom, $user);
		$rules = array();
		$req = array('fileinto');

		// spam filter: on for the account and an engine on the server
		$flag = "{$home}/.kloxo-spam";
		$spamOn = $sp && (($sp['status'] ?? 'on') !== 'off') && (self::spamEngine() !== 'none');

		if ($spamOn) {
			$rules[] = self::spamRules($a, $sp, $req);

			if (!file_exists($flag)) {
				self::writeFile($flag, "on\n", 0600, self::VMAIL_UID, self::VMAIL_GID);
			}
		} elseif (file_exists($flag)) {
			@unlink($flag);
		}

		if (($a['autorespond_status'] ?? '') === 'on' && !empty($a['autores_name'])) {
			$db = new Sqlite(null, 'autoresponder');
			$r = $db->getRowsWhere("nname = '" . kn_sql_escape($a['autores_name']) . "'");

			if (!empty($r[0])) {
				$req[] = 'vacation';
				$subj = addcslashes((string)($r[0]['reply_subject'] ?: 'Auto reply'), "\"\\");
				$msg = addcslashes((string)$r[0]['text_message'], "\"\\");
				$rules[] = "vacation :days 1 :subject \"{$subj}\" \"{$msg}\";";
			}
		}

		$script = "require [\"" . implode('", "', array_unique($req)) . "\"];\n\n" . implode("\n\n", $rules) . "\n";

		@mkdir("{$home}/sieve", 0700, true);
		@chown("{$home}/sieve", self::VMAIL_UID);
		@chgrp("{$home}/sieve", self::VMAIL_GID);
		self::writeFile("{$home}/sieve/kloxo.sieve", $script, 0600, self::VMAIL_UID, self::VMAIL_GID);

		$active = "{$home}/.dovecot.sieve";

		if (!is_link($active)) {
			@unlink($active);
			symlink('sieve/kloxo.sieve', $active);
			@lchown($active, self::VMAIL_UID);
		}
	}

	private static function writeMap($name, $lines)
	{
		sort($lines);
		$file = self::PF_DIR . "/{$name}";

		self::writeFile($file, "# generated by KloxoNext - do not edit\n" . implode("\n", $lines) . "\n", 0640, 'root', 'postfix');
		exec("postmap " . escapeshellarg(self::dbType() . ":{$file}") . " 2>&1", $out, $ret);
	}

	private static function writeFile($file, $content, $mode, $owner, $group)
	{
		@mkdir(dirname($file), 0755, true);

		$tmp = $file . '.tmp';
		file_put_contents($tmp, $content);
		chmod($tmp, $mode);
		@chown($tmp, $owner);
		@chgrp($tmp, $group);
		rename($tmp, $file);
	}

	// ------------------------------------------------------------ outgoing IPs

	// IPs of the server never used to send (one per line: without reverse DNS, blacklisted ...)
	const OUT_EXCLUDE = '/usr/local/lxlabs/kloxo/etc/conf/mail-outgoing-exclude';
	// servers behind NAT (KloxoNG format): 'public_ip:internal_ip' per line
	const NAT_MAP = '/usr/local/lxlabs/kloxo/etc/flag/manualoutgoingips.flg';
	const OUT_STATE = '/usr/local/lxlabs/kloxo/etc/conf/mail-outgoing-ips.state';

	/** IPs listed in a file (one per line, '#' comments) */
	private static function ipFile($file)
	{
		$out = array();

		foreach ((array)@file($file, FILE_IGNORE_NEW_LINES) as $l) {
			$l = trim(preg_replace('/#.*/', '', (string)$l));

			if ($l !== '') {
				$out[] = $l;
			}
		}

		return $out;
	}

	public static function outgoingExclude()
	{
		return array_values(array_filter(self::ipFile(self::OUT_EXCLUDE), function ($ip) {
			return (bool)filter_var($ip, FILTER_VALIDATE_IP);
		}));
	}

	/**
	 * The addresses of the server for mail:
	 *   send  [bind address => public address]  IPv4 Postfix sends from (rotation)
	 *   spf4  public IPv4, spf6 global IPv6     what the SPF records list
	 * Only public addresses are used (a LAN address would not reach the Internet), from
	 * the server's interfaces (container / VM bridges left out), or the internal address of
	 * a NAT pair. Without any public address there is no rotation (a single NAT'd server).
	 */
	public static function serverIps()
	{
		$out = array('send' => array(), 'spf4' => array(), 'spf6' => array(), 'local4' => array());
		$skip = '/^(lo|docker\d*|br-|virbr|veth|lxc|lxd|cni|flannel|kube|vnet|tap|podman|cali|weave)/';
		$public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		$exclude = self::outgoingExclude();

		$nat = array();

		foreach (self::ipFile(self::NAT_MAP) as $l) {
			$p = array_map('trim', explode(':', $l, 2));

			if ((count($p) === 2) && filter_var($p[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($p[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
				$nat[$p[1]] = $p[0];
			}
		}

		$lines = array();
		exec("ip -o addr show scope global 2>/dev/null", $lines);

		foreach ($lines as $l) {
			if (!preg_match('/^\d+:\s+(\S+?)(?:@\S+)?\s+(inet6?)\s+([0-9a-fA-F:.]+)\//', $l, $m) || preg_match($skip, $m[1])) {
				continue;
			}

			$ip = $m[3];

			if ($m[2] === 'inet6') {
				if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | $public) && !preg_match('/^fe80:/i', $ip)) {
					$out['spf6'][$ip] = $ip;
				}

				continue;
			}

			$out['local4'][$ip] = $ip;

			if (isset($nat[$ip])) {
				$pub = $nat[$ip];
			} elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $public)) {
				$pub = $ip;
			} else {
				continue;
			}

			$out['spf4'][$pub] = $pub;

			if (!in_array($ip, $exclude, true) && !in_array($pub, $exclude, true)) {
				$out['send'][$ip] = $pub;
			}
		}

		foreach (array('spf4', 'spf6', 'local4') as $k) {
			$out[$k] = array_values($out[$k]);
			natsort($out[$k]);
			$out[$k] = array_values($out[$k]);
		}

		ksort($out['send'], SORT_NATURAL);

		return $out;
	}

	/**
	 * Postfix sends from every public IPv4 of the server: one 'kn_outN' transport per address
	 * (smtp_bind_address), one chosen at random for every message (randmap). With a single
	 * address (or none) Postfix sends as before. Returns true when the configuration changed.
	 */
	public static function applyOutgoing()
	{
		if (!is_dir(self::PF_DIR) || !is_executable('/usr/sbin/postconf')) {
			return false;
		}

		$ips = self::serverIps();
		$send = array_keys($ips['send']);
		$state = implode(' ', $send);

		if ((trim((string)@file_get_contents(self::OUT_STATE)) === $state . "|" . count($ips['spf4'])) && self::outgoingInPlace(count($send))) {
			return false;
		}

		// the transports of a previous configuration
		$cur = array();
		exec("postconf -M 2>/dev/null", $cur);

		foreach ($cur as $l) {
			if (preg_match('/^(kn_out\d+)\s+unix\s/', $l, $m)) {
				exec("postconf -MX " . escapeshellarg("{$m[1]}/unix") . " 2>&1");
			}
		}

		$maps = trim((string)shell_exec("postconf -h sender_dependent_default_transport_maps 2>/dev/null"));

		if (count($send) >= 2) {
			$names = array();

			foreach ($send as $i => $ip) {
				$n = 'kn_out' . ($i + 1);
				$names[] = "{$n}:";

				exec("postconf -M " . escapeshellarg("{$n}/unix={$n} unix - - n - - smtp") . " 2>&1");
				exec("postconf -P " . escapeshellarg("{$n}/unix/smtp_bind_address={$ip}") . " 2>&1");
				exec("postconf -P " . escapeshellarg("{$n}/unix/syslog_name=postfix/out-{$ip}") . " 2>&1");
			}

			exec("postconf -e " . escapeshellarg('sender_dependent_default_transport_maps=randmap:{' . implode(',', $names) . '}') . " 2>&1");
		} elseif (($maps !== '') && (strpos($maps, 'kn_out') !== false)) {
			// back to a single address: only our own setting is removed
			exec("postconf -X sender_dependent_default_transport_maps 2>&1");
		}

		// one address allowed among several public ones (the others excluded): mail must not
		// leave from whichever the system picks - Postfix binds to the allowed one
		$bind = trim((string)shell_exec("postconf -h smtp_bind_address 2>/dev/null"));
		$ours = trim((string)@file_get_contents(self::OUT_STATE . '.bind'));

		if ((count($send) === 1) && (count($ips['spf4']) > 1)) {
			exec("postconf -e " . escapeshellarg("smtp_bind_address={$send[0]}") . " 2>&1");
			@file_put_contents(self::OUT_STATE . '.bind', $send[0] . "\n");
		} elseif (($ours !== '') && ($bind === $ours)) {
			exec("postconf -X smtp_bind_address 2>&1");
			@unlink(self::OUT_STATE . '.bind');
		}

		exec("postfix check >/dev/null 2>&1 && systemctl reload postfix >/dev/null 2>&1");

		@file_put_contents(self::OUT_STATE, $state . "|" . count($ips['spf4']) . "\n");

		return true;
	}

	private static function outgoingInPlace($count)
	{
		$maps = trim((string)shell_exec("postconf -h sender_dependent_default_transport_maps 2>/dev/null"));

		return ($count >= 2) ? (substr_count($maps, 'kn_out') === $count) : (strpos($maps, 'kn_out') === false);
	}
}
