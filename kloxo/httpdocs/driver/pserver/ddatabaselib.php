<?php

// KloxoNext - the MySQL Databases page (list, add form, buttons)
include_once __DIR__ . '/mysqldbuilib.php';

#[\AllowDynamicProperties]
class userlist_a 
{
}

class databasecore extends Lxdb
{
	static $__desc_username = array("n", "",  "user_name", "a=show");
	static $__desc_dbtype = array("", "",  "database_type");
	static $__desc_syncserver = array("", "",  "database_server");
	static $__desc_dbpassword = array("n", "",  "password");
	static $__desc_easyinstaller_flag = array("e", "",  "used");
	static $__desc_easyinstaller_flag_v_dull = array("", "",  "Not Used by Application");
	static $__desc_easyinstaller_flag_v_on = array("", "",  "Used By Application");
	static $__desc_mysqldb_usage = array("q", "",  "database_disk_usage_(mb)");
	static $__desc_mssqldb_usage = array("q", "",  "database_disk_usage_(mb)");
	static $__desc_phpmyadmin_f  = array("b", "",  "", "__stub_phpmyadmin_url");

	static $__acdesc_update_update = array("", "",  "edit_db");
	static $__acdesc_update_phpmyadmin = array("", "",  "phpmyadmin");

	static $__desc_clientname_as_prefix = array("f", "",  "clientname_as_prefix");

	// KloxoNext - a database can be made without its own user (MySQL Users give access to it)
	static $__desc_create_user_flag = array("f", "",  "mysql_create_db_user");

	function inheritSynserverFromParent()
	{ 
		return false; 
	}
	
	function isCoreBackup() 
	{ 
		return true; 
	}

	function createExtraVariables()
	{
		$pdb = $this->getTrueParentO()->getPrimaryDb();
		
		if ($pdb) {
			$this->__var_primary_user = $pdb->nname;
		}
		if ($this->dbtype === 'mysql') {
			$ret = $this->getDbAdminPass();
			$this->__var_dbadmin = $ret['dbadmin'];
			$this->__var_dbpassword = $ret['dbpassword'];
		}
	}

	function getQuotaNeedVar()
	{
		return array('dbname' => $this->dbname);
	}

	static function add($parent, $class, $param)
	{
		global $gbl, $sgbl, $login, $ghtml;

		if ($parent->isAdmin()) {
			// the administrator's databases keep the name as typed
		} else {
			if ($param['clientname_as_prefix'] === 'on') {
				$param['nname'] = substr($parent->nname, 0, 15) . "_" . $param['nname'];
			} else {
				$param['nname'] = random_string_lcase(4) . "_" . $param['nname'];
			}
		}

		$param['nname'] = trim($param['nname']);
		$param['dbpassword'] = trim((string)$param['dbpassword']);

		validate_database_name($param['nname']);

		$param['dbname'] = $param['nname'];

		$withuser = !isset($param['create_user_flag']) || ($param['create_user_flag'] !== 'off');

		if (!$withuser) {
			// database only: users are given access from MySQL Users
			$param['username'] = '';
			$param['dbpassword'] = '';
		} else {
			validate_password($param['dbpassword']);

			if ($parent->isAdmin()) {
				$param['username'] = substr($param['username'], 0, 15);

				// MR -- use database name for validate of admin's database username
				validate_database_name($param['nname']);
			} else {
				$param['username'] = substr($param['nname'], 0, 15);
			}

			// not a MySQL user of the panel already
			if (exists_in_db(null, 'mysqluser', $param['username'])) {
				throw new lxException($login->getThrow("user_already_exists"), '', $param['username']);
			}
		}

		unset($param['create_user_flag']);

		$param['dbtype'] = strtil($class, "db");

	/*
		if (!check_if_many_server()) {
			$param['syncserver'] = 'localhost';
		}
	*/
		return $param;
	}

	static function getDbName($parentname, $name)
	{
		$dbprefix = self::fixDbname($parentname);
		$name = $dbprefix . $name;
		$name = substr($name, 0, 63);
		
		return $name;
	}

