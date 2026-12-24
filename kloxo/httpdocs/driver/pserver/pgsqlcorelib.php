<?php

// KloxoNext - PostgreSQL: the server helper (KnPg) and the Databases page (KnPgUi).
//
// PostgreSQL is installed from Admin > Server > PostgreSQL (sh /script/pgsql-setup); until
// then the PostgreSQL pages say so and nothing is created.
//
// The model, per database <db>:
//   <db>__owner   a NOLOGIN role owning the database and its 'public' schema
//   ALL           the user is a member of <db>__owner and works as it in <db> (ALTER ROLE
//                 ... IN DATABASE ... SET role): what it creates belongs to the database,
//                 every user with ALL can change it
//   limited       CONNECT (+ TEMPORARY), USAGE on 'public', the chosen privileges on its
//                 tables / sequences / functions, also on those created later (ALTER
//                 DEFAULT PRIVILEGES FOR ROLE <db>__owner)
// Nobody else may connect (REVOKE ALL ON DATABASE ... FROM PUBLIC). User names never
// contain '__', so they never collide with an owner role.
//
// The panel runs the SQL as the 'postgres' system user (peer authentication), the
// statements on the standard input of psql (no password on a command line).
//
// Servers: PostgreSQL is installed per server (Server > PostgreSQL, a slave too). A client
// works on one of them (client pgsqldbsyncserver, else the first server of its database
// pool that has PostgreSQL); the drivers run there, what the pages read or do on the
// server goes through KnPg::on() (local call, or the master -> slave call).
//
// Account user: like the MySQL user of the account, a client has a PostgreSQL user named
// after it (no prefix: 'client'), with all privileges on every database of the client.

include_once __DIR__ . '/dbuicommonlib.php';
include_once __DIR__ . '/mysqluserlib.php';

class KnPg
{
	const MAXDB = 55;    // 63 (NAMEDATALEN - 1) less '__owner'
	const MAXUSER = 63;

	const CONF = '/usr/local/lxlabs/kloxo/etc/conf';

	/** PostgreSQL installed on this machine */
	static function enabled()
	{
		return is_file(self::CONF . '/pgsql.enabled');
	}

	/** remote connections allowed on this machine */
	static function remoteOn()
	{
		return is_file(self::CONF . '/pgsql.remote');
	}

	static function local($server)
	{
		return ((string)$server === '') || ($server === 'localhost') || isLocalhost($server);
	}

	/** the other servers with PostgreSQL, as the master knows them: [server => [remote => bool]] */
	static function slaves()
	{
		$d = json_decode((string)@file_get_contents(self::CONF . '/pgsql-servers.json'), true);

		return is_array($d) ? $d : array();
	}

	/** the master writes the state of a server (Server > PostgreSQL shows it) */
	static function markServer($server, $enabled, $remote)
	{
		if (self::local($server)) {
			return;
		}

		$d = self::slaves();
		unset($d[$server]);

		if ($enabled) {
			$d[$server] = array('remote' => (bool)$remote);
		}

		ksort($d);
		@file_put_contents(self::CONF . '/pgsql-servers.json', json_encode($d));
	}

	/** every server with PostgreSQL: [server => remote] */
	static function servers()
	{
		$out = self::enabled() ? array('localhost' => self::remoteOn()) : array();

		foreach (self::slaves() as $s => $i) {
			if (!isset($out[$s])) {
				$out[$s] = !empty($i['remote']);
			}
		}

		return $out;
	}

	static function anyEnabled()
	{
		return (bool)self::servers();
	}

	static function serverEnabled($server)
	{
		return self::local($server) ? self::enabled() : isset(self::slaves()[$server]);
	}

	static function serverRemote($server)
	{
		$all = self::servers();

		return self::local($server) ? self::remoteOn() : !empty($all[$server]);
	}

