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

class KnPg
{
	const MAXDB = 55;    // 63 (NAMEDATALEN - 1) less '__owner'
	const MAXUSER = 63;

	static function enabled()
	{
		return is_file('/usr/local/lxlabs/kloxo/etc/conf/pgsql.enabled');
	}

	static function requireEnabled()
	{
		global $login;

		if (!self::enabled()) {
			throw new lxException($login->getThrow("pgsql_not_installed"), '', '');
		}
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
		global $login;

		if (!preg_match('/^[a-z0-9_]{1,63}$/', (string)$n)) {
			throw new lxException($login->getThrow("pgsql_error"), '', "invalid name: {$n}");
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
		global $login;

		list($ok, $rows, $err) = self::exec($sql, $db);

		if (!$ok) {
			log_log("pgsql", "{$db}: {$err}");

			throw new lxException($login->getThrow("pgsql_error"), '', preg_replace('/^psql:[^:]*:\d+: /m', '', $err));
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

	/** bytes of every database (one query per page) */
	static function sizes()
	{
		static $cache = null;

		if ($cache === null) {
			$cache = array();

			try {
				foreach (self::run("SELECT datname, pg_database_size(datname) FROM pg_database WHERE NOT datistemplate") as $r) {
					$cache[$r[0]] = (int)$r[1];
				}
			} catch (Exception $e) {
			}
		}

		return $cache;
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

	// what can be given on one database (ALL = owner)
	static $privlist = array('ALL', 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER',
		'EXECUTE', 'TEMPORARY');

	// databases being added in this request: the user part, done once they exist
	static $pending = array();

	static function field($p)
	{
		return 'pgpriv_' . strtolower($p);
	}

	static function privList()
	{
		return array_values(array_diff(self::$privlist, array('ALL')));
	}

	/** the privileges asked for, checked against the list: 'SELECT,INSERT' (ALL alone) */
	static function privileges($v)
	{
		global $login;

		$out = array();

		foreach ((is_array($v) ? $v : explode(',', (string)$v)) as $p) {
			$p = strtoupper(trim((string)$p));

			if ($p === '') {
				continue;
			}

			if (!in_array($p, self::$privlist, true)) {
				throw new lxException($login->getThrow("pgsql_invalid_privilege"), '', $p);
			}

			$out[$p] = $p;
		}

		if (!$out) {
			throw new lxException($login->getThrow("pgsql_invalid_privilege"), '', "choose at least one privilege");
		}

		if (isset($out['ALL'])) {
			return 'ALL';
		}

		// the order of the list
		return implode(',', array_values(array_intersect(self::$privlist, $out)));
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
		$p = array_filter(explode(',', (string)$privs));

		if (in_array('ALL', $p, true)) {
			return 'ALL';
		}

		return (count($p) > 4) ? implode(', ', array_slice($p, 0, 4)) . ', +' . (count($p) - 4) : implode(', ', $p);
	}

	static function grantRows($where)
	{
		$sq = new Sqlite(null, 'pgsqlgrant');

		return (array)$sq->getRowsWhere($where);
	}

	/** vlist entries of the user part of a form */
	static function userFields($client, $withExisting, $dbname = null)
	{
		$users = array();

		foreach ((array)$client->getList('pgsqluser') as $u) {
			$users[$u->nname] = $u->nname;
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

			Pgsqluser::checkNew($name);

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
		if (!$plan) {
			return;
		}

		$name = $plan['user'];

		if ($plan['new']) {
			do_desc_add($client, 'pgsqluser', $plan['new']);
			$name = $plan['new']['nname'];
		}

		$users = (array)$client->getList('pgsqluser');

		do_desc_add($users[$name], 'pgsqlgrant', array('dbname' => $dbname, 'privileges' => $plan['privileges']));
	}

	/** the users that may use $db: [name => privileges] */
	static function users($db)
	{
		$out = array();

		foreach (self::grantRows("dbname = '" . kn_sql_escape($db->dbname) . "'") as $r) {
			$out[$r['username']] = $r['privileges'];
		}

		ksort($out);

		return $out;
	}

	/** the page of $db in the context of the current page (client / admin) */
	static function url($db, $action, $sub = null, $extra = array())
	{
		global $ghtml;

		$q = array('frm_action' => $action);

		if ($sub !== null) {
			$q['frm_subaction'] = $sub;
		}

		$i = 0;

		foreach ((array)$ghtml->frm_o_o as $o) {
			if (!isset($o['class']) || ($o['class'] === 'pgsqldb')) {
				break;
			}

			$q["frm_o_o[{$i}][class]"] = $o['class'];

			if (isset($o['nname'])) {
				$q["frm_o_o[{$i}][nname]"] = $o['nname'];
			}

			$i++;
		}

		$q["frm_o_o[{$i}][class]"] = 'pgsqldb';
		$q["frm_o_o[{$i}][nname]"] = $db->nname;

		if ($action === 'update') {
			$q['kn_t'] = self::token($sub . '|' . $db->nname);
		}

		return '/display.php?' . http_build_query(array_merge($q, $extra));
	}

	/** token of a button (session bound): GET updates are not checked by the panel */
	static function token($what)
	{
		global $gbl, $sgbl;

		$f = "{$sgbl->__path_program_root}/etc/conf/mysqlui-form.key";

		if (!is_file($f)) {
			@file_put_contents($f, bin2hex(random_bytes(32)));
			@chmod($f, 0600);
		}

		$sid = isset($gbl->c_session->nname) ? $gbl->c_session->nname : '';

		return hash_hmac('sha256', "pgsqlui|{$sid}|{$what}", (string)@file_get_contents($f));
	}

	static function checkToken($sub, $db)
	{
		global $ghtml, $login;

		$t = isset($ghtml->__http_vars['kn_t']) ? (string)$ghtml->__http_vars['kn_t'] : (isset($_GET['kn_t']) ? (string)$_GET['kn_t'] : '');

		if (!hash_equals(self::token($sub . '|' . $db->nname), $t)) {
			throw new lxException($login->getThrow("mysql_link_expired"), '', $db->nname);
		}
	}

	static function cellUsers($db)
	{
		$out = '';

		foreach (self::users($db) as $u => $p) {
			$out .= '<span class="kn-db-user" title="' . KnPg::h(str_replace(',', ', ', $p)) . '">' . KnPg::h($u)
				. ' <small>(' . KnPg::h(self::short($p)) . ')</small></span>';
		}

		if ($out === '') {
			$out = '<span class="kn-db-nouser">No associated user</span>';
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

		// Adminer as the first user with all privileges (else the first user)
		if (is_dir('/usr/local/lxlabs/kloxo/httpdocs/thirdparty/adminer')) {
			$users = self::users($db);
			$pick = array_search('ALL', $users, true);
			$pick = ($pick !== false) ? $pick : array_key_first($users);
			$list = (array)$db->getParentO()->getList('pgsqluser');

			if (($pick !== null) && isset($list[$pick])) {
				$out .= $b(kn_adminer_sso_url($pick, $list[$pick]->dbpassword, $db->dbname), 'Adminer', "Adminer as {$pick}", 'pma', true);
			} else {
				$out .= $b(kn_adminer_sso_url('', '', $db->dbname), 'Adminer', 'Adminer (sign in with a user of the database)', 'pma', true);
			}
		}

		$out .= $b(self::url($db, 'update', 'vacuumdb'), 'Optimize', 'VACUUM ANALYZE: reclaims space, refreshes the planner statistics');
		$out .= $b(self::url($db, 'update', 'reindexdb'), 'Reindex', 'REINDEX DATABASE: rebuilds every index', 'warn');
		$out .= $b(self::url($db, 'update', 'downloaddb'), 'Backup', 'Download a full backup (.sql.gz, plain SQL)');
		$out .= $b(self::url($db, 'updateform', 'permissions'), 'Permissions', 'Change the privileges of its users');

		return '<div class="kn-db-actions">' . $out . '</div>';
	}

	/** streams a plain SQL dump (pg_dump, no owners / grants) as .sql.gz */
	static function download($db)
	{
		$cmd = 'cd / && runuser -u postgres -- pg_dump --no-owner --no-privileges -d ' . escapeshellarg($db->dbname) . ' 2>/dev/null | gzip -c';

		while (@ob_end_clean()) {
			;
		}

		header('Content-Type: application/gzip');
		header('Content-Disposition: attachment; filename="' . $db->dbname . '-' . date('Ymd-His') . '.sql.gz"');
		header('Cache-Control: no-store');

		passthru($cmd);

		exit;
	}
}
