<?php

// KloxoNext - the MySQL Databases page (list, add form, the buttons of every database).
//
//   list         database, its users (or "No associated user"), size, buttons:
//                phpMyAdmin, Check, Optimize, Repair, Backup (full .sql.gz), Add User,
//                Permissions
//   add          name, character set, user: none / a new one (host, password, privileges,
//                resource limits) / an existing one
//   Add User     a new or an existing user on the database, with its privileges
//   Permissions  the users that have access, their privileges changed (or removed)
//
// The account's own user (the user of its primary database) gets every new database.
// Users are MySQL Users of the account (mysqluser), their access mysqlgrant objects.

include_once __DIR__ . '/mysqluserlib.php';
include_once __DIR__ . '/mysqluser__mysqllib.php';

class KnMysqlUi
{
	// character sets offered (the default collation of each is used)
	static $charsets = array(
		'default' => 'Default (server)',
		'utf8mb4' => 'utf8mb4 - Unicode, emoji (recommended)',
		'utf8mb3' => 'utf8mb3 - Unicode without emoji (old "utf8")',
		'latin1' => 'latin1 - Western European',
		'latin2' => 'latin2 - Central European',
		'cp1250' => 'cp1250 - Windows Central European',
		'ascii' => 'ascii',
		'binary' => 'binary',
	);

	static $privsets = array(
		'all' => 'All privileges',
		'data' => 'Data only (SELECT, INSERT, UPDATE, DELETE)',
		'read' => 'Read only (SELECT)',
		'custom' => 'Custom (choose below)',
	);

	static $data = array('SELECT', 'INSERT', 'UPDATE', 'DELETE');

	static $hosts = array(
		'localhost' => 'localhost (this server)',
		'%' => 'Any host (%) - remote connections too',
	);

	// databases being added in this request: what to do after (see afterAdd)
	static $pending = array();

	/** form field of a privilege: 'CREATE TEMPORARY TABLES' -> priv_create_temporary_tables */
	static function field($p)
	{
		return 'priv_' . strtolower(preg_replace('/[^A-Za-z]+/', '_', $p));
	}

	static function privList()
	{
		return array_values(array_diff(Mysqlgrant::$privlist, array('ALL')));
	}

	static function h($s)
	{
		return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
	}

	/** the privileges chosen on a form: 'ALL', 'SELECT,INSERT' ... */
	static function privilegesFrom($param)
	{
		global $login;

		$set = isset($param['kn_privset']) ? (string)$param['kn_privset'] : 'all';

		switch ($set) {
			case 'all':
				return 'ALL';
			case 'data':
				return implode(',', self::$data);
			case 'read':
				return 'SELECT';
			case 'custom':
				$p = array();

				foreach (self::privList() as $priv) {
					if (isset($param[self::field($priv)]) && ($param[self::field($priv)] === 'on')) {
						$p[] = $priv;
					}
				}

				return Mysqlgrant::knPrivileges($p);
		}

		throw new lxException($login->getThrow("mysql_invalid_privilege"), '', $set);
	}

	/** the 'custom' fields of a form set to the given privileges (forms of an object) */
	static function setPrivileges($obj, $privs)
	{
		$p = array_filter(explode(',', (string)$privs));
		$all = in_array('ALL', $p, true);

		foreach (self::privList() as $priv) {
			$f = self::field($priv);
			$obj->$f = ($all || in_array($priv, $p, true)) ? 'on' : 'off';
		}

		$obj->kn_privset = $all ? 'all' : (($p === self::$data) ? 'data' : (($p === array('SELECT')) ? 'read' : 'custom'));
	}

	static function limitsFrom($param)
	{
		global $login;

		$out = array();

		foreach (array('max_queries', 'max_updates', 'max_connections', 'max_user_connections') as $k) {
			$v = isset($param["kn_{$k}"]) ? trim((string)$param["kn_{$k}"]) : '';
			$v = ($v === '') ? '0' : $v;

			if (!ctype_digit($v) || ((int)$v > 4294967295)) {
				throw new lxException($login->getThrow("mysql_invalid_limit"), '', "{$k}: {$v}");
			}

			$out[$k] = (string)(int)$v;
		}

		return $out;
	}

