<?php

// KloxoNext - PostgreSQL Databases and PostgreSQL Users of a client (see pgsqlcorelib.php).
//
//   client -> pgsqldb    a database (its owner role <db>__owner)
//          -> pgsqluser  a login role, with its password
//                -> pgsqlgrant  one database the user may use, with its privileges
//
// Server > PostgreSQL (serverpgsql) installs the server, on the master or on a slave.

include_once __DIR__ . '/pgsqlcorelib.php';

class Pgsqldb extends Lxdb
{
	static $__table = 'pgsqldb';

	static $__desc = array("", "", "pgsql_database");
	static $__desc_nname = array("n", "", "pgsql_database_name", URL_SHOW);
	static $__desc_dbname = array("n", "", "pgsql_database_name", URL_SHOW);
	static $__desc_encoding = array("", "", "pgsql_encoding");
	static $__desc_syncserver = array("", "", "database_server");
	static $__desc_kn_host_f = array("", "", "pgsql_connect_host");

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

	// the data goes with the panel's backup when its server has PostgreSQL
	function extraBackup()
	{
		return KnPg::serverEnabled($this->syncserver ? $this->syncserver : 'localhost');
	}

	function server()
	{
		return $this->syncserver ? (string)$this->syncserver : 'localhost';
	}

	/**
	 * To another server: the data must arrive (the driver throws otherwise); on an error
	 * the database stays on its server, the copy on the new one goes away.
	 */
	function doupdateSwitchserver($param)
	{
		$old = $this->server();
		$this->__var_strict_restore = true;

		try {
			parent::doupdateSwitchserver($param);
		} catch (Exception $e) {
			if ((string)$param['syncserver'] !== $old) {
				try {
					KnPg::on($param['syncserver'], 'dropDatabase', array($this->dbname));
				} catch (Exception $x) {
					log_log("pgsql", "move {$this->dbname}: the copy on {$param['syncserver']} stays: " . $x->getMessage());
				}
			}

			$sq = new Sqlite(null, 'pgsqldb');
			$sq->rawQuery("UPDATE pgsqldb SET syncserver = '" . kn_sql_escape($old) . "' WHERE nname = '" . kn_sql_escape($this->nname) . "'");
			$this->syncserver = $old;

			throw $e;
		} finally {
			unset($this->__var_strict_restore);
		}
	}

	// on the master, before the driver runs (a slave has no panel database): the
	// privileges a restore gives again
	function createExtraVariables()
	{
		$this->__var_grants = array();

		foreach (KnPgUi::grantRows("dbname = '" . kn_sql_escape($this->dbname) . "'") as $r) {
			$this->__var_grants[] = array('username' => $r['username'], 'privileges' => $r['privileges']);
		}
	}

