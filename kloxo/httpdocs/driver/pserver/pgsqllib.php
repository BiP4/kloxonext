<?php

// KloxoNext - PostgreSQL Databases and PostgreSQL Users of a client (see pgsqlcorelib.php).
//
//   client -> pgsqldb    a database (its owner role <db>__owner)
//          -> pgsqluser  a login role, with its password
//                -> pgsqlgrant  one database the user may use, with its privileges
//
// Admin > Server > PostgreSQL (serverpgsql) installs the server.

include_once __DIR__ . '/pgsqlcorelib.php';

class Pgsqldb extends Lxdb
{
	static $__table = 'pgsqldb';

	static $__desc = array("", "", "pgsql_database");
	static $__desc_nname = array("n", "", "pgsql_database_name", URL_SHOW);
	static $__desc_dbname = array("n", "", "pgsql_database_name", URL_SHOW);
	static $__desc_encoding = array("", "", "pgsql_encoding");
	static $__desc_syncserver = array("", "", "database_server");

	static $__desc_kn_dbuser = array("", "", "mysql_select_user");
	static $__desc_kn_newuser = array("", "", "mysql_new_user_name");
	static $__desc_kn_privset = array("", "", "mysql_privileges");
	static $__desc_kn_puser = array("", "", "mysql_user_with_access");
	static $__desc_kn_users_f = array("", "", "mysql_users");
	static $__desc_kn_size_f = array("", "", "mysql_size");
	static $__desc_kn_actions_f = array("", "", "mysql_actions");
	static $__desc_dbpassword = array("n", "", "password");

	static $__desc_pgpriv_select = array("f", "", "SELECT");
	static $__desc_pgpriv_insert = array("f", "", "INSERT");
	static $__desc_pgpriv_update = array("f", "", "UPDATE");
	static $__desc_pgpriv_delete = array("f", "", "DELETE");
	static $__desc_pgpriv_truncate = array("f", "", "TRUNCATE");
	static $__desc_pgpriv_references = array("f", "", "REFERENCES");
	static $__desc_pgpriv_trigger = array("f", "", "TRIGGER");
	static $__desc_pgpriv_execute = array("f", "", "EXECUTE (functions)");
	static $__desc_pgpriv_temporary = array("f", "", "TEMPORARY (temporary tables)");

	static $__acdesc_update_adduser = array("", "", "mysql_add_user");
	static $__acdesc_update_permissions = array("", "", "mysql_permissions");
	static $__acdesc_update_vacuumdb = array("", "", "mysql_optimize");
	static $__acdesc_update_reindexdb = array("", "", "pgsql_reindex");
	static $__acdesc_update_downloaddb = array("", "", "mysql_backup");

	function inheritSynserverFromParent()
	{
		return false;
	}

	function isCoreBackup()
	{
		return true;
	}

	// the data goes with the panel's backup when this server has PostgreSQL
	function extraBackup()
	{
		return KnPg::enabled();
	}

	static function add($parent, $class, $param)
	{
		global $login;

		KnPg::requireEnabled();

		// the client writes its lists in the order they were loaded: the databases before
		// the users, so a database exists before the access of an existing user to it
		$parent->getList('pgsqldb');

		$raw = $param;
		$name = KnPg::prefixed($parent, isset($param['nname']) ? $param['nname'] : '');

		if (!KnPg::validDb($name)) {
			throw new lxException($login->getThrow("pgsql_invalid_database_name"), '', $name);
		}

		if (exists_in_db(null, 'pgsqldb', $name) || KnPg::dbExists($name) || KnPg::roleExists(KnPg::owner($name))) {
			throw new lxException($login->getThrow("database_already_exists"), '', $name);
		}

		$enc = isset($param['encoding']) ? (string)$param['encoding'] : 'UTF8';

		if (!isset(KnPgUi::$encodings[$enc])) {
			throw new lxException($login->getThrow("mysql_invalid_charset"), '', $enc);
		}

		// the user part checked now, carried out once the database exists (superPostAdd)
		KnPgUi::$pending[$name] = KnPgUi::userPlan($parent, $raw, $name);

		$out = array('nname' => $name, 'dbname' => $name, 'encoding' => $enc);

		foreach ($param as $k => $v) {
			if (!isset($out[$k]) && (strpos($k, 'kn_') !== 0) && (strpos($k, 'pgpriv_') !== 0) && ($k !== 'dbpassword')) {
				$out[$k] = $v;
			}
		}

		return $out;
	}

