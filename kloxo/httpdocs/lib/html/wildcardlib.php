<?php

// KloxoNext - wildcard certificates of Let's Encrypt (example.com and *.example.com), only for the
// domains the administrator asks for in Security > Wildcard Certificates or with sh /script/kn-wildcard.
//
// Let's Encrypt gives a wildcard only against a TXT record (dns-01). acme.sh asks for it through the
// hook file/acme.sh/dns_kloxo.sh; the record goes into the zone on its way to the name servers or to
// Cloudflare (kn_dns_get_subdomain_records), never into the DNS page of the domain.

class KnWild
{
	const DIR = '/var/lib/kloxo-ssl/wildcard';
	/** acme.sh has a home of its own here: the weekly job for the other certificates does not see them */
	const HOME = '/var/lib/kloxo-ssl/acme';
	const TXT = '/var/lib/kloxo-ssl/dns01.json';
	const WHY = '/var/lib/kloxo-ssl/dns01.error';
	/** the address of a DNS resolver, when the public ones do not see the zones of this server */
	const RESOLVER = '/var/lib/kloxo-ssl/resolver';
	const LOG = '/var/log/acme.sh/wildcard.log';
	const CRON = '/etc/cron.d/kloxo_wildcard';
	const PRE = '_wildcard.';
	/** a first request that failed is tried again every day, for this long */
	const RETRY_DAYS = 14;
	/** seconds until the name servers have to show a record */
	const WAIT = 180;

	static $states = array(
		'issuing' => array('warn', 'Working'), 'active' => array('good', 'Active'), 'failed' => array('bad', 'Failed'),
		'removing' => array('warn', 'Being removed'), 'expired' => array('bad', 'Expired'),
	);

	// ------------------------------------------------------------------------- state

