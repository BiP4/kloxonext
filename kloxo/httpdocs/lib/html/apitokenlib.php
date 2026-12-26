<?php

// KloxoNext - API tokens: authentication of /api/v1/ and of the old webcommand.php.
//
//   kn_<id: 12 hex>_<secret: 48 hex>
//
//   - the secret (192 random bits) is shown once; only its SHA-256 is stored
//   - a token acts for the account that made it (administrator or reseller), limited by its
//     permissions, its list of addresses and its expiry date; it cannot change that account
//   - 10 failed logins from an address in 10 minutes: refused until the 10 minutes are over
//   - every request is written to log/api.log, without passwords and tokens
//
// Storage (root only, never part of the repository or of updates):
//   etc/conf/api/tokens/<id>.json, <id>.last    the tokens and their last use
//   etc/conf/api/settings.json                  {"legacy": "token|off"}
//   /var/lib/kloxo-api/                         counters, one-time login links

class KnApi
{
	const DIR = '/usr/local/lxlabs/kloxo/etc/conf/api';
	const RUN = '/var/lib/kloxo-api';
	const LOG = '/usr/local/lxlabs/kloxo/log/api.log';

	const TOKEN = '/^kn_([0-9a-f]{12})_([0-9a-f]{48})$/';

	const FAIL_MAX = 10;
	const FAIL_TIME = 600;
	const RATE_MAX = 300;
	const LINK_TIME = 60;

	static $scopes = array(
		'accounts:read' => 'See the accounts, their plan, status and usage',
		'accounts:write' => 'Create accounts, suspend and unsuspend them, change plan, password, e-mail and PHP version',
		'accounts:delete' => 'Delete accounts, with their sites and mail',
		'accounts:login' => 'Make one-time links that log in to an account',
		'domains:read' => 'See the domains of the accounts, their PHP version, SSL certificate and HTTPS redirect',
		'domains:write' => 'Add and delete domains, set their PHP version, SSL certificate and HTTPS redirect',
		'plans:read' => 'See the resource plans and the DNS templates',
	);

	static $legacyModes = array(
		'token' => 'On, with tokens',
		'off' => 'Off: only the new API (/api/v1/)',
	);

	// ------------------------------------------------------------------------ files

	static function dir($path)
	{
		if (!is_dir($path)) {
			@mkdir($path, 0700, true);
		}

		return $path;
	}

	static function save($file, $data)
	{
		self::dir(dirname($file));
		$tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
		$old = umask(0077);
		$ok = (file_put_contents($tmp, is_string($data) ? $data : json_encode($data)) !== false) && rename($tmp, $file);
		umask($old);

		return $ok;
	}

	static function load($file)
	{
		$d = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;

		return is_array($d) ? $d : array();
	}

	/** a counter that starts again every $time seconds; $add = 0 only reads it: [count, seconds left] */
	static function counter($kind, $key, $time, $add = 1)
	{
		$file = self::dir(self::RUN . '/' . $kind) . '/' . hash('sha256', $key);
		$now = time();

		if (!$add && !is_file($file)) {
			return array(0, 0);
		}

		$f = fopen($file, 'c+');

		if (!$f) {
			return array(0, 0);
		}

		flock($f, LOCK_EX);
		list($start, $n) = array_pad(array_map('intval', explode(' ', (string)stream_get_contents($f))), 2, 0);

		if (($now - $start) >= $time) {
			$start = $now;
			$n = 0;
		}

		if ($add) {
			$n += $add;
			ftruncate($f, 0);
			rewind($f);
			fwrite($f, "{$start} {$n}");
		}

		fclose($f);

		return array($n, max(1, $start + $time - $now));
	}

	/** old counters and login links that nobody used */
	static function purge()
	{
		foreach ((array)glob(self::RUN . '/*/*') as $f) {
			if (is_file($f) && (filemtime($f) < (time() - 3600))) {
				@unlink($f);
			}
		}
	}

	// --------------------------------------------------------------------- settings

	static function legacyMode()
	{
		$s = self::load(self::DIR . '/settings.json');

		return (isset($s['legacy']) && ($s['legacy'] === 'off')) ? 'off' : 'token';
	}

