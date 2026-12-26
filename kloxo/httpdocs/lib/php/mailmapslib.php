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

		// certificates of the domains for mail.<domain> (TLS SNI) and for the panel
		self::applySni($domains);
		KnPanelSsl::apply();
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

	public static function rows($table)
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

	// ------------------------------------------------------------ TLS SNI

	// key + certificate + chain per name, read by Postfix (postmap -F) and Dovecot
	const SNI_DIR = '/etc/dovecot/kloxo/sni';
	const SNI_MAP = 'sni_maps';
	// after 99-kloxonext.conf (the global ssl_cert must come before the filters)
	const SNI_DOVECOT = '/etc/dovecot/conf.d/zz-kloxonext-sni.conf';
	const SNI_STATE = '/usr/local/lxlabs/kloxo/etc/conf/mail-sni.state';
	const SSL_DIR = '/home/kloxo/ssl';

	/** a certificate name ('*.example.com' included) valid for $host */
	private static function certCovers(array $names, $host)
	{
		foreach ($names as $n) {
			if ($n === $host) {
				return true;
			}

			if ((strpos($n, '*.') === 0) && (substr_count($host, '.') === substr_count($n, '.'))
					&& (substr($host, -(strlen($n) - 1)) === substr($n, 1))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * SSL certificate of a domain (Domain > SSL, Let's Encrypt included) when it is not
	 * expired and matches its key: ['pem' => key + certificate + chain, 'names' => [...]],
	 * otherwise null. Used for mail (Postfix / Dovecot) and the panel (KnPanelSsl).
	 */
	public static function domainCert($dom)
	{
		$dom = strtolower(trim((string)$dom));

		if (($dom === '') || (strpos($dom, '/') !== false)) {
			return null;
		}

		// a wildcard, when the site uses one
		$base = self::SSL_DIR . '/' . (KnWild::choose($dom) ?? $dom);

		if (!is_file("{$base}.crt") || !is_file("{$base}.key")) {
			return null;
		}

		$crt = trim((string)@file_get_contents("{$base}.crt"));
		$key = trim((string)@file_get_contents("{$base}.key"));
		$ca = is_file("{$base}.ca") ? trim((string)@file_get_contents("{$base}.ca")) : '';
		$x = @openssl_x509_parse($crt);

		if (!$x || (($x['validTo_time_t'] ?? 0) <= time()) || !@openssl_x509_check_private_key($crt, $key)) {
			return null;
		}

		$names = array();

		foreach (explode(',', (string)($x['extensions']['subjectAltName'] ?? '')) as $n) {
			if (stripos(trim($n), 'DNS:') === 0) {
				$names[] = strtolower(trim(substr(trim($n), 4)));
			}
		}

		if (!$names && !empty($x['subject']['CN'])) {
			$names[] = strtolower((string)$x['subject']['CN']);
		}

		return array('pem' => $key . "\n" . $crt . (($ca !== '') ? "\n" . $ca : '') . "\n", 'names' => $names);
	}

	/** public form of certCovers (the panel uses it too) */
	public static function covers(array $names, $host)
	{
		return self::certCovers($names, $host);
	}

	/**
	 * [name => key + certificate + chain]: mail.<domain> and <domain> for every mail
	 * domain whose SSL certificate (Domain > SSL, Let's Encrypt with mail.<domain>) is
	 * valid for the name, not expired and matches its key. The other names get the
	 * certificate of the server (its hostname).
	 */
	public static function sniPlan(array $domains = null)
	{
		$plan = array();

		if ($domains === null) {
			$domains = (array)self::rows('mmail');
		}

		foreach ($domains as $d) {
			$dom = strtolower(trim((string)(is_array($d) ? $d['nname'] : $d)));
			$c = self::domainCert($dom);

			if ($c === null) {
				continue;
			}

			foreach (array("mail.{$dom}", $dom) as $host) {
				if (self::certCovers($c['names'], $host)) {
					$plan[$host] = $c['pem'];
				}
			}
		}

		ksort($plan);

		return $plan;
	}

	/**
	 * Postfix (tls_server_sni_maps) and Dovecot (local_name) answer mail.<domain> with
	 * the certificate of the domain; mail still leaves with the server name (myhostname,
	 * the name of the reverse DNS). Returns true when the configuration changed.
	 */
	public static function applySni(array $domains = null, $force = false)
	{
		if (!is_dir(self::PF_DIR) || !is_executable('/usr/sbin/postconf')) {
			return false;
		}

		$plan = self::sniPlan($domains);
		$dc24 = self::dovecot24();
		$map = self::PF_DIR . '/' . self::SNI_MAP;
		$state = hash('sha256', json_encode($plan) . ($dc24 ? '|2.4' : '|2.3') . '|' . self::dbType());

		if (!$force && (trim((string)@file_get_contents(self::SNI_STATE)) === $state) && is_file($map)) {
			return false;
		}

		@mkdir(self::SNI_DIR, 0700, true);
		@chmod(self::SNI_DIR, 0700);

		foreach ((array)glob(self::SNI_DIR . '/*.pem') as $f) {
			if (!isset($plan[basename($f, '.pem')])) {
				@unlink($f);
			}
		}

		$pf = array();
		$dc = array();

		foreach ($plan as $host => $pem) {
			$file = self::SNI_DIR . "/{$host}.pem";
			self::writeFile($file, $pem, 0600, 'root', 'root');
			$pf[] = "{$host} {$file}";

			$dc[] = "local_name {$host} {\n" . ($dc24
				? "  ssl_server_cert_file = {$file}\n  ssl_server_key_file = {$file}\n"
				: "  ssl_cert = <{$file}\n  ssl_key = <{$file}\n") . "}\n";
		}

		// Postfix 3.4+: the files go into the table (-F), smtpd reads no key file
		self::writeFile($map, "# generated by KloxoNext - do not edit\n" . implode("\n", $pf) . "\n", 0600, 'root', 'root');
		exec("postmap -F " . escapeshellarg(self::dbType() . ":{$map}") . " 2>&1", $out, $ret);

		foreach (array('db', 'lmdb') as $ext) {
			if (is_file("{$map}.{$ext}")) {
				@chmod("{$map}.{$ext}", 0600);
			}
		}

		if ($ret === 0) {
			exec("postconf -e " . escapeshellarg("tls_server_sni_maps=" . self::dbType() . ":{$map}") . " 2>&1");
		} else {
			exec("postconf -X tls_server_sni_maps 2>&1");
			self::log("SNI: postmap failed: " . implode(' ', (array)$out));
		}

		// Dovecot: the previous file back when the new one is refused
		$old = is_file(self::SNI_DOVECOT) ? (string)file_get_contents(self::SNI_DOVECOT) : null;
		self::writeFile(self::SNI_DOVECOT, "# generated by KloxoNext (mail.<domain> certificates) - do not edit\n" . implode("\n", $dc), 0644, 'root', 'root');

		$chk = array();
		exec("doveconf -n >/dev/null 2>&1", $chk, $rc);

		if ($rc !== 0) {
			self::log("SNI: the Dovecot configuration was refused; " . (($old === null) ? 'removed' : 'previous one kept'));

			if ($old === null) {
				@unlink(self::SNI_DOVECOT);
			} else {
				self::writeFile(self::SNI_DOVECOT, $old, 0644, 'root', 'root');
			}
		}

		exec("postfix check >/dev/null 2>&1 && systemctl reload postfix >/dev/null 2>&1");
		exec("systemctl reload dovecot >/dev/null 2>&1");

		@file_put_contents(self::SNI_STATE, $state . "\n");

		return true;
	}

	private static function log($msg)
	{
		@file_put_contents('/usr/local/lxlabs/kloxo/log/mail', date('H:i M/d/Y') . ": {$msg}\n", FILE_APPEND);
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
		$out = array('send' => array(), 'send6' => array(), 'spf4' => array(), 'spf6' => array(), 'local4' => array());
		$exclude = self::outgoingExclude();

		$nat = array();

		foreach (self::ipFile(self::NAT_MAP) as $l) {
			$p = array_map('trim', explode(':', $l, 2));

			if ((count($p) === 2) && filter_var($p[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($p[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
				$nat[$p[1]] = $p[0];
			}
		}

		foreach (kn_server_addresses() as $a) {
			$ip = $a['ip'];

			if ($a['family'] === 6) {
				if ($a['public']) {
					$out['spf6'][$ip] = $ip;

					if (!in_array($ip, $exclude, true)) {
						$out['send6'][$ip] = $ip;
					}
				}

				continue;
			}

			$out['local4'][$ip] = $ip;

			if (isset($nat[$ip])) {
				$pub = $nat[$ip];
			} elseif ($a['public']) {
				$pub = $ip;
			} else {
				continue;
			}

			$out['spf4'][$pub] = $pub;

			if (!in_array($ip, $exclude, true) && !in_array($pub, $exclude, true)) {
				$out['send'][$ip] = $pub;
			}
		}

		foreach (array('send6', 'spf4', 'spf6', 'local4') as $k) {
			$out[$k] = array_values($out[$k]);
			natsort($out[$k]);
			$out[$k] = array_values($out[$k]);
		}

		ksort($out['send'], SORT_NATURAL);

		return $out;
	}

	const SENDER_MAP = 'kn_sender_ip';

	/**
	 * The plan of the outgoing addresses:
	 *   out  [transport => bind IPv4]   the shared IPv4, one chosen at random per message
	 *   ded  [transport => [v4, v6]]    one per client with dedicated addresses
	 *   dom  [domain => transport]      the domains of those clients
	 *   bind4 / bind6                   main.cf smtp_bind_address / smtp_bind_address6
	 * Addresses given to a client (Exclusive Client) are not shared; a family without a
	 * dedicated address uses the shared one. IPv6: every domain sends over IPv6 when the
	 * receiving server has it (the first shared public IPv6, or the client's own).
	 */
	public static function outgoingPlan()
	{
		$ips = self::serverIps();
		$ded = kn_dedicated_ips('localhost', true);
		$isDed = function ($ip) use ($ded) {
			return isset($ded['ip'][kn_ip_norm($ip)]);
		};

		$plan = array('out' => array(), 'ded' => array(), 'dom' => array(), 'bind4' => '', 'bind6' => '');
		$shared4 = array();

		foreach ($ips['send'] as $bind => $pub) {
			if (!$isDed($bind) && !$isDed($pub)) {
				$shared4[] = $bind;
			}
		}

		$shared6 = array_values(array_filter($ips['send6'], function ($ip) use ($isDed) {
			return !$isDed($ip);
		}));

		if (count($shared4) >= 2) {
			foreach ($shared4 as $i => $ip) {
				$plan['out']['kn_out' . ($i + 1)] = $ip;
			}
		} elseif ($shared4 && ((count($ips['spf4']) > 1) || $ded['client'])) {
			// one shared address among several: mail must not leave from a dedicated one
			$plan['bind4'] = $shared4[0];
		}

		if ($shared6 && ((count($ips['spf6']) > 1) || $ded['client'])) {
			$plan['bind6'] = $shared6[0];
		}

		$n = 0;
		$byClient = array();

		foreach ($ded['client'] as $c => $a) {
			$v4 = (($a['v4'] !== '') && isset($ips['send'][$a['v4']])) ? $a['v4'] : '';
			$v6 = (($a['v6'] !== '') && in_array(kn_ip_norm($a['v6']), array_map('kn_ip_norm', $ips['send6']), true)) ? $a['v6'] : '';

			if (($v4 === '') && ($v6 === '')) {
				continue;
			}

			$t = 'kn_ded' . (++$n);
			$plan['ded'][$t] = array($v4, $v6);
			$byClient[$c] = $t;
		}

		if ($byClient) {
			foreach ((array)self::rows('domain') as $d) {
				$own = kn_domain_dedicated((string)$d['nname']);

				if (($own['client'] !== '') && isset($byClient[$own['client']])) {
					$plan['dom'][strtolower((string)$d['nname'])] = $byClient[$own['client']];
				}
			}

			ksort($plan['dom']);
		}

		return $plan;
	}

	/**
	 * Postfix sends from every public IP of the server: one 'kn_outN' transport per shared
	 * IPv4 (smtp_bind_address), one chosen at random for every message (randmap); the
	 * domains of a client with dedicated addresses through its own 'kn_dedN' transport
	 * (sender map). IPv6 for every domain (smtp_bind_address6). Returns true when the
	 * configuration changed.
	 */
	public static function applyOutgoing()
	{
		if (!is_dir(self::PF_DIR) || !is_executable('/usr/sbin/postconf')) {
			return false;
		}

		$plan = self::outgoingPlan();
		$map = self::PF_DIR . '/' . self::SENDER_MAP;

		$want = array();

		if ($plan['dom']) {
			$want[] = "hash:{$map}";
		}

		if ($plan['out']) {
			$want[] = 'randmap:{' . implode(',', array_map(function ($t) { return "{$t}:"; }, array_keys($plan['out']))) . '}';
		}

		$wantMaps = implode(', ', $want);
		$state = hash('sha256', json_encode($plan));
		$maps = trim((string)shell_exec("postconf -h sender_dependent_default_transport_maps 2>/dev/null"));
		$ours = ($maps === '') || (strpos($maps, 'kn_out') !== false) || (strpos($maps, self::SENDER_MAP) !== false);

		if ((trim((string)@file_get_contents(self::OUT_STATE)) === $state) && (!$ours || ($maps === $wantMaps))) {
			return false;
		}

		// the transports of a previous configuration
		$cur = array();
		exec("postconf -M 2>/dev/null", $cur);

		foreach ($cur as $l) {
			if (preg_match('/^(kn_(?:out|ded)\d+)\s+unix\s/', $l, $m)) {
				exec("postconf -MX " . escapeshellarg("{$m[1]}/unix") . " 2>&1");
			}
		}

		$add = function ($t, $v4, $v6) {
			exec("postconf -M " . escapeshellarg("{$t}/unix={$t} unix - - n - - smtp") . " 2>&1");

			if ($v4 !== '') {
				exec("postconf -P " . escapeshellarg("{$t}/unix/smtp_bind_address={$v4}") . " 2>&1");
			}

			if ($v6 !== '') {
				exec("postconf -P " . escapeshellarg("{$t}/unix/smtp_bind_address6={$v6}") . " 2>&1");
			}

			exec("postconf -P " . escapeshellarg("{$t}/unix/syslog_name=postfix/out-" . (($v4 !== '') ? $v4 : $v6)) . " 2>&1");
		};

		foreach ($plan['out'] as $t => $ip) {
			$add($t, $ip, '');
		}

		// a dedicated family missing: the shared one (main.cf smtp_bind_address[6] or random)
		foreach ($plan['ded'] as $t => $a) {
			$add($t, $a[0], $a[1]);
		}

		$lines = array();

		foreach ($plan['dom'] as $d => $t) {
			$lines[] = "@{$d} {$t}:";
		}

		if ($lines) {
			self::writeFile($map, implode("\n", $lines) . "\n", 0644, 'root', 'root');
			exec("postmap " . escapeshellarg("hash:{$map}") . " 2>&1");
		} else {
			@unlink($map);
			@unlink("{$map}.db");
		}

		if ($ours) {
			if ($wantMaps !== '') {
				exec("postconf -e " . escapeshellarg("sender_dependent_default_transport_maps={$wantMaps}") . " 2>&1");
			} elseif ($maps !== '') {
				exec("postconf -X sender_dependent_default_transport_maps 2>&1");
			}
		}

		// the single-address setting of the previous version
		if (file_exists(self::OUT_STATE . '.bind')) {
			@rename(self::OUT_STATE . '.bind', self::OUT_STATE . '.bind4');
		}

		// main.cf bind addresses: only our own settings are changed or removed
		foreach (array('bind4' => 'smtp_bind_address', 'bind6' => 'smtp_bind_address6') as $k => $param) {
			$file = self::OUT_STATE . '.' . $k;
			$cur = trim((string)shell_exec("postconf -h {$param} 2>/dev/null"));
			$mine = trim((string)@file_get_contents($file));

			if ($plan[$k] !== '') {
				if (($cur === '') || ($cur === $mine)) {
					exec("postconf -e " . escapeshellarg("{$param}={$plan[$k]}") . " 2>&1");
					@file_put_contents($file, $plan[$k] . "\n");
				}
			} elseif (($mine !== '') && ($cur === $mine)) {
				exec("postconf -X {$param} 2>&1");
				@unlink($file);
			}
		}

		exec("postfix check >/dev/null 2>&1 && systemctl reload postfix >/dev/null 2>&1");

		@file_put_contents(self::OUT_STATE, $state . "\n");

		return true;
	}
}
