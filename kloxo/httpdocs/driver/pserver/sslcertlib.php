<?php

class Certificate_b extends LxaClass
{
	static $__desc_private_key = array("", "", "private_key");
	static $__desc_certificate = array("", "", "certificate");
	static $__desc_ca_certificate = array("", "", "ca_certificates");
}

class Ssl_data_b extends LxaClass
{
	static $__desc_countryName_r = array("", "", "countryname");
	static $__desc_stateOrProvinceName_r = array("", "", "state");
	static $__desc_localityName_r = array("", "", "city");
	static $__desc_organizationName_r = array("", "", "organization");
	static $__desc_organizationalUnitName_r = array("", "", "department_name");
	static $__desc_commonName_r = array("n", "", "common_name");
	static $__desc_emailAddress_r = array("n", "", "email_address");
	static $__desc_subjectAltName_r = array("n", "", "subject_alt_name");
	static $__desc_key_bits_r = array("", "", "ssl_key_bits");
}

class SslCert extends Lxdb
{
	static $__table = 'sslcert';

	static $__desc = array("", "", "ssl_certificate");

	static $__desc_nname = array("n", "", "ssl_certificate_name", URL_SHOW);
	static $__desc_certname = array("n", "", "ssl_certificate_name", URL_SHOW);
	static $__desc_add_type = array("n", "", "ssl_add_type", URL_SHOW);
	static $__desc_parent_domain = array("n", "", "parent_domain", URL_SHOW);
	static $__desc_syncserver = array("", "", "");
	static $__desc_slave_id = array("", "", "slave_ID");
	static $__desc_text_csr_content = array("t", "", "CSR");
	static $__desc_text_key_content = array("t", "", "Key");
	static $__desc_text_crt_content = array("t", "", "Certificate");
	static $__desc_text_ca_content = array("t", "", "CACert");
	static $__desc_ssl_key_file_f = array("n:F", "", "key_file");
	static $__desc_ssl_crt_file_f = array("n:F", "", "certificate_file");
	static $__desc_ssl_ca_file_f = array("F", "", "certificate_CA_file");
//	static $__desc_ssl_ca_file_f =  array("F", "",  "authority_file");
	static $__desc_upload = array("", "", "data");
	static $__desc_username = array("", "", "user_name");

	static $__desc_ssl_action = array("", "", "ssl_action");
	static $__desc_upload_v_file = array("", "", "ssl_file");
	static $__desc_upload_v_text = array("", "", "ssl_text");
	static $__desc_upload_v_letsencrypt = array("", "", "ssl_letsencrypt");
//	static $__desc_upload_v_startapi = array("", "", "ssl_startapi");
	static $__desc_upload_v_link = array("", "", "ssl_link");

	static $__desc_warning = array("", "", "ssl_warning");


	static $__acdesc_update_update = array("", "", "certificate_info");
	static $__acdesc_update_ssl_kloxo = array("", "", "set_ssl_for_kloxo");
	static $__acdesc_update_ssl_hypervm = array("", "", "set_ssl_for_hypervm");

	function updateform($subaction, $param)
	{
		$parent = $this->getParentO();

		if (csa($subaction, "ssl_")) {
			$this->slave_id = "localhost";
			$vlist['slave_id'] = array('s', get_all_pserver());

			return $vlist;
		}

		$vlist['nname'] = $this->certname;

		$this->convertToUnmodifiable($vlist);

		if ($this->add_type !== 'link') {
			$string = $this->getCRTParse();

			$vlist['upload'] = array('M', $string);
		}

		$vlist['username'] = array("s", $this->getUserList());

		if ($parent->getClass() === 'web') {
			$this->setDefaultValue('username', $parent->getParentO()->__parent_o->nname);
		} else {
			$this->setDefaultValue('username', $parent->nname);
		}

		if ($parent->getClass() === 'web') {
		//	if ($this->isOn('upload_status')) {
			if (($this->add_type === 'text') || ($this->add_type === 'file')
					|| ($this->add_type === 'on')) {
			} elseif (($this->add_type === 'letsencrypt') || ($this->add_type === 'startapi')) {
				$vlist['ssl_data_b_s_key_bits_r'] = array("s", array("2048", "4096", "ec-256", "ec-384"));
				$vlist["ssl_data_b_s_subjectAltName_r"] = array("t", null);
			} elseif ($this->add_type === 'link') {
				$ssllist = self::getSSLParentList($param['nname']);
				$vlist['parent_domain'] = array("s", $ssllist);
			}
		} else {
			$vlist['ssl_data_b_s_key_bits_r'] = array("s", array("2048", "4096"));

			$vlist["ssl_data_b_s_commonName_r"] = null;

			$temp = self::getCountryList();
			$vlist["ssl_data_b_s_countryName_r"] = array("s", $temp);

			$vlist["ssl_data_b_s_stateOrProvinceName_r"] = null;
			$vlist["ssl_data_b_s_localityName_r"] = null;
			$vlist["ssl_data_b_s_organizationName_r"] = null;
			$vlist["ssl_data_b_s_organizationalUnitName_r"] = null;
			$vlist["ssl_data_b_s_emailAddress_r"] = null;
		//	$vlist["ssl_data_b_s_subjectAltName_r"] = null;
		}

		if ($this->add_type !== 'link') {
			if (($this->add_type === 'text') || ($this->add_type === 'file')
				|| ($this->add_type === 'on')) {
				$vlist['text_key_content'] = null;
				$vlist['text_crt_content'] = null;
				$vlist['text_ca_content'] = null;
			} else {
				$x['text_key_content'] = null;
				$x['text_crt_content'] = null;

				if ($this->add_type === 'self') {
					$x['text_csr_content'] = null;
				} else {
					$x['text_ca_content'] = null;
				}

				$this->convertToUnmodifiable($x);

				$vlist['text_key_content'] = $x['text_key_content'];
				$vlist['text_crt_content'] = $x['text_crt_content'];

				if ($this->add_type === 'self') {
					$vlist['text_csr_content'] = $x['text_csr_content'];
				} else {
					$vlist['text_ca_content'] = $x['text_ca_content'];
				}
			}
		}

		// MR -- disable it for enable 'update' button

		$vlist['__v_button'] = array();

		return $vlist;
	}