	/** the error of the panel (also on a slave, where nobody is logged in) */
	static function fail($key, $extra = '')
	{
		global $login;

		// a slave has no texts loaded: the master shows the message
		$text = is_object($login) ? $login->getThrow($key) : (($key === 'pgsql_error') ? 'PostgreSQL' : $key);

		throw new lxException($text, '', $extra);
	}

	static function requireEnabled($server = 'localhost')
	{
		if (!self::serverEnabled($server)) {
			self::fail("pgsql_not_installed", self::local($server) ? '' : $server);
		}
	}

	/** KnPg::$func(...$args) on $server: here, or on the slave */
	static function on($server, $func, $args = array())
	{
		if (self::local($server)) {
			return call_user_func_array(array('KnPg', $func), $args);
		}

		return rl_exec_get(null, $server, array('KnPg', $func), $args);
	}

	/** the PostgreSQL server of a client */
	static function serverOf($client)
	{
		$s = isset($client->pgsqldbsyncserver) ? (string)$client->pgsqldbsyncserver : '';

		if (($s !== '') && self::serverEnabled($s)) {
			return $s;
		}

		foreach (self::candidates($client) as $c) {
			return $c;
		}

		return ($s !== '') ? $s : 'localhost';
	}

	/** the servers a client may work on: its database pool, with PostgreSQL (localhost first) */
	static function candidates($client)
	{
		$pool = array();

		try {
			$pool = (array)$client->getServerList('mysqldb');
		} catch (Exception $e) {
		}

		if (!$pool || $client->isAdmin()) {
			$pool = array_merge(array('localhost'), $pool, array_keys(self::slaves()));
		}

		$out = array();

		foreach ($pool as $p) {
			if (self::serverEnabled($p) && !in_array($p, $out, true)) {
				$out[] = $p;
			}
		}

		usort($out, function ($a, $b) { return ($b === 'localhost') - ($a === 'localhost'); });

		return $out;
	}

	/** the host the users connect to: localhost, or the server's name when remote is on */
	static function connectHost($server)
	{
		if (!self::serverRemote($server)) {
			return 'localhost';
		}

		$h = self::local($server) ? trim((string)@exec('hostname -f 2>/dev/null')) : getFQDNforServer($server);

		return ($h !== '' ? $h : 'localhost') . ':5432';
	}

	// ------------------------------------------------------------ run on the server (KnPg::on)

	/** sh /script/pgsql-setup <args>: [ok, lines] */
	static function setup($args)
	{
		$out = kn_script_run('pgsql-setup', (array)$args, $ok);

		return array($ok, $out);
	}

	static function adminerInstalled()
	{
		return is_file('/usr/local/lxlabs/kloxo/httpdocs/thirdparty/adminer/index.php');
	}

	static function adminerPath($user, $pass, $db)
	{
		return kn_adminer_sso_url($user, $pass, $db);
	}

	/** the address of the panel on $server ('' here) */
	static function panelBase($server)
	{
		if (self::local($server)) {
			return '';
		}

		$https = !empty($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] !== 'off');

