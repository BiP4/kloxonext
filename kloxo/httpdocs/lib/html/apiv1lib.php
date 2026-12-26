<?php

// KloxoNext - the REST API, https://<panel>:7777/api/v1/ (documentation: docs/API.md, docs/openapi.yaml)
//
//   Authorization: Bearer <token>       tokens: panel, Security > API Access (lib/html/apitokenlib.php)
//   answers: {"data": ...} or {"error": {"code": "...", "message": "..."}}

class KnApiError extends Exception
{
	public $status;
	public $slug;

	function __construct($status, $slug, $message)
	{
		parent::__construct($message);
		$this->status = $status;
		$this->slug = $slug;
	}
}

class KnApiV1
{
	const VERSION = 1;

	// method, path, permission, function
	static $routes = array(
		array('GET', '/ping', null, 'ping'),
		array('GET', '/plans', 'plans:read', 'plans'),
		array('GET', '/dns-templates', 'plans:read', 'dnsTemplates'),
		array('GET', '/php-versions', 'domains:read', 'phpVersions'),
		array('GET', '/accounts', 'accounts:read', 'accounts'),
		array('POST', '/accounts', 'accounts:write', 'createAccount'),
		array('GET', '/accounts/{u}', 'accounts:read', 'account'),
		array('PATCH', '/accounts/{u}', 'accounts:write', 'changeAccount'),
		array('DELETE', '/accounts/{u}', 'accounts:delete', 'deleteAccount'),
		array('POST', '/accounts/{u}/suspend', 'accounts:write', 'suspend'),
		array('POST', '/accounts/{u}/unsuspend', 'accounts:write', 'unsuspend'),
		array('POST', '/accounts/{u}/login', 'accounts:login', 'login'),
		array('GET', '/accounts/{u}/domains', 'domains:read', 'domains'),
		array('POST', '/accounts/{u}/domains', 'domains:write', 'addDomain'),
		array('GET', '/accounts/{u}/domains/{d}', 'domains:read', 'domain'),
		array('PATCH', '/accounts/{u}/domains/{d}', 'domains:write', 'changeDomain'),
		array('DELETE', '/accounts/{u}/domains/{d}', 'domains:write', 'deleteDomain'),
		array('GET', '/accounts/{u}/domains/{d}/ssl', 'domains:read', 'ssl'),
		array('POST', '/accounts/{u}/domains/{d}/ssl', 'domains:write', 'requestSsl'),
		array('DELETE', '/accounts/{u}/domains/{d}/ssl', 'domains:write', 'deleteSsl'),
	);

	public $token;
	public $sent = false;
	public $path = '';

	// ------------------------------------------------------------------------ request

	static function main()
	{
		$api = new self();
		ob_start();
		// panel code may print or exit: the answer stays JSON
		register_shutdown_function(array($api, 'atEnd'));

		try {
			$api->run();
		} catch (KnApiError $e) {
			$api->send($e->status, array('error' => array('code' => $e->slug, 'message' => $e->getMessage())));
		} catch (lxException $e) {
			$api->sendPanelError($e);
		} catch (Throwable $e) {
			@file_put_contents('/usr/local/lxlabs/kloxo/log/php-exceptions.log',
				date('c') . ' API ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n"
				. $e->getTraceAsString() . "\n\n", FILE_APPEND);
			$api->internalError();
		}
	}

	function atEnd()
	{
		if (!$this->sent) {
			$this->internalError();
		}
	}

	function internalError()
	{
		$this->send(500, array('error' => array('code' => 'internal_error',
			'message' => 'The panel could not finish the request; see log/php-exceptions.log on the server')));
	}

