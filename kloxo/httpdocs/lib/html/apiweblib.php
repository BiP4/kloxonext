<?php

// KloxoNext - what the REST API (lib/html/apiv1lib.php) does with the sites:
//   KnPhp  the PHP version of a domain, the same setting as Domain > Web Features
//   KnSsl  Let's Encrypt certificates, asked for in the background (bin/api/kn_ssl.php), and
//          the redirect from http to https, the same setting as Domain > Web Basics

class KnPhp
{
	/** the value of the panel for "the PHP version of the server" */
	const SERVER = '--PHP Used--';

	/** "8.4" for php84m, "default" for the version of the server */
	static function id($selected)
	{
		return preg_match('/^php(\d)(\d+)m$/D', (string)$selected, $m) ? "{$m[1]}.{$m[2]}" : 'default';
	}

	/** [id => value of the panel], what the sites on a server can use */
	static function choices($server = 'localhost')
	{
		$out = array('default' => self::SERVER);

		if (file_exists('../etc/flag/enablemultiplephp.flg')) {
			foreach ((array)rl_exec_get(null, $server, 'getMultiplePhpList', array()) as $v) {
				$id = self::id($v);

				if ($id !== 'default') {
					$out[$id] = $v;
				}
			}
		}

		return $out;
	}

	/** the version behind "default" */
	static function serverVersion()
	{
		$f = glob('../etc/flag/use_php*m.flg');
		$v = $f ? substr(basename($f[0], '.flg'), strlen('use_')) : getNativePhpBranch() . 'm';
		$id = self::id($v);

		return ($id !== 'default') ? $id : implode('.', array_slice(explode('.', getPhpVersion()), 0, 2));
	}

	/** Apache can use another version for a site only through PHP-FPM */
	static function selectable($web)
	{
		global $gbl;

		$driver = $gbl->getSyncClass(null, $web->syncserver, 'web');
		$apache = ($driver === 'apache') || ((strpos($driver, 'proxy') !== false) && ($web->web_selected !== 'front-end'));

		return !$apache || preg_match('/php-fpm|proxy_fcgi/', (string)db_get_value('serverweb', "pserver-{$web->syncserver}", 'php_type'));
	}

	/**
	 * The PHP-FPM pool of an account, after its domain is in the database: fixphp reads it from
	 * there. Without this the first site of an account answered 503 until the next change.
	 */
	static function poolLater($client)
	{
		static $asked = array();

		if (isset($asked[$client])) {
			return;
		}

		$asked[$client] = true;

		kn_register_shutdown(function () use ($client) {
			lxshell_return('sh', '/script/fixphp', "--client={$client}", '--nolog');
			createRestartFile('reload-php-fpm');
		});
	}

	static function set($web, $value)
	{
		if (self::id($web->php_selected) === self::id($value)) {
			return;
		}

		$web->php_selected = $value;
		$web->setUpdateSubaction('create_config');
		$web->was();
	}
}

class KnSsl
{
	const DIR = '/var/lib/kloxo-ssl';
	const FILES = '/home/kloxo/ssl';
	const ACME = '/root/.acme.sh/acme.sh';

	/** a certificate that is valid for longer is not asked for again (Let's Encrypt has weekly limits) */
	const KEEP_DAYS = 30;

	static $types = array('letsencrypt' => 'letsencrypt', 'link' => 'linked', 'self' => 'self-signed');

	// ------------------------------------------------------------------- http to https

	/** the configuration of Lighttpd has no such redirect */
	static function canRedirect($web)
	{
		global $gbl;

		return strpos($gbl->getSyncClass(null, $web->syncserver, 'web'), 'lighttpd') !== 0;
	}

	static function setRedirect($web, $on)
	{
		if ($web->isOn('force_https_redirect') === $on) {
			return;
		}

		$web->force_https_redirect = $on ? 'on' : 'off';
		$web->setUpdateSubaction('create_config');
		$web->was();
	}

	// ------------------------------------------------------------------------- requests