	function postAdd()
	{
		global $login;

		$parent = $this->getParentO();
		$nname = $this->username;
		$pp = $this->getRealClientParentO();
		$this->syncserver = $pp->mysqldbsyncserver;
		$this->fixSyncServer();
		
		if (exists_in_db($parent->__masterserver, 'mysqldbuser', $nname)) {
		//	throw new lxException($login->getThrow('database_user_already_exists'), '', $nname);
		}
	}

	Function display($var)
	{
		if ($var === 'easyinstaller_flag') {
			if ($this->$var === 'on') {
				return 'on';
			} else {
				return "dull";
			}
		}
	
		return parent::display($var);
	}

	function extraBackup()
	{ 
		return true; 
	}

	static function mysql_dbase_usage($name)
	{
		return lxfile_dirsize("/var/lib/mysql/$name");
	}

	static function findDdatabaseUsage($name, $dbtype)
	{
		$func = $dbtype . "_dbase_usage";
		$val = self::$func($name);
		
		return round($val / 1024);
	}

	function getquotaDdatabase_usage()
	{
		global $gbl, $sgbl, $login, $ghtml;
		
		return $sgbl->__var_ddatabase_usage[$this->nname];
	}

	function createShowUpdateform()
	{
		$uflist['update'] = null;
		
		return $uflist;

	}

	function createShowRlist($subaction)
	{
		return null;
	}

	function getDbAdminUrl()
	{
		global $gbl, $sgbl, $login, $ghtml;

//		$flagfile = "../etc/flag/user_sql_manager.flg";

//		if (file_exists($flagfile)) {
//			$url = file_get_contents($flagfile);
//			$url = trim($url);
//			$url = trim($url, "\n");

//			return $url;

		$incfile = "lib/sqlmgr.php";

		if (file_exists($incfile)) {
			// MR -- logic must be declare $dbadminUrl
			include $incfile;
			
			return $dbadminUrl;
		} else {
			if ($this->dbtype === 'mysql') {
				if (file_exists("./thirdparty/mywebsql/")) {
					$url = "/thirdparty/mywebsql/";
				} else {
					$url = "/thirdparty/phpMyAdmin/";
				}
			} elseif ($this->dbtype === 'pgsql') {
					$url = "/thirdparty/phpPgAdmin/";
			}

			if ($this->isLocalhost()) {
				return $url;
			} else {
				$fqdn = getFQDNforServer($this->syncserver);

				if (http_is_self_ssl()) {
					$port = get_kloxo_port('ssl');
					$schema = "https://";
				} else {
					$port = get_kloxo_port('nonssl');
					$schema = "http://";
				}

				return "{$schema}{$fqdn}:{$port}{$url}";
			}
		}
	}

	function createShowPropertyList(&$alist)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$alist['property'][] = 'a=show';
		$this->getSwitchServerUrl($alist['property']);
		$user = $this->username;

		$pass = $this->dbpassword;