	function postAdd()
	{
		$this->syncserver = 'localhost';
		$this->fixSyncServer();
	}

	function superPostAdd()
	{
		parent::superPostAdd();

		if (!empty(KnPgUi::$pending[$this->nname])) {
			KnPgUi::applyPlan($this->getParentO(), KnPgUi::$pending[$this->nname], $this->dbname);
			unset(KnPgUi::$pending[$this->nname]);
		}
	}

	static function AddListForm($parent, $class)
	{
		return self::addform($parent, $class);
	}

	static function addform($parent, $class, $typetd = null)
	{
		KnPg::requireEnabled();

		$prefix = KnPg::prefix($parent);

		$vlist['nname'] = ($prefix !== '') ? array('m', array('pretext' => $prefix)) : null;
		$vlist['encoding'] = array('A', KnPgUi::$encodings);
		$vlist = array_merge($vlist, KnPgUi::userFields($parent, true));

		return array('variable' => $vlist, 'action' => 'add');
	}

	static function createListNlist($parent, $view)
	{
		$nlist['nname'] = '25%';
		$nlist['kn_users_f'] = '35%';
		$nlist['kn_size_f'] = '8%';
		$nlist['kn_actions_f'] = '32%';

		return $nlist;
	}

	static function createListAlist($parent, $class)
	{
		$alist[] = "a=list&c=pgsqldb";
		$alist[] = "a=list&c=pgsqluser";

		if (KnPg::enabled()) {
			$alist[] = "a=addform&c=pgsqldb";
		}

		return $alist;
	}

	function knListHtml($var)
	{
		if ($var === 'kn_users_f') {
			return KnPgUi::cellUsers($this);
		}

		if ($var === 'kn_actions_f') {
			return KnPgUi::cellActions($this);
		}

		return null;
	}

	function display($var)
	{
		if ($var === 'kn_size_f') {
			$s = KnPg::sizes();

			return isset($s[$this->dbname]) ? KnPg::size($s[$this->dbname]) : '-';
		}

		return parent::display($var);
	}

	function updateform($subaction, $param)
	{
		$client = $this->getParentO();

		switch ($subaction) {
			case 'adduser':
				$v = KnPgUi::userFields($client, false, $this->dbname);

				// 'Use an existing user': an existing one first in the list
				if ((isset($_GET['kn_mode']) && ($_GET['kn_mode'] === 'existing')) && (count($v['kn_dbuser'][1]) > 1)) {
					$new = array('--new--' => $v['kn_dbuser'][1]['--new--']);
					unset($v['kn_dbuser'][1]['--new--']);
					$v['kn_dbuser'][1] = $v['kn_dbuser'][1] + $new;
				}

				$this->kn_privset = 'all';

				return array_merge(array('nname' => array('M', $this->dbname)), $v);

			case 'permissions':
				$given = KnPgUi::users($this);
				$vlist['nname'] = array('M', $this->dbname);

				if (!$given) {
					$vlist['kn_puser'] = array('M', 'No PostgreSQL User has access yet: use Add User.');

					return $vlist;
				}

				$u = (isset($_GET['kn_user']) && isset($given[$_GET['kn_user']])) ? (string)$_GET['kn_user'] : array_key_first($given);
				$users = array();

				foreach (array_keys($given) as $g) {
					$users[$g] = $g;
				}

				// the chosen user first: its privileges are shown below
				$users = array($u => $u) + $users;
				$this->kn_puser = $u;
				KnPgUi::setPrivileges($this, $given[$u]);

				$vlist['kn_puser'] = array('A', $users);
				$vlist['kn_privset'] = array('A', KnPgUi::$privsets + array('none' => 'No access (remove the user from this database)'));

				foreach (KnPgUi::privList() as $p) {
					$vlist[KnPgUi::field($p)] = null;
				}

				return $vlist;
		}

		return parent::updateform($subaction, $param);
	}

	function knDone($text)
	{
		global $gbl;

		$gbl->__this_redirect = get_return_url("update") . "&frm_smessage=" . urlencode($text);
	}