	/** vlist entries of the user part of a form (new user, privileges, limits) */
	static function userFields($client, $withExisting, $dbname = null)
	{
		$users = array();

		foreach ((array)$client->getList('mysqluser') as $u) {
			$users[$u->nname] = $u->nname;
		}

		if ($dbname !== null) {
			foreach (Mysqlgrant::knRows("dbname = '" . kn_sql_escape($dbname) . "'") as $r) {
				unset($users[$r['username']]);
			}
		}

		ksort($users);

		$choice = $withExisting ? array('--none--' => 'Do not add a user to this database') : array();
		$choice['--new--'] = 'Create a new user';

		foreach ($users as $u) {
			$choice[$u] = "Existing user: {$u}";
		}

		$prefix = Mysqluser::knPrefix($client);

		$vlist['kn_dbuser'] = array('A', $choice);
		$vlist['kn_newuser'] = ($prefix !== '') ? array('m', array('pretext' => $prefix)) : null;
		$vlist['kn_host'] = array('A', self::$hosts);
		$vlist['dbpassword'] = null;
		$vlist['kn_privset'] = array('A', self::$privsets);

		foreach (self::privList() as $p) {
			$vlist[self::field($p)] = null;
		}

		foreach (array('max_queries', 'max_updates', 'max_connections', 'max_user_connections') as $k) {
			$vlist["kn_{$k}"] = null;
		}

		return $vlist;
	}

	/**
	 * The user part of a form, checked before anything is written: returns the work to do
	 * ['user' => existing name | null, 'new' => [nname, dbpassword, host, limits] | null, 'privileges']
	 */
	static function userPlan($client, $param, $dbname)
	{
		global $login;

		$choice = isset($param['kn_dbuser']) ? (string)$param['kn_dbuser'] : '--none--';

		if (($choice === '--none--') || ($choice === '')) {
			return null;
		}

		$plan = array('user' => null, 'new' => null, 'privileges' => self::privilegesFrom($param));

		if ($choice === '--new--') {
			$name = strtolower(trim(isset($param['kn_newuser']) ? (string)$param['kn_newuser'] : ''));
			$prefix = Mysqluser::knPrefix($client);

			if ($name === '') {
				// the database's name, as cPanel does
				$name = preg_replace('/^' . preg_quote($prefix, '/') . '/', '', (string)$dbname);
			}

			if (($prefix !== '') && (strpos($name, $prefix) !== 0)) {
				$name = $prefix . $name;
			}

			$name = substr($name, 0, Mysqluser::MAXLEN);
			Mysqluser::knValidateName($name);

			if (exists_in_db(null, 'mysqluser', $name) || db_get_count('mysqldb', "username = '" . kn_sql_escape($name) . "'")) {
				throw new lxException($login->getThrow("user_already_exists"), '', $name);
			}

			$pass = trim(isset($param['dbpassword']) ? (string)$param['dbpassword'] : '');
			validate_password($pass);

			$host = isset($param['kn_host']) ? (string)$param['kn_host'] : 'localhost';

			if (!isset(self::$hosts[$host])) {
				throw new lxException($login->getThrow("mysql_invalid_host"), '', $host);
			}

			$plan['new'] = array_merge(array('nname' => $name, 'dbpassword' => $pass, 'host' => $host), self::limitsFrom($param));
		} else {
			$users = (array)$client->getList('mysqluser');

			if (!isset($users[$choice])) {
				throw new lxException($login->getThrow("mysql_invalid_user_name"), '', $choice);
			}

			$plan['user'] = $choice;
		}

		return $plan;
	}

	/** carries out a user plan on a database of $client (nothing written: the caller saves) */
	static function applyPlan($client, $plan, $dbname)
	{
		if (!$plan) {
			return;
		}

		$name = $plan['user'];

		if ($plan['new']) {
			do_desc_add($client, 'mysqluser', $plan['new']);
			$name = $plan['new']['nname'];
		}

		$users = (array)$client->getList('mysqluser');
		$u = $users[$name];

		do_desc_add($u, 'mysqlgrant', array('dbname' => $dbname, 'privileges' => $plan['privileges']));
	}

