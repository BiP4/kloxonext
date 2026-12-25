<?php

// KloxoNext - runs the WHMCS and FOSSBilling modules against a test container (makes and deletes
// the accounts apim*):
//   php apimodules.php whmcs <integrations dir> <host> "<token> <pin>"
//   php apimodules.php fossbilling <integrations dir> <host> "<token> <pin>" <dir: vendor/ of symfony/http-client, fb/ of FOSSBilling library/Server>
// WHMCS itself is commercial: its functions are replaced here by small ones.

namespace WHMCS\Database {
	class Capsule
	{
		static $log = array();
		public $w = array();

		static function table($t) { return new self(); }
		static function raw($s) { return $s; }
		function where($k, $v) { $this->w[$k] = $v; return $this; }
		function update($d) { self::$log[$this->w['username']] = $d; }
	}
}

namespace WHMCS\Service {
	class Status { const ACTIVE = 'Active'; const SUSPENDED = 'Suspended'; }
}

namespace FOSSBilling {
	class Exception extends \Exception
	{
		function __construct(string $m, ?array $v = null, int $c = 0, bool $p = false) { parent::__construct(strtr($m, $v ?: array()), $c); }
	}
}

namespace {
	class Box_Log { function __call($n, $a) {} }

	class Props { public $saved = array(); function save($a) { $this->saved = $a + $this->saved; } }

	$bad = 0;
	$moduleLog = '';

	function logModuleCall($m, $f, $req, $resp, $data = '', $hide = array())
	{
		global $moduleLog;
		$moduleLog .= str_replace($hide, '***', json_encode(array($f, $req, $resp, $data))) . "\n";
	}

	function ok($name, $cond, $info = '')
	{
		global $bad;
		$bad += $cond ? 0 : 1;
		printf("  %-62s %s\n", $name, $cond ? 'OK' : 'FAILED: ' . json_encode($info));
	}

	function fails($f, $text)
	{
		try {
			$f();
		} catch (Throwable $e) {
			return (stripos($e->getMessage(), $text) !== false) ?: $e->getMessage();
		}

		return 'no error';
	}

	list(, $what, $dir, $host, $hash) = $argv;
	$token = strtok($hash, ' ');