	function updateAdduser($param)
	{
		global $login;

		KnPg::requireEnabled();

		$client = $this->getParentO();
		$plan = KnPgUi::userPlan($client, $param, $this->dbname);

		if (!$plan) {
			throw new lxException($login->getThrow("pgsql_invalid_user_name"), '', '');
		}

		KnPgUi::applyPlan($client, $plan, $this->dbname);
		$client->was();

		$name = $plan['new'] ? $plan['new']['nname'] : $plan['user'];
		$this->knDone("{$name} added to {$this->dbname} (" . str_replace(',', ', ', $plan['privileges']) . ")");

		return array();
	}

	function updatePermissions($param)
	{
		global $login;

		KnPg::requireEnabled();

		$u = isset($param['kn_puser']) ? (string)$param['kn_puser'] : '';
		$users = (array)$this->getParentO()->getList('pgsqluser');

		if (!isset($users[$u])) {
			throw new lxException($login->getThrow("pgsql_invalid_user_name"), '', $u);
		}

		$grants = (array)$users[$u]->getList('pgsqlgrant');
		$key = "{$u}___{$this->dbname}";

		if (!isset($grants[$key])) {
			throw new lxException($login->getThrow("mysql_invalid_database"), '', $this->dbname);
		}

		if (isset($param['kn_privset']) && ($param['kn_privset'] === 'none')) {
			do_desc_delete_single($grants[$key]);
			$grants[$key]->was();
			$this->knDone("{$u} removed from {$this->dbname}");

			return array();
		}

		$privs = KnPgUi::privilegesFrom($param);
		do_desc_update($grants[$key], 'update', array('privileges' => $privs));
		$grants[$key]->was();
		$this->knDone("Privileges of {$u} on {$this->dbname}: " . str_replace(',', ', ', $privs));

		return array();
	}

	function updateVacuumdb($param)
	{
		KnPgUi::checkToken('vacuumdb', $this);
		KnPg::requireEnabled();

		KnPg::run("VACUUM (ANALYZE)", $this->dbname);
		$this->knDone("Optimized {$this->dbname} (VACUUM ANALYZE)");

		return array();
	}

	function updateReindexdb($param)
	{
		KnPgUi::checkToken('reindexdb', $this);
		KnPg::requireEnabled();

		KnPg::run("REINDEX DATABASE " . KnPg::id($this->dbname), $this->dbname);
		$this->knDone("Reindexed {$this->dbname}");

		return array();
	}

	function updateDownloaddb($param)
	{
		KnPgUi::checkToken('downloaddb', $this);
		KnPg::requireEnabled();
		KnPgUi::download($this);
	}

	// the access given to users goes with the database
	function deleteSpecific()
	{
		$sq = new Sqlite(null, 'pgsqlgrant');
		$sq->rawQuery("DELETE FROM pgsqlgrant WHERE dbname = '" . kn_sql_escape($this->dbname) . "'");
	}

	function createShowPropertyList(&$alist)
	{
		$alist['property'][] = 'a=show';
		$alist['property'][] = 'a=updateform&sa=adduser';
		$alist['property'][] = 'a=updateform&sa=permissions';
	}

	function createShowUpdateform()
	{
		$uflist['permissions'] = null;

		return $uflist;
	}
}

class Pgsqluser extends Lxdb
{
	static $__table = 'pgsqluser';

	static $__desc = array("", "", "pgsql_user");
	static $__desc_nname = array("n", "", "pgsql_user_name", URL_SHOW);
	static $__desc_username = array("", "", "pgsql_user_name");
	static $__desc_dbpassword = array("n", "", "password");
	static $__desc_connlimit = array("", "", "pgsql_connlimit");
	static $__desc_syncserver = array("", "", "database_server");
	static $__desc_access_f = array("", "", "mysql_user_databases");
	static $__desc_adminer_f = array("b", "", "", "__stub_adminer_url");

	static $__desc_pgsqlgrant_l = array("db", "", "");

	static $__acdesc_update_password = array("", "", "password");

	function inheritSynserverFromParent()
	{
		return false;
	}

	function isCoreBackup()
	{
		return true;
	}