	static function setLegacyMode($mode)
	{
		return isset(self::$legacyModes[$mode]) && self::save(self::DIR . '/settings.json', array('legacy' => $mode));
	}

	// ------------------------------------------------------------------------ tokens

	/** @return array [token shown once, stored data] */
	static function create($owner, $name, $scopes, $ips = array(), $days = 0, $by = '')
	{
		$id = bin2hex(random_bytes(6));
		$secret = bin2hex(random_bytes(24));

		$t = array(
			'id' => $id,
			'name' => $name,
			'owner' => $owner,
			'hash' => hash('sha256', $secret),
			'scopes' => array_values(array_intersect(array_keys(self::$scopes), $scopes)),
			'ips' => array_values($ips),
			'created' => time(),
			'expires' => $days ? (time() + ($days * 86400)) : 0,
			'by' => $by,
		);

		if (!self::save(self::DIR . "/tokens/{$id}.json", $t)) {
			throw new RuntimeException('The token could not be saved in ' . self::DIR);
		}

		return array("kn_{$id}_{$secret}", $t);
	}

	/** the tokens of an account; null = of all accounts */
	static function tokens($owner = null)
	{
		$out = array();

		foreach ((array)glob(self::DIR . '/tokens/*.json') as $f) {
			$t = self::load($f);

			if (isset($t['id'], $t['owner']) && (($owner === null) || ($t['owner'] === $owner))) {
				$t['last'] = array_pad(explode(' ', trim((string)@file_get_contents(self::DIR . "/tokens/{$t['id']}.last"))), 2, '');
				$out[] = $t;
			}
		}

		usort($out, function ($a, $b) { return $b['created'] - $a['created']; });

		return $out;
	}

	static function revoke($id, $owner = null)
	{
		if (!preg_match('/^[0-9a-f]{12}$/', (string)$id)) {
			return false;
		}

		$t = self::load(self::DIR . "/tokens/{$id}.json");

		if (!$t || (($owner !== null) && ($t['owner'] !== $owner))) {
			return false;
		}

		@unlink(self::DIR . "/tokens/{$id}.last");

		return unlink(self::DIR . "/tokens/{$id}.json");
	}

	/** the account was deleted: a new one with the same name must not inherit its tokens */
	static function forget($owner)
	{
		foreach (self::tokens($owner) as $t) {
			self::revoke($t['id']);
		}
	}

	static function isToken($s)
	{
		return is_string($s) && (preg_match(self::TOKEN, $s) === 1);
	}

	/**
	 * May a token of $owner work on the account $name? Never on its own one or the administrator.
	 * MySQL finds "ADMIN" and "admin " as admin: only the exact form of a name is taken.
	 */
	static function targetOk($name, $owner)
	{
		return is_string($name) && (preg_match('/^[a-z0-9_.-]{1,64}$/D', $name) === 1)
			&& ($name !== 'admin') && ($name !== strtolower($owner));
	}

	static function can($token, $scope)
	{
		return ($scope === null) || in_array($scope, $token['scopes'], true);
	}

	// --------------------------------------------------------------------- addresses

	static function ip()
	{
		$ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';

		return (stripos($ip, '::ffff:') === 0) ? substr($ip, 7) : $ip;
	}

	static function isLocal($ip)
	{
		return ($ip === '::1') || (strpos($ip, '127.') === 0);
	}