	if ($what === 'whmcs') {
		define('WHMCS', true);
		require "{$dir}/whmcs/modules/servers/kloxonext/kloxonext.php";

		$model = new stdClass();
		$model->serviceProperties = new Props();
		$p = array('serverhostname' => $host, 'serverip' => '', 'serverport' => 7777, 'serveraccesshash' => $hash, 'serverpassword' => '', 'serverid' => 1,
			'username' => '9Apim-One', 'password' => 'bad ^pass&amp;', 'domain' => 'www.apimone.test', 'clientsdetails' => array('email' => 'm@apim.test'), 'model' => $model,
			'configoption1' => '', 'configoption2' => 'customer', 'configoption3' => '', 'configoption4' => '');

		ok('meta data, options', kloxonext_MetaData()['APIVersion'] === '1.1' && isset(kloxonext_ConfigOptions()['Plan']['Loader']));
		$r = kloxonext_TestConnection($p);
		ok('test connection', $r === array('success' => true, 'error' => ''), $r);
		$r = kloxonext_TestConnection(array('serveraccesshash' => $token) + $p);
		ok('self-signed certificate without pin refused', !$r['success'] && stripos($r['error'], 'certificate') !== false, $r);
		$r = kloxonext_TestConnection(array('serveraccesshash' => $token . ' sha256//' . str_repeat('A', 43) . '=') + $p);
		ok('another key refused', !$r['success'] && stripos($r['error'], 'key') !== false, $r);
		$r = kloxonext_TestConnection(array('serveraccesshash' => 'x') + $p);
		ok('not a token', !$r['success'], $r);
		$plans = kloxonext_PlanLoader($p);
		ok('plans', count($plans) >= 2, $plans);
		$ids = array_keys($plans);
		$p['configoption1'] = $ids[0];
		$r = kloxonext_CreateAccount($p);
		$saved = $model->serviceProperties->saved;
		ok('create; name and password that the panel refuses are replaced', $r === 'success' && $saved['Username'] === 'u9apimone' && strlen($saved['Password']) === 16, array($r, $saved));
		$p['username'] = $saved['Username'];
		$p['password'] = $saved['Password'];
		$r = kloxonext_CreateAccount($p);
		ok('create again: error, no second account', stripos($r, 'already') !== false, $r);
		$r = kloxonext_CreateAccount(array('username' => 'U9apimone', 'domain' => '') + $p);
		ok('changed name that is taken: gets a number', $r === 'success' && preg_match('/^u9apimone\d{3}$/', $model->serviceProperties->saved['Username']), array($r, $model->serviceProperties->saved));
		ok('  and it is deleted', kloxonext_TerminateAccount(array('username' => $model->serviceProperties->saved['Username']) + $p) === 'success');
		ok('suspend, unsuspend', kloxonext_SuspendAccount($p) === 'success' && kloxonext_ListAccounts($p)['accounts'] && kloxonext_UnsuspendAccount($p) === 'success');
		ok('change package', kloxonext_ChangePackage(array('configoption1' => $ids[1]) + $p) === 'success');
		ok('change password, encoded by WHMCS', kloxonext_ChangePassword(array('password' => 'New&amp;Pass-(26)+') + $p) === 'success');
		$r = kloxonext_ServiceSingleSignOn($p);
		ok('single sign-on', $r['success'] && strpos($r['redirectTo'], "https://{$host}:7777/api/login.php?code=") === 0, $r);
		$r = kloxonext_UsageUpdate($p);
		ok('usage', $r === 'success' && isset(\WHMCS\Database\Capsule::$log['u9apimone']['diskusage']), array($r, \WHMCS\Database\Capsule::$log));
		$r = kloxonext_ListAccounts($p);
		$a = $r['success'] ? array_values(array_filter($r['accounts'], function ($x) { return $x['username'] === 'u9apimone'; })) : array();
		ok('server sync', $a && $a[0]['domain'] === 'apimone.test' && $a[0]['product'] === $ids[1] && $a[0]['status'] === 'Active' && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $a[0]['created']), $r);
		ok('admin link', strpos(kloxonext_AdminLink($p), 'https://') !== false);
		ok('terminate', kloxonext_TerminateAccount($p) === 'success');
		ok('unknown account: error', stripos(kloxonext_SuspendAccount($p), 'no such account') !== false);
		ok('no secret in the module log', strpos($moduleLog, $token) === false && strpos($moduleLog, $saved['Password']) === false && strpos($moduleLog, 'New&') === false);
	} else {
		define('BIND_TO', '0');
		require "{$argv[5]}/vendor/autoload.php";

		foreach (array('Exception', 'Client', 'Package', 'Account', 'Manager', 'Tools') as $f) {
			require "{$argv[5]}/fb/{$f}.php";
		}

		require "{$dir}/fossbilling/library/Server/Manager/Kloxonext.php";

		$o = array('host' => $host, 'ip' => '127.0.0.1', 'secure' => true, 'port' => 7777, 'accesshash' => $hash);
		$new = function ($x = array()) use ($o) { return (new Server_Manager_Kloxonext($x + $o))->setLog(new Box_Log()); };
		$m = $new();
		ok('form, secret fields', Server_Manager_Kloxonext::getForm()['label'] === 'KloxoNext' && Server_Manager_Kloxonext::getSecretFields() === array('accesshash'));
		ok('test connection', $m->testConnection() === true);
		ok('port not set: 7777', $new(array('port' => ''))->testConnection() === true);
		$r = fails(function () use ($new, $token) { $new(array('accesshash' => $token))->testConnection(); }, 'Failed to connect');
		ok('self-signed certificate without pin refused', $r === true, $r);
		$r = fails(function () use ($new, $token) { $new(array('accesshash' => $token . ' sha256//' . str_repeat('A', 43) . '='))->testConnection(); }, 'Failed to connect');
		ok('another key refused', $r === true, $r);
		$r = fails(function () use ($new) { $new(array('accesshash' => 'kn_' . str_repeat('a', 12) . '_' . str_repeat('b', 48) . strstr($GLOBALS['hash'], ' ')))->testConnection(); }, 'not valid');
		ok('wrong token: the message of the panel', $r === true, $r);

		$pw = '';
		$tools = (new ReflectionClass('FOSSBilling\Tools'))->newInstanceWithoutConstructor();

		while (!preg_match('/[()+]/', $pw)) {
			$pw = $tools->generatePassword($m->getPasswordLength(), true);
		}

		$user = $m->generateUsername('9apimfoss.test');
		ok('user name', preg_match('/^u9apimfosst?\d\d$/', $user), $user);
		$pk = array();

		foreach (array('Basic_10GB', 'Unlimited') as $n) {
			$pk[] = (new Server_Package())->setName($n);
		}

		$a = (new Server_Account())->setUsername($user)->setPassword($pw)->setDomain('apimfoss.test')->setPackage($pk[0])->setReseller(false)
			->setClient((new Server_Client())->setEmail('f@apim.test'));
		ok('create, with a password generated by FOSSBilling', $m->createAccount($a) === true);
		$r = fails(function () use ($m, $a) { $m->createAccount($a); }, 'already in use');
		ok('create again: error', $r === true, $r);
		ok('suspend, synchronize', $m->suspendAccount($a) === true && $m->synchronizeAccount($a)->getSuspended() === true);
		ok('login of a suspended account: the login page', $m->getLoginUrl($a) === "https://{$host}:7777/");
		ok('unsuspend, synchronize', $m->unsuspendAccount($a) === true && $m->synchronizeAccount($a)->getSuspended() === false);
		ok('package, password', $m->changeAccountPackage($a, $pk[1]) === true && $m->changeAccountPassword($a, 'New&Pass-(26)+') === true);
		ok('login link', strpos($m->getLoginUrl($a), '/api/login.php?code=') !== false && $m->getLoginUrl() === "https://{$host}:7777/");
		$r = fails(function () use ($m, $a) { $m->changeAccountUsername($a, 'x'); }, 'does not change');
		ok('what the panel cannot do says so', $r === true, $r);
		ok('cancel', $m->cancelAccount($a) === true);
	}

	print($bad ? "\n{$bad} FAILED\n" : "\nALL OK\n");
	exit($bad ? 1 : 0);
}