	// ------------------------------------------------------------ list

	/** bytes used by every database of the server (one query per page) */
	static function sizes($syncserver)
	{
		static $cache = array();

		$s = $syncserver ? $syncserver : 'localhost';

		if (!isset($cache[$s])) {
			$cache[$s] = array();

			try {
				$a = Mysqluser::knDbAdmin($s);
				$rdb = Mysqluser__mysql::knConnect($a['dbadmin'], $a['dbpassword']);
				$res = $rdb->query("SELECT table_schema, SUM(data_length + index_length) FROM information_schema.tables GROUP BY table_schema");

				while ($res && ($r = $res->fetch_row())) {
					$cache[$s][$r[0]] = (int)$r[1];
				}
			} catch (Exception $e) {
			}
		}

		return $cache[$s];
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

	/** the users that may use $db: [name => [host, privileges, kind: account|own|user]] */
	static function users($db)
	{
		$out = array();
		$client = $db->getParentO();
		$primary = is_object($client) && method_exists($client, 'getPrimaryDb') ? $client->getPrimaryDb() : null;

		if ($primary && ((string)$primary->username !== '')) {
			$out[(string)$primary->username] = array('localhost', 'ALL', 'account');
		}

		if ((string)$db->username !== '') {
			$out[(string)$db->username] = isset($out[(string)$db->username]) ? $out[(string)$db->username] : array('localhost', 'ALL', 'own');
		}

		$hosts = array();

		foreach ((array)(is_object($client) ? $client->getList('mysqluser') : array()) as $u) {
			$hosts[$u->nname] = (isset($u->host) && ($u->host === '%')) ? '%' : 'localhost';
		}

		foreach (Mysqlgrant::knRows("dbname = '" . kn_sql_escape($db->dbname) . "'") as $r) {
			$out[$r['username']] = array(isset($hosts[$r['username']]) ? $hosts[$r['username']] : 'localhost', $r['privileges'], 'user');
		}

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
			if (!isset($o['class']) || ($o['class'] === 'mysqldb')) {
				break;
			}

			$q["frm_o_o[{$i}][class]"] = $o['class'];

			if (isset($o['nname'])) {
				$q["frm_o_o[{$i}][nname]"] = $o['nname'];
			}

			$i++;
		}

		$q["frm_o_o[{$i}][class]"] = 'mysqldb';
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

		return hash_hmac('sha256', "mysqlui|{$sid}|{$what}", (string)@file_get_contents($f));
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

		foreach (self::users($db) as $u => $i) {
			$tag = ($i[2] === 'account') ? ' <small>(account)</small>' : '';
			$out .= '<span class="kn-db-user" title="' . self::h(str_replace(',', ', ', $i[1])) . '">' . self::h($u) . ' [' . self::h($i[0]) . ']' . $tag . '</span>';
		}

		// the account's user may use every database: none other is "no associated user"
		$others = array_filter(self::users($db), function ($i) { return $i[2] !== 'account'; });

		if (!$others) {
			$out .= '<span class="kn-db-nouser">No associated user</span>';
		}

		return '<div class="kn-db-users">' . $out . '</div><div class="kn-db-useradd">'
			. '<a class="kn-db-btn kn-db-btn-sm" href="' . self::h(self::url($db, 'updateform', 'adduser', array('kn_mode' => 'new'))) . '">+ Add New User</a>'
			. '<a class="kn-db-btn kn-db-btn-sm" href="' . self::h(self::url($db, 'updateform', 'adduser', array('kn_mode' => 'existing'))) . '">Use an existing user</a></div>';
	}