	function send($status, $body, $headers = array())
	{
		if ($this->sent) {
			return;
		}

		$this->sent = true;

		while (@ob_end_clean());

		if (!headers_sent()) {
			http_response_code($status);
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: no-store');

			if ($status === 401) {
				header('WWW-Authenticate: Bearer');
			}

			foreach ($headers as $h) {
				header($h);
			}
		}

		if ($status !== 204) {
			print(json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n");
		}

		KnApi::log(array(
			'token' => $this->token ? $this->token['id'] : '',
			'owner' => $this->token ? $this->token['owner'] : '',
			'do' => (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') . ' ' . substr($this->path, 0, 200),
			'status' => $status,
			'error' => isset($body['error']['code']) ? $body['error']['code'] : '',
		));
	}

	/** an error of the panel itself: its keyword is the code */
	function sendPanelError($e)
	{
		$key = trim((string)$e->getMessage(), " _\n");
		$slug = trim(strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $key)), '_');
		$val = isset($e->value) && is_scalar($e->value) ? trim((string)$e->value) : '';
		$conflict = array('already_exists', 'quota_exceeded', 'resource_quota_more_than_available', 'locked_by_parent');

		$this->send(in_array($slug, $conflict, true) ? 409 : 422, array('error' => array(
			'code' => $slug ? substr($slug, 0, 60) : 'refused',
			'message' => ucfirst(str_replace('_', ' ', $key)) . (($val !== '') ? ": {$val}" : ''),
		)));
	}

	static function bearer()
	{
		foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION') as $k) {
			if (!empty($_SERVER[$k]) && preg_match('/^Bearer\s+(\S+)$/i', trim($_SERVER[$k]), $m)) {
				return $m[1];
			}
		}

