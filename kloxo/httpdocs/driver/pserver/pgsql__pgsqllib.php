<?php

// KloxoNext - PostgreSQL drivers: what the panel's objects do on the server (pgsqlcorelib.php).

include_once __DIR__ . '/pgsqllib.php';

class Pgsqldb__pgsql extends lxDriverClass
{
	function createDatabase()
	{
		$db = (string)$this->main->dbname;
		$o = KnPg::owner($db);
		$enc = isset(KnPgUi::$encodings[(string)$this->main->encoding]) ? (string)$this->main->encoding : 'UTF8';

		if (!KnPg::roleExists($o)) {
			KnPg::run("CREATE ROLE " . KnPg::id($o) . " NOLOGIN");
		}

		if (!KnPg::dbExists($db)) {
			// another encoding than the cluster's needs template0 and the C locale
			$extra = ($enc === 'UTF8') ? '' : " TEMPLATE template0 LC_COLLATE 'C' LC_CTYPE 'C'";

			KnPg::run("CREATE DATABASE " . KnPg::id($db) . " OWNER " . KnPg::id($o) . " ENCODING " . KnPg::lit($enc) . $extra);
		}

		// only its users connect; 'public' belongs to the database (PostgreSQL < 15: postgres)
		KnPg::run("REVOKE ALL ON DATABASE " . KnPg::id($db) . " FROM PUBLIC");
		KnPg::run("REVOKE CREATE ON SCHEMA public FROM PUBLIC;\nALTER SCHEMA public OWNER TO " . KnPg::id($o), $db);
	}

	function deleteDatabase()
	{
		$db = (string)$this->main->dbname;

		if (KnPg::dbExists($db)) {
			KnPg::run("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = " . KnPg::lit($db) . " AND pid <> pg_backend_pid()");
			KnPg::run("DROP DATABASE IF EXISTS " . KnPg::id($db));
		}

		// its members lose it with the role
		KnPg::exec("DROP ROLE IF EXISTS " . KnPg::id(KnPg::owner($db)));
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
		// nothing on the server: the users are changed through pgsqlgrant
	}

	// ------------------------------------------------------------ panel backup

	function do_backup()
	{
		$db = (string)$this->main->dbname;
		$vd = tempnam("/tmp", "pgdump");
		lunlink($vd);
		mkdir($vd);

		$f = "{$vd}/pgsql-{$db}.dump";

		// custom format, without owners and grants: restored as the database's owner role
		exec("cd / && runuser -u postgres -- pg_dump -Fc --no-owner --no-privileges -d " . escapeshellarg($db) . " > " . escapeshellarg($f) . " 2>/dev/null", $o, $rc);

		if ($rc !== 0) {
			log_log("backup", "- pg_dump failed for '{$db}'");
		}

		return array($vd, array(basename($f)));
	}

	function do_backup_cleanup($list)
	{
		lxfile_tmp_rm_rec($list[0]);
	}

	function do_restore($docd)
	{
		$db = (string)$this->main->dbname;
		$vd = tempnam("/tmp", "pgdump");
		lunlink($vd);
		mkdir($vd);

		lxshell_unzip('__system__', $vd, $docd);
		$f = "{$vd}/pgsql-{$db}.dump";

		if (!lxfile_exists($f)) {
			log_log("restore", "- No {$f} file for the PostgreSQL database");
			lxfile_tmp_rm_rec($vd);

			return;
		}

		$this->createDatabase();

		// the archive on the standard input: postgres needs no access to the root-owned file
		exec("cd / && runuser -u postgres -- pg_restore --clean --if-exists --no-owner --no-privileges --role="
			. escapeshellarg(KnPg::owner($db)) . " -d " . escapeshellarg($db) . " < " . escapeshellarg($f) . " 2>&1", $out, $rc);

		if ($rc !== 0) {
			log_log("restore", "- pg_restore '{$db}': " . implode(' ', array_slice($out, 0, 5)));
		}

		lxfile_tmp_rm_rec($vd);

		// the privileges of the users on the restored objects
		foreach (KnPgUi::grantRows("dbname = '" . kn_sql_escape($db) . "'") as $r) {
			if (KnPg::roleExists($r['username'])) {
				KnPg::exec(KnPg::revokeSql($r['username'], $db) . ";\n" . KnPg::grantSql($r['username'], $db, $r['privileges']), $db);
			}
		}
	}
}

class Pgsqluser__pgsql extends lxDriverClass
{
	function knOptions()
	{
		$limit = isset($this->main->connlimit) ? (int)$this->main->connlimit : 0;

		return " LOGIN " . KnPg::passwordSql($this->main->dbpassword) . " CONNECTION LIMIT " . (($limit > 0) ? $limit : -1);
	}

	function dbactionAdd()
	{
		$u = KnPg::id($this->main->username);

		// a restored backup finds the role there: it gets the password again
		KnPg::run((KnPg::roleExists($this->main->username) ? "ALTER ROLE {$u}" : "CREATE ROLE {$u}") . $this->knOptions());
	}

	function dbactionUpdate($subaction)
	{
		KnPg::run("ALTER ROLE " . KnPg::id($this->main->username) . $this->knOptions());
	}

	function dbactionDelete()
	{
		$name = (string)$this->main->username;

		if (!KnPg::roleExists($name)) {
			return;
		}

		// what it owns goes to the owner of each database, its privileges go away
		$dbs = KnPg::run("SELECT DISTINCT d.datname, pg_get_userbyid(d.datdba) FROM pg_shdepend s JOIN pg_database d ON d.oid = s.dbid"
			. " WHERE s.refclassid = 'pg_authid'::regclass AND s.refobjid = (SELECT oid FROM pg_roles WHERE rolname = " . KnPg::lit($name) . ")");

		foreach ($dbs as $r) {
			KnPg::exec("REASSIGN OWNED BY " . KnPg::id($name) . " TO " . KnPg::id($r[1]) . ";\nDROP OWNED BY " . KnPg::id($name), $r[0]);
		}

		KnPg::run("DROP ROLE IF EXISTS " . KnPg::id($name));
	}
}

class Pgsqlgrant__pgsql extends lxDriverClass
{
	function knApply()
	{
		$u = (string)$this->main->username;
		$db = (string)$this->main->dbname;

		KnPg::run(KnPg::revokeSql($u, $db) . ";\n" . KnPg::grantSql($u, $db, $this->main->privileges), $db);
	}

	function dbactionAdd()
	{
		$this->knApply();
	}

	function dbactionUpdate($subaction)
	{
		$this->knApply();
	}

	function dbactionDelete()
	{
		$u = (string)$this->main->username;
		$db = (string)$this->main->dbname;

		// the database may be gone already (deleted with its grants)
		if (KnPg::dbExists($db) && KnPg::roleExists($u)) {
			KnPg::run(KnPg::revokeSql($u, $db), $db);
		}
	}
}