		return ($https ? 'https://' : 'http://') . getFQDNforServer($server) . ':' . get_kloxo_port($https ? 'ssl' : 'nonssl');
	}

	/** Adminer of $server, signed in as $user */
	static function adminerUrl($server, $user, $pass, $db)
	{
		return self::panelBase($server) . self::on($server, 'adminerPath', array($user, $pass, $db));
	}

	/** a database and its owner role removed (a copy left by a failed move) */
	static function dropDatabase($db)
	{
		if (self::dbExists($db)) {
			self::run("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = " . self::lit($db) . " AND pid <> pg_backend_pid()");
			self::run("DROP DATABASE IF EXISTS " . self::id($db));
		}

		self::exec("DROP ROLE IF EXISTS " . self::id(self::owner($db)));

		return true;
	}

	/** a plain SQL dump (.sql.gz) handed to the master's file transfer */
	static function dumpServ($db)
	{
		$dir = '/tmp/kn-pgdump';
		@mkdir($dir, 0700, true);

		// what an earlier download left
		foreach ((array)glob("{$dir}/*.sql.gz") as $old) {
			if (filemtime($old) < time() - 3600) {
				@unlink($old);
			}
		}

		$f = "{$dir}/" . bin2hex(random_bytes(8)) . '.sql.gz';
		exec('cd / && runuser -u postgres -- pg_dump --no-owner --no-privileges -d ' . escapeshellarg($db)
			. ' 2>/dev/null | gzip -c > ' . escapeshellarg($f));

		return cp_fileserv($f);
	}

	static function validName($n, $max)
	{
		return (bool)preg_match('/^[a-z0-9][a-z0-9_]{0,' . ($max - 1) . '}$/', (string)$n)
			&& (strpos((string)$n, '__') === false) && !preg_match('/_$/', (string)$n);
	}

	static function validDb($n)
	{
		return self::validName($n, self::MAXDB) && !in_array($n, array('postgres', 'template0', 'template1'), true);
	}

	static function validUser($n)
	{
		return self::validName($n, self::MAXUSER) && ($n !== 'postgres') && (strpos($n, 'pg_') !== 0)
			&& !in_array($n, array('public', 'none', 'current_user', 'session_user', 'current_role'), true);
	}

	/** quoted identifier (the names were validated: [a-z0-9_]) */
	static function id($n)
	{
		if (!preg_match('/^[a-z0-9_]{1,63}$/', (string)$n)) {
			self::fail("pgsql_error", "invalid name: {$n}");
		}

		return '"' . $n . '"';
	}

	/** string literal (standard_conforming_strings: only ' is special) */
	static function lit($s)
	{
		return "'" . str_replace("'", "''", str_replace("\0", '', (string)$s)) . "'";
	}

	static function owner($db)
	{
		return "{$db}__owner";
	}

	/**
	 * Runs SQL as postgres in $db: [ok, rows (fields split on \x1f), error text].
	 * Each statement on its own (psql reading the standard input), so CREATE / DROP
	 * DATABASE work; ON_ERROR_STOP ends at the first error.
	 */
	static function exec($sql, $db = 'postgres')
	{
		$cmd = array('runuser', '-u', 'postgres', '--', 'psql', '-X', '-q', '-A', '-t', '-F', "\x1f",
			'-v', 'ON_ERROR_STOP=1', '-d', (string)$db);

		$p = @proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, '/');

		if (!is_resource($p)) {
			return array(false, array(), 'psql could not be started');
		}

		fwrite($pipes[0], rtrim((string)$sql, "; \n") . ";\n");
		fclose($pipes[0]);

		$out = stream_get_contents($pipes[1]);
		$err = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		$rc = proc_close($p);
		$rows = array();

		foreach (explode("\n", (string)$out) as $l) {
			if ($l !== '') {
				$rows[] = explode("\x1f", $l);
			}
		}

		// notices / warnings ('role is not a member') are not errors
		$err = trim(implode("\n", array_filter(explode("\n", (string)$err), function ($l) {
			return (stripos($l, 'NOTICE:') !== 0) && (stripos($l, 'WARNING:') !== 0) && (trim($l) !== '');
		})));

		return array($rc === 0, $rows, $err);
	}

	/** exec(), an error thrown */
	static function run($sql, $db = 'postgres')
	{
		list($ok, $rows, $err) = self::exec($sql, $db);

		if (!$ok) {
			log_log("pgsql", "{$db}: {$err}");

			self::fail("pgsql_error", preg_replace('/^psql:[^:]*:\d+: /m', '', $err));
		}

		return $rows;
	}

	static function one($sql, $db = 'postgres')
	{
		$rows = self::run($sql, $db);

		return isset($rows[0][0]) ? $rows[0][0] : null;
	}

	static function dbExists($db)
	{
		return self::one("SELECT 1 FROM pg_database WHERE datname = " . self::lit($db)) === '1';
	}

	static function roleExists($r)
	{
		return self::one("SELECT 1 FROM pg_roles WHERE rolname = " . self::lit($r)) === '1';
	}

	/**
	 * SCRAM-SHA-256 verifier of a password (the password never reaches the server
	 * in clear); null for a non ASCII password (SASLprep is left to PostgreSQL)
	 */
	static function scram($pass)
	{
		if (!preg_match('/^[\x20-\x7e]+$/', (string)$pass)) {
			return null;
		}

		$salt = random_bytes(16);
		$salted = hash_pbkdf2('sha256', (string)$pass, $salt, 4096, 32, true);
		$client = hash_hmac('sha256', 'Client Key', $salted, true);
		$server = hash_hmac('sha256', 'Server Key', $salted, true);

		return 'SCRAM-SHA-256$4096:' . base64_encode($salt) . '$' . base64_encode(hash('sha256', $client, true))
			. ':' . base64_encode($server);
	}

	static function passwordSql($pass)
	{
		$v = self::scram($pass);

		return 'PASSWORD ' . self::lit(($v !== null) ? $v : (string)$pass);
	}

	/** bytes of every database of this server */
	static function sizes()
	{
		$out = array();

		foreach (self::run("SELECT datname, pg_database_size(datname) FROM pg_database WHERE NOT datistemplate") as $r) {
			$out[$r[0]] = (int)$r[1];
		}

		return $out;
	}

	/** sizes() of $server, once per page */
	static function sizesOn($server)
	{
		static $cache = array();

		$k = self::local($server) ? 'localhost' : (string)$server;

		if (!isset($cache[$k])) {
			try {
				$cache[$k] = (array)self::on($k, 'sizes');
			} catch (Exception $e) {
				$cache[$k] = array();
			}
		}

		return $cache[$k];
	}

	/** the user of the account of a client ('client'; none for the administrator) */
	static function accountName($client)
	{
		$p = self::prefix($client);

		return ($p === '') ? null : rtrim($p, '_');
	}

	/** prefix of the users and databases of a client: '<client>_' (none for the administrator) */
	static function prefix($client)
	{
		if ($client->isAdmin()) {
			return '';
		}

		return substr(preg_replace('/[^a-z0-9]/', '', strtolower((string)$client->nname)), 0, 15) . '_';
	}

	/** a name typed on a form, with the client's prefix */
	static function prefixed($client, $name)
	{
		$name = strtolower(trim((string)$name));
		$p = self::prefix($client);

		return (($p !== '') && (strpos($name, $p) !== 0)) ? $p . $name : $name;
	}

	static function h($s)
	{
		return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
	}

	static function size($b)
	{
		foreach (array('B', 'KB', 'MB', 'GB') as $i => $u) {
			if (($b < 1024) || ($u === 'GB')) {
				return ($i ? number_format($b, 2) : (int)$b) . " {$u}";
			}

			$b /= 1024;
		}
	}

	// ------------------------------------------------------------ access of a user

	static $tablePrivs = array('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER');

	/** SQL that removes every access of $user to $db (run in $db) */
	static function revokeSql($user, $db)
	{
		$u = self::id($user);
		$d = self::id($db);
		$o = self::id(self::owner($db));

		$sql = array(
			"REVOKE {$o} FROM {$u}",
			"ALTER ROLE {$u} IN DATABASE {$d} RESET role",
			"REVOKE ALL ON DATABASE {$d} FROM {$u}",
			"REVOKE ALL ON SCHEMA public FROM {$u}",
		);

		foreach (array('TABLES', 'SEQUENCES', 'FUNCTIONS') as $t) {
			$sql[] = "REVOKE ALL ON ALL {$t} IN SCHEMA public FROM {$u}";
			$sql[] = "ALTER DEFAULT PRIVILEGES FOR ROLE {$o} IN SCHEMA public REVOKE ALL ON {$t} FROM {$u}";
		}

		return implode(";\n", $sql);
	}

	/** SQL that gives $user the privileges $privs ('ALL' or a list) on $db (run in $db) */
	static function grantSql($user, $db, $privs)
	{
		$u = self::id($user);
		$d = self::id($db);
		$o = self::id(self::owner($db));
		$p = array_filter(explode(',', (string)$privs));

		if (in_array('ALL', $p, true)) {
			return implode(";\n", array(
				"GRANT {$o} TO {$u}",
				"ALTER ROLE {$u} IN DATABASE {$d} SET role = " . self::lit(self::owner($db)),
				"GRANT CONNECT, TEMPORARY ON DATABASE {$d} TO {$u}",
			));
		}

		$sql = array("GRANT CONNECT" . (in_array('TEMPORARY', $p, true) ? ', TEMPORARY' : '') . " ON DATABASE {$d} TO {$u}",
			"GRANT USAGE ON SCHEMA public TO {$u}");

		$objects = array();
		$t = array_values(array_intersect(self::$tablePrivs, $p));

		if ($t) {
			$objects['TABLES'] = implode(', ', $t);
		}

		// sequences: nextval() for INSERT, setval() for UPDATE, currval() / reading for SELECT
		$s = array();

		if (in_array('SELECT', $p, true)) {
			$s[] = 'SELECT';
		}

		if (in_array('INSERT', $p, true) || in_array('UPDATE', $p, true)) {
			$s[] = 'USAGE';
		}

		if (in_array('UPDATE', $p, true)) {
			$s[] = 'UPDATE';
		}

		if ($s) {
			$objects['SEQUENCES'] = implode(', ', $s);
		}

		if (in_array('EXECUTE', $p, true)) {
			$objects['FUNCTIONS'] = 'EXECUTE';
		}

		foreach ($objects as $kind => $list) {
			$sql[] = "GRANT {$list} ON ALL {$kind} IN SCHEMA public TO {$u}";
			$sql[] = "ALTER DEFAULT PRIVILEGES FOR ROLE {$o} IN SCHEMA public GRANT {$list} ON {$kind} TO {$u}";
		}

		return implode(";\n", $sql);
	}
}