	/** a new user name: valid, used neither by the panel nor by the server */
	static function checkNew($name)
	{
		global $login;

		if (!KnPg::validUser($name)) {
			throw new lxException($login->getThrow("pgsql_invalid_user_name"), '', $name);
		}

		if (exists_in_db(null, 'pgsqluser', $name) || KnPg::roleExists($name)) {
			throw new lxException($login->getThrow("user_already_exists"), '', $name);
		}
	}

	static function connlimit($v)
	{
		global $login;

		$v = trim((string)$v);
		$v = ($v === '') ? '0' : $v;

		if (!ctype_digit($v) || ((int)$v > 10000)) {
			throw new lxException($login->getThrow("mysql_invalid_limit"), '', "connections: {$v}");
		}

		return (string)(int)$v;
	}

	static function add($parent, $class, $param)
	{
		KnPg::requireEnabled();

		$name = KnPg::prefixed($parent, isset($param['nname']) ? $param['nname'] : '');
		self::checkNew($name);

		$param['dbpassword'] = trim((string)$param['dbpassword']);
		validate_password($param['dbpassword']);

		$param['nname'] = $name;
		$param['username'] = $name;
		$param['connlimit'] = self::connlimit(isset($param['connlimit']) ? $param['connlimit'] : '0');

		return $param;
	}

	function postAdd()
	{
		$this->syncserver = 'localhost';
		$this->fixSyncServer();
	}

	static function AddListForm($parent, $class)
	{
		return self::addform($parent, $class);
	}

	static function addform($parent, $class, $typetd = null)
	{
		KnPg::requireEnabled();

		$prefix = KnPg::prefix($parent);

		$vlist['nname'] = ($prefix !== '') ? array('m', array('pretext' => $prefix)) : null;
		$vlist['dbpassword'] = null;
		$vlist['connlimit'] = array('m', '0');

		return array('variable' => $vlist, 'action' => 'add');
	}

	function updateform($subaction, $param)
	{
		if ($subaction === 'password') {
			$vlist['nname'] = array('M', $this->nname);
			$vlist['dbpassword'] = null;
			$vlist['connlimit'] = null;

			return $vlist;
		}

		return parent::updateform($subaction, $param);
	}

	function updatePassword($param)
	{
		KnPg::requireEnabled();

		$param['dbpassword'] = trim((string)$param['dbpassword']);
		validate_password($param['dbpassword']);
		$param['connlimit'] = self::connlimit(isset($param['connlimit']) ? $param['connlimit'] : '0');

		return $param;
	}

	function createShowUpdateform()
	{
		$uflist['password'] = null;

		return $uflist;
	}

	function createShowPropertyList(&$alist)
	{
		$alist['property'][] = 'a=show';
		$alist['property'][] = 'a=updateform&sa=password';
		$alist['property'][] = 'a=list&c=pgsqlgrant';
	}

	function createShowClist($subaction)
	{
		$clist['pgsqlgrant'] = null;

		return $clist;
	}

	function getStubUrl($name)
	{
		if (($name === '__stub_adminer_url') && is_dir('/usr/local/lxlabs/kloxo/httpdocs/thirdparty/adminer')) {
			return create_simpleObject(array('url' => kn_adminer_sso_url($this->username, $this->dbpassword),
				'purl' => "c=mysqldb&a=updateform&sa=phpmyadmin", 'target' => "target='_blank'"));
		}

		return null;
	}

	function display($var)
	{
		if ($var === 'access_f') {
			$out = array();

			foreach (KnPgUi::grantRows("username = '" . kn_sql_escape($this->nname) . "'") as $r) {
				$out[] = $r['dbname'] . ' (' . KnPgUi::short($r['privileges']) . ')';
			}

			return $out ? implode(', ', $out) : '-';
		}

		return parent::display($var);
	}

	static function createListNlist($parent, $view)
	{
		$nlist['adminer_f'] = '3%';
		$nlist['nname'] = '30%';
		$nlist['access_f'] = '67%';

		return $nlist;
	}

	static function createListAlist($parent, $class)
	{
		$alist[] = "a=list&c=pgsqldb";
		$alist[] = "a=list&c=pgsqluser";

		if (KnPg::enabled()) {
			$alist[] = "a=addform&c=pgsqluser";
		}

		return $alist;
	}
}

class Pgsqlgrant extends Lxdb
{
	static $__table = 'pgsqlgrant';

