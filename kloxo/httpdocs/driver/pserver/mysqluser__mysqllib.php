<?php

// KloxoNext - MySQL / MariaDB accounts of the panel (see mysqluserlib.php)

class Mysqluser__mysql extends lxDriverClass
{
	static function knConnect($admin, $pass)
	{
		global $login;

		$rdb = @new mysqli('localhost', $admin, $pass);

		if ($rdb->connect_errno) {
			log_error($rdb->connect_error);

			throw new lxException($login->getThrow('could_not_connect_to_db'), '', $rdb->connect_error);
		}

		return $rdb;
	}

	/** 'user'@'host' with the value escaped */
	static function knAccount($rdb, $user, $host)
	{
		return "'" . $rdb->real_escape_string($user) . "'@'" . $rdb->real_escape_string($host) . "'";
	}

	static function knRun($rdb, $sql, $throw = true)
	{
		global $login;

		if (!$rdb->query($sql) && $throw) {
			throw new lxException($login->getThrow('mysql_error'), '', $rdb->error);
		}
	}

	function knDb()
	{
		return self::knConnect($this->main->__var_dbadmin, $this->main->__var_dbpassword);
	}

	/** the accounts of a user: localhost, plus % for remote connections */
	static function knHosts($host)
	{
		return ($host === '%') ? array('localhost', '%') : array('localhost');
	}

	/** resource limits of the user ('' when none was set) */
	function knLimits()
	{
		$map = array('max_queries' => 'MAX_QUERIES_PER_HOUR', 'max_updates' => 'MAX_UPDATES_PER_HOUR',
			'max_connections' => 'MAX_CONNECTIONS_PER_HOUR', 'max_user_connections' => 'MAX_USER_CONNECTIONS');
		$out = array();

		foreach ($map as $k => $sql) {
			$out[] = $sql . ' ' . (isset($this->main->$k) ? (int)$this->main->$k : 0);
		}

		return ' WITH ' . implode(' ', $out);
	}

	function dbactionAdd()
	{
		global $login;

		$rdb = $this->knDb();
		$u = $this->main->username;

		$res = $rdb->query("SELECT 1 FROM mysql.user WHERE User = '" . $rdb->real_escape_string($u) . "'");

		if ($res && $res->num_rows) {
			throw new lxException($login->getThrow('user_already_exists'), '', $u);
		}

		$p = "'" . $rdb->real_escape_string($this->main->dbpassword) . "'";

		foreach (self::knHosts(isset($this->main->host) ? $this->main->host : 'localhost') as $h) {
			self::knRun($rdb, "CREATE USER " . self::knAccount($rdb, $u, $h) . " IDENTIFIED BY {$p}");
			self::knRun($rdb, "ALTER USER " . self::knAccount($rdb, $u, $h) . $this->knLimits());
		}

		$rdb->query("FLUSH PRIVILEGES");
	}

	function dbactionDelete()
	{
		$rdb = $this->knDb();

		foreach (array('localhost', '%') as $h) {
			self::knRun($rdb, "DROP USER IF EXISTS " . self::knAccount($rdb, $this->main->username, $h), false);
		}

		$rdb->query("FLUSH PRIVILEGES");
	}

	function dbactionUpdate($subaction)
	{
		$rdb = $this->knDb();
		$p = "'" . $rdb->real_escape_string($this->main->dbpassword) . "'";

		// every account of the user (older users have both localhost and %)
		$res = $rdb->query("SELECT Host FROM mysql.user WHERE User = '" . $rdb->real_escape_string($this->main->username) . "'");

		while ($res && ($r = $res->fetch_row())) {
			self::knRun($rdb, "ALTER USER " . self::knAccount($rdb, $this->main->username, $r[0]) . " IDENTIFIED BY {$p}" . $this->knLimits());
		}

		$rdb->query("FLUSH PRIVILEGES");
	}
}