	function getUserList()
	{
		$clist = rl_exec_get('localhost', 'localhost', 'getAllClientList', array($this->main->__syncserver));

		$users = array();

		foreach ($clist as &$n) {
			$userinfo = posix_getpwnam($n);
			$fpmport = (50000 + $userinfo['uid']);

			if ($fpmport === 50000) { continue; }

			$users[] = $n;
		}

		return $users;
	}

	function getCRTParse()
	{
		$res = openssl_x509_read($this->text_crt_content);
		$ar = openssl_x509_parse($res);

		$validfrom = date('Y-m-d', $ar['validFrom_time_t']);
		$validto = date('Y-m-d', $ar['validTo_time_t']);

		$san = $ar['extensions']['subjectAltName'];

		if (!isset($san)) {
			$san = '-';
		} else {
			$san = str_replace("DNS:", "", $san);
		}

		$issuer = $ar['issuer']['CN'];

		if (!isset($issuer)) {
			$issuer = "-";
		}
	
		$string = "- Common Name: {$ar['subject']['CN']}\n" .
			"- Subject Alt Name: {$san}\n" .
			"- Issuer: {$issuer}\n" .
			"- Valid: {$validfrom} - {$validto}";

		return $string;
	}

	static function checkAndThrow($publickey, $privatekey, $throwname = null)
	{
		global $gbl, $sgbl, $login, $ghtml;

		if (!self::checkKeyCert($publickey, $privatekey)) {
			if ($gbl->__restore_flag) {
				log_log("restore", "certificate_key_file_corrupted");
			} else {
				throw new lxException($login->getThrow("certificate_key_file_corrupted"), '', $throwname);
			}
		}
	}

	static function checkKeyCert($public_key, $privatekey)
	{
		$pubkey_res = openssl_get_publickey($public_key);

		$s = "mystring";
		$priv_key_res = openssl_get_privatekey($privatekey, "");
		openssl_private_encrypt($s, $encrypted_string, $priv_key_res);
		openssl_public_decrypt($encrypted_string, $decrypted_string, $public_key);

		return ($decrypted_string === $s);
	}

	static function createListNlist($parent, $view)
	{
		$nlist['username'] = '15%';
		$nlist['nname'] = '40%';
		$nlist['add_type'] = '15%';
		$nlist['parent_domain'] = '15%';
		$nlist['syncserver'] = '15%';

		return $nlist;
	}

	function createShowUpdateform()
	{
		$uflist['update'] = null;

		return $uflist;
	}

	static function createListAlist($parent, $class)
	{
		$alist[] = "a=list&c=$class";

		if ($parent->getClass() === 'web') {
			$alist[] = "a=addform&c=$class&dta[var]=upload&dta[val]=file";
			$alist[] = "a=addform&c=$class&dta[var]=upload&dta[val]=text";
			$alist[] = "a=addform&c=$class&dta[var]=upload&dta[val]=letsencrypt";
		//	$alist[] = "a=addform&c=$class&dta[var]=upload&dta[val]=startapi";
			$alist[] = "a=addform&c=$class&dta[var]=upload&dta[val]=link";
		} else {
			$alist[] = "a=addform&c=$class";
		}

		return $alist;
	}

	function createShowPropertyList(&$alist)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$prgm = $sgbl->__var_program_name;

		$alist['property'][] = 'a=show';

