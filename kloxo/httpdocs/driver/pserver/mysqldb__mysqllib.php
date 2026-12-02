<?php

class Mysqldb__mysql extends lxDriverClass
{
	// KloxoNext - the database name as a quoted identifier, values as escaped literals
	function qdb()
	{
		return '`' . str_replace('`', '``', (string)$this->main->dbname) . '`';
	}

	function qs($v)
	{
		return kn_sql_escape($v);
	}

	function lx_mysql_connect($server, $dbadmin, $dbpass)
	{
		global $login;

		$rdb = new mysqli('localhost', $dbadmin, $dbpass);

		if (!$rdb) {
			log_error($rdb->connect_error);

			exec_with_all_closed("sh /script/load-wrapper >/dev/null 2>&1 &");
			throw new lxException($login->getThrow('could_not_connect_to_db'), '', $rdb->connect_error);
		}

		return $rdb;
	}

	function createDatabase()
	{
		global $login;

		$rdb = $this->lx_mysql_connect('localhost', $this->main->__var_dbadmin, $this->main->__var_dbpassword);

		$rdb->query("use mysql");
		$res = $rdb->query("select * from user where User = '{$this->qs($this->main->username)}'");

		$ret = null;

		if ($res) {
			$ret = $res->fetch_row();
		}

		if ($ret) {
		//	throw new lxException($login->getThrow("database_user_already_exists"), '', $this->main->username);
		}

		// KloxoNext - the character set chosen (its default collation)
		$cs = isset($this->main->charset) ? (string)$this->main->charset : '';
		$cs = preg_match('/^[a-z0-9]+$/', $cs) ? " CHARACTER SET {$cs}" : '';

		$rdb->query("create database {$this->qdb()}{$cs};");
		$this->log_error_messages();

		// the database's own user (older databases; new ones get MySQL Users instead)
		if ((string)$this->main->username !== '') {
			$rdb->query("grant all on {$this->qdb()}.* to '{$this->qs($this->main->username)}'@'%' identified by '{$this->qs($this->main->dbpassword)}';");
			$rdb->query("grant all on {$this->qdb()}.* to '{$this->qs($this->main->username)}'@'localhost' identified by '{$this->qs($this->main->dbpassword)}';");
		}

		// the account's user (user of its primary database) may use every database of it
		if (isset($this->main->__var_primary_user) && ((string)$this->main->__var_primary_user !== '')) {
			$parentname = $this->main->__var_primary_user;

			$res = $rdb->query("SELECT Host FROM mysql.user WHERE User = '{$this->qs($parentname)}'");

			while ($res && ($r = $res->fetch_row())) {
				$rdb->query("grant all on {$this->qdb()}.* to '{$this->qs($parentname)}'@'{$this->qs($r[0])}';");
			}
		}

		$this->log_error_messages(false);

		$rdb->query("flush privileges;");
	}

	function extraGrant()
	{
		$rdb = $this->lx_mysql_connect('localhost', $this->main->__var_dbadmin, $this->main->__var_dbpassword);

		$rdb->query("revoke show databases on *.* from '{$this->qs($this->main->username)}'@'%' identified by '{$this->qs($this->main->dbpassword)}';");

		$this->log_error_messages(false);

		$rdb->query("grant SELECT,INSERT,UPDATE,DELETE,CREATE,DROP,ALTER on {$this->qdb()}.* to '{$this->qs($this->main->username)}'@'localhost' identified by '{$this->qs($this->main->dbpassword)}';");

		$this->log_error_messages(false);

		$rdb->query("revoke show databases on *.* from '{$this->qs($this->main->username)}'@'localhost' identified by '{$this->qs($this->main->dbpassword)}';");

		$this->log_error_messages(false);
	}

	function deleteDatabase()
	{
		$rdb = $this->lx_mysql_connect('localhost', $this->main->__var_dbadmin, $this->main->__var_dbpassword);

		$rdb->query("drop database {$this->qdb()};");

		$this->log_error_messages(false);

		// KloxoNext - the access of MySQL Users to it goes too (a new database of the same
		// name must not open to them)
		$res = $rdb->query("SELECT DISTINCT User, Host FROM mysql.db WHERE Db = '{$this->qs($this->main->dbname)}'");

		while ($res && ($r = $res->fetch_assoc())) {
			$rdb->query("REVOKE ALL PRIVILEGES ON {$this->qdb()}.* FROM '{$this->qs($r['User'])}'@'{$this->qs($r['Host'])}'");
		}

		// MR -- fix delete database username
	//	$rdb->query("delete from mysql.user where user = '{$this->qs($this->main->username)}';");
		if ((string)$this->main->username !== '') {
			$rdb->query("drop user if exists '{$this->qs($this->main->username)}'@'%';");
			$rdb->query("drop user if exists '{$this->qs($this->main->username)}'@'localhost';");
		}

		$this->log_error_messages(false);

		$rdb->query("flush privileges;");
	}