		return isset($_SERVER['HTTP_X_API_KEY']) ? trim($_SERVER['HTTP_X_API_KEY']) : '';
	}

	function run()
	{
		global $sgbl;

		$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
		$this->path = preg_replace('#^/api/v1(/index\.php)?#', '', (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
		$path = '/' . trim($this->path, '/');

		// a token sent in clear text is no longer a secret; behind a proxy on this server it was not
		if (!KnApi::isHttps() && !KnApi::isLocal(KnApi::ip())) {
			throw new KnApiError(403, 'https_required', 'Use https:// (port 7777); replace this token if it was sent over http://');
		}

		if ($sgbl->is_this_slave()) {
			throw new KnApiError(503, 'slave_server', 'This is a slave server: use the API of its master');
		}

		list($t, $status, $slug, $msg) = KnApi::authenticate(self::bearer());

		if (!$t) {
			throw new KnApiError($status, $slug, $msg);
		}

		$this->token = $t;

		if (!KnApi::loginAs($t)) {
			throw new KnApiError(403, 'account_disabled', 'The account of this token is suspended, blocked or no longer exists');
		}

		$allow = array();

		foreach (self::$routes as $r) {
			$re = '#^' . strtr($r[1], array('{u}' => '([^/]+)', '{d}' => '([^/]+)')) . '$#';

			if (!preg_match($re, $path, $m)) {
				continue;
			}

			if ($r[0] !== $method) {
				$allow[] = $r[0];

				continue;
			}

			if (!KnApi::can($t, $r[2])) {
				throw new KnApiError(403, 'missing_permission', "This token does not have the permission {$r[2]}");
			}

			$this->{$r[3]}(...array_map('rawurldecode', array_slice($m, 1)));

			return;
		}

		if ($allow) {
			throw new KnApiError(405, 'method_not_allowed', 'Allowed here: ' . implode(', ', $allow));
		}

		throw new KnApiError(404, 'not_found', 'There is no such address in the API');
	}

	/** the JSON body: only the fields in $types (name => string|boolean|array), anything else is an error */
	function body($types, $required = array())
	{
		$raw = (string)file_get_contents('php://input', false, null, 0, 65537);

		if (strlen($raw) > 65536) {
			throw new KnApiError(413, 'too_large', 'The request is larger than 64 KB');
		}

		$d = ($raw === '') ? array() : json_decode($raw, true);

		if (!is_array($d) || ($d && array_is_list($d))) {
			throw new KnApiError(400, 'invalid_json', 'The body must be a JSON object');
		}

		foreach ($d as $k => $v) {
			if (!isset($types[$k])) {
				throw new KnApiError(422, 'unknown_field', "Unknown field: {$k}");
			}

			if (gettype($v) !== $types[$k]) {
				throw new KnApiError(422, 'invalid_field', "{$k} must be of type {$types[$k]}");
			}
		}

		foreach ($required as $k) {
			if (!isset($d[$k]) || ($d[$k] === '')) {
				throw new KnApiError(422, 'missing_field', "{$k} is required");
			}
		}

		return $d;
	}

	// -------------------------------------------------------------------------- values

	static function need($ok, $slug, $msg)
	{
		if (!$ok) {
			throw new KnApiError(422, $slug, $msg);
		}
	}

	static function checkEmail($v)
	{
		self::need(filter_var($v, FILTER_VALIDATE_EMAIL) !== false, 'invalid_email', 'email is not a valid address');
	}

	static function checkPassword($v)
	{
		self::need(preg_match('/^[A-Za-z0-9!@#$%&*?_.()+-]{8,64}$/D', $v) === 1, 'invalid_password',
			'password: 8 to 64 letters, digits or ! @ # $ % & * ? _ - . ( ) +');
	}

	static function checkDomain($v)
	{
		self::need(preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,16}|xn--[a-z0-9-]{4,59})$/D', $v) === 1 && (strlen($v) <= 253),
			'invalid_domain', 'domain is not valid (lower case, without www., international names as xn--...)');
		validate_domain_name($v);
	}

	static function query($k, $default = '')
	{
		return (isset($_GET[$k]) && is_string($_GET[$k])) ? trim($_GET[$k]) : $default;
	}

	static function rows($sql)
	{
		$db = new Sqlite(null, 'client');
		$r = $db->rawQuery($sql);

		return is_array($r) ? $r : array();
	}

	static function str($v)
	{
		return "'" . kn_sql_escape($v) . "'";
	}

	/** plan by id or by the name shown in the panel, among those of the account of the token */
	function plan($v)
	{
		$list = $this->planList();

		if (isset($list[$v])) {
			return $v;
		}

		$ids = array_keys(array_filter($list, function ($n) use ($v) { return strcasecmp($n, $v) === 0; }));
		self::need(count($ids) === 1, 'unknown_plan', "There is no plan '{$v}' (see /plans)");

		return $ids[0];
	}

	function planList()
	{
		global $login;

		return (array)$login->getCommandResource('resourceplan');
	}

	/** DNS template: the one asked for, else the only / the default one */
	function dnsTemplate($v)
	{
		global $login;

		$list = array_values((array)$login->getCommandResource('dnstemplate'));

		if ($v !== '') {
			self::need(in_array($v, $list, true), 'unknown_dns_template', "There is no DNS template '{$v}' (see /dns-templates)");

			return $v;
		}

		self::need(count($list) > 0, 'no_dns_template', 'The panel has no DNS template: add one first');

		return in_array('default.dnst.dnst', $list, true) ? 'default.dnst.dnst' : $list[0];
	}

	/** what the panel calls the PHP version $v ("8.4" or "default") on a server */
	static function php($v, $server = 'localhost')
	{
		$list = KnPhp::choices($server);
		self::need(isset($list[$v]), 'unknown_php_version',
			"There is no PHP version '{$v}'; the server has: " . implode(', ', array_keys($list)));

		return $list[$v];
	}

	/** an account under the one of the token, never that one or the administrator */
	function target($name)
	{
		global $login;

		if (KnApi::targetOk($name, $login->nname)) {
			$o = new Client(null, 'localhost', $name);
			$o->get();

			// the same answer for "not yours": names of other accounts are not given away
			if (($o->dbaction !== 'add') && $o->checkIfSomeParent($login->getClName())) {
				return $o;
			}
		}

		throw new KnApiError(404, 'account_not_found', 'There is no such account');
	}

	/** the rows of the accounts under the one of the token */
	function accountRows($name = null)
	{
		global $login;

		$rows = self::rows('select nname, parent_clname, cttype, status, contactemail, ddate, resourceplan_used, default_domain, php_selected, '
			. 'priv_q_totaldisk_usage, used_q_totaldisk_usage, priv_q_traffic_usage, used_q_traffic_usage '
			. 'from client' . (($name === null) ? '' : ' where nname = ' . self::str($name)));

		if ($name !== null) {
			return $rows;
		}

		$parent = array();

		foreach ($rows as $r) {
			$parent["client-{$r['nname']}"] = $r['parent_clname'];
		}

		$me = $login->getClName();
		$admin = $login->isAdmin();

		return array_values(array_filter($rows, function ($r) use ($parent, $me, $admin) {
			if (($r['nname'] === 'admin') || ("client-{$r['nname']}" === $me)) {
				return false;
			}

			for ($p = $r['parent_clname'], $i = 0; !$admin && ($p !== $me); $p = $parent[$p], $i++) {
				if (!isset($parent[$p]) || ($i > 20)) {
					return false;
				}
			}

			return true;
		}));
	}

	static function quota($v)
	{
		return is_numeric($v) ? round($v + 0, 2) : null;
	}

	function accountData($r)
	{
		static $plans = null;

		if ($plans === null) {
			$plans = array();

			foreach (self::rows('select nname, realname from resourceplan') as $p) {
				$plans[$p['nname']] = ($p['realname'] !== '') ? $p['realname'] : $p['nname'];
			}
		}

		// "(--Mod--) plan": the limits were changed by hand after the plan was given
		$plan = trim(str_replace('(--Mod--)', '', (string)$r['resourceplan_used']));

		return array(
			'username' => $r['nname'],
			'type' => $r['cttype'],
			'status' => ($r['status'] === 'off') ? 'suspended' : 'active',
			'email' => (string)$r['contactemail'],
			'plan' => ($plan === '') ? null : array('id' => $plan, 'name' => isset($plans[$plan]) ? $plans[$plan] : $plan),
			'domain' => ((string)$r['default_domain'] !== '') ? $r['default_domain'] : null,
			'php' => KnPhp::id($r['php_selected']),
			'parent' => preg_replace('/^client-/', '', (string)$r['parent_clname']),
			'created' => is_numeric($r['ddate']) ? gmdate('Y-m-d\TH:i:s\Z', (int)$r['ddate']) : null,
			'usage' => array(
				'disk_mb' => kn_num($r['used_q_totaldisk_usage']),
				'disk_limit_mb' => self::quota($r['priv_q_totaldisk_usage']),
				'traffic_mb' => kn_num($r['used_q_traffic_usage']),
				'traffic_limit_mb' => self::quota($r['priv_q_traffic_usage']),
			),
		);
	}

	function sendAccount($name, $status = 200)
	{
		$rows = $this->accountRows($name);

		if (!$rows) {
			throw new KnApiError(500, 'internal_error', 'The account was not saved');
		}

		$this->send($status, array('data' => $this->accountData($rows[0])),
			($status === 201) ? array('Location: /api/v1/accounts/' . rawurlencode($name)) : array());
	}

	// ------------------------------------------------------------------------- answers

	function ping()
	{
		global $login;

		$this->send(200, array('data' => array(
			'panel' => 'KloxoNext',
			'version' => trim((string)@file_get_contents('/usr/local/lxlabs/kloxo/bin/kloxoversion')),
			'api' => self::VERSION,
			'account' => $login->nname,
			'token' => $this->token['name'],
			'permissions' => $this->token['scopes'],
			'expires' => $this->token['expires'] ? gmdate('Y-m-d\TH:i:s\Z', $this->token['expires']) : null,
		)));
	}

	function plans()
	{
		$out = array();

		foreach ($this->planList() as $id => $name) {
			$out[] = array('id' => (string)$id, 'name' => (string)$name);
		}

		$this->send(200, array('data' => $out));
	}

	function dnsTemplates()
	{
		global $login;

		$this->send(200, array('data' => array_values((array)$login->getCommandResource('dnstemplate'))));
	}

	function phpVersions()
	{
		$out = array();

		foreach (array_keys(KnPhp::choices()) as $id) {
			$out[] = array('id' => (string)$id, 'version' => ($id === 'default') ? KnPhp::serverVersion() : (string)$id);
		}

		$this->send(200, array('data' => $out));
	}

	function accounts()
	{
		$page = self::query('page', '1');
		$per = self::query('per_page', '100');
		$status = self::query('status');
		$q = strtolower(self::query('search'));

		self::need(ctype_digit($page) && ctype_digit($per) && ($page >= 1) && ($per >= 1) && ($per <= 500),
			'invalid_page', 'page starts at 1, per_page is 1 to 500');
		self::need(in_array($status, array('', 'active', 'suspended'), true), 'invalid_status', 'status is active or suspended');

		$rows = array_values(array_filter($this->accountRows(), function ($r) use ($status, $q) {
			$text = strtolower("{$r['nname']} {$r['contactemail']} {$r['default_domain']}");

			return (($status === '') || (($r['status'] === 'off') === ($status === 'suspended')))
				&& (($q === '') || (strpos($text, $q) !== false));
		}));

		usort($rows, function ($a, $b) { return strcmp($a['nname'], $b['nname']); });

		$this->send(200, array(
			'data' => array_map(array($this, 'accountData'), array_slice($rows, ($page - 1) * $per, (int)$per)),
			'meta' => array('total' => count($rows), 'page' => (int)$page, 'per_page' => (int)$per),
		));
	}

	function account($name)
	{
		$this->target($name);
		$this->sendAccount($name);
	}

	function createAccount()
	{
		$d = $this->body(array('username' => 'string', 'password' => 'string', 'plan' => 'string', 'email' => 'string',
			'domain' => 'string', 'type' => 'string', 'dns_template' => 'string', 'php' => 'string', 'send_welcome' => 'boolean'),
			array('username', 'password', 'plan', 'email'));

		$name = $d['username'];
		$type = isset($d['type']) ? $d['type'] : 'customer';

		self::need(preg_match('/^[a-z][a-z0-9_]{0,29}[a-z0-9]$/D', $name) === 1, 'invalid_username',
			'username: 2 to 31 lower case letters, digits or _, starting with a letter');
		self::need(in_array($type, array('customer', 'reseller'), true), 'invalid_type', 'type is customer or reseller');
		self::checkPassword($d['password']);
		self::checkEmail($d['email']);

		$p = array('action' => 'add', 'class' => 'client', 'name' => $name, 'v-type' => $type,
			'v-password' => $d['password'], 'v-contactemail' => $d['email'], 'v-plan_name' => $this->plan($d['plan']),
			'v-send_welcome_f' => empty($d['send_welcome']) ? 'off' : 'on');

		if (isset($d['php'])) {
			$p['v-php_selected'] = self::php($d['php']);
		}

		if (self::rows('select nname from client where nname = ' . self::str($name)) || (function_exists('posix_getpwnam') && posix_getpwnam($name))) {
			throw new KnApiError(409, 'username_taken', 'This username is already in use on the server');
		}

		if (!empty($d['domain'])) {
			$this->freeDomain($d['domain']);
			$p['v-domain_name'] = $d['domain'];
			$p['v-dnstemplate_name'] = $this->dnsTemplate(isset($d['dns_template']) ? $d['dns_template'] : '');
		}

		__cmd_desc_add($p);
		$this->sendAccount($name, 201);
	}

	function changeAccount($name)
	{
		$d = $this->body(array('plan' => 'string', 'email' => 'string', 'password' => 'string', 'php' => 'string'));
		self::need(count($d) > 0, 'missing_field', 'Send at least one of: plan, email, password, php');
		$this->target($name);

		// everything is checked before the first change
		$do = array();

		if (isset($d['plan'])) {
			$do['change_plan'] = array('v-resourceplan_name' => $this->plan($d['plan']));
		}

		if (isset($d['email'])) {
			self::checkEmail($d['email']);
			$do['information'] = array('v-contactemail' => $d['email']);
		}

		if (isset($d['password'])) {
			self::checkPassword($d['password']);
			$do['password'] = array('v-password' => $d['password']);
		}

		$webs = array();

		if (isset($d['php'])) {
			$php = self::php($d['php']);

			foreach ($this->domainRows($name) as $r) {
				$web = $this->webOf($r['nname']);
				$webs[] = array($web, $this->phpFor($web, $d['php']));
			}
		}

		foreach ($do as $sub => $v) {
			__cmd_desc_update(array('class' => 'client', 'name' => $name, 'subaction' => $sub) + $v);
		}

		if (isset($d['php'])) {
			// for the domains that it has and for those that will be added
			$o = $this->target($name);
			$o->php_selected = $php;
			$o->setUpdateSubaction();
			$o->write();

			foreach ($webs as $w) {
				KnPhp::set($w[0], $w[1]);
			}
		}

		$this->sendAccount($name);
	}

	function setStatus($name, $on)
	{
		$this->target($name);
		__cmd_desc_update(array('class' => 'client', 'name' => $name, 'subaction' => $on ? 'enable' : 'disable'));
		$this->sendAccount($name);
	}

	function suspend($name)
	{
		$this->setStatus($name, false);
	}

	function unsuspend($name)
	{
		$this->setStatus($name, true);
	}

	function deleteAccount($name)
	{
		$this->target($name);
		$n = count(self::rows('select nname from client where parent_clname = ' . self::str("client-{$name}")));

		if ($n && (self::query('recursive') !== '1')) {
			throw new KnApiError(409, 'has_accounts', "This reseller has {$n} accounts; add ?recursive=1 to delete them too");
		}

		__cmd_desc_delete(array('class' => 'client', 'name' => $name));
		$this->send(204, null);
	}

	function login($name)
	{
		$o = $this->target($name);

		if (!$o->isOn('status') || !$o->isOn('cpstatus')) {
			throw new KnApiError(409, 'account_suspended', 'The account cannot log in to the panel now');
		}

		$url = KnApi::makeLink($name, $this->token['id']);
		$this->send(201, array('data' => array('url' => $url, 'expires_in' => KnApi::LINK_TIME)));
	}

	// ------------------------------------------------------------------------- domains

	function domainRows($name)
	{
		return self::rows('select d.nname, d.status, w.php_selected, w.force_https_redirect from domain d left join web w on w.nname = d.nname '
			. 'where d.parent_clname = ' . self::str("client-{$name}") . ' order by d.nname');
	}

	static function domainData($r)
	{
		return array('domain' => $r['nname'], 'status' => ($r['status'] === 'off') ? 'suspended' : 'active',
			'php' => KnPhp::id($r['php_selected']), 'https_redirect' => (strtolower((string)$r['force_https_redirect']) === 'on'));
	}

	/** the row of a domain of the account */
	function ownDomain($name, $domain)
	{
		$this->target($name);

		foreach ($this->domainRows($name) as $r) {
			if ($r['nname'] === $domain) {
				return $r;
			}
		}

		throw new KnApiError(404, 'domain_not_found', 'The account has no such domain');
	}

	function webOf($domain)
	{
		$o = new Domain(null, 'localhost', $domain);
		$o->get();

		return $o->getObject('web');
	}

	/** the value of the panel for a PHP version, for this site */
	function phpFor($web, $v)
	{
		if (!KnPhp::selectable($web)) {
			throw new KnApiError(409, 'php_not_selectable', 'The web server uses one PHP version for all sites (PHP type without PHP-FPM)');
		}

		return self::php($v, $web->syncserver);
	}

	function freeDomain($domain)
	{
		self::checkDomain($domain);

		if (self::rows('select nname from domain where nname = ' . self::str($domain))) {
			throw new KnApiError(409, 'domain_taken', 'This domain is already on the server');
		}
	}

	function domains($name)
	{
		$this->target($name);
		$this->send(200, array('data' => array_map(array('KnApiV1', 'domainData'), $this->domainRows($name))));
	}

	function addDomain($name)
	{
		$d = $this->body(array('domain' => 'string', 'dns_template' => 'string', 'docroot' => 'string', 'php' => 'string'), array('domain'));
		$this->target($name);
		$this->freeDomain($d['domain']);

		$p = array('class' => 'domain', 'name' => $d['domain'], 'parent-class' => 'client', 'parent-name' => $name,
			'v-dnstemplate_name' => $this->dnsTemplate(isset($d['dns_template']) ? $d['dns_template'] : ''));

		if (isset($d['docroot'])) {
			validate_docroot($d['docroot']);
			$p['v-docroot'] = $d['docroot'];
		}

		if (isset($d['php'])) {
			self::php($d['php']);
		}

		__cmd_desc_add($p);

		if (isset($d['php'])) {
			$web = $this->webOf($d['domain']);
			KnPhp::set($web, $this->phpFor($web, $d['php']));
		}

		$this->send(201, array('data' => self::domainData($this->ownDomain($name, $d['domain']))));
	}

	function domain($name, $domain)
	{
		$this->send(200, array('data' => self::domainData($this->ownDomain($name, $domain))));
	}

	function changeDomain($name, $domain)
	{
		$d = $this->body(array('php' => 'string', 'https_redirect' => 'boolean'));
		self::need(count($d) > 0, 'missing_field', 'Send at least one of: php, https_redirect');
		$this->ownDomain($name, $domain);
		$web = $this->webOf($domain);

		// everything is checked before the first change
		$php = isset($d['php']) ? $this->phpFor($web, $d['php']) : null;

		if (!empty($d['https_redirect'])) {
			$this->redirectable($web, $domain);
		}

		if ($php !== null) {
			KnPhp::set($web, $php);
		}

		if (isset($d['https_redirect'])) {
			KnSsl::setRedirect($web, $d['https_redirect']);
		}

		$this->domain($name, $domain);
	}

	/** without a good certificate the redirect would send every visitor to a warning of the browser */
	function redirectable($web, $domain)
	{
		if (!KnSsl::canRedirect($web)) {
			throw new KnApiError(409, 'redirect_not_available', 'Lighttpd has no redirect from http to https');
		}

		$cert = KnSsl::certificate($domain);

		if ((!$cert || !$cert['valid']) && !KnWild::choose($domain)) {
			throw new KnApiError(409, 'certificate_needed', 'The domain has no valid certificate; ask for one first (POST .../ssl)');
		}
	}

	function deleteDomain($name, $domain)
	{
		$this->ownDomain($name, $domain);
		__cmd_desc_delete(array('class' => 'domain', 'name' => $domain));
		$this->send(204, null);
	}

	// --------------------------------------------------------------------- certificates

	function sendSsl($name, $domain, $status = 200)
	{
		$r = KnSsl::request($domain, $name);

		$this->send($status, array('data' => array(
			'certificate' => KnSsl::certificate($domain),
			'wildcard' => ($w = KnWild::choose($domain)) ? '*.' . substr($w, strlen(KnWild::PRE)) : null,
			'request' => $r ? array('state' => $r['state'], 'names' => $r['names'],
				'started' => gmdate('Y-m-d\TH:i:s\Z', $r['started']), 'error' => $r['error']) : null,
		)));
	}

	function ssl($name, $domain)
	{
		$this->ownDomain($name, $domain);
		$this->sendSsl($name, $domain);
	}

	/** Let's Encrypt needs up to a few minutes: the answer is 202 and GET tells how it went */
	function requestSsl($name, $domain)
	{
		$d = $this->body(array('names' => 'array', 'force' => 'boolean'));
		$this->ownDomain($name, $domain);
		$names = null;

		if (!empty($d['names'])) {
			self::need(array_is_list($d['names']) && !array_filter($d['names'], function ($n) { return !is_string($n); }),
				'invalid_field', 'names must be a list of host names');

			try {
				$names = sslcert::certNames($domain, $d['names']);
			} catch (lxException $e) {
				throw new KnApiError(422, 'invalid_name', "Not a name of a domain of this account: {$e->value}");
			}
		}

		if (($this->webOf($domain)->syncserver !== 'localhost') || !is_file(KnSsl::ACME)) {
			throw new KnApiError(409, 'ssl_not_available', "This server cannot ask for certificates: the site is on a slave server, "
				. "or acme.sh is missing (sh /script/acme.sh-installer)");
		}

		$r = KnSsl::request($domain, $name);

		if ($r && ($r['state'] === 'issuing')) {
			$this->sendSsl($name, $domain, 202);

			return;
		}

		$cert = KnSsl::certificate($domain);

		if ($cert && $cert['valid'] && empty($d['force'])) {
			if ($cert['type'] !== 'letsencrypt') {
				throw new KnApiError(409, 'has_certificate', "The domain has a certificate that is not from here ({$cert['type']}); send \"force\": true to replace it");
			}

			if (KnSsl::enough($cert, $names)) {
				$this->sendSsl($name, $domain);

				return;
			}
		}

		if (!KnSsl::start($domain, $name, $names)) {
			throw new KnApiError(500, 'internal_error', 'The request could not be saved');
		}

		$this->sendSsl($name, $domain, 202);
	}

	function deleteSsl($name, $domain)
	{
		$this->ownDomain($name, $domain);
		$r = KnSsl::request($domain, $name);

		if ($r && ($r['state'] === 'issuing')) {
			throw new KnApiError(409, 'ssl_request_running', 'A certificate is being issued for this domain; wait for it to end');
		}

		if (!KnSsl::certificate($domain)) {
			throw new KnApiError(404, 'no_certificate', 'The domain has no certificate');
		}

		$cert = $this->webOf($domain)->getFromList('sslcert', $domain);
		$cert->delete();
		$cert->was();
		$this->send(204, null);
	}
}