		try {
			$dbadminUrl = $this->getDbAdminUrl();
			$servernum = $this->getDbServerNum();
		//	$pass = urlencode($pass);

			if ($dbadminUrl) {
				if (strpos($dbadminUrl, 'mywebsql') !== false) {
					$alist['property'][] = create_simpleObject(array('url' => "{$dbadminUrl}?auth_user={$user}&auth_pwd={$pass}",
						'purl' => "c=mysqldb&a=updateform&sa=phpmyadmin", 'target' => "target='_blank'"));
				} else {
					$alist['property'][] = create_simpleObject(array('url' => kn_pma_sso_url($dbadminUrl, $user, $pass), 
						'purl' => "c=mysqldb&a=updateform&sa=phpmyadmin", 'target' => "target='_blank'"));
				}
			}
		} catch (Exception $e) {}

	}

	function createShowAlist(&$alist, $subaction = null)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$user = $this->username;
		$pass = $this->dbpassword;
		$dbadminUrl = $this->getDbAdminUrl();
		$servernum = $this->getDbServerNum();

		return $alist;
	}

	static function createListAlist($parent, $class)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$alist[] = "a=list&c=$class";
	//	$alist['__v_dialog_add'] = "a=addform&c=$class";
	//	$alist[] = create_simpleObject(array('url' => "/thirdparty/phpMyAdmin/", 'purl' => "c=ddatabase&a=updateform&sa=phpmyadmin", 'target' => "target='_blank'"));

		return $alist;
	}

	function isSelect()
	{
		if ($this->isOn('primarydb')) {
			return false;
		}

		return true;

	}

	static function createListNlist($parent, $view)
	{
		$nlist['easyinstaller_flag'] = '5%';
		$nlist['phpmyadmin_f'] = '5%';
		$nlist['parent_clname'] = '5%';
		$nlist['syncserver'] = '5%';
		$nlist['username'] =  '10%';
		$nlist['nname'] =  '70%';
		$nlist['dbtype'] = '10%';
		return $nlist;
	}

	function updateform($subaction, $param)
	{
		global $gbl, $sgbl, $login, $ghtml;
		
		switch($subaction) {
			case "update":
				$vlist['nname'] = array('M', null);
				$vlist['dbtype'] = array('M', null);
				$vlist['syncserver'] = array('M', null);

				// a database without its own user: access is given from MySQL Users
				if ((string)$this->username !== '') {
					$vlist['username'] = array('M', null);
					$vlist['dbpassword'] = null;
				}
				
				return $vlist;
		}
		
		return parent::updateform($subaction, $param);
	}

	static function fixDbname($pname)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$dbprefix = str_replace(".", "", $pname);
		$dbprefix = str_replace("-", "", $dbprefix);
		$dbprefix = substr($dbprefix, 0, 8);
		$dbprefix .= "_";
		
		return $dbprefix;
	}

	static function AddListForm($parent, $class)
	{
		return self::addform($parent, $class);
	}

	static function addform($parent, $class, $typetd = null)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$dbprefix = null;

	//	if (!$parent->isAdmin()) {
	//		$dbprefix = self::fixDbname($parent->nname);
	//	}

		if ($parent->isAdmin()) {
			$vlist['nname'] = null;
		} else {
			$vlist['nname'] = array('m', array('pretext' => 'prefix_'));
		}

	//	$vlist['dbtype'] = $class;
		
		if (0 && check_if_many_server()) {
			$var = "{$class}pserver_list";

		//	if ($parent->is__table('domain')) {
			if ($parent->getClass() === 'domain') {
				$pp = $parent->getRealClientParentO();
			} else {
				$pp = $parent;
			}

			$list = $pp->listpriv->$var;

			if (!$list) {
				throw new lxException($login->getThrow('no_database_server_pool_in_client'), '', $class);
			}

			$vlist['syncserver'] = array('s', $pp->listpriv->$var);
		}

		if (!$parent->isAdmin()) {
			$vlist['clientname_as_prefix'] = null;
		}

		// KloxoNext - its own user (as before), or the database alone
		$vlist['create_user_flag'] = array('f', array('on', 'off'));
		$ghtml->__http_vars['frm_mysqldb_c_create_user_flag'] = 'on';

		if ($parent->isAdmin()) {
			$vlist['username'] = null;
		}

	//	$vlist['username'] = array('m', array('pretext' => $dbprefix));
		$vlist['dbpassword'] = null;

		$ret['variable'] = $vlist;
		$ret['action'] = 'add';
		
		return $ret;
	}

	static function loadExtension($dbtype)
	{
		// KloxoNext - the old 'mysql' extension was removed in PHP 7; Kloxo uses mysqli
		$ext = array('mysql' => 'mysqli', 'pgsql' => 'pgsql', 'mssql' => 'pdo_dblib');
		$dbtype = isset($ext[$dbtype]) ? $ext[$dbtype] : $dbtype;

		if (!extension_loaded($dbtype)) {
			dprint("Warning No $dbtype <br> ");
			exit;
		}
	}

	function getDbAdminPass()
	{
		global $gbl, $sgbl, $login, $ghtml;
		
		$db = new Sqlite($this->__masterserver, 'dbadmin');

		$res = $db->getRowsWhere("dbtype = '" . kn_sql_escape($this->dbtype) . "' AND syncserver = '" . kn_sql_escape($this->syncserver) . "'");

		if (!$res) {
			dprintr("NO database admin entries... <br> ");
			
			if ($login->isAdmin()) {
				$err = 'e_no_dbadmin_entries_admin';
			} else {
				$err = 'e_no_dbadmin_entries';
			}
			
			throw new lxException($err, '', $this->syncserver);
		}

		$ret['dbadmin'] = $res[0]['dbadmin_name'];
		$ret['dbpassword'] = $res[0]['dbpassword'];

		return $ret;
	}
}