	static $__desc = array("", "", "mysql_database_access");
	static $__desc_nname = array("", "", "mysql_database_access");
	static $__desc_username = array("n", "", "pgsql_user_name");
	static $__desc_dbname = array("n", "", "pgsql_database_name");
	static $__desc_privileges = array("", "", "mysql_privileges");
	static $__desc_syncserver = array("", "", "database_server");

	static $__acdesc_update_update = array("", "", "mysql_privileges");

	function inheritSynserverFromParent()
	{
		return true;
	}

	function isCoreBackup()
	{
		return true;
	}

	/** databases of the client of $user */
	static function databases($user)
	{
		$list = array();

		foreach ((array)$user->getParentO()->getList('pgsqldb') as $d) {
			$list[] = $d->dbname;
		}

		sort($list);

		return $list;
	}

	static function add($parent, $class, $param)
	{
		global $login;

		KnPg::requireEnabled();

		$db = trim((string)$param['dbname']);

		// only a database of the same client
		if (!in_array($db, self::databases($parent), true)) {
			throw new lxException($login->getThrow("mysql_invalid_database"), '', $db);
		}

		$param['privileges'] = KnPgUi::privileges($param['privileges']);
		$param['username'] = $parent->nname;
		$param['dbname'] = $db;
		$param['nname'] = "{$parent->nname}___{$db}";

		if (exists_in_db(null, 'pgsqlgrant', $param['nname'])) {
			throw new lxException($login->getThrow("mysql_access_exists"), '', $db);
		}

		return $param;
	}

	static function AddListForm($parent, $class)
	{
		return self::addform($parent, $class);
	}

	static function addform($parent, $class, $typetd = null)
	{
		global $login;

		$given = array();

		foreach (KnPgUi::grantRows("username = '" . kn_sql_escape($parent->nname) . "'") as $r) {
			$given[] = $r['dbname'];
		}

		$dbs = array_values(array_diff(self::databases($parent), $given));

		if (!$dbs) {
			throw new lxException($login->getThrow("mysql_no_database_left"), '', $parent->nname);
		}

		$vlist['username'] = array('M', $parent->nname);
		$vlist['dbname'] = array('s', $dbs);
		$vlist['privileges'] = array('U', KnPgUi::$privlist);

		return array('variable' => $vlist, 'action' => 'add');
	}

	function updateform($subaction, $param)
	{
		// the multiple select shows the privileges given
		$this->privileges = array_values(array_filter(explode(',', (string)$this->privileges)));

		$vlist['username'] = array('M', $this->username);
		$vlist['dbname'] = array('M', $this->dbname);
		$vlist['privileges'] = array('U', KnPgUi::$privlist);

		return $vlist;
	}

	function update($subaction, $param)
	{
		$param['privileges'] = KnPgUi::privileges($param['privileges']);

		return $param;
	}

	function createShowUpdateform()
	{
		$uflist['update'] = null;

		return $uflist;
	}

	function display($var)
	{
		if ($var === 'privileges') {
			return str_replace(',', ', ', (string)$this->privileges);
		}

		return parent::display($var);
	}

	static function createListNlist($parent, $view)
	{
		$nlist['dbname'] = '30%';
		$nlist['privileges'] = '70%';

		return $nlist;
	}

	static function createListAlist($parent, $class)
	{
		$alist[] = "a=list&c=$class";
		$alist[] = "a=addform&c=$class";

		return $alist;
	}
}

// Admin > Server > PostgreSQL: install the server, its state
class Serverpgsql extends lxClass
{
	static $__ttype = "permanent";
	static $__desc = array("S", "", "serverpgsql");

	static $__desc_nname = array("n", "", "serverpgsql", "a=show");
	static $__desc_pg_state_f = array("", "", "pgsql_state");
	static $__desc_pg_version_f = array("", "", "pgsql_version");
	static $__desc_pg_datadir_f = array("", "", "pgsql_datadir");
	static $__desc_pg_phpext_f = array("", "", "pgsql_phpext");
	static $__desc_pg_adminer_f = array("", "", "pgsql_adminer");
	static $__desc_pg_log_f = array("t", "", "pgsql_log");
	static $__desc_pg_action_f = array("", "", "pgsql_action");

