<?php

// KloxoNext - what the MySQL and the PostgreSQL Databases pages share (KnMysqlUi, KnPgUi):
// links of a database in the context of the current page, the tokens of the buttons, the
// user part of the forms carried out, the Permissions form saved.

class KnDbUi
{
	/** the frm_o_o part of the current page above $stop: [query, next index] */
	static function context($stop)
	{
		global $ghtml;

		$q = ($ghtml->knLoginAsQuery() !== '') ? array('frm_consumedlogin' => 'true') : array();
		$i = 0;

		foreach ((array)$ghtml->frm_o_o as $o) {
			if (!isset($o['class']) || ($o['class'] === $stop)) {
				break;
			}

			$q["frm_o_o[{$i}][class]"] = $o['class'];

			if (isset($o['nname'])) {
				$q["frm_o_o[{$i}][nname]"] = $o['nname'];
			}

			$i++;
		}

		return array($q, $i);
	}

	/** a page of the object $class/$nname under the current page ($scope: the token's) */
	static function url($scope, $class, $nname, $action, $sub = null, $extra = array())
	{
		list($q, $i) = self::context($class);
		$q = array('frm_action' => $action) + $q;

		if ($sub !== null) {
			$q['frm_subaction'] = $sub;
		}

		$q["frm_o_o[{$i}][class]"] = $class;
		$q["frm_o_o[{$i}][nname]"] = $nname;

		if ($action === 'update') {
			$q['kn_t'] = self::token($scope, $sub . '|' . $nname);
		}

		return '/display.php?' . http_build_query(array_merge($q, $extra));
	}

	/** token of a button (session bound): GET updates are not checked by the panel */
	static function token($scope, $what)
	{
		global $gbl, $sgbl;

		$f = "{$sgbl->__path_program_root}/etc/conf/mysqlui-form.key";

		if (!is_file($f)) {
			@file_put_contents($f, bin2hex(random_bytes(32)));
			@chmod($f, 0600);
		}

		$sid = isset($gbl->c_session->nname) ? $gbl->c_session->nname : '';

		return hash_hmac('sha256', "{$scope}|{$sid}|{$what}", (string)@file_get_contents($f));
	}

	static function checkToken($scope, $sub, $nname)
	{
		global $ghtml, $login;

		$t = isset($ghtml->__http_vars['kn_t']) ? (string)$ghtml->__http_vars['kn_t'] : (isset($_GET['kn_t']) ? (string)$_GET['kn_t'] : '');

		if (!hash_equals(self::token($scope, $sub . '|' . $nname), $t)) {
			throw new lxException($login->getThrow("mysql_link_expired"), '', $nname);
		}
	}

	/** carries out a user plan (a new user or an existing one, its privileges) on $dbname */
	static function applyPlan($client, $plan, $dbname, $userClass, $grantClass)
	{
		if (!$plan) {
			return;
		}

		$name = $plan['user'];

		if ($plan['new']) {
			do_desc_add($client, $userClass, $plan['new']);
			$name = $plan['new']['nname'];
		}

		$users = (array)$client->getList($userClass);

		do_desc_add($users[$name], $grantClass, array('dbname' => $dbname, 'privileges' => $plan['privileges']));
	}

	/**
	 * The Permissions form of $db saved: the privileges of a user changed, or its access
	 * removed ('none'). $privileges turns the form into a list. Returns the message.
	 */
	static function savePermissions($db, $param, $userClass, $grantClass, $privileges)
	{
		global $login;

		$u = isset($param['kn_puser']) ? (string)$param['kn_puser'] : '';
		$users = (array)$db->getParentO()->getList($userClass);

		if (!isset($users[$u])) {
			throw new lxException($login->getThrow("mysql_invalid_user_name"), '', $u);
		}

		$grants = (array)$users[$u]->getList($grantClass);
		$key = "{$u}___{$db->dbname}";

		if (!isset($grants[$key])) {
			throw new lxException($login->getThrow("mysql_invalid_database"), '', $db->dbname);
		}

		if (isset($param['kn_privset']) && ($param['kn_privset'] === 'none')) {
			do_desc_delete_single($grants[$key]);
			$grants[$key]->was();

			return "{$u} removed from {$db->dbname}";
		}

		$privs = call_user_func($privileges, $param);
		do_desc_update($grants[$key], 'update', array('privileges' => $privs));
		$grants[$key]->was();

		return "Privileges of {$u} on {$db->dbname}: " . str_replace(',', ', ', $privs);
	}
}