	static function cellActions($db)
	{
		$b = function ($href, $label, $title, $cls = '', $blank = false) {
			return '<a class="kn-db-btn ' . $cls . '" href="' . self::h($href) . '" title="' . self::h($title) . '"'
				. ($blank ? ' target="_blank" rel="noopener"' : '') . '>' . self::h($label) . '</a>';
		};

		$out = '';
		$users = self::users($db);

		// phpMyAdmin with the database's own user, else the account's
		foreach ($users as $u => $i) {
			if (in_array($i[2], array('own', 'account'), true)) {
				$o = ($i[2] === 'own') ? $db : $db->getParentO()->getPrimaryDb();

				if ($o) {
					$out .= $b(kn_pma_sso_url('/thirdparty/phpMyAdmin/', $o->username, $o->dbpassword), 'phpMyAdmin', "phpMyAdmin as {$u}", 'pma', true);
				}

				break;
			}
		}

		$out .= $b(self::url($db, 'update', 'checkdb'), 'Check', 'Check every table');
		$out .= $b(self::url($db, 'update', 'optimizedb'), 'Optimize', 'Optimize every table (reclaims free space)');
		$out .= $b(self::url($db, 'update', 'repairdb'), 'Repair', 'Repair every table', 'warn');
		$out .= $b(self::url($db, 'update', 'downloaddb'), 'Backup', 'Download a full backup (.sql.gz)');
		$out .= $b(self::url($db, 'updateform', 'permissions'), 'Permissions', 'Change the privileges of its users');

		return '<div class="kn-db-actions">' . $out . '</div>';
	}

	// ------------------------------------------------------------ maintenance

	static function dbAdmin($db)
	{
		$a = Mysqluser::knDbAdmin($db->syncserver ? $db->syncserver : 'localhost');

		return array(Mysqluser__mysql::knConnect($a['dbadmin'], $a['dbpassword']), $a);
	}

	/** CHECK / OPTIMIZE / REPAIR TABLE of every table: [tables, problems, summary lines] */
	static function maintain($db, $op)
	{
		list($rdb) = self::dbAdmin($db);
		$q = '`' . str_replace('`', '``', $db->dbname) . '`';
		$tables = array();
		$res = $rdb->query("SHOW FULL TABLES FROM {$q} WHERE Table_type = 'BASE TABLE'");

		while ($res && ($r = $res->fetch_row())) {
			$tables[] = $q . '.`' . str_replace('`', '``', $r[0]) . '`';
		}

		$bad = array();

		foreach (array_chunk($tables, 50) as $chunk) {
			$res = $rdb->query("{$op} TABLE " . implode(', ', $chunk));

			while ($res && ($r = $res->fetch_assoc())) {
				$type = strtolower((string)$r['Msg_type']);
				$text = (string)$r['Msg_text'];

				// InnoDB answers OPTIMIZE with a 'recreate + analyze' note: that is the normal case
				if (($type === 'error') || (($type === 'status') && (strtolower($text) !== 'ok') && (stripos($text, 'up to date') === false))) {
					$bad[] = preg_replace('/^[^.]*\./', '', (string)$r['Table']) . ": {$text}";
				}
			}
		}

		return array(count($tables), $bad);
	}

	/** streams a full dump (structure, data, routines, triggers, events) as .sql.gz */
	static function download($db)
	{
		global $sgbl;

		list($rdb, $a) = self::dbAdmin($db);

		$cnf = tempnam('/tmp', 'kndump');
		file_put_contents($cnf, "[client]\nuser=\"" . addcslashes($a['dbadmin'], "\"\\") . "\"\npassword=\"" . addcslashes($a['dbpassword'], "\"\\") . "\"\n");
		chmod($cnf, 0600);

		$dump = is_executable('/usr/bin/mariadb-dump') ? '/usr/bin/mariadb-dump' : 'mysqldump';
		$cmd = "{$dump} --defaults-extra-file=" . escapeshellarg($cnf) . " --single-transaction --quick --routines --triggers --events"
			. " --databases " . escapeshellarg($db->dbname) . " 2>/dev/null | gzip -c";

		while (@ob_end_clean()) {
			;
		}

		$name = $db->dbname . '-' . date('Ymd-His') . '.sql.gz';

		header('Content-Type: application/gzip');
		header('Content-Disposition: attachment; filename="' . $name . '"');
		header('Cache-Control: no-store');

		passthru($cmd);
		@unlink($cnf);

		exit;
	}
}