	private static function save($domain, $job)
	{
		if (!is_dir(self::DIR)) {
			mkdir(self::DIR, 0700, true);
		}

		$f = self::DIR . "/{$domain}.json";

		return (file_put_contents("{$f}.new", json_encode($job)) !== false) && rename("{$f}.new", $f);
	}

	/** the lock of the request, null when it is running */
	private static function lock($domain)
	{
		$f = fopen(self::DIR . "/{$domain}.lock", 'c');

		return ($f && flock($f, LOCK_EX | LOCK_NB)) ? $f : null;
	}

	/** for the templates of the web servers: the site has files of its own (and they are not about to go, see withdraw) */
	static function usable($domain)
	{
		return file_exists(self::FILES . "/{$domain}.key") && (getenv('KN_SSL_GONE') !== (string)$domain);
	}

	/** the files of the certificate of a site, without .pem / .key: a wildcard, its own, or those of the server */
	static function fileFor($domain, $default)
	{
		return self::FILES . '/' . (KnWild::choose($domain) ?? (self::usable($domain) ? $domain : $default));
	}

	/**
	 * Before the files of a certificate are deleted: the configuration of the site without them.
	 * A web server that starts while a file named in its configuration is missing stays down.
	 */
	static function withdraw($domain)
	{
		putenv("KN_SSL_GONE={$domain}");
		lxshell_return('sh', '/script/fixweb', "--domain={$domain}");
		putenv('KN_SSL_GONE');
	}

	/** the last request for a domain of this account, or null */
	static function request($domain, $owner)
	{
		$j = json_decode((string)@file_get_contents(self::DIR . "/{$domain}.json"), true);

		if (!is_array($j) || ($j['owner'] !== $owner)) {
			return null;
		}

		if (($j['state'] === 'issuing') && ($j['started'] < (time() - 30)) && self::lock($domain)) {
			$j['state'] = 'failed';
			$j['error'] = 'The request was interrupted; send it again';
		}

		return $j;
	}

	static function forget($domain)
	{
		foreach (array('json', 'lock') as $k) {
			@unlink(self::DIR . "/{$domain}.{$k}");
		}
	}

	/** requests that nobody asks about any more */
	static function purge()
	{
		foreach ((array)glob(self::DIR . '/*') as $f) {
			if (is_file($f) && (filemtime($f) < (time() - (30 * 86400)))) {
				@unlink($f);
			}
		}
	}

	/** $names: null for the usual ones */
	static function start($domain, $owner, $names)
	{
		self::purge();
		$job = array('owner' => $owner, 'state' => 'issuing', 'names' => $names, 'started' => time(), 'error' => null);

		if (!self::save($domain, $job)) {
			return false;
		}

		lxshell_background('__path_php_path', '../bin/api/kn_ssl.php', $domain);

		return true;
	}

	/** the background part: a certificate that the domain has is replaced only when the new one is here */
	static function run($domain)
	{
		$job = json_decode((string)@file_get_contents(self::DIR . "/{$domain}.json"), true);
		$lock = is_array($job) ? self::lock($domain) : null;

		if (!$lock || ($job['state'] !== 'issuing')) {
			return false;
		}

		try {
			$o = new Domain(null, 'localhost', $domain);
			$o->get();

			if ($o->dbaction === 'add') {
				throw new Exception('The domain does not exist any more');
			}

			$web = $o->getObject('web');

			if ($job['names'] === null) {
				$job['names'] = self::usualNames($domain);
			}

			// shown while it runs
			$job['names'] = sslcert::certNames($domain, $job['names']);
			self::save($domain, $job);

			self::issue($web, $job);
			$job['state'] = 'issued';
		} catch (Throwable $e) {
			$job['state'] = 'failed';
			$value = isset($e->value) && is_scalar($e->value) ? trim((string)$e->value) : '';
			$job['error'] = trim(str_replace('_', ' ', $e->getMessage())) . (($value !== '') ? ": {$value}" : '');
		}

		self::save($domain, $job);

		return ($job['state'] === 'issued');
	}