	function updateDatabase()
	{
		$rdb = $this->lx_mysql_connect('localhost', $this->main->__var_dbadmin, $this->main->__var_dbpassword);

		if ((string)$this->main->username === '') {
			return;
		}

		// KloxoNext - mysql.user is a view on MariaDB 10.4+ (UPDATE ... SET password changed nothing)
		foreach (array('localhost', '%') as $h) {
			$rdb->query("ALTER USER '{$this->qs($this->main->username)}'@'{$h}' IDENTIFIED BY '{$this->qs($this->main->dbpassword)}'");
		}

		$this->log_error_messages();

		$rdb->query("flush privileges;");
	}

	function log_error_messages($throwflag = true)
	{
		global $login;

		$rdb = $this->lx_mysql_connect('localhost', $this->main->__var_dbadmin, $this->main->__var_dbpassword);

		if ($rdb->connect_errno) {
			dprint($rdb->connect_error);

			log_error($rdb->connect_error);

			if ($throwflag) {
				throw new lxException($login->getThrow('could_not_connect_to_db'), '', $rdb->connect_error);
			}
		}
	}

	static function take_dump($dbname, $dbuser, $dbpass, $docf)
	{
		// Issue #671 - Fixed backup-restore issue

		global $gbl, $sgbl, $login, $ghtml;

		$arg[0] = $sgbl->__path_mysqldump_path;
		$arg[1] = "--add-drop-table";
		$arg[2] = "-u";
		$arg[3] = escapeshellarg($dbuser);
		$arg[4] = escapeshellarg($dbname);

		if ($dbpass) {
			$arg[5] = "-p" . escapeshellarg($dbpass);
		} else {
			$arg[5] = "";
		}

		$cmd = implode(" ", $arg);
	/*
		$output = null;
		$ret = null;

		exec("exec $cmd > $docf", $output, $ret);
	*/

		$link = new mysqli('localhost', $dbuser, $dbpass);
		$result = $link->query("CREATE DATABASE IF NOT EXISTS `" . str_replace("`", "``", $dbname) . "`");

		try {
			system("{$cmd} > " . escapeshellarg($docf));
		} catch (Exception $e) {
			throw new lxException('Error: ' . $e->getMessage(), $dbname);
		}

	}

	static function drop_all_table($dbname, $dbuser, $dbpass)
	{
		$con = new mysqli("localhost", $dbuser, $dbpass, $dbname);
		// KloxoNext - query($con, ...) was a TypeError on PHP 8: restores stopped here
		$query = $con->query("show tables");
		$total = array();

		while ($query && ($res = $query->fetch_array(MYSQLI_ASSOC))) {
			$total[] = getFirstFromList($res);
		}

		foreach($total as $k => $v) {
			$con->query("drop table `" . str_replace("`", "``", $v) . "`");
		}

		$con->close();
	}

	static function restore_dump($dbname, $dbuser, $dbpass, $docf)
	{
		// Issue #671 - Fixed backup-restore issue

		global $gbl, $sgbl, $login, $ghtml;

		self::drop_all_table($dbname, $dbuser, $dbpass);

		$arg[0] = $sgbl->__path_mysqlclient_path;
		$arg[1] = "-u";
		$arg[2] = escapeshellarg($dbuser);

		if ($dbpass) {
			$arg[3] = "-p" . escapeshellarg($dbpass);
		} else {
			$arg[3] = "";
		}

		$arg[4] = escapeshellarg($dbname);

		// MR -- missing this!
		$cmd = implode(" ", $arg);

		try {
			// MR -- remove 'engine=' to make portable
			system("sed -i 's/engine=\([a-zA-z0-9]*\) //gi' " . escapeshellarg($docf));
			system("{$cmd} < " . escapeshellarg($docf));
		} catch (Exception $e) {
			throw new lxException('Error: ' . $e->getMessage(), $dbname);
		}
	}