	static function validName($d)
	{
		return is_string($d) && (strlen($d) < 230) && (preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D', $d) === 1);
	}

	private static function file($zone, $ext = 'json')
	{
		return self::DIR . "/{$zone}.{$ext}";
	}

	/** what is known about the wildcard of a domain; null when none was asked for */
	static function state($zone)
	{
		$j = self::validName($zone) ? json_decode((string)@file_get_contents(self::file($zone)), true) : null;

		return is_array($j) ? $j : null;
	}

	private static function save($zone, $j)
	{
		if (!is_dir(self::DIR)) {
			mkdir(self::DIR, 0700, true);
		}

		$f = self::file($zone);

		return (file_put_contents("{$f}.new", json_encode($j, JSON_INVALID_UTF8_SUBSTITUTE)) !== false) && rename("{$f}.new", $f);
	}

	private static function set($zone, $add)
	{
		return self::save($zone, array_merge((array)self::state($zone), $add));
	}

	static function zones()
	{
		$out = array();

		foreach ((array)glob(self::DIR . '/*.json') as $f) {
			$out[] = basename($f, '.json');
		}

		return $out;
	}

	private static function lock($zone, $wait = false)
	{
		$f = fopen(self::file($zone, 'lock'), 'c');

		return ($f && flock($f, $wait ? LOCK_EX : (LOCK_EX | LOCK_NB))) ? $f : null;
	}

	// ------------------------------------------------------- which certificate a site uses

	/** certificate and key of <base>.crt / <base>.key: names, dates; null when they cannot be used now */
	static function info($base)
	{
		static $cache = array();

		clearstatcache();
		$key = $base . '|' . @filemtime("{$base}.crt") . '|' . @filemtime("{$base}.key") . '|' . @fileinode("{$base}.crt");

		if (!array_key_exists($key, $cache)) {
			$crt = (string)@file_get_contents("{$base}.crt");
			$x = ($crt !== '') ? @openssl_x509_parse($crt) : null;
			$cache[$key] = null;

			if ($x && @openssl_x509_check_private_key($crt, (string)@file_get_contents("{$base}.key"))) {
				$names = array();

				foreach (explode(',', (string)($x['extensions']['subjectAltName'] ?? '')) as $n) {
					if (stripos(trim($n), 'DNS:') === 0) {
						$names[] = strtolower(trim(substr(trim($n), 4)));
					}
				}

				$cache[$key] = array('names' => $names, 'from' => (int)$x['validFrom_time_t'], 'to' => (int)$x['validTo_time_t'],
					'self' => ($x['issuer'] === $x['subject']), 'issuer' => (string)($x['issuer']['O'] ?? ''), 'crt' => trim($crt));
			}
		}

		$i = $cache[$key];

		return ($i && ($i['from'] <= time()) && ($i['to'] > time())) ? $i : null;
	}

	/** the wildcard that is valid for this name: the one of the domain itself or the one of the domain above it */
	static function covering($domain)
	{
		foreach (array($domain, (string)substr((string)strstr($domain, '.'), 1)) as $z) {
			$s = self::state($z);

			if ($s && ($s['state'] !== 'removing') && self::info(KnSsl::FILES . '/' . self::PRE . $z)) {
				return $z;
			}
		}

		return null;
	}

	/** made by Let's Encrypt, from here: nobody chose it for what it is */
	private static function automatic($domain, $own)
	{
		if (stripos($own['issuer'], "Let's Encrypt") !== false) {
			return true;
		}

		foreach (array('', '_ecc') as $k) {
			if (trim((string)@file_get_contents("/root/.acme.sh/{$domain}{$k}/{$domain}.cer")) === $own['crt']) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The name (without .pem, .key ...) of the wildcard files for a site, null when it keeps its own
	 * certificate: one that was uploaded, or one with names the wildcard does not have.
	 */
	static function choose($domain)
	{
		$domain = strtolower(trim((string)$domain));
		$z = self::validName($domain) ? self::covering($domain) : null;

		if ($z === null) {
			return null;
		}

		$own = KnSsl::usable($domain) ? self::info(KnSsl::FILES . "/{$domain}") : null;

		if ($own && !$own['self'] && KnMail::covers($own['names'], $domain)) {
			$more = array_filter($own['names'], function ($n) use ($z) { return ($n !== "*.{$z}") && !KnMail::covers(array($z, "*.{$z}"), $n); });

			if ($more || !self::automatic($domain, $own)) {
				return null;
			}
		}

		return self::PRE . $z;
	}

	/** the domains with the web on this server: [name => is a subdomain] */
	static function domains()
	{
		$db = new Sqlite(null, 'web');
		$out = array();

		foreach ((array)$db->getRowsWhere("syncserver = 'localhost'", array('nname')) as $r) {
			if (self::validName($r['nname'])) {
				$out[] = $r['nname'];
			}
		}

		sort($out);

		return $out;
	}

	/** the sites that use the wildcard of a domain */
	static function users($zone)
	{
		return array_values(array_filter(self::domains(), function ($d) use ($zone) { return self::choose($d) === self::PRE . $zone; }));
	}

	/**
	 * The configuration of the sites with the files that they should use now, then the web server,
	 * mail.<domain> and the panel. Returns the sites that changed.
	 */
	static function sync($reload = false)
	{
		$drv = getWebDriverList();
		$drv = reset($drv);
		$changed = array();

		foreach (self::domains() as $d) {
			$c = (string)@file_get_contents("/opt/configs/{$drv}/conf/domains/{$d}.conf");
			$has = preg_match('~' . KnSsl::FILES . '/(' . preg_quote(self::PRE, '~') . '[a-z0-9.-]+)\.(pem|key|crt|ca)\b~', $c, $m) ? $m[1] : null;

			if (($c !== '') && ($has !== self::choose($d))) {
				lxshell_return('sh', '/script/fixweb', "--domain={$d}");
				$changed[] = $d;
			}
		}

		if ($changed || $reload) {
			createRestartFile('reload-web');
		}

		KnMail::applySni();
		KnPanelSsl::apply();

		return $changed;
	}

	// ------------------------------------------------------------------------ requests

	/** null or why there cannot be a wildcard for this domain */
	static function problem($zone)
	{
		if (!self::validName($zone) || !in_array($zone, self::domains(), true)) {
			return "{$zone} is not a domain with its web site on this server.";
		}

		if (!is_file(KnSsl::ACME)) {
			return 'acme.sh is missing (sh /script/acme.sh-installer).';
		}

		if (trim((string)shell_exec('command -v dig 2>/dev/null')) === '') {
			return "The program 'dig' is missing (package bind-utils, on Ubuntu bind9-dnsutils).";
		}

		list($dns, $host) = self::place("_acme-challenge.{$zone}");

		if ($dns === null) {
			return "The panel has no DNS zone for {$zone}.";
		}

		$o = new Dns(null, null, $dns);
		$o->get();

		foreach (kn_dns_merge_records((array)$o->dns_record_a, kn_dns_get_subdomain_records($dns)) as $r) {
			if (in_array($r->ttype, array('cname', 'cn', 'fcname', 'ns'), true) && (strtolower(rtrim((string)$r->hostname, '.')) === $host)) {
				return "The DNS zone of {$dns} has a " . strtoupper($r->ttype) . " record for {$host}: the validation needs that name.";
			}
		}

		return null;
	}

	/** ask for the wildcard of a domain, or for a new one before its time; the work is done in the background */
	static function request($zone, $by)
	{
		$err = self::problem($zone);

		if ($err !== null) {
			return $err;
		}

		$s = self::current($zone);

		if ($s && in_array($s['state'], array('issuing', 'removing'), true)) {
			return "{$zone}: a request is running already.";
		}

		self::cron();

		if (!self::set($zone, array('state' => 'issuing', 'by' => $by, 'created' => time(), 'started' => time(), 'error' => null))) {
			return 'The request could not be saved.';
		}

		lxshell_background('__path_php_path', '../bin/misc/wildcard.php', 'run', $zone);

		return null;
	}

	/** the state for people: a request that was interrupted is a failed one */
	static function current($zone)
	{
		$s = self::state($zone);

		if ($s && in_array($s['state'], array('issuing', 'removing'), true) && ($s['started'] < (time() - 30)) && self::lock($zone)) {
			$s['error'] = 'The request was interrupted; send it again.';
			$s['state'] = 'failed';
		}

		if ($s && in_array($s['state'], array('active', 'failed'), true)) {
			$ok = self::info(KnSsl::FILES . '/' . self::PRE . $zone);
			$s['state'] = $ok ? 'active' : (($s['state'] === 'active') ? 'expired' : 'failed');
		}

		return $s;
	}

	/** every day: what is close to its end; the hour and the minute differ from server to server */
	static function cron()
	{
		if (!is_file(self::CRON)) {
			file_put_contents(self::CRON, random_int(0, 59) . ' ' . random_int(1, 5) . " * * * root sh /script/kn-wildcard daily >/dev/null 2>&1\n");
			chmod(self::CRON, 0644); // NOSONAR: like every file of cron, it holds no secret
		}
	}

	/** where acme.sh asks: the server chosen for the other certificates */
	private static function server()
	{
		$n = preg_match_all('/^DEFAULT_ACME_SERVER=[\'"]?([^\'"\s]+)/m', (string)@file_get_contents('/root/.acme.sh/account.conf'), $m);

		// acme.sh reads the file as a script: the last one counts
		return $n ? end($m[1]) : 'letsencrypt';
	}

	/** the part in the background: null or the reason; the certificate in use is replaced only by a new one */
	static function run($zone)
	{
		if (!self::state($zone) || !($lock = self::lock($zone))) {
			return 'Nothing to do.';
		}

		self::set($zone, array('state' => 'issuing', 'started' => time()));
		$err = self::problem($zone);

		// one after the other
		$all = fopen(self::DIR . '/.lock', 'c');
		flock($all, LOCK_EX);

		if ($err === null) {
			try {
				$err = self::issue($zone);
			} catch (Throwable $e) {
				$err = $e->getMessage();
			}

			self::txtForget("_acme-challenge.{$zone}");
		}

		// the domain, or its wildcard, was removed meanwhile
		$s = self::state($zone);

		if ($s && ($s['state'] !== 'removing')) {
			self::set($zone, array('state' => ($err === null) ? 'active' : 'failed', 'error' => $err) + (($err === null) ? array('issued' => time()) : array()));
		}

		flock($all, LOCK_UN);

		if ($err === null) {
			self::sync(true);
		}

		flock($lock, LOCK_UN);

		return $err;
	}

	private static function issue($zone)
	{
		foreach (array(self::HOME, dirname(self::LOG)) as $d) {
			if (!is_dir($d)) {
				mkdir($d, 0700, true);
			}
		}

		list($dns) = self::place("_acme-challenge.{$zone}");

		if (!self::nameServers($dns, $err)) {
			return $err;
		}

		// an update of acme.sh empties the folder
		copy('/usr/local/lxlabs/kloxo/file/acme.sh/dns_kloxo.sh', '/root/.acme.sh/dnsapi/dns_kloxo.sh');
		@unlink(self::WHY);
		$tmp = self::file($zone, 'log');

		$cmd = array(KnSsl::ACME, '--issue', '--force', '--home', '/root/.acme.sh', '--config-home', self::HOME, '--server', self::server(),
			'--dns', 'dns_kloxo', '--dnssleep', '1', '--keylength', '2048', '--domain', $zone, '--domain', "*.{$zone}");

		exec('HOME=/root ' . implode(' ', array_map('escapeshellarg', $cmd)) . ' > ' . escapeshellarg($tmp) . ' 2>&1', $out, $ret);
		$log = (string)@file_get_contents($tmp);
		file_put_contents(self::LOG, $log, FILE_APPEND);
		@unlink($tmp);

		if ($ret !== 0) {
			$why = trim((string)@file_get_contents(self::WHY));

			return ($why !== '') ? $why : "Let's Encrypt did not give the certificate" . sslcert::acmeError($log);
		}

		$from = self::HOME . "/{$zone}/";
		$key = (string)@file_get_contents("{$from}{$zone}.key");
		$crt = (string)@file_get_contents("{$from}{$zone}.cer");
		$ca = (string)@file_get_contents("{$from}ca.cer");
		$x = @openssl_x509_parse($crt);
		$san = (string)($x['extensions']['subjectAltName'] ?? '');

		if (!$x || !@openssl_x509_check_private_key($crt, $key) || (strpos($san, "DNS:*.{$zone}") === false)) {
			return 'The certificate that came is not the one that was asked for.';
		}

		$s = self::state($zone);

		if (!$s || ($s['state'] === 'removing')) {
			return 'The wildcard was removed meanwhile.';
		}

		$to = KnSsl::FILES . '/' . self::PRE . $zone;

		// the web servers read the .pem, or the .crt and the .key: all of them are written, then renamed together
		$files = array('ca' => $ca, 'crt' => $crt, 'key' => $key, 'pem' => trim($key) . "\n" . trim($crt) . "\n" . trim($ca) . "\n");

		foreach ($files as $k => $v) {
			if (!sslcert::saveFile("{$to}.new.{$k}", $v)) {
				return "Cannot write in " . KnSsl::FILES . '.';
			}
		}

		foreach ($files as $k => $v) {
			rename("{$to}.new.{$k}", "{$to}.{$k}");
		}

		return null;
	}

	/** from now on nobody chooses it; the files go in the background, after the configurations that name them */
	static function remove($zone)
	{
		if (!self::state($zone)) {
			return "There is no wildcard certificate for {$zone}.";
		}

		self::set($zone, array('state' => 'removing', 'started' => time()));
		lxshell_background('__path_php_path', '../bin/misc/wildcard.php', 'clean');

		return null;
	}

	/** a domain is being deleted */
	static function forget($domain)
	{
		if (self::state($domain)) {
			self::remove($domain);
		}
	}

	/** ends the removals. A web server does not start while a file named in its configuration is missing */
	static function clean()
	{
		$go = array();

		foreach (self::zones() as $z) {
			$s = self::state($z);

			if (!$s || ($s['state'] === 'removing')) {
				// waits for a request that is just running
				$go[$z] = self::lock($z, true);
				self::set($z, array('state' => 'removing', 'started' => time()));
			}
		}

		foreach ((array)glob(KnSsl::FILES . '/' . self::PRE . '*.key') as $f) {
			$z = substr(basename($f, '.key'), strlen(self::PRE));

			if (!isset($go[$z]) && !self::state($z) && (substr($z, -4) !== '.new')) {
				$go[$z] = null;
			}
		}

		if (!$go) {
			return array();
		}

		self::sync();

		foreach ($go as $z => $lock) {
			foreach ((array)glob('/opt/configs/*/conf/domains/*.conf') as $f) {
				if (strpos((string)@file_get_contents($f), KnSsl::FILES . '/' . self::PRE . $z . '.') !== false) {
					// a configuration that could not be written again: the files stay, tomorrow is another try
					continue 2;
				}
			}

			foreach (array('ca', 'crt', 'key', 'pem') as $k) {
				@unlink(KnSsl::FILES . '/' . self::PRE . "{$z}.{$k}");
			}

			if (self::validName($z)) {
				lxfile_rm_rec(self::HOME . "/{$z}");
			}

			foreach (array('json', 'log', 'lock') as $k) {
				@unlink(self::file($z, $k));
			}
		}

		return array_keys($go);
	}

	/** is it time for a new one: in the last third of its life, 30 days before the end of one of 90 */
	static function due($zone)
	{
		$s = self::current($zone);
		$i = self::info(KnSsl::FILES . '/' . self::PRE . $zone);

		if (!$s || in_array($s['state'], array('issuing', 'removing'), true)) {
			return false;
		}

		if (!$i) {
			// never had one: some days, one that had: always
			return !empty($s['issued']) || ($s['created'] > (time() - (self::RETRY_DAYS * 86400)));
		}

		return ($i['to'] - time()) < min(30 * 86400, ($i['to'] - $i['from']) / 3);
	}

	static function daily()
	{
		$out = array();
		$all = self::domains();

		foreach (self::zones() as $z) {
			if (!in_array($z, $all, true)) {
				self::set($z, array('state' => 'removing', 'started' => time()));
			}
		}

		self::clean();

		foreach (self::zones() as $z) {
			if (self::due($z)) {
				$out[$z] = self::run($z);
			}
		}

		// a certificate of a site that ended meanwhile
		self::sync();

		return $out;
	}

	// ----------------------------------------------------------------------- DNS record

	/** [zone of the panel, host in it] of a name; a subdomain is in the zone of its parent */
	private static function place($name)
	{
		$db = new Sqlite(null, 'domain');

		for ($d = $name; strpos($d, '.') !== false; $d = substr(strstr($d, '.'), 1)) {
			$r = self::validName($d) ? $db->getRowsWhere("nname = '" . kn_sql_escape($d) . "'", array('dtype', 'subdomain_parent')) : null;

			if ($r) {
				$z = (($r[0]['dtype'] === 'subdomain') && $r[0]['subdomain_parent']) ? $r[0]['subdomain_parent'] : $d;

				return array($z, substr($name, 0, -strlen(".{$z}")));
			}
		}

		return array(null, null);
	}

	/** the records of the validations that run now, changed under a lock */
	private static function txt($change = null)
	{
		if (!is_dir(self::DIR)) {
			mkdir(self::DIR, 0700, true);
		}

		$f = fopen(self::TXT, 'c+');
		flock($f, LOCK_EX);
		$list = json_decode((string)stream_get_contents($f), true) ?: array();
		$list = array_values(array_filter($list, function ($r) { return $r['ts'] > (time() - 7200); }));

		if ($change) {
			$list = array_values($change($list));
			ftruncate($f, 0);
			rewind($f);
			fwrite($f, json_encode($list));
			fflush($f);
		}

		flock($f, LOCK_UN);

		return $list;
	}

	/** for kn_dns_get_subdomain_records() */
	static function records($zone)
	{
		$out = array();

		if (!is_file(self::TXT)) {
			return $out;
		}

		foreach (self::txt() as $i => $r) {
			if ($r['zone'] === $zone) {
				$o = new dns_record_a(null, null, "kn_acme_{$i}");
				$o->ttype = 'txt';
				$o->hostname = $r['host'];
				$o->param = $r['value'];
				// next to a record with the same name, not instead of it
				$o->__kn_always = true;
				$out["kn_acme_{$i}"] = $o;
			}
		}

		return $out;
	}

	private static function publish($zone)
	{
		if (kn_cf_uses_cloudflare($zone)) {
			$r = kn_cf_sync_domain($zone);

			return (strpos($r, 'ERROR') === 0) ? "Cloudflare: {$r}" : null;
		}

		kn_dns_refresh_parent_zone($zone);

		return null;
	}

	/** what acme.sh asks for: null when the name servers of the domain show the record, or the reason */
	static function txtAdd($name, $value)
	{
		$name = strtolower(rtrim((string)$name, '.'));

		if (!preg_match('/^_acme-challenge\.(.+)$/D', $name, $m) || !self::validName($m[1]) || !preg_match('/^[A-Za-z0-9_-]{20,100}$/D', (string)$value)) {
			return 'Not a record of a validation.';
		}

		list($zone, $host) = self::place($m[1]);
		$host = trim("_acme-challenge.{$host}", '.');

		if ($zone === null) {
			return "The panel has no DNS zone for {$m[1]}.";
		}

		$servers = self::nameServers($zone, $err);

		if (!$servers) {
			return $err;
		}

		$row = array('zone' => $zone, 'host' => $host, 'name' => $name, 'value' => $value, 'ts' => time());
		$list = self::txt(function ($l) use ($row) { $l[] = $row; return $l; });
		$err = self::publish($zone);

		return ($err !== null) ? $err : self::wait($zone, $name, array_column(array_filter($list, function ($r) use ($name) { return $r['name'] === $name; }), 'value'), $servers);
	}

	/** acme.sh removes the records one by one; the zone is written once, after the last one */
	static function txtForget($name, $value = null)
	{
		$name = strtolower(rtrim((string)$name, '.'));
		$zones = array();
		$left = 0;

		self::txt(function ($l) use ($name, $value, &$zones, &$left) {
			$keep = array();

			foreach ($l as $r) {
				if (($r['name'] === $name) && (($value === null) || ($r['value'] === $value))) {
					$zones[$r['zone']] = true;
				} else {
					$keep[] = $r;
					$left += ($r['name'] === $name) ? 1 : 0;
				}
			}

			return $keep;
		});

		if (!$left) {
			foreach (array_keys($zones) as $z) {
				self::publish($z);
			}
		}
	}

	/** the lines of an answer; null when there was none */
	private static function dig($type, $name, $server = null, $opt = '')
	{
		$cmd = 'dig +short +tries=1 +time=4 ' . $opt . ' ' . escapeshellarg($type) . ' ' . escapeshellarg($name)
			. ($server ? ' ' . escapeshellarg("@{$server}") : '') . ' 2>/dev/null';
		$out = array();
		exec($cmd, $out, $ret);

		return ($ret === 0) ? array_values(array_filter($out, function ($l) { return ($l !== '') && ($l[0] !== ';'); })) : null;
	}

	private static function resolvers()
	{
		$own = trim((string)@file_get_contents(self::RESOLVER));

		return filter_var($own, FILTER_VALIDATE_IP) ? array($own) : array('1.1.1.1', '8.8.8.8', null); // NOSONAR: public resolvers, to see the zone as the world does
	}

	/** [address => name] of the name servers that the world asks about a zone */
	private static function nameServers($zone, &$err)
	{
		$err = null;
		$answered = false;

		foreach (self::resolvers() as $r) {
			$ns = self::dig('NS', $zone, $r);

			if ($ns === null) {
				continue;
			}

			$answered = true;
			$out = array();

			foreach ($ns as $n) {
				foreach ((array)self::dig('A', $n, $r) as $a) {
					if (filter_var($a, FILTER_VALIDATE_IP)) {
						$out[$a] = rtrim($n, '.');
					}
				}
			}

			if ($out) {
				return $out;
			}
		}

		$err = $answered ? "{$zone} has no name servers in the public DNS. Set them at the registrar of the domain, then try again."
			: 'No DNS resolver answered.';

		return array();
	}

	private static function wait($zone, $name, $values, $servers)
	{
		$end = time() + self::WAIT;

		do {
			$bad = array();
			$good = 0;

			foreach ($servers as $ip => $n) {
				$got = self::dig('TXT', $name, $ip, '+norecurse');

				// one that is down does not decide
				if ($got === null) {
					continue;
				}

				if (array_diff($values, array_map(function ($l) { return str_replace(array('"', ' '), '', $l); }, $got))) {
					$bad[] = $n;
				} else {
					$good++;
				}
			}

			// name servers that this server cannot reach, as behind a router: what the world sees
			if (!$good && !$bad) {
				foreach (self::resolvers() as $r) {
					$good += array_intersect($values, array_map(function ($l) { return trim($l, '"'); }, (array)self::dig('TXT', $name, $r))) ? 1 : 0;
				}
			}

			if ($good && !$bad) {
				return null;
			}

			sleep(3);
		} while (time() < $end);

		$where = kn_cf_uses_cloudflare($zone) ? 'Cloudflare is chosen for it in the panel' : 'the panel writes its zone on this server';

		return 'The validation record is not visible at ' . implode(', ', array_unique($bad ?: array_values($servers)))
			. ", the name servers of {$zone}, while {$where}. The name servers at the registrar have to be the ones the panel works with.";
	}
}

class wildcardssl extends lxclass
{
	static $__desc = array("", "", "wildcardssl");
	static $__desc_nname = array("", "", "wildcardssl");
	static $__acdesc_show = array("", "", "wildcardssl");

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'wildcardssl';
	}

	/** what a form asked for: [ok, message] */
	function handlePost()
	{
		global $login;

		$do = clamav::post('kn_av_do');
		$name = strtolower(clamav::post('kn_av_domain'));

		// the name as this server has it, never the one from the form
		$known = array_merge(KnWild::domains(), KnWild::zones());
		$i = array_search($name, $known, true);

		if ($i === false) {
			return array(false, "{$name} is not a domain with its web site on this server.");
		}

		$zone = $known[$i];

		if ($do === 'request') {
			$err = KnWild::request($zone, $login->isAuxiliary() ? $login->getAuxiliaryId() : $login->nname);

			return array($err === null, ($err === null) ? "Asking Let's Encrypt for {$zone} and *.{$zone}; this takes one to a few minutes." : $err);
		}

		if ($do === 'remove') {
			$err = KnWild::remove($zone);

			return array($err === null, ($err === null) ? "The wildcard certificate of {$zone} is being removed." : $err);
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

		$msg = (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['kn_av_do'])) ? $this->handlePost() : null;
		$h = array('KnClam', 'h');
		$rows = array();
		$busy = false;

		foreach (KnWild::zones() as $z) {
			$rows[$z] = KnWild::current($z);
			$busy = $busy || in_array($rows[$z]['state'], array('issuing', 'removing'), true);
		}

		$free = array_diff(KnWild::domains(), array_keys($rows));

		KnDev::printStyle();
		echo '<div class="kn-av">';
		KnDev::printMessage($msg);
?>
	<p>A wildcard certificate of Let's Encrypt is valid for the domain and for every name directly under it: <code>*.example.com</code> covers
		<code>blog.example.com</code>, not <code>www.blog.example.com</code>. The sites of these names, their mail and the panel use it by themselves,
		new subdomains too. A site keeps its own certificate when it was uploaded, or has names that the wildcard lacks.</p>
	<div class="kn-av-tablebox"><table>
		<thead><tr><th scope="col">Domain</th><th scope="col">State</th><th scope="col">Valid until</th><th scope="col">Used by</th><th scope="col">Action</th></tr></thead>
		<tbody>
		<?php foreach ($rows as $z => $s) { $i = KnWild::info(KnSsl::FILES . '/' . KnWild::PRE . $z); $u = $i ? KnWild::users($z) : array(); $st = KnWild::$states[$s['state']]; ?>
		<tr>
			<td><?= $h($z) ?><small>*.<?= $h($z) ?></small><small>asked for by <?= $h($s['by'] ?? '') ?></small></td>
			<td><span class="kn-av-badge <?= $st[0] ?>"><?= $h($st[1]) ?></span><?php if (!empty($s['error'])) { ?><small><?= $i ? 'The last renewal failed: ' : '' ?><?= $h($s['error']) ?></small><?php } ?></td>
			<td><?= $i ? date('Y-m-d', $i['to']) : '-' ?></td>
			<td><?= count($u) ?> <?= (count($u) === 1) ? 'site' : 'sites' ?><small><?= $h(implode(', ', array_slice($u, 0, 8)) . ((count($u) > 8) ? ', ...' : '')) ?></small></td>
			<td><div class="kn-av-acts">
			<?php if (!in_array($s['state'], array('issuing', 'removing'), true)) { ?>
				<?= clamav::form('request') ?><input type="hidden" name="kn_av_domain" value="<?= $h($z) ?>"><button type="submit" class="kn-av-btn"><?= $i ? 'Renew now' : 'Try again' ?></button></form>
				<?= clamav::form('remove') ?><input type="hidden" name="kn_av_domain" value="<?= $h($z) ?>"><button type="submit" class="kn-av-btn danger" onclick="return confirm('Remove this wildcard certificate? The sites that use it go back to their own certificate, or to the one of the server.')">Remove</button></form>
			<?php } ?>
			</div></td>
		</tr>
		<?php } ?>
		<?php if (!$rows) { ?><tr><td colspan="5"><div class="kn-av-empty">No wildcard certificate yet.</div></td></tr><?php } ?>
		</tbody>
	</table></div>
	<?= clamav::form('request', 'kn-av-card kn-av-form') ?>
		<h3>New wildcard certificate</h3>
		<label for="kn_av_domain">Domain<input type="text" id="kn_av_domain" name="kn_av_domain" list="kn_av_domains" required maxlength="230" autocomplete="off" placeholder="example.com"
			value="<?= ($msg && !$msg[0]) ? $h(clamav::post('kn_av_domain')) : '' ?>">
			<span>Its DNS has to be on this server, or at Cloudflare connected in the panel: the proof for Let's Encrypt is a DNS record, which the panel adds and removes by itself.</span></label>
		<datalist id="kn_av_domains"><?php foreach ($free as $d) { ?><option value="<?= $h($d) ?>"></option><?php } ?></datalist>
		<div><button type="submit" class="kn-av-btn primary">Ask for the certificate</button></div>
	</form>
	<p>It is renewed by itself 30 days before its end. Only domains in this list get a wildcard; log: <code><?= KnWild::LOG ?></code></p>
</div>
<?php
		if ($busy) {
			KnDev::reload(KnClam::url());
		}
	}
}