class mssqldb extends databasecore
{

	static $__table =  'mssqldb';
	static $__desc = array("", "",  "mssql_database");
	static $__desc_nname = array("n", "",  "Db Name", URL_SHOW);
	static $__desc_dbname = array("n", "",  "mssql_database_name", URL_SHOW);

//	static $__desc_mssqldbuser_l = array("db", "", "");
}

class mysqldb extends databasecore
{
	static $__table =  'mysqldb';
	static $__desc = array("", "",  "mysql_database");
	static $__desc_nname = array("n", "",  "Db Name", URL_SHOW);
	static $__desc_dbname = array("n", "",  "mysql_database_name", URL_SHOW);
	static $__desc_mysqldb_usage = array("q", "",  "mysqldisk:mysql_disk_usage");

//	static $__desc_mysqldbuser_l = array("db", "", "");

	// KloxoNext - who may use the database (its own user + MySQL Users given access)
	static $__desc_mysqldbaccess_l = array("v", "", "virtual");

	// KloxoNext - the MySQL Databases page (driver/pserver/mysqldbuilib.php)
	static $__desc_charset = array("", "", "mysql_character_set");
	static $__desc_kn_dbuser = array("", "", "mysql_select_user");
	static $__desc_kn_newuser = array("", "", "mysql_new_user_name");
	static $__desc_kn_host = array("", "", "mysql_host");
	static $__desc_kn_privset = array("", "", "mysql_privileges");
	static $__desc_kn_puser = array("", "", "mysql_user_with_access");
	static $__desc_kn_max_queries = array("", "", "MAX QUERIES PER HOUR (0 = no limit)");
	static $__desc_kn_max_updates = array("", "", "MAX UPDATES PER HOUR (0 = no limit)");
	static $__desc_kn_max_connections = array("", "", "MAX CONNECTIONS PER HOUR (0 = no limit)");
	static $__desc_kn_max_user_connections = array("", "", "MAX USER CONNECTIONS (0 = no limit)");
	static $__desc_kn_users_f = array("", "", "mysql_users");
	static $__desc_kn_size_f = array("", "", "mysql_size");
	static $__desc_kn_actions_f = array("", "", "mysql_actions");

	// one check box per privilege (Custom)
	static $__desc_priv_select = array("f", "", "SELECT");
	static $__desc_priv_insert = array("f", "", "INSERT");
	static $__desc_priv_update = array("f", "", "UPDATE");
	static $__desc_priv_delete = array("f", "", "DELETE");
	static $__desc_priv_create = array("f", "", "CREATE");
	static $__desc_priv_drop = array("f", "", "DROP");
	static $__desc_priv_alter = array("f", "", "ALTER");
	static $__desc_priv_index = array("f", "", "INDEX");
	static $__desc_priv_references = array("f", "", "REFERENCES");
	static $__desc_priv_create_temporary_tables = array("f", "", "CREATE TEMPORARY TABLES");
	static $__desc_priv_lock_tables = array("f", "", "LOCK TABLES");
	static $__desc_priv_execute = array("f", "", "EXECUTE");
	static $__desc_priv_create_view = array("f", "", "CREATE VIEW");
	static $__desc_priv_show_view = array("f", "", "SHOW VIEW");
	static $__desc_priv_create_routine = array("f", "", "CREATE ROUTINE");
	static $__desc_priv_alter_routine = array("f", "", "ALTER ROUTINE");
	static $__desc_priv_event = array("f", "", "EVENT");
	static $__desc_priv_trigger = array("f", "", "TRIGGER");