	static $__acdesc_update_setup = array("", "", "serverpgsql");

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'serverpgsql';
	}

	function createShowPropertyList(&$alist)
	{
		$alist['property'][] = 'a=show';
	}

	function createShowUpdateform()
	{
		$uflist['setup'] = null;

		return $uflist;
	}

	static function status()
	{
		$st = array();

		foreach (kn_script_run('pgsql-setup', 'status') as $l) {
			$p = strpos($l, '=');

			if ($p !== false) {
				$st[substr($l, 0, $p)] = trim(substr($l, $p + 1));
			}
		}

		return $st;
	}

	static function stateText($st)
	{
		$v = function ($k) use ($st) {
			return isset($st[$k]) ? $st[$k] : '';
		};

		if ($v('INSTALLING') === 'yes') {
			return 'Installing... (reload this page in a minute)';
		}

		if ($v('INSTALLED') !== 'yes') {
			return 'Not installed';
		}

		return (($v('RUNNING') === 'yes') ? 'Running' : 'Installed, STOPPED')
			. (($v('ENABLED') === 'yes') ? '' : ' - the installation did not finish (see the log, run it again)');
	}

	/** the actions offered in the state $st */
	static function actions($st)
	{
		$installed = isset($st['INSTALLED']) && ($st['INSTALLED'] === 'yes');
		$enabled = isset($st['ENABLED']) && ($st['ENABLED'] === 'yes');

		$a = array('none' => '-- no change --');

		if (isset($st['INSTALLING']) && ($st['INSTALLING'] === 'yes')) {
			return $a;
		}

		if (!$installed || !$enabled) {
			$a['install'] = 'Install PostgreSQL (packages of the distribution, PHP extension, Adminer)';
		}

		if ($installed) {
			$a['restart'] = 'Restart PostgreSQL';

			if (!db_get_count('pgsqldb', '1 = 1')) {
				$a['remove'] = 'Remove PostgreSQL (the data directory is kept)';
			}
		}

		return $a;
	}

	function updateform($subaction, $param)
	{
		kn_admin_only();

		$st = self::status();
		$log = is_file('/usr/local/lxlabs/kloxo/log/pgsql-setup.log') ? (string)@file_get_contents('/usr/local/lxlabs/kloxo/log/pgsql-setup.log') : '';

		$vlist['pg_state_f'] = array('M', self::stateText($st));
		$vlist['pg_version_f'] = array('M', (isset($st['VERSION']) && ($st['VERSION'] !== '')) ? $st['VERSION'] : '-');
		$vlist['pg_datadir_f'] = array('M', isset($st['DATADIR']) ? $st['DATADIR'] : '-');
		$ext = array();

		foreach (preg_split('/\s+/', isset($st['PHPEXT']) ? trim($st['PHPEXT']) : '', -1, PREG_SPLIT_NO_EMPTY) as $e) {
			list($xy, $on) = array_pad(explode(':', $e, 2), 2, '');
			$ext[] = 'PHP ' . substr($xy, 0, 1) . '.' . substr($xy, 1) . ': ' . (($on === 'yes') ? 'yes' : 'no');
		}

		$vlist['pg_phpext_f'] = array('M', $ext ? implode(', ', $ext) : '-');
		$vlist['pg_adminer_f'] = array('M', (isset($st['ADMINER']) && ($st['ADMINER'] === 'yes')) ? 'installed (/thirdparty/adminer/)' : 'not installed');

		if ($log !== '') {
			$vlist['pg_log_f'] = array('M', substr($log, -4000));
		}

		$vlist['pg_action_f'] = array('A', self::actions($st));

		return $vlist;
	}

	function updateSetup($param)
	{
		global $gbl, $ghtml, $login;

		kn_admin_only();

		$act = isset($param['pg_action_f']) ? (string)$param['pg_action_f'] : 'none';
		$allowed = self::actions(self::status());

		if (!isset($allowed[$act])) {
			throw new lxException($login->getThrow("pgsql_error"), '', "action not available now: {$act}");
		}

		$map = array('install' => 'install-bg', 'restart' => 'restart', 'remove' => 'remove');

		if (isset($map[$act])) {
			$out = kn_script_run('pgsql-setup', $map[$act], $ok);

			if (!$ok) {
				kn_script_fail($out, 'pgsql_error');
			}
		}

		$gbl->__this_redirect = $ghtml->getFullUrl("a=show");

		return null;
	}
}