	static function add($parent, $class, $param)
	{
		global $login;

		$server = KnPg::serverOf($parent);
		KnPg::requireEnabled($server);

		// the client writes its lists in the order they were loaded: the databases before
		// the users, so a database exists before the access of an existing user to it
		$parent->getList('pgsqldb');

		$raw = $param;
		$name = KnPg::prefixed($parent, isset($param['nname']) ? $param['nname'] : '');

		if (!KnPg::validDb($name)) {
			throw new lxException($login->getThrow("pgsql_invalid_database_name"), '', $name);
		}

		if (exists_in_db(null, 'pgsqldb', $name) || KnPg::on($server, 'dbExists', array($name))
			|| KnPg::on($server, 'roleExists', array(KnPg::owner($name)))) {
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
		$this->syncserver = KnPg::serverOf($this->getParentO());
		$this->fixSyncServer();
	}

	function superPostAdd()
	{
		parent::superPostAdd();

		if (!empty(KnPgUi::$pending[$this->nname])) {
			KnPgUi::applyPlan($this->getParentO(), KnPgUi::$pending[$this->nname], $this->dbname);
			unset(KnPgUi::$pending[$this->nname]);
		}

		// the account's user: all privileges on every database
		KnPgUi::ensureAccount($this->getParentO());
	}

	static function AddListForm($parent, $class)
	{
		return self::addform($parent, $class);
	}

	static function addform($parent, $class, $typetd = null)
	{
		$server = KnPg::serverOf($parent);
		KnPg::requireEnabled($server);

		$prefix = KnPg::prefix($parent);

		$vlist['nname'] = ($prefix !== '') ? array('m', array('pretext' => $prefix)) : null;

		if (count(KnPg::servers()) > 1) {
			$vlist['syncserver'] = array('M', $server);
		}

		$vlist['encoding'] = array('A', KnPgUi::$encodings);
		$vlist = array_merge($vlist, KnPgUi::userFields($parent, true));

		return array('variable' => $vlist, 'action' => 'add');
	}

	static function createListNlist($parent, $view)
	{
		$nlist['nname'] = '20%';
		$nlist['kn_users_f'] = '32%';
		$nlist['kn_host_f'] = '10%';
		$nlist['kn_size_f'] = '8%';
		$nlist['kn_actions_f'] = '30%';

		return $nlist;
	}

	static function createListAlist($parent, $class)
	{
		$alist[] = "a=list&c=pgsqldb";
		$alist[] = "a=list&c=pgsqluser";

		if (KnPg::serverEnabled(KnPg::serverOf($parent))) {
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
			$s = KnPg::sizesOn($this->server());

			return isset($s[$this->dbname]) ? KnPg::size($s[$this->dbname]) : '-';
		}

		if ($var === 'kn_host_f') {
			return KnPg::connectHost($this->server());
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
				$acc = KnPgUi::accountOf($client);

				// the account's user keeps all privileges
				if ($acc !== null) {
					unset($given[$acc]);
				}

				$vlist['nname'] = array('M', $this->dbname);

				if (!$given) {
					$vlist['kn_puser'] = array('M', 'No PostgreSQL User has access yet (besides the account\'s user): use Add User.');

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

		KnPg::requireEnabled($this->server());

		$client = $this->getParentO();
		$plan = KnPgUi::userPlan($client, $param, $this->dbname);

		if (!$plan) {
			throw new lxException($login->getThrow("pgsql_invalid_user_name"), '', '');
		}

		KnPgUi::applyPlan($client, $plan, $this->dbname);
		KnPgUi::ensureAccount($client);
		$client->was();

		$name = $plan['new'] ? $plan['new']['nname'] : $plan['user'];
		$this->knDone("{$name} added to {$this->dbname} (" . str_replace(',', ', ', $plan['privileges']) . ")");

		return array();
	}

	function updatePermissions($param)
	{
		KnPg::requireEnabled($this->server());

		if (isset($param['kn_puser']) && ($param['kn_puser'] === KnPgUi::accountOf($this->getParentO()))) {
			KnPg::fail("pgsql_account_user", $param['kn_puser']);
		}

		$this->knDone(KnDbUi::savePermissions($this, $param, 'pgsqluser', 'pgsqlgrant', array('KnPgUi', 'privilegesFrom')));

		return array();
	}

	function updateVacuumdb($param)
	{
		KnPgUi::checkToken('vacuumdb', $this);
		KnPg::requireEnabled($this->server());

		KnPg::on($this->server(), 'run', array("VACUUM (ANALYZE)", $this->dbname));
		$this->knDone("Optimized {$this->dbname} (VACUUM ANALYZE)");

		return array();
	}

	function updateReindexdb($param)
	{
		KnPgUi::checkToken('reindexdb', $this);
		KnPg::requireEnabled($this->server());

		KnPg::on($this->server(), 'run', array("REINDEX DATABASE " . KnPg::id($this->dbname), $this->dbname));
		$this->knDone("Reindexed {$this->dbname}");

		return array();
	}

	function updateDownloaddb($param)
	{
		KnPgUi::checkToken('downloaddb', $this);
		KnPg::requireEnabled($this->server());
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
	static $__desc_host = array("", "", "mysql_host");
	static $__desc_account = array("", "", "pgsql_account_user");
	static $__desc_syncserver = array("", "", "database_server");
	static $__desc_access_f = array("", "", "mysql_user_databases");
	static $__desc_adminer_f = array("b", "", "", "__stub_adminer_url");

	static $__desc_pgsqlgrant_l = array("db", "", "");

	static $__acdesc_update_password = array("", "", "password");

	// localhost only, or other hosts too (member of kn_remote: pgsql-setup remote on)
	static $hosts = array('localhost' => 'localhost only', '%' => 'Any host - remote connections too (when the server allows them)');

	// set while the account's user is made (KnPgUi::ensureAccount)
	static $knAccount = false;

	function inheritSynserverFromParent()
	{
		return false;
	}

	function isCoreBackup()
	{
		return true;
	}

	// the account's user goes with the account
	function isSelect()
	{
		return !KnPgUi::isAccount($this);
	}

	/** a new user name: valid, used neither by the panel nor by the client's server */
	static function checkNew($name, $client = null)
	{
		global $login;

		if (!KnPg::validUser($name)) {
			throw new lxException($login->getThrow("pgsql_invalid_user_name"), '', $name);
		}

		$server = $client ? KnPg::serverOf($client) : 'localhost';

		if (exists_in_db(null, 'pgsqluser', $name) || KnPg::on($server, 'roleExists', array($name))) {
			throw new lxException($login->getThrow("user_already_exists"), '', $name);
		}
	}

	static function host($v)
	{
		return ((string)$v === '%') ? '%' : 'localhost';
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
		KnPg::requireEnabled(KnPg::serverOf($parent));

		$param['connlimit'] = self::connlimit(isset($param['connlimit']) ? $param['connlimit'] : '0');
		$param['host'] = self::host(isset($param['host']) ? $param['host'] : 'localhost');
		$param['dbpassword'] = trim((string)$param['dbpassword']);

		// the account's user: named after the client, checked by ensureAccount()
		if (self::$knAccount) {
			$param['username'] = $param['nname'];
			$param['account'] = 'on';

			return $param;
		}

		$name = KnPg::prefixed($parent, isset($param['nname']) ? $param['nname'] : '');
		self::checkNew($name, $parent);
		validate_password($param['dbpassword']);

		$param['nname'] = $name;
		$param['username'] = $name;
		$param['account'] = 'off';

		return $param;
	}

	function postAdd()
	{
		$this->syncserver = KnPg::serverOf($this->getParentO());
		$this->fixSyncServer();
	}

	static function AddListForm($parent, $class)
	{
		return self::addform($parent, $class);
	}

	static function addform($parent, $class, $typetd = null)
	{
		KnPg::requireEnabled(KnPg::serverOf($parent));

		$prefix = KnPg::prefix($parent);

		$vlist['nname'] = ($prefix !== '') ? array('m', array('pretext' => $prefix)) : null;
		$vlist['dbpassword'] = null;
		$vlist['host'] = array('A', self::$hosts);
		$vlist['connlimit'] = array('m', '0');

		return array('variable' => $vlist, 'action' => 'add');
	}

	function updateform($subaction, $param)
	{
		if ($subaction === 'password') {
			$vlist['nname'] = array('M', $this->nname);
			$vlist['dbpassword'] = null;
			$vlist['host'] = array('A', self::$hosts);
			$vlist['connlimit'] = null;

			return $vlist;
		}

		return parent::updateform($subaction, $param);
	}

	function updatePassword($param)
	{
		KnPg::requireEnabled($this->syncserver ? $this->syncserver : 'localhost');

		$param['dbpassword'] = trim((string)$param['dbpassword']);
		validate_password($param['dbpassword']);
		$param['connlimit'] = self::connlimit(isset($param['connlimit']) ? $param['connlimit'] : '0');
		$param['host'] = self::host(isset($param['host']) ? $param['host'] : 'localhost');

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
		$server = $this->syncserver ? (string)$this->syncserver : 'localhost';

		if (($name === '__stub_adminer_url') && (!KnPg::local($server) || KnPg::adminerInstalled())) {
			try {
				return create_simpleObject(array('url' => KnPg::adminerUrl($server, $this->username, $this->dbpassword, ''),
					'purl' => "c=mysqldb&a=updateform&sa=phpmyadmin", 'target' => "target='_blank'"));
			} catch (Exception $e) {
				return null;
			}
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

			$all = KnPgUi::isAccount($this) ? 'Account user - every database: ' : '';

			return $all . ($out ? implode(', ', $out) : '-');
		}

		if ($var === 'host') {
			return ($this->host === '%') ? 'any host (remote)' : 'localhost';
		}

		return parent::display($var);
	}

	static function createListNlist($parent, $view)
	{
		$nlist['adminer_f'] = '3%';
		$nlist['nname'] = '25%';
		$nlist['host'] = '12%';
		$nlist['access_f'] = '60%';

		return $nlist;
	}

	static function createListAlist($parent, $class)
	{
		$alist[] = "a=list&c=pgsqldb";
		$alist[] = "a=list&c=pgsqluser";

		if (KnPg::serverEnabled(KnPg::serverOf($parent))) {
			$alist[] = "a=addform&c=pgsqluser";
		}

		return $alist;
	}
}

// the same as a MySQL grant (mysqluserlib.php), on the PostgreSQL databases of the client
class Pgsqlgrant extends Mysqlgrant
{
	static $__table = 'pgsqlgrant';

	static $__desc_username = array("n", "", "pgsql_user_name");
	static $__desc_dbname = array("n", "", "pgsql_database_name");

	// what can be given on one database (ALL = owner, see pgsqlcorelib.php)
	static $privlist = array('ALL', 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER',
		'EXECUTE', 'TEMPORARY');

	static $knDbClass = 'pgsqldb';
	static $knThrowPrefix = 'pgsql';

	// no MySQL administrator: the driver works as postgres
	function createExtraVariables()
	{
	}

	// the account's user keeps every database with all privileges
	function isSelect()
	{
		return !KnPgUi::isAccount($this->getParentO());
	}

	static function add($parent, $class, $param)
	{
		KnPg::requireEnabled($parent->syncserver ? $parent->syncserver : 'localhost');

		return parent::add($parent, $class, $param);
	}

	function update($subaction, $param)
	{
		if (KnPgUi::isAccount($this->getParentO())) {
			KnPg::fail("pgsql_account_user", $this->username);
		}

		return parent::update($subaction, $param);
	}
}

// Server > PostgreSQL: install the server (the master or a slave), its state
class Serverpgsql extends lxClass
{
	static $__ttype = "permanent";
	static $__desc = array("S", "", "serverpgsql");

	static $__desc_nname = array("n", "", "serverpgsql", "a=show");
	static $__desc_pg_server_f = array("", "", "server");
	static $__desc_pg_state_f = array("", "", "pgsql_state");
	static $__desc_pg_version_f = array("", "", "pgsql_version");
	static $__desc_pg_datadir_f = array("", "", "pgsql_datadir");
	static $__desc_pg_remote_f = array("", "", "pgsql_remote");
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

	/** the server of this page (Server > <server> > PostgreSQL) */
	function server()
	{
		$p = $this->getParentO();

		return (is_object($p) && ((string)$p->nname !== '')) ? (string)$p->nname : 'localhost';
	}

	/** the state of $server, kept by the master for the pages of the clients */
	static function status($server)
	{
		list(, $out) = KnPg::on($server, 'setup', array(array('status')));
		$st = array();

		foreach ((array)$out as $l) {
			$p = strpos($l, '=');

			if ($p !== false) {
				$st[substr($l, 0, $p)] = trim(substr($l, $p + 1));
			}
		}

		KnPg::markServer($server, isset($st['ENABLED']) && ($st['ENABLED'] === 'yes'), isset($st['REMOTE']) && ($st['REMOTE'] === 'yes'));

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
	static function actions($st, $server)
	{
		$is = function ($k) use ($st) {
			return isset($st[$k]) && ($st[$k] === 'yes');
		};

		$a = array('none' => '-- no change --');

		if ($is('INSTALLING')) {
			return $a;
		}

		if (!$is('INSTALLED') || !$is('ENABLED')) {
			$a['install'] = 'Install PostgreSQL (packages of the distribution, PHP extension, Adminer)';
		}

		if ($is('INSTALLED')) {
			$a['restart'] = 'Restart PostgreSQL';

			if ($is('ENABLED')) {
				$a[$is('REMOTE') ? 'remote-off' : 'remote-on'] = $is('REMOTE')
					? 'Refuse remote connections (localhost only, port 5432 closed)'
					: 'Allow remote connections (users with "Any host", SSL, port 5432 opened)';
			}

			if (!db_get_count('pgsqldb', "syncserver = '" . kn_sql_escape($server) . "'" . (KnPg::local($server) ? " OR syncserver = '' OR syncserver IS NULL" : ''))) {
				$a['remove'] = 'Remove PostgreSQL (the data directory is kept)';
			}
		}

		return $a;
	}

	function updateform($subaction, $param)
	{
		kn_admin_only();

		$server = $this->server();
		$st = self::status($server);
		list(, $log) = KnPg::on($server, 'setup', array(array('log')));
		$log = implode("\n", (array)$log);

		$vlist['pg_server_f'] = array('M', $server);
		$vlist['pg_state_f'] = array('M', self::stateText($st));
		$vlist['pg_version_f'] = array('M', (isset($st['VERSION']) && ($st['VERSION'] !== '')) ? $st['VERSION'] : '-');
		$vlist['pg_datadir_f'] = array('M', isset($st['DATADIR']) ? $st['DATADIR'] : '-');
		$vlist['pg_remote_f'] = array('M', (isset($st['REMOTE']) && ($st['REMOTE'] === 'yes'))
			? 'allowed: ' . KnPg::connectHost($server) . ' (users with "Any host", SSL required)' : 'no (localhost only)');
		$ext = array();

		foreach (preg_split('/\s+/', isset($st['PHPEXT']) ? trim($st['PHPEXT']) : '', -1, PREG_SPLIT_NO_EMPTY) as $e) {
			list($xy, $on) = array_pad(explode(':', $e, 2), 2, '');
			$ext[] = 'PHP ' . substr($xy, 0, 1) . '.' . substr($xy, 1) . ': ' . (($on === 'yes') ? 'yes' : 'no');
		}

		$vlist['pg_phpext_f'] = array('M', $ext ? implode(', ', $ext) : '-');
		$vlist['pg_adminer_f'] = array('M', (isset($st['ADMINER']) && ($st['ADMINER'] === 'yes')) ? 'installed (/thirdparty/adminer/)' : 'not installed');

		if (trim($log) !== '') {
			$vlist['pg_log_f'] = array('M', $log);
		}

		$vlist['pg_action_f'] = array('A', self::actions($st, $server));

		return $vlist;
	}

	function updateSetup($param)
	{
		global $gbl, $ghtml, $login;

		kn_admin_only();

		$server = $this->server();
		$act = isset($param['pg_action_f']) ? (string)$param['pg_action_f'] : 'none';
		$allowed = self::actions(self::status($server), $server);

		if (!isset($allowed[$act])) {
			throw new lxException($login->getThrow("pgsql_error"), '', "action not available now: {$act}");
		}

		$map = array('install' => array('install-bg'), 'restart' => array('restart'), 'remove' => array('remove'),
			'remote-on' => array('remote', 'on'), 'remote-off' => array('remote', 'off'));

		if (isset($map[$act])) {
			list($ok, $out) = KnPg::on($server, 'setup', array($map[$act]));

			if (!$ok) {
				kn_script_fail($out, 'pgsql_error');
			}

			self::status($server);
		}

		$gbl->__this_redirect = $ghtml->getFullUrl("a=show");

		return null;
	}
}