	private static function issue($web, $job)
	{
		$data = array('key_bits_r' => '2048', 'subjectAltName_r' => implode(' ', $job['names']), 'emailAddress_r' => 'N/A');

		if (!self::row($web->nname)) {
			$p = array('nname' => $web->nname, 'upload' => 'letsencrypt', 'username' => $web->customer_name);

			foreach ($data as $k => $v) {
				$p["ssl_data_b_s_{$k}"] = $v;
			}

			do_desc_add($web, 'sslcert', $p);
			$web->was();

			return;
		}

		$cert = $web->getFromList('sslcert', $web->nname);
		$cert->ssl_data_b = new Ssl_data_b(null, null, $web->nname);

		foreach ($data as $k => $v) {
			$cert->ssl_data_b->$k = $v;
		}

		$cert->createLetsencrypt();
		$cert->add_type = 'letsencrypt';
		$cert->parent_domain = '';
		$cert->setUpdateSubaction();
		$cert->write();
		KnMail::scheduleRebuild();
	}

	// ---------------------------------------------------------------------------- names

	private static function addresses($name)
	{
		$v6 = (array)@dns_get_record($name, DNS_AAAA);

		return array_merge((array)(@gethostbynamel($name) ?: array()), array_column($v6, 'ipv6'));
	}

	/**
	 * The names that the form of the panel proposes, without those that do not lead where the
	 * domain leads: with one of them the certificate would be refused for all.
	 */
	static function usualNames($domain)
	{
		$db = new Sqlite(null, 'addondomain');
		$all = array($domain);

		foreach ((array)$db->getRowsWhere("ttype = 'parked' and parent_clname = 'domain-" . kn_sql_escape($domain) . "'", array('nname')) as $r) {
			$all[] = strtolower($r['nname']);
		}

		$home = self::addresses($domain);
		$out = array($domain);

		foreach ($all as $d) {
			foreach (array('', 'www.', 'cp.', 'stats.', 'webmail.', 'mail.') as $p) {
				if (array_intersect(self::addresses($p . $d), $home)) {
					$out[] = $p . $d;
				}
			}
		}

		return array_values(array_unique($out));
	}

	// ---------------------------------------------------------------------- certificate

	private static function row($domain)
	{
		$db = new Sqlite(null, 'sslcert');
		$r = $db->getRowsWhere("nname = '" . kn_sql_escape($domain) . "' and parent_clname = 'web-" . kn_sql_escape($domain) . "'",
			array('nname', 'add_type', 'parent_domain', 'text_crt_content'));

		return $r ? $r[0] : null;
	}

	/** the certificate of a domain, or null */
	static function certificate($domain)
	{
		$r = self::row($domain);

		if (!$r) {
			return null;
		}

		$x = @openssl_x509_parse((string)@file_get_contents(self::FILES . "/{$domain}.crt")) ?: @openssl_x509_parse((string)$r['text_crt_content']);
		$names = array();

		foreach (explode(',', (string)($x['extensions']['subjectAltName'] ?? '')) as $n) {
			if (stripos(trim($n), 'DNS:') === 0) {
				$names[] = strtolower(substr(trim($n), 4));
			}
		}

		$date = function ($t) { return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : null; };

		return array(
			'type' => self::$types[$r['add_type']] ?? 'uploaded',
			'issuer' => $x['issuer']['O'] ?? ($x['issuer']['CN'] ?? null),
			'names' => $names,
			'valid_from' => $date($x['validFrom_time_t'] ?? 0),
			'valid_until' => $date($x['validTo_time_t'] ?? 0),
			'valid' => $x && ($x['validFrom_time_t'] <= time()) && ($x['validTo_time_t'] > time()),
		);
	}

	/** is the certificate good enough not to ask for another one with these names? */
	static function enough($cert, $names)
	{
		foreach ((array)$names as $n) {
			if (!KnMail::covers($cert['names'], $n)) {
				return false;
			}
		}

		return $cert['valid'] && (strtotime($cert['valid_until']) > (time() + (self::KEEP_DAYS * 86400)));
	}
}