	static $__acdesc_update_adduser = array("", "", "mysql_add_user");
	static $__acdesc_update_permissions = array("", "", "mysql_permissions");
	static $__acdesc_update_checkdb = array("", "", "mysql_check");
	static $__acdesc_update_optimizedb = array("", "", "mysql_optimize");
	static $__acdesc_update_repairdb = array("", "", "mysql_repair");
	static $__acdesc_update_downloaddb = array("", "", "mysql_backup");

	static function add($parent, $class, $param)
	{
		global $login;

		$cs = isset($param['charset']) ? (string)$param['charset'] : 'default';
		$cs = ($cs === '') ? 'default' : $cs;

		if (!isset(KnMysqlUi::$charsets[$cs])) {
			throw new lxException($login->getThrow("mysql_invalid_charset"), '', $cs);
		}

		// the account's prefix always; users are MySQL Users of the account (no own user)
		$raw = $param;
		$param['clientname_as_prefix'] = 'on';
		$param['create_user_flag'] = 'off';
		$param = parent::add($parent, $class, $param);
		$param['charset'] = ($cs === 'default') ? '' : $cs;

		// the user part checked now, carried out once the database exists (postAdd)
		KnMysqlUi::$pending[$param['nname']] = KnMysqlUi::userPlan($parent, $raw, $param['dbname']);

		foreach (array_keys($param) as $k) {
			if ((strpos($k, 'kn_') === 0) || (strpos($k, 'priv_') === 0)) {
				unset($param[$k]);
			}
		}

		return $param;
	}

	// once the database is in the account's list (its user may then be given it)
	function superPostAdd()
	{
		parent::superPostAdd();

		if (!empty(KnMysqlUi::$pending[$this->nname])) {
			KnMysqlUi::applyPlan($this->getParentO(), KnMysqlUi::$pending[$this->nname], $this->dbname);
			unset(KnMysqlUi::$pending[$this->nname]);
		}
	}

	static function AddListForm($parent, $class)
	{
		return self::addform($parent, $class);
	}