	static function isHttps()
	{
		return (!empty($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] !== 'off'))
			|| (isset($_SERVER['HTTP_SCHEME']) && ($_SERVER['HTTP_SCHEME'] === 'https'));
	}

	/** an address or a network (CIDR), IPv4 or IPv6 */
	static function validNet($s)
	{
		list($a, $bits) = array_pad(explode('/', (string)$s, 2), 2, null);
		$bin = filter_var($a, FILTER_VALIDATE_IP) ? inet_pton($a) : false;

		return ($bin !== false) && (($bits === null) || (ctype_digit($bits) && ((int)$bits <= (strlen($bin) * 8))));
	}

	static function inNet($ip, $net)
	{
		list($a, $bits) = array_pad(explode('/', $net, 2), 2, null);
		$x = @inet_pton($ip);
		$y = @inet_pton($a);

		if (($x === false) || ($y === false) || (strlen($x) !== strlen($y))) {
			return false;
		}

		$bits = ($bits === null) ? (strlen($x) * 8) : (int)$bits;
		$bytes = intdiv($bits, 8);
		$rest = $bits % 8;

		if (substr($x, 0, $bytes) !== substr($y, 0, $bytes)) {
			return false;
		}

		$mask = 0xff & (0xff << (8 - $rest));

		return !$rest || ((ord($x[$bytes]) & $mask) === (ord($y[$bytes]) & $mask));
	}

	static function ipAllowed($ip, $nets)
	{
		foreach ($nets as $n) {
			if (self::inNet($ip, $n)) {
				return true;
			}
		}

		return !$nets;
	}

	// ---------------------------------------------------------------- authentication

	static function fail()
	{
		self::counter('fail', self::ip(), self::FAIL_TIME);
	}

	/** seconds until this address may try again; 0 = now */
	static function locked()
	{
		list($n, $left) = self::counter('fail', self::ip(), self::FAIL_TIME, 0);

		return ($n >= self::FAIL_MAX) ? $left : 0;
	}

	/** @return array [token data or null, HTTP status, code, message] */
	static function authenticate($raw)
	{
		$left = self::locked();

		if ($left) {
			return array(null, 429, 'too_many_attempts', "Too many failed logins from this address, try again in {$left} seconds");
		}

		$t = preg_match(self::TOKEN, (string)$raw, $m) ? self::load(self::DIR . "/tokens/{$m[1]}.json") : array();
		$known = isset($t['hash']) ? $t['hash'] : str_repeat('0', 64);

		if (!hash_equals($known, hash('sha256', isset($m[2]) ? $m[2] : '')) || !isset($t['id'])) {
			self::fail();

			return array(null, 401, 'invalid_token', 'The API token is missing or not valid');
		}

		if ($t['expires'] && ($t['expires'] < time())) {
			return array(null, 401, 'token_expired', 'The API token has expired');
		}

		if (!self::ipAllowed(self::ip(), $t['ips'])) {
			return array(null, 403, 'address_not_allowed', 'The API token may not be used from ' . self::ip());
		}

		list($n, $left) = self::counter('rate', $t['id'], 60);

		if ($n > self::RATE_MAX) {
			return array(null, 429, 'rate_limited', "Too many requests, try again in {$left} seconds");
		}

		self::save(self::DIR . "/tokens/{$t['id']}.last", time() . ' ' . self::ip());

		if (random_int(1, 200) === 1) {
			self::purge();
		}

		return array($t, 200, '', '');
	}

	/** $login = the account of the token; false when it no longer exists or is suspended */
	static function loginAs($token)
	{
		global $login;

		$o = kn_new_account_object('client', null, 'localhost', $token['owner']);
		$o->get();

		if (($o->dbaction === 'add') || !$o->isNotCustomer() || (!$o->isAdmin() && !$o->isOn('status'))) {
			return false;
		}

		$login = $o;

		return !$o->isBlocked();
	}

	// ------------------------------------------------------------ one-time login links

	static function makeLink($client, $by)
	{
		$code = bin2hex(random_bytes(24));
		self::save(self::RUN . '/link/' . hash('sha256', $code), array('client' => $client, 'by' => $by, 'expires' => time() + self::LINK_TIME));

		$host = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '';

		if (!preg_match('/^(\[[0-9a-fA-F:]+\]|[A-Za-z0-9._-]+)(:\d{1,5})?$/', $host)) {
			throw new RuntimeException('The request has no valid Host header');
		}

		return (self::isHttps() ? 'https' : 'http') . "://{$host}/api/login.php?code={$code}";
	}

	/** the link data, once; null when it is unknown, used or too old */
	static function useLink($code)
	{
		if (!is_string($code) || !preg_match('/^[0-9a-f]{48}$/', $code)) {
			return null;
		}

		$file = self::RUN . '/link/' . hash('sha256', $code);
		$mine = $file . '.' . bin2hex(random_bytes(6));

		if (!@rename($file, $mine)) {
			return null;
		}

		$d = self::load($mine);
		unlink($mine);

		return (isset($d['client']) && ($d['expires'] >= time())) ? $d : null;
	}

	// ---------------------------------------------------------------------------- log

	static function log($entry)
	{
		if (is_file(self::LOG) && (filesize(self::LOG) > 5000000)) {
			@rename(self::LOG, self::LOG . '.1');
		}

		// which program asked, as it names itself; never the address, it may hold a password
		$agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr(preg_replace('/[^\x20-\x7e]/', '', $_SERVER['HTTP_USER_AGENT']), 0, 160) : '';
		$entry = array('ts' => time(), 'ip' => self::ip()) + $entry + array('agent' => $agent);
		$old = umask(0077);
		file_put_contents(self::LOG, json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
		umask($old);
	}

	/** the newest entries; of one account, or of all with null */
	static function lastLog($owner = null, $max = 100)
	{
		$out = array();

		if (!is_file(self::LOG)) {
			return $out;
		}

		$f = fopen(self::LOG, 'r');
		fseek($f, max(0, filesize(self::LOG) - 1000000));

		while (($l = fgets($f)) !== false) {
			$d = json_decode($l, true);

			if (is_array($d) && (($owner === null) || (isset($d['owner']) && ($d['owner'] === $owner)))) {
				$out[] = $d;
			}
		}

		fclose($f);

		return array_reverse(array_slice($out, -$max));
	}

	/** request data for a log: no passwords, no tokens */
	static function redact($opt)
	{
		foreach ($opt as $k => $v) {
			if (preg_match('/pass|secret|token|hash/i', (string)$k) || self::isToken($v)) {
				$opt[$k] = '***';
			}
		}

		return $opt;
	}

	/** passwords that the old API wrote to log/web_command until this version */
	static function cleanOldLog()
	{
		$file = dirname(self::LOG) . '/web_command';

		if (is_file($file) && is_string($s = file_get_contents($file))) {
			$new = preg_replace("/^(\s*'[^'\n]*pass[^'\n]*' => )'(?!\*\*\*')(?:[^'\\\\]|\\\\.)*'/mi", "$1'***'", $s);

			if (is_string($new) && ($new !== $s)) {
				file_put_contents($file, $new, LOCK_EX);
			}
		}
	}

	// ------------------------------------------------------------ the old webcommand.php

	/** the permission a token needs for an old command; false = never with a token */
	static function legacyScope($opt)
	{
		$get = function ($k) use ($opt) { return (isset($opt[$k]) && is_string($opt[$k])) ? strtolower($opt[$k]) : ''; };
		$class = $get('class');

		switch ($get('action')) {
			case 'simplelist':
				$map = array('resourceplan' => 'plans:read', 'dnstemplate' => 'plans:read', 'pserver' => 'plans:read',
					'client' => 'accounts:read', 'domain' => 'domains:read');
				$r = $get('resource');

				return isset($map[$r]) ? $map[$r] : false;

			case 'getproperty':
				$map = array('' => 'accounts:read', 'client' => 'accounts:read', 'domain' => 'domains:read');

				return isset($map[$class]) ? $map[$class] : false;

			case 'add':
				$map = array('client' => 'accounts:write', 'domain' => 'domains:write');

				return isset($map[$class]) ? $map[$class] : false;

			case 'delete':
				$map = array('client' => 'accounts:delete', 'domain' => 'domains:write');

				return isset($map[$class]) ? $map[$class] : false;

			case 'update':
				$sub = array('enable', 'disable', 'toggle_status', 'change_plan', 'password', 'information', 'limit');

				return (($class === 'client') && in_array($get('subaction'), $sub, true)) ? 'accounts:write' : false;
		}

		return false;
	}

	/** a class of the panel, as a name in a web command */
	static function classOk($class)
	{
		return is_string($class) && preg_match('/^[a-z][a-z0-9_]{0,40}$/i', $class) && is_subclass_of($class, 'lxclass');
	}
}
