<?php

// KloxoNext - sh /script/kn-dev panel ...: what the command nodeapp of a shell and the script
// need from the database of the panel (the domains, the plan, the web server configuration)

include_once "lib/html/include.php";

initProgram('admin');

exit(kn_dev_cli(array_slice($argv, 1)));

function kn_dev_error($text)
{
	echo "ERROR={$text}\n";

	return 1;
}

function kn_dev_cli($args)
{
	$user = (string)array_shift($args);

	// every site of this server with its PHP version, after Composer was installed
	if ($user === 'sites') {
		list($ok, $out) = KnDev::pushSites('localhost');

		return $ok ? 0 : kn_dev_error(clamav::error($out));
	}

	$do = (string)array_shift($args);
	$file = (string)array_shift($args);
	$req = json_decode((strpos($file, '@' . KnDev::STATE . '/req.') === 0) ? (string)file_get_contents(substr($file, 1)) : $file, true);

	if ($file && ($file[0] === '@')) {
		@unlink(substr($file, 1));
	}

	if (!is_array($req) || !preg_match('/^[a-z_][a-z0-9_.-]*$/D', $user)) {
		return kn_dev_error('invalid request');
	}

	$db = new Sqlite(null, 'client');
	$rows = $db->getRowsWhere("username = '" . kn_sql_escape($user) . "'", array('nname'));

	if (!$rows) {
		return kn_dev_error('no such account in the panel');
	}

	$client = new Client(null, 'localhost', $rows[0]['nname']);
	$client->get();
	$name = isset($req['name']) ? (string)$req['name'] : '';

	if (!KnClam::local(KnDev::serverOf($client))) {
		return kn_dev_error('the web server of this account is another one');
	}

	if ($do === 'delete') {
		list($r, $err) = KnDev::delete($client, $name);
	} else {
		$d = array('new' => ($do === 'create'), 'name' => $name, 'env' => array());

		if ($do === 'set') {
			list($have) = KnDev::ask('localhost', array('apps', $user));

			foreach ($have ? $have['apps'] : array() as $a) {
				if ($a['name'] === $name) {
					$d = array_intersect_key($a, array_flip(array('name', 'dir', 'node', 'start', 'mode', 'domain', 'path', 'env')));
				}
			}
		}

		foreach (array('dir', 'node', 'start', 'mode', 'domain', 'path') as $k) {
			if (isset($req[$k]) && is_string($req[$k])) {
				$d[$k] = $req[$k];
			}
		}

		$d['env'] = (array)$d['env'];

		foreach (isset($req['env']) ? (array)$req['env'] : array() as $k => $v) {
			$d['env'][$k] = $v;
		}

		foreach (isset($req['unset']) ? (array)$req['unset'] : array() as $k) {
			unset($d['env'][$k]);
		}

		$d['env'] = (object)$d['env'];
		list($r, $err) = KnDev::save($client, $d);
	}

	if (!$r) {
		return kn_dev_error($err);
	}

	echo json_encode($r), "\n";

	return 0;
}