class KnPgUi
{
	static $encodings = array(
		'UTF8' => 'UTF8 - Unicode (recommended)',
		'LATIN1' => 'LATIN1 - Western European',
		'LATIN2' => 'LATIN2 - Central European',
		'WIN1250' => 'WIN1250 - Windows Central European',
		'SQL_ASCII' => 'SQL_ASCII - no conversion',
	);

	static $privsets = array(
		'all' => 'All privileges (owner: tables, schema changes)',
		'data' => 'Read / write (SELECT, INSERT, UPDATE, DELETE, EXECUTE, TEMPORARY)',
		'read' => 'Read only (SELECT)',
		'custom' => 'Custom (choose below)',
	);

	static $data = array('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'EXECUTE', 'TEMPORARY');

	// databases being added in this request: the user part, done once they exist
	static $pending = array();

	static function field($p)
	{
		return 'pgpriv_' . strtolower($p);
	}

	static function privList()
	{
		return array_values(array_diff(Pgsqlgrant::$privlist, array('ALL')));
	}

	/** the privileges asked for, checked against the list: 'SELECT,INSERT' (ALL alone) */
	static function privileges($v)
	{
		return Pgsqlgrant::knPrivileges($v);
	}

	static function privilegesFrom($param)
	{
		global $login;

		$set = isset($param['kn_privset']) ? (string)$param['kn_privset'] : 'all';

		switch ($set) {
			case 'all':
				return 'ALL';
			case 'data':
				return self::privileges(self::$data);
			case 'read':
				return 'SELECT';
			case 'custom':
				$p = array();

				foreach (self::privList() as $priv) {
					if (isset($param[self::field($priv)]) && ($param[self::field($priv)] === 'on')) {
						$p[] = $priv;
					}
				}

				return self::privileges($p);
		}

		throw new lxException($login->getThrow("pgsql_invalid_privilege"), '', $set);
	}

	static function setPrivileges($obj, $privs)
	{
		$p = array_filter(explode(',', (string)$privs));
		$all = in_array('ALL', $p, true);

		foreach (self::privList() as $priv) {
			$f = self::field($priv);
			$obj->$f = ($all || in_array($priv, $p, true)) ? 'on' : 'off';
		}

		$data = explode(',', self::privileges(self::$data));
		$obj->kn_privset = $all ? 'all' : (($p === $data) ? 'data' : (($p === array('SELECT')) ? 'read' : 'custom'));
	}

	static function short($privs)
	{
		return Pgsqlgrant::knShort($privs);
	}

	static function grantRows($where)
	{
		return Pgsqlgrant::knRows($where);
	}

	/** vlist entries of the user part of a form */
	static function userFields($client, $withExisting, $dbname = null)
	{
		$users = array();

		// the account's user is given every database anyway
		foreach ((array)$client->getList('pgsqluser') as $u) {
			if (!self::isAccount($u)) {
				$users[$u->nname] = $u->nname;
			}
		}

		if ($dbname !== null) {
			foreach (self::grantRows("dbname = '" . kn_sql_escape($dbname) . "'") as $r) {
				unset($users[$r['username']]);
			}
		}

		ksort($users);

		$choice = $withExisting ? array('--none--' => 'Do not add a user to this database') : array();
		$choice['--new--'] = 'Create a new user';

		foreach ($users as $u) {
			$choice[$u] = "Existing user: {$u}";
		}

		$prefix = KnPg::prefix($client);

		$vlist['kn_dbuser'] = array('A', $choice);
		$vlist['kn_newuser'] = ($prefix !== '') ? array('m', array('pretext' => $prefix)) : null;
		$vlist['dbpassword'] = null;
		$vlist['kn_privset'] = array('A', self::$privsets);

		foreach (self::privList() as $p) {
			$vlist[self::field($p)] = null;
		}

		return $vlist;
	}

	/** the user part of a form, checked before anything is written */
	static function userPlan($client, $param, $dbname)
	{
		global $login;

		$choice = isset($param['kn_dbuser']) ? (string)$param['kn_dbuser'] : '--none--';

		if (($choice === '--none--') || ($choice === '')) {
			return null;
		}

		$plan = array('user' => null, 'new' => null, 'privileges' => self::privilegesFrom($param));

		if ($choice === '--new--') {
			$name = trim(isset($param['kn_newuser']) ? (string)$param['kn_newuser'] : '');

			// the database's name, as for MySQL
			$name = KnPg::prefixed($client, ($name === '') ? preg_replace('/^' . preg_quote(KnPg::prefix($client), '/') . '/', '', (string)$dbname) : $name);

			Pgsqluser::checkNew($name, $client);

			$pass = trim(isset($param['dbpassword']) ? (string)$param['dbpassword'] : '');
			validate_password($pass);

			$plan['new'] = array('nname' => $name, 'dbpassword' => $pass);
		} else {
			$users = (array)$client->getList('pgsqluser');

			if (!isset($users[$choice])) {
				throw new lxException($login->getThrow("pgsql_invalid_user_name"), '', $choice);
			}

			$plan['user'] = $choice;
		}

		return $plan;
	}

	static function applyPlan($client, $plan, $dbname)
	{
		KnDbUi::applyPlan($client, $plan, $dbname, 'pgsqluser', 'pgsqlgrant');
	}

	/** the users that may use $db: [name => privileges] (the account's user first) */
	static function users($db)
	{
		$out = array();

		foreach (self::grantRows("dbname = '" . kn_sql_escape($db->dbname) . "'") as $r) {
			$out[$r['username']] = $r['privileges'];
		}

		ksort($out);

		$acc = self::accountOf($db->getParentO());

		if (($acc !== null) && isset($out[$acc])) {
			$out = array($acc => $out[$acc]) + $out;
		}

		return $out;
	}

	static function isAccount($user)
	{
		return is_object($user) && isset($user->account) && ($user->account === 'on');
	}

	/** the name of the account's user of $client, when it has one */
	static function accountOf($client)
	{
		$name = is_object($client) ? KnPg::accountName($client) : null;

		if ($name === null) {
			return null;
		}

		$users = (array)$client->getList('pgsqluser');

		return (isset($users[$name]) && self::isAccount($users[$name])) ? $name : null;
	}

	/**
	 * The account's user of $client, made when missing (the password of the MySQL user of
	 * the account, else a random one), given all privileges on every database of the client.
	 * Nothing written: the caller saves.
	 */
	static function ensureAccount($client)
	{
		$name = KnPg::accountName($client);

		if ($name === null) {
			return null;
		}

		$users = (array)$client->getList('pgsqluser');

		if (!isset($users[$name])) {
			// the name taken elsewhere (an administrator's user, a role of the server)
			if (exists_in_db(null, 'pgsqluser', $name) || KnPg::on(KnPg::serverOf($client), 'roleExists', array($name))) {
				log_log("pgsql", "account user {$name}: the name is taken");

				return null;
			}

			$primary = method_exists($client, 'getPrimaryDb') ? $client->getPrimaryDb() : null;
			$pass = ($primary && ((string)$primary->dbpassword !== '')) ? (string)$primary->dbpassword : bin2hex(random_bytes(10));

			Pgsqluser::$knAccount = true;

			try {
				do_desc_add($client, 'pgsqluser', array('nname' => $name, 'dbpassword' => $pass, 'connlimit' => '0', 'host' => 'localhost'));
			} finally {
				Pgsqluser::$knAccount = false;
			}

			$users = (array)$client->getList('pgsqluser');
		}

		if (!isset($users[$name]) || !self::isAccount($users[$name])) {
			return null;
		}

		$given = array();

		foreach ((array)$users[$name]->getList('pgsqlgrant') as $g) {
			$given[$g->dbname] = true;
		}

		foreach ((array)$client->getList('pgsqldb') as $d) {
			if (!isset($given[$d->dbname])) {
				do_desc_add($users[$name], 'pgsqlgrant', array('dbname' => $d->dbname, 'privileges' => 'ALL'));
			}
		}

		return $name;
	}

	/**
	 * Moves the PostgreSQL databases and users of $client to $server. The databases first
	 * (dump on the old server, restore on the new one; on the old one they go with their
	 * owner roles), then the users: their roles made on the new server get their access to
	 * the databases already there, and nothing is left of them on the old one.
	 */
	static function switchServer($client, $server)
	{
		KnPg::requireEnabled($server);

		foreach ((array)$client->getList('pgsqldb') as $d) {
			if ((string)$d->syncserver !== (string)$server) {
				$d->doupdateSwitchserver(array('syncserver' => $server));
			}
		}

		foreach ((array)$client->getList('pgsqluser') as $u) {
			if ((string)$u->syncserver !== (string)$server) {
				$u->doupdateSwitchserver(array('syncserver' => $server));
			}
		}
	}

	/** the page of $db in the context of the current page (client / admin) */
	static function url($db, $action, $sub = null, $extra = array())
	{
		return KnDbUi::url('pgsqlui', 'pgsqldb', $db->nname, $action, $sub, $extra);
	}

	static function checkToken($sub, $db)
	{
		KnDbUi::checkToken('pgsqlui', $sub, $db->nname);
	}

	static function cellUsers($db)
	{
		$out = '';

		$acc = self::accountOf($db->getParentO());
		$remote = array();

		foreach ((array)$db->getParentO()->getList('pgsqluser') as $o) {
			$remote[$o->nname] = (isset($o->host) && ($o->host === '%'));
		}

		$users = self::users($db);

		foreach ($users as $u => $p) {
			$tags = (($u === $acc) ? ' <small>(account)</small>' : '') . (!empty($remote[$u]) ? ' <small>[remote]</small>' : '');
			$out .= '<span class="kn-db-user" title="' . KnPg::h(str_replace(',', ', ', $p)) . '">' . KnPg::h($u)
				. ' <small>(' . KnPg::h(self::short($p)) . ')</small>' . $tags . '</span>';
		}

		// the account's user may use every database: none other is "no associated user"
		if (!$users || (array_keys($users) === array($acc))) {
			$out .= '<span class="kn-db-nouser">No associated user</span>';
		}

		return '<div class="kn-db-users">' . $out . '</div><div class="kn-db-useradd">'
			. '<a class="kn-db-btn kn-db-btn-sm" href="' . KnPg::h(self::url($db, 'updateform', 'adduser', array('kn_mode' => 'new'))) . '">+ Add New User</a>'
			. '<a class="kn-db-btn kn-db-btn-sm" href="' . KnPg::h(self::url($db, 'updateform', 'adduser', array('kn_mode' => 'existing'))) . '">Use an existing user</a></div>';
	}

	static function cellActions($db)
	{
		$b = function ($href, $label, $title, $cls = '', $blank = false) {
			return '<a class="kn-db-btn ' . $cls . '" href="' . KnPg::h($href) . '" title="' . KnPg::h($title) . '"'
				. ($blank ? ' target="_blank" rel="noopener"' : '') . '>' . KnPg::h($label) . '</a>';
		};

		$out = '';

		// Adminer of the database's server, as the first user with all privileges (else the first user)
		$server = $db->syncserver ? (string)$db->syncserver : 'localhost';

		if (!KnPg::local($server) || KnPg::adminerInstalled()) {
			$users = self::users($db);
			$pick = array_search('ALL', $users, true);
			$pick = ($pick !== false) ? $pick : array_key_first($users);
			$list = (array)$db->getParentO()->getList('pgsqluser');

			try {
				if (($pick !== null) && isset($list[$pick])) {
					$out .= $b(KnPg::adminerUrl($server, $pick, $list[$pick]->dbpassword, $db->dbname), 'Adminer', "Adminer as {$pick}", 'pma', true);
				} else {
					$out .= $b(KnPg::adminerUrl($server, '', '', $db->dbname), 'Adminer', 'Adminer (sign in with a user of the database)', 'pma', true);
				}
			} catch (Exception $e) {
				// the server does not answer: no Adminer button
			}
		}

		$out .= $b(self::url($db, 'update', 'vacuumdb'), 'Optimize', 'VACUUM ANALYZE: reclaims space, refreshes the planner statistics');
		$out .= $b(self::url($db, 'update', 'reindexdb'), 'Reindex', 'REINDEX DATABASE: rebuilds every index', 'warn');
		$out .= $b(self::url($db, 'update', 'downloaddb'), 'Backup', 'Download a full backup (.sql.gz, plain SQL)');
		$out .= $b(self::url($db, 'updateform', 'permissions'), 'Permissions', 'Change the privileges of its users');

		return '<div class="kn-db-actions">' . $out . '</div>';
	}

	/** streams a plain SQL dump (pg_dump, no owners / grants) as .sql.gz, from the database's server */
	static function download($db)
	{
		$server = $db->syncserver ? (string)$db->syncserver : 'localhost';

		// made on the slave before anything is sent (an error is still a page)
		$pass = KnPg::local($server) ? null : KnPg::on($server, 'dumpServ', array($db->dbname));

		while (@ob_end_clean()) {
			;
		}

		header('Content-Type: application/gzip');
		header('Content-Disposition: attachment; filename="' . $db->dbname . '-' . date('Ymd-His') . '.sql.gz"');
		header('Cache-Control: no-store');

		if ($pass === null) {
			passthru('cd / && runuser -u postgres -- pg_dump --no-owner --no-privileges -d ' . escapeshellarg($db->dbname) . ' 2>/dev/null | gzip -c');
		} else {
			printFromFileServ($server, $pass);
		}

		exit;
	}
}