		if ($login->isAdmin()) {
			$alist['property'][] = "a=updateform&sa=ssl_$prgm";
		}
	}

	function updateSetProgramSSL($param)
	{
		global $login;

		$contentscrt = $this->text_crt_content;
		$contentskey = $this->text_key_content;
		$contentsca = trim($this->text_ca_content);

		if (!$contentscrt || !$contentskey) {
			throw new lxException($login->getThrow("certificate_key_file_empty"));
		}

		self::checkAndThrow($contentscrt, $contentskey, null);

		// MR -- make the same as program.pem; like inside lighttpd.conf example inside
		$contentspem = "$contentskey\n$contentscrt";

		rl_exec_get(null, $param['slave_id'], array("sslcert", "setProgramSsl"),
			array($contentspem, $contentsca, $contentscrt, $contentskey));
	}

	static function setProgramSsl($contentspem, $contentsca, $contentscrt, $contentskey)
	{
		$list = array('key' => $contentskey, 'crt' => $contentscrt, 'pem' => $contentspem, 'ca' => $contentsca);

		foreach ($list as $k => $v) {
			if ($v) {
				lfile_put_contents("../etc/program.{$k}", $v);
				lxfile_unix_chown("../etc/program.{$k}", "lxlabs:lxlabs");
			}
		}
	}

	function updatessl_hypervm($param)
	{
		self::onlyAdmin();
		$this->updateSetProgramSSL($param);
	}

	function updatessl_kloxo($param)
	{
		global $login, $sgbl;

		self::onlyAdmin();

		$parent = $this->getParentO();

		if ($parent->getClass() === 'web') {
			$spath = "/home/kloxo/ssl";
			$tpath = $sgbl->__path_program_etc;
			$dom = $this->nname;

			$list = array('key', 'crt', 'ca', 'pem');
			
			foreach ($list as $k => $v) {
				if (file_exists("{$spath}/{$dom}.{$v}")) {
					exec("ln -sf {$spath}/{$dom}.{$v} {$tpath}/program.{$v}");
				}
			}

			// MR -- make qmail using the same ssl

			$mpath = "/var/qmail/control";

			// MR -- symlink may trouble for qmail and then change to copy
			if (!is_link("{$mpath}/servercert.pem")) {
				if (file_exists("{$mpath}/servercert.pem")) {
					exec("'mv' -f {$mpath}/servercert.pem {$mpath}/servercert.pem.old");
				}
			//	exec("'ln' -sf {$tpath}/program.pem {$mpath}/servercert.pem");
				exec("'cp' -f {$tpath}/program.pem {$mpath}/servercert.pem");
			} else {
				exec("'cp' -f {$tpath}/program.pem {$mpath}/servercert.pem; ".
					"chown -f root:qmail {$mpath}/servercert.pem");
			}

			// MR -- make pure-ftp using the same ssl

			$ppath = "/etc/pki/pure-ftpd";

			if (!is_link("{$ppath}/pure-ftpd.pem")) {
				if (file_exists("{$ppath}/pure-ftpd.pem")) {
					exec("'mv' -f {$ppath}/pure-ftpd.pem {$ppath}/pure-ftpd.pem.old");
				}
				exec("'ln' -sf {$tpath}/program.pem {$ppath}/pure-ftpd.pem");
			}
		} else {
			$this->updateSetProgramSSL($param);
		}
	}

	function deleteSpecific()
	{
		global $gbl;

		$parent = $this->getParentO();

		if ($parent->getClass() === 'web') {
			$name = $parent->nname;
			$user = $parent->customer_name;

		//	$path = "/home/{$user}/ssl";
		//	$path = "/home/kloxo/client/{$user}/ssl";
			$spath = "/home/kloxo/ssl";

			$acpath = "/root/.acme.sh";
			$lepath = "/etc/letsencrypt";
			$stpath = "/root/.startapi.sh";
			
			// JP -- big error here where $name had wildcard after it causing matching and deleting of similar domain names
			exec("'rm' -rf {$acpath}/{$name} {$acpath}/{$name}_ecc");
			exec("'rm' -rf {$lepath}/live/{$name} {$lepath}/archive/{$name} {$lepath}/renewal/{$name}");

			KnSsl::withdraw($name);

			// one by one: {a,b} of bash means nothing to the sh of Ubuntu
			foreach (array('.ca', '.crt', '.csr', '.key', '.pem', '_acme.sh') as $k) {
				@unlink("{$spath}/{$name}{$k}");
			}

			KnSsl::forget($name);
			exec("'rm' -rf {$stpath}/{$name}");

			// a customized template that does not know about withdraw()
			foreach ((array)glob("/opt/configs/*/conf/domains/{$name}.conf") as $f) {
				if (strpos((string)@file_get_contents($f), "{$spath}/{$name}.") !== false) {
					lxshell_return("sh", "/script/fixweb", "--domain={$name}");
					break;
				}
			}

			createRestartFile("reload-web");

			// mail.<domain> back to the certificate of the server
			KnMail::scheduleRebuild();
		}
	}

	static function add($parent, $class, $param)
	{
		global $login;

		foreach ($param as $k => $v) {
			if (strtoupper(trim($v)) === 'N/A') {
			//	$param[$k] = '.';
			}
		}

		if ($parent->getClass() === 'web') {
			$param['nname'] = $parent->nname;
		}

		if (isset($param['upload'])) {
			if ($param['upload'] === 'file') {
				$param['add_type'] = 'file';

				$key_file = $_FILES['ssl_key_file_f']['tmp_name'];
				$crt_file = $_FILES['ssl_crt_file_f']['tmp_name'];
				$ca_file = $_FILES['ssl_ca_file_f']['tmp_name'];

				if (!$key_file || !$crt_file) {
					throw new lxException($login->getThrow("key_crt_files_needed"));
				}

				$param['text_key_content'] = lfile_get_contents($key_file);
				$param['text_crt_content'] = lfile_get_contents($crt_file);

				if ($ca_file && lxfile_exists($ca_file)) {
					$param['text_ca_content'] = lfile_get_contents($ca_file);
				}
			} elseif ($param['upload'] === 'text') {
				$param['add_type'] = 'text';

				self::checkAndThrow($param['text_crt_content'], $param['text_key_content']);
			} elseif ($param['upload'] === 'letsencrypt') {
				$param['add_type'] = 'letsencrypt';

				$param['ssl_data_b_s_subjectAltName_r'] = replace_to_space($param['ssl_data_b_s_subjectAltName_r']);
			} elseif ($param['upload'] === 'startapi') {
				$param['add_type'] = 'startapi';

				$param['ssl_data_b_s_subjectAltName_r'] = replace_to_space($param['ssl_data_b_s_subjectAltName_r']);
			} elseif ($param['upload'] === 'link') {
				$param['add_type'] = 'link';
			}
		} else {
			$param['add_type'] = 'self';

			$param['ssl_data_b_s_commonName_r'] = replace_to_space($param['ssl_data_b_s_commonName_r']);
		}

		$param['certname'] = $param['nname'];

		return $param;
	}

	function postAdd()
	{
		switch ($this->add_type) {
			case 'self':
				$this->createSelfCertificate();
				break;
			case 'letsencrypt':
				$this->createLetsencrypt();
				break;
		//	case 'startapi':
		//		$this->createStartapi();
		//		break;
			case 'link':
				$this->createLink();
				break;
			default:
				$parent = $this->getParentO();

				if ($parent->getClass() === 'web') {
					$this->createDomainSSL();
				}
		}

		// the certificate for mail.<domain> too (Postfix / Dovecot SNI)
		KnMail::scheduleRebuild();
	}

	/** the certificate of the panel is a matter of the administrator */
	static function onlyAdmin()
	{
		global $login;

		if (!$login->isAdmin()) {
			throw new lxException($login->getThrow("only_admin_can_access"));
		}
	}

	// KloxoNext - the values below reach a script that runs as root and come from the
	// forms of the clients and from the API: only what is checked here gets there

	const KEY_BITS = array('2048', '4096', 'ec-256', 'ec-384');

	/**
	 * The names of a certificate for $domain, that one first (it is also the name of the files).
	 * The challenges of all sites are answered from one folder, so a name must belong to
	 * the account of the domain: nobody gets a certificate for the site of somebody else.
	 */
	static function certNames($domain, $names)
	{
		global $login;

		$sq = new Sqlite(null, 'domain');
		$owner = array();

		foreach ((array)$sq->getTable(array('nname', 'parent_clname')) as $r) {
			$owner[strtolower($r['nname'])] = $r['parent_clname'];
		}

		$sq = new Sqlite(null, 'addondomain');

		foreach ((array)$sq->getTable(array('nname', 'parent_clname')) as $r) {
			$to = strtolower(preg_replace('/^domain-/', '', (string)$r['parent_clname']));

			if (isset($owner[$to]) && !isset($owner[strtolower($r['nname'])])) {
				$owner[strtolower($r['nname'])] = $owner[$to];
			}
		}

		$domain = strtolower($domain);
		$out = array($domain);

		foreach ($names as $n) {
			$n = strtolower(trim((string)$n));

			if ($n === '') {
				continue;
			}

			// the closest domain of this server that the name is a part of
			for ($d = $n; ($d !== '') && !isset($owner[$d]); $d = (string)substr(strstr($d, '.'), 1));

			if ((strlen($n) > 253) || !preg_match('/^([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D', $n)
				|| ($d === '') || !isset($owner[$domain]) || ($owner[$d] !== $owner[$domain])) {
				throw new lxException($login->getThrow("ssl_name_not_allowed"), '', $n);
			}

			$out[] = $n;
		}

		$out = array_values(array_unique($out));

		if (count($out) > 100) {
			throw new lxException($login->getThrow("ssl_name_not_allowed"), '', '> 100');
		}

		return $out;
	}

	/** the fields of a certificate request, checked; an empty one is 'N/A', as in the templates */
	static function certFields($in)
	{
		global $login;

		foreach ($in as $k => $v) {
			$v = trim((string)$v);
			$v = ($v === '') ? 'N/A' : $v;

			if ($v !== 'N/A') {
				if ($k === 'key_bits') {
					$ok = in_array($v, self::KEY_BITS, true);
				} elseif ($k === 'emailAddress') {
					$ok = preg_match('/^[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+$/D', $v);
				} else {
					$ok = preg_match('/^[\p{L}\p{N}*][\p{L}\p{N} .,:@*_()&+-]{0,200}$/Du', $v);
				}

				if (!$ok) {
					throw new lxException($login->getThrow("ssl_field_not_valid"), $k, $k);
				}
			}

			$in[$k] = $v;
		}

		if (!isset($in['key_bits']) || ($in['key_bits'] === 'N/A')) {
			$in['key_bits'] = '2048';
		}

		return $in;
	}

	/** the reason in the log of acme.sh, as plain text: a part of it comes from other servers */
	static function acmeError($log)
	{
		$out = array();

		// what the certificate authority says itself
		if (preg_match_all('/"detail":\s*"((?:[^"\\\\]|\\\\.)+)"/', $log, $m)) {
			$log = 'error: ' . implode("\nerror: ", array_reverse($m[1]));
		}

		foreach (explode("\n", $log) as $l) {
			$l = preg_replace('/\e\[[0-9;]*m|^\[[^\]]*\]\s*/', '', $l);

			if (preg_match('/error|invalid|fail|refused|denied|limit|not /i', $l) && !preg_match('/--debug|acme\.sh\/wiki/', $l)) {
				$out[] = substr(trim(preg_replace('/[^A-Za-z0-9 .,:;_\/()-]+/', ' ', $l)), 0, 250);
			}
		}

		return $out ? ' - ' . implode(' - ', array_slice(array_values(array_unique($out)), 0, 2)) : '';
	}

	/** where acme.sh keeps the certificate of a domain: elliptic curve keys have a folder of their own */
	static function acmeDir($domain, $bits)
	{
		return "/root/.acme.sh/{$domain}" . ((strpos((string)$bits, 'ec-') === 0) ? '_ecc' : '');
	}

	/** a file of a certificate; the private key is for root only */
	static function saveFile($file, $content)
	{
		$tmp = "{$file}.new";
		@unlink($tmp);
		$old = umask(preg_match('/\.(key|pem)$/', $file) ? 0177 : 0133);
		$ok = (file_put_contents($tmp, $content) !== false) && rename($tmp, $file);
		umask($old);

		return $ok;
	}

	function createDomainSSL()
	{
		global $gbl, $login;

		$parent = $this->getParentO();
		$name = $parent->nname;
	//	$user = $parent->customer_name;

	//	$path = "/home/kloxo/client/{$user}/ssl";
		$path = "/home/kloxo/ssl";

		$contentscrt = $this->text_crt_content;
		$contentskey = $this->text_key_content;

		if (isset($this->text_csr_content)) {
			$contentscsr = $this->text_csr_content;
		}

		if (isset($this->text_ca_content)) {
			$contentsca = trim($this->text_ca_content);
		}

		if (!$contentscrt || !$contentskey) {
			throw new lxException($login->getThrow("certificate_key_file_empty"));
		}

		self::checkAndThrow($contentscrt, $contentskey, $name);

		$list = array('key' => $contentskey, 'crt' => $contentscrt, 'csr' => $contentscsr, 'ca' => $contentsca);

		foreach ($list as $k => $v) {
			if ($v) {
				self::saveFile("{$path}/{$name}.{$k}", $v);
			}
		}

		if (isset($this->text_ca_content)) {
			$contentspem = "{$contentskey}\n{$contentscrt}\n{$contentsca}";
		} else {
			$contentspem = "{$contentskey}\n{$contentscrt}";
		}

		self::saveFile("{$path}/{$name}.pem", $contentspem);

		exec("sh /script/fixweb --domain={$name}");
	//	createRestartFile($gbl->getSyncClass(null, $this->syncserver, 'web'));
		createRestartFile("reload-web");
	}

	function isSelect()
	{
		return true;

	//	$db = new Sqlite($this->__masterserver, "sslipaddress");
	//	$res = $db->getRowsWhere("sslcert = '$this->certname'", array('nname'));

	//	return ($res ? false : true);
	}

	static function addform($parent, $class, $typetd = null)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$d = $parent->nname;

		if ($parent->getClass() === 'web') {
			$nname = array('M', $d);
			$action = array("s", array("test", "add", "renew", "revoke"));
			$keybits = array("s", array("2048", "4096", "ec-256", "ec-384"));
			$warning = array('W', $login->getKeywordUc('startapi_warning'));

			$vlist['username'] = array("h", $parent->getParentO()->__parent_o->nname);

			if ($typetd['val'] === 'file') {
				$vlist['nname'] = $nname;
				$vlist['ssl_key_file_f'] = null;
				$vlist['ssl_crt_file_f'] = null;
				$vlist['ssl_ca_file_f'] = null;
				$sgbl->method = 'post';
			} else if ($typetd['val'] === 'text') {
				$vlist['nname'] = $nname;
				$vlist['text_key_content'] = null;
				$vlist['text_crt_content'] = null;
				$vlist['text_ca_content'] = null;
			} else if ($typetd['val'] === 'letsencrypt') {
				$vlist['nname'] = $nname;
			//	$vlist['ssl_action'] = $action;
				$vlist['ssl_data_b_s_key_bits_r'] = $keybits;

				$san = "{$d} www.{$d} cp.{$d} stats.{$d} webmail.{$d} mail.{$d}";

				// MR -- include parked domains
				foreach ((array)$parent->getParentO()->getList('addondomain') as $k => $v) {
					if ($v->ttype === 'parked') {
						$san .= " {$k} www.{$k} stats.{$k} cp.{$k} webmail.{$k} mail.{$k}";
					}
				}

				$vlist["ssl_data_b_s_subjectAltName_r"] = array('t', $san);
				$vlist["ssl_data_b_s_emailAddress_r"] = array("m", "admin@{$d}");
			/* MR -- disable StartAPI because stopped (https://www.startcomca.com/)
			} else if ($typetd['val'] === 'startapi') {
				$vlist['warning'] = $warning;
				$vlist['nname'] = $nname;
			//	$vlist['ssl_action'] = $action;;
				$vlist['ssl_data_b_s_key_bits_r'] = $keybits;
				$vlist["ssl_data_b_s_subjectAltName_r"] =
					array('t', "{$d} www.{$d} cp.{$d} stats.{$d} webmail.{$d} mail.{$d}");
			*/
			} else if ($typetd['val'] === 'link') {
				$vlist['nname'] = $nname;

				$ssllist = self::getSSLParentList($d);

				if ($ssllist[0] !== null) {
					$vlist['parent_domain'] = array("s", $ssllist);
				}
			}
		} else {
			$nname = null;
			$cname = null;
			$saname = null;
			$email = null;
			$vlist['username'] = array("h", $d);

			$vlist['nname'] = $nname;

			// MR -- add key_bits options
			$vlist['ssl_data_b_s_key_bits_r'] = array("s", array("2048", "4096"));

			$vlist["ssl_data_b_s_commonName_r"] = $cname;

		//	$vlist["ssl_data_b_s_subjectAltName_r"] = $saname;

			$temp = self::getCountryList();

			$vlist["ssl_data_b_s_countryName_r"] = array("s", $temp);
			$vlist["ssl_data_b_s_stateOrProvinceName_r"] = array("m", "N/A");
			$vlist["ssl_data_b_s_localityName_r"] = array("m", "N/A");
			$vlist["ssl_data_b_s_organizationName_r"] = array("m", "N/A");
			$vlist["ssl_data_b_s_organizationalUnitName_r"] = array("m", "N/A");
			$vlist["ssl_data_b_s_emailAddress_r"] = $email;
		}

		// MR -- TODO: link still disabled
	//	if ($typetd['val'] !== 'link') {
			$ret['action'] = 'add';
	//	}

		$ret['variable'] = $vlist;

		return $ret;
	}

	static function getSSLParentList($nname)
	{
		global $login;

		$filesearch = "/home/kloxo/ssl/*.ca";
	
		foreach (glob($filesearch, GLOB_MARK) as $filename) {
			if (!is_link($filename)) {
				$x = str_replace(".ca", "", basename($filename));

				if ($x !== $nname) {
					$ssllist[] = $x;
				} else {
					continue;
				}
			}
		}

		return $ssllist;
	}

	static function getCountryList()
	{
		include "lib/html/countrycode.inc";
		$a[] = "N/A";

		foreach ($gl_country_code as $key => $name) {
			$a[] = "$key:$name";
		}

		return $a;
	}

	function createSelfCertificate()
	{
		global $gbl, $sgbl, $login, $ghtml;

		foreach ($this->ssl_data_b as $key => $value) {
			if (!cse($key, "_r")) {
				continue;
			}

			$nk = strtil($key, "_r");
			$temp[$nk] = $value;
		}

		$parent = $this->getParentO();

		if ($parent->getClass() === 'web') {
			$name = $temp['name'] = $parent->nname;
			$user = $parent->customer_name;
		} else {
			$name = $temp['name'] = 'openssl';
		}

		foreach ($temp as $key => $t) {
			if ($key === "countryName") {
				$l = explode(":", $t);

				$val = $l[0];
			} else {
				if ($key === 'commonName') {
					$val = replace_to_space($t);
				} else {
					$val = $t;
				}
			}

			$input[$key] = $val;
		}

		$input = self::certFields($input);

		// MR -- disable because use ssl_data_b for key_bits
	//	$input['key_bits'] = $this->key_bits;

		if ($parent->getClass() === 'web') {
		//	$shpath = "/home/kloxo/client/{$user}/ssl";
			$shpath = "/home/kloxo/ssl";
		} else {
			$shpath = "/tmp";
		}

		$tplsource = getLinkCustomfile("/opt/configs/openssl/tpl", "openssl.sh.tpl");

		$tpltarget = "{$shpath}/{$name}_openssl.sh";

		$tpl = lfile_get_contents($tplsource);

		$tplparse = getParseInlinePhp($tpl, $input);

		if ($parent->getClass() === 'web') {
			if (!file_exists($shpath)) {
				mkdir($shpath);
			}
		}

		if ($tplparse) {
			lfile_put_contents($tpltarget, $tplparse);
		}

		exec("cd {$shpath}; sh {$name}_openssl.sh", $out, $ret);

		if ($ret !== 0) {
			throw new lxException($login->getThrow("create_certificate_failed"), '', $parent->nname);
		}

		$this->text_key_content = lfile_get_contents("{$shpath}/{$name}.key");
		$this->text_crt_content = lfile_get_contents("{$shpath}/{$name}.crt");
		$this->text_csr_content = lfile_get_contents("{$shpath}/{$name}.csr");

		if ($parent->getClass() === 'web') {
			$this->createDomainSSL();
		}
	}

	function createLetsencrypt()
	{
		global $gbl, $sgbl, $login, $ghtml;

		foreach ($this->ssl_data_b as $key => $value) {
			if (!cse($key, "_r")) {
				continue;
			}

			$nk = strtil($key, "_r");
			$temp[$nk] = $value;
		}

		$parent = $this->getParentO();
	//	$user = $parent->customer_name;

		$name = $temp['name'] = $parent->nname;

	//	$shpath = "/home/kloxo/client/{$user}/ssl";
		$shpath = "/home/kloxo/ssl";

		foreach ($temp as $key => $t) {
			if ($key === 'subjectAltName') {
				$val = replace_to_space($t);
			} else {
				$val = $t;
			}

			$input[$key] = $val;
		}

		$san = implode(' ', self::certNames($name, explode(' ', isset($input['subjectAltName']) ? $input['subjectAltName'] : '')));
		unset($input['subjectAltName']);
		$input = array('subjectAltName' => $san) + self::certFields($input + array('emailAddress' => ''));

		// MR -- disable because use ssl_data_b for key_bits
	//	$input['key_bits'] = $this->key_bits;

		// one request at a time: they share the log of acme.sh
		$lock = fopen('/var/run/kloxo-acme.lock', 'c');
		flock($lock, LOCK_EX);

		if (file_exists("/root/.acme.sh/acme.sh")) {
			$use_acmesh = true;
		} else {
			$use_acmesh = false;
		}

		if ($use_acmesh) {
			$tplsource = getLinkCustomfile("/opt/configs/acme.sh/tpl", "acme.sh.tpl");
			$tpltarget = "{$shpath}/{$name}_acme.sh";
		} else {
			$tplsource = getLinkCustomfile("/opt/configs/letsencrypt/tpl", "letsencrypt.sh.tpl");
			$tpltarget = "{$shpath}/{$name}_letsencrypt.sh";
		}

		$tpl = lfile_get_contents($tplsource);

		$tplparse = getParseInlinePhp($tpl, $input);

		if (!file_exists($shpath)) {
			mkdir($shpath);
		}

		if ($tplparse) {
			lfile_put_contents($tpltarget, $tplparse);
		}

		$log = '/var/log/acme.sh/acme.sh.log';
		clearstatcache();
		$from = $use_acmesh ? (int)@filesize($log) : 0;

		if ($use_acmesh) {
			exec("mkdir -p /var/log/acme.sh; cd {$shpath}; sh {$name}_acme.sh", $out, $ret);
		} else {
			exec("cd {$shpath}; sh {$name}_letsencrypt.sh", $out, $ret);
		}

		$why = ($use_acmesh && ($ret !== 0)) ? self::acmeError((string)@file_get_contents($log, false, null, $from)) : '';
		flock($lock, LOCK_UN);

		if ($ret !== 0) {
			throw new lxException($login->getThrow("create_certificate_failed"), '', $parent->nname . $why);
		}

		if ($use_acmesh) {
			$acpath = self::acmeDir($name, $input['key_bits']);

			$this->text_key_content = lfile_get_contents("{$acpath}/{$name}.key");
			$this->text_crt_content = lfile_get_contents("{$acpath}/{$name}.cer");
			$this->text_ca_content = lfile_get_contents("{$acpath}/ca.cer");
		} else {
			$lepath = "/etc/letsencrypt/live/{$name}";

			$this->text_key_content = lfile_get_contents("{$lepath}/privkey.pem");
			$this->text_crt_content = lfile_get_contents("{$lepath}/cert.pem");
			$this->text_ca_content = lfile_get_contents("{$lepath}/chain.pem");
		}

		if (!@openssl_x509_check_private_key((string)$this->text_crt_content, (string)$this->text_key_content)) {
			throw new lxException($login->getThrow("create_certificate_failed"), '', $parent->nname);
		}

		exec("sh /script/fixweb --domain={$name}");
	//	createRestartFile($gbl->getSyncClass(null, $this->syncserver, 'web'));
		createRestartFile("reload-web");
	}

	function createStartapi()
	{
		global $gbl, $sgbl, $login, $ghtml;

		foreach ($this->ssl_data_b as $key => $value) {
			if (!cse($key, "_r")) {
				continue;
			}

			$nk = strtil($key, "_r");
			$temp[$nk] = $value;
		}

		$parent = $this->getParentO();

		$name = $temp['name'] = $parent->nname;

		$shpath = "/home/kloxo/ssl";

		foreach ($temp as $key => $t) {
			if ($key === 'subjectAltName') {
				$val = replace_to_space($t);
			} else {
				$val = $t;
			}

			$input[$key] = $val;
		}

		$input['docroot'] = $parent->getFullDocRoot();

		$tplsource = getLinkCustomfile("/opt/configs/startapi.sh/tpl", "startapi.sh.tpl");
		$tpltarget = "{$shpath}/{$name}_startapi.sh";

		$tpl = lfile_get_contents($tplsource);

		$tplparse = getParseInlinePhp($tpl, $input);

		if (!file_exists($shpath)) {
			mkdir($shpath);
		}

		if ($tplparse) {
			lfile_put_contents($tpltarget, $tplparse);
		}

		exec("cd {$shpath}; sh {$name}_startapi.sh", $out, $ret);

		if ($ret !== 0) {
			throw new lxException($login->getThrow("create_certificate_failed"), '', $parent->nname);
		}

		$stpath = "/root/.startapi.sh/{$name}";

		$this->text_key_content = lfile_get_contents("{$stpath}/{$name}.key");
		$this->text_crt_content = lfile_get_contents("{$stpath}/{$name}.cer");
		$this->text_ca_content = lfile_get_contents("{$stpath}/ca.cer");

		exec("sh /script/fixweb --domain={$name}");
		createRestartFile("reload-web");
	}

	function createLink()
	{
		global $login;

		$parent = $this->getParentO();
	//	$user = $parent->customer_name;

		if (!preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/Di', (string)$this->parent_domain)) {
			throw new lxException($login->getThrow("ssl_name_not_allowed"), '', 'parent_domain');
		}

	//	$filesearch = "/home/kloxo/client/*/ssl/{$this->parent_domain}.ca";
		$filesearch = "/home/kloxo/ssl/{$this->parent_domain}.ca";
	
		foreach (glob($filesearch, GLOB_MARK) as $filename) {
			$sslparent = str_replace(".ca", "", $filename);
		}

	//	$targetpath = "/home/kloxo/client/{$user}/ssl";
		$targetpath = "/home/kloxo/ssl";

		if (!file_exists($targetpath)) {
			mkdir($targetpath);
		}

		$list = array('key', 'crt', 'ca', 'pem');

		foreach ($list as $k => $v) {
			if (file_exists("{$sslparent}.{$v}")) {
				exec("ln -sf {$sslparent}.{$v} {$targetpath}/{$parent->nname}.{$v}");
			}
		}
//update config files
		exec("sh /script/fixweb --domain={$parent->nname}");
		exec("sh /script/fixweb --domain={$this->parent_domain}");
	//	createRestartFile($gbl->getSyncClass(null, $this->syncserver, 'web'));
		createRestartFile("reload-web");
	}

	static function getSslCertnameFromIP($ipname)
	{
		return fix_nname_to_be_variable($ipname);
	}

	function isSync() { return false; }
}

class all_sslcert extends SslCert
{
	static $__desc = array("n", "",  "all_sslcert");
	static $__desc_parent_name_f =  array("n", "",  "owner");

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