	function do_backup()
	{
		// Issue #671 - Fixed backup-restore issue

		global $gbl, $sgbl, $login, $ghtml;

		$dbadmin = $this->main->__var_dbadmin;
		$dbpass = $this->main->__var_dbpassword;
		$dbname = $this->main->dbname;

		$vd = tempnam("/tmp", "mysqldump");
		lunlink($vd);
		mkdir($vd);

		$docf = "{$vd}/mysql-{$dbname}.dump";

		$arg[0] = $sgbl->__path_mysqldump_path;
		$arg[1] = "--add-drop-table";
		$arg[2] = "-u";
		$arg[3] = escapeshellarg($dbadmin);

		if ($dbpass) {
			$arg[4] = "-p" . escapeshellarg($dbpass);
		} else {
			$arg[4] = "";
		}

		$arg[5] = escapeshellarg($this->main->dbname);

		$cmd = implode(" ", $arg);

		$link = new mysqli('localhost', $dbadmin, $dbpass);
		$result = $link->query("CREATE DATABASE IF NOT EXISTS `" . str_replace("`", "``", $dbname) . "`");

		try {
			// MR -- remove 'engine=' to make portable
			system("{$cmd} > " . escapeshellarg($docf));
			system("sed -i 's/engine=\([a-zA-z0-9]*\) //gi' " . escapeshellarg($docf));
		} catch (Exception $e) {
			lxfile_tmp_rm_rec($vd);

		//	throw new lxException('Error: ' . $e->getMessage(), $dbname);
			log_log("backup", "- Error '{$e->getMessage()}' for '{$dbname}'");
		}

		return array($vd, array(basename($docf)));
	}

	function do_backup_cleanup($list)
	{
		lxfile_tmp_rm_rec($list[0]);
	}

	function fix_grant_all()
	{
		if ((string)$this->main->username === '') {
			return;
		}

		$rdb = $this->lx_mysql_connect('localhost', $this->main->__var_dbadmin, $this->main->__var_dbpassword);

		$rdb->query("grant all on {$this->qdb()}.* to '{$this->qs($this->main->username)}'@'%'");
		$rdb->query("grant all on {$this->qdb()}.* to '{$this->qs($this->main->username)}'@'localhost'");
	}

	function do_restore($docd)
	{
		// Issue #671 - Fixed backup-restore issue

		global $gbl, $sgbl, $login, $ghtml;

		$dbadmin = $this->main->__var_dbadmin;
		$dbpass = $this->main->__var_dbpassword;
		$dbname = $this->main->dbname;

		$vd = tempnam("/tmp", "mysqldump");

		lunlink($vd);
		mkdir($vd);

	//	$docf = "$vd/mysql-{$this->main->dbname}.dump";
		$docf = "$vd/mysql-{$dbname}.dump";

	//	$ret = lxshell_unzip_with_throw($vd, $docd);
		$ret = lxshell_unzip('__system__', $vd, $docd);

		if (!lxfile_exists($docf)) {
		//	throw new lxException($login->getThrow('could_not_find_matching_dumpfile_for_db'), '', $docf);
			log_log("restore", "- Not match $docf file for database");
		}

		$arg[0] = $sgbl->__path_mysqlclient_path;
		$arg[1] = "-u";
		$arg[2] = escapeshellarg($dbadmin);

		if ($dbpass) {
			$arg[3] = "-p" . escapeshellarg($dbpass);
		} else {
			$arg[3] = "";
		}

		$arg[4] = escapeshellarg($dbname);

		$cmd = implode(" ", $arg);

		$link = new mysqli('localhost', $dbadmin, $dbpass);
		$result = $link->query("CREATE DATABASE IF NOT EXISTS `" . str_replace("`", "``", $dbname) . "`");

		try {
			system("{$cmd} < " . escapeshellarg($docf));

			lunlink($docf);
			lxfile_tmp_rm_rec($vd);
		} catch (Exception $e) {
			throw new lxException('Error: ' . $e->getMessage(), $dbname);
		}
	}

	function doSyncToSystemPre()
	{
		global $gbl, $sgbl, $login, $ghtml;

		databasecore::loadExtension('mysql');
	}

	function dbactionAdd()
	{
		$this->createDatabase();
	}

	function dbactionDelete()
	{
		$this->deleteDatabase();
	}

	function dbactionUpdate($subaction)
	{
		$this->fix_grant_all();
		$this->updateDatabase();
	}
}