	static function addform($parent, $class, $typetd = null)
	{
		$vlist['nname'] = $parent->isAdmin() ? null : array('m', array('pretext' => substr((string)$parent->nname, 0, 15) . '_'));
		$vlist['charset'] = array('A', KnMysqlUi::$charsets);
		$vlist = array_merge($vlist, KnMysqlUi::userFields($parent, true));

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

	/** cells of the list written as HTML by the class (escaped there) */
	function knListHtml($var)
	{
		if ($var === 'kn_users_f') {
			return KnMysqlUi::cellUsers($this);
		}

		if ($var === 'kn_actions_f') {
			return KnMysqlUi::cellActions($this);
		}

		return null;
	}

	function display($var)
	{
		if ($var === 'kn_size_f') {
			$s = KnMysqlUi::sizes($this->syncserver);

			return KnMysqlUi::size(isset($s[$this->dbname]) ? $s[$this->dbname] : 0);
		}

		return parent::display($var);
	}

	function updateform($subaction, $param)
	{
		global $login;

		$client = $this->getParentO();

		switch ($subaction) {
			case 'adduser':
				$v = KnMysqlUi::userFields($client, false, $this->dbname);

				// 'Use an existing user': an existing one first in the list
				if ((isset($_GET['kn_mode']) && ($_GET['kn_mode'] === 'existing')) && (count($v['kn_dbuser'][1]) > 1)) {
					$new = array('--new--' => $v['kn_dbuser'][1]['--new--']);
					unset($v['kn_dbuser'][1]['--new--']);
					$v['kn_dbuser'][1] = $v['kn_dbuser'][1] + $new;
				}

				$this->kn_privset = 'all';

				return array_merge(array('nname' => array('M', $this->dbname)), $v);

			case 'permissions':
				$given = array();

				foreach (Mysqlgrant::knRows("dbname = '" . kn_sql_escape($this->dbname) . "'") as $r) {
					$given[$r['username']] = $r['privileges'];
				}

				ksort($given);
				$vlist['nname'] = array('M', $this->dbname);

				$fixed = array();

				foreach (KnMysqlUi::users($this) as $u => $i) {
					if ($i[2] !== 'user') {
						$fixed[] = "{$u} (" . (($i[2] === 'account') ? 'account' : 'user of the database') . ', all privileges)';
					}
				}

				if ($fixed) {
					$vlist['kn_users_f'] = array('M', implode(', ', $fixed));
				}

				if (!$given) {
					$vlist['kn_puser'] = array('M', 'No MySQL User has access yet: use Add User.');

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
				KnMysqlUi::setPrivileges($this, $given[$u]);

				$vlist['kn_puser'] = array('A', $users);
				$vlist['kn_privset'] = array('A', KnMysqlUi::$privsets + array('none' => 'No access (remove the user from this database)'));

				foreach (KnMysqlUi::privList() as $p) {
					$vlist[KnMysqlUi::field($p)] = null;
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

		$client = $this->getParentO();
		$plan = KnMysqlUi::userPlan($client, $param, $this->dbname);

		if (!$plan) {
			throw new lxException($login->getThrow("mysql_invalid_user_name"), '', '');
		}

		KnMysqlUi::applyPlan($client, $plan, $this->dbname);
		$client->was();

		$name = $plan['new'] ? $plan['new']['nname'] : $plan['user'];
		$this->knDone("{$name} added to {$this->dbname} (" . str_replace(',', ', ', $plan['privileges']) . ")");

		return array();
	}

	function updatePermissions($param)
	{
		global $login;

		$u = isset($param['kn_puser']) ? (string)$param['kn_puser'] : '';
		$users = (array)$this->getParentO()->getList('mysqluser');

		if (!isset($users[$u])) {
			throw new lxException($login->getThrow("mysql_invalid_user_name"), '', $u);
		}

		$grants = (array)$users[$u]->getList('mysqlgrant');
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

		$privs = KnMysqlUi::privilegesFrom($param);
		do_desc_update($grants[$key], 'update', array('privileges' => $privs));
		$grants[$key]->was();
		$this->knDone("Privileges of {$u} on {$this->dbname}: " . str_replace(',', ', ', $privs));

		return array();
	}

	function knMaintain($sub, $op, $done)
	{
		KnMysqlUi::checkToken($sub, $this);
		list($n, $bad) = KnMysqlUi::maintain($this, $op);

		$this->knDone(ucfirst($done) . " {$this->dbname}: {$n} tables" . ($bad ? ', problems - ' . implode('; ', array_slice($bad, 0, 5)) : ', everything OK'));

		return array();
	}

	function updateCheckdb($param)
	{
		return $this->knMaintain('checkdb', 'CHECK', 'checked');
	}

	function updateOptimizedb($param)
	{
		return $this->knMaintain('optimizedb', 'OPTIMIZE', 'optimized');
	}

	function updateRepairdb($param)
	{
		return $this->knMaintain('repairdb', 'REPAIR', 'repaired');
	}

	function updateDownloaddb($param)
	{
		KnMysqlUi::checkToken('downloaddb', $this);
		KnMysqlUi::download($this);
	}

	function createShowClist($subaction)
	{
		$clist['mysqldbaccess'] = null;

		return $clist;
	}

	// KloxoNext - the access given to MySQL Users goes with the database
	function deleteSpecific()
	{
		foreach (Mysqlgrant::knRows("dbname = '" . kn_sql_escape($this->dbname) . "'") as $r) {
			$sq = new Sqlite(null, 'mysqlgrant');
			$sq->rawQuery("DELETE FROM mysqlgrant WHERE nname = '" . kn_sql_escape($r['nname']) . "'");
		}

		if (method_exists('databasecore', 'deleteSpecific')) {
			parent::deleteSpecific();
		}
	}

	function getStubUrl($name)
	{
		if ($name == '__stub_phpmyadmin_url') {

			$dbadminUrl = $this->getDbAdminUrl();
			$user = $this->username;
			$pass = $this->dbpassword;
		//	$pass = urlencode($pass);
			
			if ($dbadminUrl && ((string)$user !== "")) {
				return create_simpleObject(array('url' => kn_pma_sso_url($dbadminUrl, $user, $pass),
					'purl' => "c=mysqldb&a=updateform&sa=phpmyadmin", 'target' => "target='_blank'"));
			}
		}
	}

	static function findTotalUsage($driver, $list)
	{
		foreach($list as $k => $l) {
			$name = $l['dbname'];
			$ret[$k] = lxfile_dirsize("__path_mysql_datadir/$name");
		}

		return $ret;
	}

	function isRealQuotaVariable($k)
	{
		$list['mysqldb_usage'] = 'a';

		return isset($list[$k]);
	}

	function createShowPropertyList(&$alist)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$alist['property'][] = 'a=show';
		$alist['property'][] = 'a=updateform&sa=adduser';
		$alist['property'][] = 'a=updateform&sa=permissions';
		$this->getSwitchServerUrl($alist['property']);
		$alist['property'][] = "a=update&sa=backup";
		$alist['property'][] = "a=updateform&sa=restore";
		$alist['property'][] = "a=updateform&sa=changeowner";

		$server = $_SERVER['SERVER_NAME'];

		list($server, $port) = explode(":", $server);

		$user = $this->username;
		$pass = $this->dbpassword;

		$dbadminUrl = $this->getDbAdminUrl();
		$servernum = $this->getDbServerNum();
	//	$pass = urlencode($pass);

		// a database without its own user: phpMyAdmin from the MySQL User's page
		if ($dbadminUrl && ((string)$user !== '')) {
			$alist['property'][] = create_simpleObject(array('url' => kn_pma_sso_url($dbadminUrl, $user, $pass),
				'purl' => "c=mysqldb&a=updateform&sa=phpmyadmin", 'target' => "target='_blank'"));
		}

		$alist['property'][] = 'a=list&c=mysqldbaccess';
	}

	function createShowAlist(&$alist, $subaction = null)
	{
		global $gbl, $sgbl, $login, $ghtml;
		
	//	$alist['__title_main'] = $login->getKeywordUc('resource');
	//	$alist[] = "a=list&c=mysqldbuser";
		$alist = parent::createShowAlist($alist);

		return $alist;
	}
}

class all_mysqldb extends mysqldb
{
	static $__desc = array("", "",  "all_mysql_database");
	static $__desc_parent_name_f =  array("n", "",  "owner");
	static $__desc_parent_clname =  array("n", "",  "owner");

	function isSelect()
	{
		return false;
	}

	static function initThisListRule($parent, $class)
	{
		global $login;

		if (!$parent->isAdmin()) {
			throw new lxException($login->getThrow("only_admin_can_access"));
		}

		return "__v_table";
	}

	static function createListSlist($parent)
	{
		$nlist['nname'] = null;
		$nlist['parent_clname'] = null;

		return $nlist;
	}

	static function AddListForm($parent, $class)
	{
		return null;
	}

	static function createListAlist($parent, $class)
	{
		return all_domain::createListAlist($parent, $class);
	}

	static function createListNlist($parent, $view)
	{
		$nlist['nname'] = '50%';
		$nlist['parent_name_f'] = '50%';
		
		return $nlist;
	}

	static function createListUpdateForm($object, $class)
	{
		return null;
	}
}
