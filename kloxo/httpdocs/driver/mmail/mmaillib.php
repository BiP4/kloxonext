<?php

class Mmail extends Lxdb
{
	// Core
	static $__desc = array("", "", "mail_");

	//Data
	static $__desc_catchall = array("", "", "catchall_account");
//	static $__desc_autoresponder_num  	 = array("q", "",  "number_of_autoresponders");
	static $__desc_mx_f = array("n", "", "MX_record");
	static $__desc_syncserver = array("sd", "", "mail_server");
	static $__desc_maildisk_usage = array("q", "", "mail_disk_usage");
	static $__desc_mailaccount_num = array("q", "", "number_of_mail_account");
	static $__desc_nname = array("", "", "domain");
	static $__desc_password = array("", "", "");
	static $__desc_redirect_domain = array("", "", "Redirect_to_Mail_Domain");
	static $__desc_status = array("e", "", "s:status");
	static $__desc_mx_record = array("e", "", "mx_record");
	static $__desc_status_v_on = array("", "", "enabled");
	static $__desc_webmailprog = array("", "", "webmail_application");

	static $__desc_domainkey_f = array("", "", "domainkeys");
	static $__desc_enable_dkim_flag = array("f", "", "enable_DKIM");
	static $__desc_status_v_off = array("", "", "disabled");
	static $__desc_mailinglist_num = array("q", "", "number_of_mailing_lists");
	static $__desc_logo_manage_flag = array("q", "", "can_change_logo");
	static $__desc_remotelocalflag = array("", "", "mail_hosted_remotely");
	static $__desc_webmail_url = array("", "", "webmail_url");

	static $__desc_enable_spf_flag = array("f", "", "enable_SPF");
	static $__desc_spf_protocol = array("", "", "protocol_version_SPF");
	static $__desc_text_spf_include = array("t", "", "additional_include_SPF");
	static $__desc_text_spf_redirect = array("t", "", "additional_redirect_SPF");
	static $__desc_text_spf_domain = array("t", "", "additional_domain_SPF");
	static $__desc_enable_spf_autoip = array("f", "", "enable_autoip_SPF");
	static $__desc_text_spf_ip = array("t", "", "additional_ip_SPF");
	static $__desc_exclude_all = array("", "", "exclude_all_others_SPF");

	static $__desc_enable_dmarc_flag = array("f", "", "enable_DMARC");
	static $__desc_dmarc_protocol = array("", "", "protocol_version_DMARC");
	static $__desc_percentage_filtering = array("", "", "percentage_to_filtering_DMARC");
	static $__desc_receiver_policy = array("", "", "receiver_policy_DMARC");
	static $__desc_mail_feedback = array("", "", "mail_feedback_DMARC");

	// Objects
	static $__desc_spam_o = array("db", "", "");
	static $__desc_mailinglist_l = array("qdb", "", "");

	// Lists
	static $__desc_mailaccount_l = array("dqb", "", "");
	static $__desc_mailforward_l = array("db", "", "");
	static $__acdesc_update_spam = array("", "", "spam_config");
	static $__acdesc_update_remotelocalmail = array("", "", "remote_mail");
	static $__acdesc_graph_mailtraffic = array("", "", "mail_traffic");
	static $__acdesc_update_catchall = array("", "", "configure_catchall");
	static $__acdesc_update_editmx = array("", "", "edit_MX");
	static $__acdesc_update_authentication = array("", "", "email_auth");
	static $__acdesc_update_webmail_select = array("", "", "webmail_application");
	static $__acdesc_update_redirect_domain = array("", "", "Redirect Mail Domain");
	static $__acdesc_show = array("", "", "mail");

	// ------------------------------------------------------------ SPF

	/** 'ip4:... ip6:...' of the server: its public addresses (see KnMail::serverIps) */
	static function knSpfIps($domain)
	{
		$ips = KnMail::serverIps();
		$out = array();

		foreach ($ips['spf4'] as $ip) {
			$out[] = "ip4:{$ip}";
		}

		foreach ($ips['spf6'] as $ip) {
			$out[] = "ip6:{$ip}";
		}

		// no public address seen (a server behind NAT without a map): the panel's IP list
		if (!$out) {
			foreach ((array)Dnsbase::getIpaddressList($domain, true) as $ip) {
				$out[] = (strpos($ip, ':') !== false) ? "ip6:{$ip}" : "ip4:{$ip}";
			}
		}

		return $out;
	}

	/**
	 * The SPF record of a domain from its settings: $s is the Authentication form, or the
	 * stored fields of its mmail. 'Automatic IPs' (the default) lists every public address
	 * of the server, so mail sent from any of them (Postfix rotates them) passes SPF.
	 */
	static function knSpfRecord($s, $domain)
	{
		$v = function ($k, $def = '') use ($s) {
			return (isset($s[$k]) && ($s[$k] !== null) && ($s[$k] !== '')) ? trim((string)$s[$k]) : $def;
		};

		$lines = function ($k) use ($v) {
			return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $v($k)))));
		};

		$terms = array('a', 'mx');

		foreach ($lines('text_spf_domain') as $d) {
			$terms[] = "a:{$d}";
		}

		if ($v('enable_spf_autoip', 'on') !== 'off') {
			$terms = array_merge($terms, self::knSpfIps($domain));
		} else {
			foreach ($lines('text_spf_ip') as $ip) {
				$terms[] = ((strpos($ip, ':') !== false) ? 'ip6:' : 'ip4:') . $ip;
			}
		}

		foreach ($lines('text_spf_include') as $d) {
			$terms[] = "include:{$d}";
		}

		$terms[] = ($v('exclude_all', 'soft') === 'soft') ? '~all' : '-all';

		// a modifier, after the mechanisms (written 'redirect:' before: not valid SPF)
		$redirect = $lines('text_spf_redirect');

		if ($redirect) {
			$terms[] = "redirect={$redirect[0]}";
		}

		return 'v=' . $v('spf_protocol', 'spf1') . ' ' . implode(' ', array_unique($terms));
	}

	/**
	 * Brings the SPF record of a domain up to date with the server's addresses (after an IP
	 * was added or removed). Only domains whose SPF is on and lists the server's IPs
	 * automatically; a hand written SPF TXT record of the domain is never doubled.
	 * Returns true when the zone changed.
	 */
	static function knRefreshSpf($domain)
	{
		$mmail = $domain->getObject('mmail');
		$dns = $domain->getObject('dns');

		if (!is_object($mmail) || !is_object($dns) || !$mmail->isOn('enable_spf_flag')
			|| (isset($mmail->enable_spf_autoip) && ($mmail->enable_spf_autoip === 'off'))) {
			return false;
		}

		foreach ((array)$dns->dns_record_a as $k => $r) {
			if (($k !== 'txt__spf') && ($r->ttype === 'txt') && in_array($r->hostname, array('__base__', '', $domain->nname), true)
				&& (stripos(trim((string)$r->param, '" '), 'v=spf1') === 0)) {
				return false;
			}
		}

		$fields = array();

		foreach (array('enable_spf_autoip', 'text_spf_domain', 'text_spf_ip', 'text_spf_include', 'text_spf_redirect', 'exclude_all', 'spf_protocol') as $f) {
			$fields[$f] = isset($mmail->$f) ? $mmail->$f : null;
		}

		$rec = self::knSpfRecord($fields, $domain);
		$cur = isset($dns->dns_record_a['txt__spf']) ? (string)$dns->dns_record_a['txt__spf']->param : null;

		if ($cur === $rec) {
			return false;
		}

		$nrc = new dns_record_a(null, null, 'txt__spf');
		$nrc->ttype = 'txt';
		$nrc->hostname = '__base__';
		$nrc->param = $rec;
		$dns->dns_record_a['txt__spf'] = $nrc;

		$dns->setUpdateSubaction('domain');
		$dns->was();

		return true;
	}

	// KloxoNext - DKIM signing of the domain: its own choice ('on' / 'off'), otherwise the
	// server mail setting 'domain key'
	static function knDkimOn($mmail)
	{
		$v = (is_object($mmail) && isset($mmail->enable_dkim_flag)) ? $mmail->enable_dkim_flag : '';

		if (($v === 'on') || ($v === 'off')) {
			return ($v === 'on');
		}

		$server = (is_object($mmail) && $mmail->syncserver) ? $mmail->syncserver : 'localhost';

		return isOn(db_get_value('servermail', $server, 'domainkey_flag'));
	}

	function createExtraVariables()
	{
		if ($this->ttype === 'forward') {
			return;
		}

		$this->__var_addonlist = $this->getParentO()->getList('addondomain');

		$spam = $this->getObject('spam');
		$this->__var_spam_status = $spam->status;
		$master = null;

		if ($this->dbaction === 'add' || $this->dbaction === 'syncadd') {
			try {
				$master = $this->getFromList('mailaccount', "postmaster@$this->nname");
			} catch (exception $e) {
			//	$this->__var_password = "hello";
				$this->__var_password = randomString(8);
			}
			if ($master) {
				$this->__var_password = $master->realpass;
			}
		}

		if (!$this->systemuser) {
			$dom = $this->getParentO();
			$web = $dom->getObject('web');
			$this->systemuser = $web->username;
		}

		if (cse($this->subaction, 'backup')) {
			$this->createMailaccountList();
		}
	}

	function createGraphList()
	{
		$alist[] = "a=graph&sa=mailtraffic";

		return $alist;
	}

	function inheritSynserverFromParent()
	{
		return false;
	}

	function extraBackup()
	{
		return true;
	}

	function createMailaccountList()
	{
		$mlist = $this->getList('mailaccount');
		$nmlist = get_namelist_from_objectlist($mlist);

		foreach ($nmlist as &$__nm) {
			$tmp = explode("@", $__nm);
			$__nm = $tmp[0];
		}

		$this->__var_accountlist = $nmlist;
	}

	function mailtemplateUpdate($result)
	{
		$this->quota = $result['quota'];
		$this->maxpopaccounts = $result['maxpopaccounts'];
		$this->dbaction = "update";
	}

	function isBounce($var)
	{
		return (strtolower($this->$var) === '--bounce--');
	}

	function createShowClist($subaction)
	{
		if ($this->ttype === 'forward') {
		//	return null;
		}

		if ($this->remotelocalflag === 'remote') {
		//	return null;
		}

		return null;

	//	$clist['mailaccount'] = null;

	//	return $clist;
	}


	function createShowRlist($subaction)
	{
		return null;

	//	$rlist['priv'] = null;
	//	return $rlist;

	}

	static function createListIlist()
	{
		$ilist["nname"] = "80%";
		$ilist["quota"] = "20%";

		return $ilist;
	}

	function getSpecialParentClass()
	{
		return 'domain';
	}

	function getQuotamail_usage()
	{
		return null;
	}

	function getShowInfo()
	{
		return "Catchall: $this->catchall;";
	}

	function toggleforwardStatus($forward_status = NULL)
	{
		if ($forward_status) {
			$this->forward_status = $forward_status;
		} else {
			$this->forward_status = ($this->forward_status === "on") ? "off" : "on";
		}

		$this->dbaction = "update";
		$this->subaction = "toggle_status";
	}

	function makeDnsChanges($newserver)
	{
		$ip = getOneIPForServer($newserver);
		$dns = $this->getParentO()->getObject('dns');

		$dns->dns_record_a['a_mail']->param = $ip;
		$dns->setUpdateSubaction('subdomain');
		$dns->was();
		$domain = $this->getParentO();

		$var = "mmailpserver";
		$domain->$var = $newserver;
		$domain->setUpdateSubaction();
		$domain->write();
	}

	function updateEditMX($param)
	{
		$dns = $this->getParentO()->getObject('dns');
		$rec = $dns->dns_record_a;

		if (!isset($rec['mx_10'])) {
			$mxrec = new dns_record_a(null, null, 'mx_10');
			$mxrec->hostname = $this->nname;
			$mxrec->ttype = 'mx';
			$mxrec->priority = '10';
		} else {
			$mxrec = $rec['mx_10'];
		}

		$mxrec->param = $param['mx_f'];
		$dns->dns_record_a['mx_10'] = $mxrec;
		$dns->setUpdateSubaction('full_update');

		// MR -- must be return null
		return null;
	}

	function updateRedirect_Domain($param)
	{
		if ($this->ttype !== 'forward') {
			$this->ttype = 'forward';
		}

		return $param;
	}

	function updateauthentication($param)
	{
		$dns = $this->getParentO()->getObject('dns');
	//	$rec = $dns->dns_record_a;

		// MR -- must be unset to make no double spf 'txt record'
		$nn = "txt__base";
		unset($dns->dns_record_a[$nn]);


		$this->__t_spf_f = $param['enable_spf_flag'];

		$nn = "txt__spf";

		if ($this->isOn('__t_spf_f')) {
			$nrc = new dns_record_a(null, null, $nn);
			$nrc->ttype = "txt";
			$nrc->hostname = "__base__";
			$nrc->param = self::knSpfRecord($param, $this->getParentO());
			$dns->dns_record_a[$nn] = $nrc;
		} else {
			unset($dns->dns_record_a[$nn]);
		}

		$this->__t_dmarc_f = $param['enable_dmarc_flag'];

		$nn = "txt__dmarc";

		$dmarcproto = trim($param['dmarc_protocol']);
		$dmarcpct = trim($param['percentage_filtering']);
		$dmarcp = trim($param['receiver_policy']);
		$dmarcrua = trim($param['mail_feedback']);

		if ($this->isOn('__t_dmarc_f')) {
			$nrc = new dns_record_a(null, null, $nn);
			$nrc->ttype = "txt";
			$nrc->hostname = "_dmarc";
			$nrc->param = "v={$dmarcproto}; p={$dmarcp}; pct={$dmarcpct}; rua=mailto:{$dmarcrua}";
			$dns->dns_record_a[$nn] = $nrc;
		} else {
			unset($dns->dns_record_a[$nn]);
		}

		// KloxoNext - DKIM: key created (or signing stopped) now, the records go into the zone
		// saved with the rest of this form
		$this->enable_dkim_flag = (isset($param['enable_dkim_flag']) && ($param['enable_dkim_flag'] === 'on')) ? 'on' : 'off';
		$param['enable_dkim_flag'] = $this->enable_dkim_flag;
		$this->getParentO()->generateDomainKey(true);

		$dns->setUpdateSubaction('full_update');

		return $param;
	}

	function updateform($subaction, $param)
	{
		switch ($subaction) {
			case "editmx":
				$v = null;

				$rec = $this->getParentO()->getObject('dns')->dns_record_a;

				foreach ($rec as $a) {
					if ($a->ttype === 'mx') {
						if ($a->priority === '10') {
							$v = $a->param;
							continue;
						}
					}
				}

				$vlist['nname'] = array('M', null);
				$vlist['mx_f'] = array('m', $v);
				$vlist['__v_updateall_button'] = array();

				return $vlist;

			case "authentication":
				// KloxoNext - DKIM per domain (default: the server mail setting)
				$this->setDefaultValue('enable_dkim_flag', self::knDkimOn($this) ? 'on' : 'off');
				$vlist['enable_dkim_flag'] = null;

				$dkrec = self::knDkimOn($this) ? $this->getParentO()->getObject('dns')->knDkimRecord() : '';
				$vlist['domainkey_f'] = array('M', $dkrec ? "private._domainkey.{$this->nname} TXT \"{$dkrec}\"" : '-');
				$vlist['enable_spf_flag'] = null;
				$this->setDefaultValue('spf_protocol', 'spf1');
				$vlist['spf_protocol'] = null;

				$vlist['text_spf_include'] = null;

				$vlist['text_spf_redirect'] = null;

				$vlist['text_spf_domain'] = null;
				
				// every public IP of the server, kept up to date (the default)
				$this->setDefaultValue('enable_spf_autoip', 'on');
				$vlist['enable_spf_autoip'] = null;

				$autoip = db_get_value("mmail", $this->nname, "enable_spf_autoip");

				if (!isset($autoip) || ($autoip !== 'on')) {
					$vlist['text_spf_ip'] = null;
				}

				$this->setDefaultValue('exclude_all', 'soft');
				$vlist['exclude_all'] = array('s', array('soft', 'hard'));
				$vlist['enable_dmarc_flag'] = null;
				$this->setDefaultValue('dmarc_protocol', 'DMARC1');
				$vlist['dmarc_protocol'] = null;
				$this->setDefaultValue('percentage_filtering', '20');
				$vlist['percentage_filtering'] = null;
				$this->setDefaultValue('receiver_policy', 'none');
				$vlist['receiver_policy'] = array('s', array('none', 'quarantine', 'reject'));
			//	$this->setDefaultValue('mail_feedback', "admin@{$this->nname}");
				$this->setDefaultValue('mail_feedback', "admin@__base__");
				$vlist['mail_feedback'] = null;
				$vlist['__v_updateall_button'] = array();

				return $vlist;

			case "webmail_select":

			//	$this->fixWebmailRedirect();

				$this->setDefaultValue('webmailprog', '--system-default--');
				$base = "/home/kloxo/httpd/webmail/";
			//	$list = lscandir_without_dot_or_underscore($base);
				$nlist[] = '--system-default--';
				$nlist[] = '--chooser--';
				$nlist = add_disabled($nlist);
				$plist = self::getWebmailProgList();
				$nlist = lx_merge_good($nlist, $plist);
				$vlist['webmailprog'] = array('s', $nlist);
				$vlist['__v_updateall_button'] = array();

				return $vlist;

			case "catchall":
				$list = $this->getList('mailaccount');
				$name[] = "--bounce--";
				$name[] = "Delete";
				$nn = get_namelist_from_objectlist($list);

				foreach ($nn as &$___t) {
					$tmp = explode("@", $___t);
					$___t = $tmp[0];
				}

				$name = lx_array_merge(array($name, $nn));
				$vlist['catchall'] = array('s', $name);
				$vlist['__v_updateall_button'] = array();

				return $vlist;

			case "remotelocalmail":

			//	$this->fixWebmailRedirect();

				$vlist['remotelocalflag'] = array('s', array('local', 'remote'));
				$vlist['webmail_url'] = null;
				$vlist['__v_updateall_button'] = array();

				return $vlist;
		}

		// MR -- this is for what?. Useless?

	//	return parent::updateform($subaction, $param);

	}


	static function getWebmailProgList()
	{
		$plist = lscandir_without_dot_or_underscore("__path_kloxo_httpd_root/webmail");

		foreach ($plist as $k => $v) {
			if ($v === 'img') {
				unset($plist[$k]);
			}

			if ($v === 'images') {
				unset($plist[$k]);
			}

			if ($v === 'disabled') {
				unset($plist[$k]);
			}

			// <app>.previous: a copy kept by thirdparty-update; .roundcube: the application
			// behind the roundcube link (hidden on purpose)
			if ((substr($v, -9) === '.previous') || ($v[0] === '.')) {
				unset($plist[$k]);
			}

			if (!lis_dir("__path_kloxo_httpd_root/webmail/$v")) {
				unset($plist[$k]);
			}
		}

		return $plist;
	}

	function createShowPropertyList(&$alist)
	{
		global $gbl, $sgbl, $login, $ghtml;

	//	$this->getParentO()->getObject('web')->createShowPropertyList($alist);

		if ($ghtml->frm_subaction === 'catchall') {
			$alist['property'][] = "a=updateform&sa=catchall";
		} elseif ($ghtml->frm_subaction === 'remotelocalmail') {
			$alist['property'][] = "a=updateform&sa=remotelocalmail";
		} elseif (isset($ghtml->frm_o_o['2']['class']) && $ghtml->frm_o_o['2']['class'] === 'spam') {
			$alist['property'][] = "a=updateform&sa=update&o=spam";
		} elseif ($ghtml->frm_subaction === 'editmx') {
			$alist['property'][] = "a=updateform&sa=editmx";
		} elseif ($ghtml->frm_subaction === 'authentication') {
			$alist['property'][] = "a=updateform&sa=authentication";
		} elseif ($ghtml->frm_subaction === 'webmail_select') {
			$alist['property'][] = "a=updateform&sa=webmail_select";
		} else {
			$alist['property'][] = "a=show";
		}

		return $alist;
	}

	function postUpdate()
	{
		// We need to write because reads everything from the database.
		$this->write();
		
		if ($this->subaction === 'remotelocalmail' || $this->subaction === 'webmail_select') {
			$web = $this->getParentO()->getObject('web');

			$web->setUpdateSubaction('addondomain');
		}
	}

	function getFfileFromVirtualList($name)
	{
		$name = coreFfile::getRealpath($name);
		$name = "/$name";
		$root = "__path_mail_root/domains/$this->nname/";

		$ffile = new Ffile($this->__masterserver, $this->syncserver, $root, $name, $this->username);
		$ffile->__parent_o = $this;
		$ffile->get();
		$ffile->readonly = 'on';
		return $ffile;
	}

	function fixWebmailRedirect()
	{
		global $gbl, $sgbl, $login, $ghtml;

		$web = $this->getParentO()->getObject('web');

		$web->setUpdateSubaction('addondomain');
	}


	function createShowAlist(&$alist, $subaction = null)
	{
		global $login;

		if ($this->ttype === 'forward') {
			return $alist;
		}

		$alist['__title_classmmail'] = $this->getTitleWithSync();

		$alist[] = "a=list&c=mailforward";
		$alist['__v_dialog_ct'] = "a=updateform&sa=catchall";
		$alist['__v_dialog_remote'] = "a=updateform&sa=remotelocalmail";
	//	$alist[] =  "a=show&l[class]=ffile&l[nname]=/";
		$alist[] = "a=list&c=mailinglist";
		$alist['__v_dialog_spam'] = "o=spam&a=updateform&sa=update";

		if ($login->isAdmin() || $login->priv->isOn('dns_manage_flag')) {
			$alist['__v_dialog_editmx'] = "a=updateform&sa=editmx";
		}

		$alist['__v_dialog_auth'] = "a=updateform&sa=authentication";
	//	$alist[] = "a=graph&sa=mailtraffic";
	//	$alist[] = create_simpleObject(array( 'url' => "http://webmail.$this->nname", 'purl' => "a=updateform&sa=webmail&c=mailaccount", "target"=> 'target=_blank'));
		$alist['__v_dialog_webm'] = "a=updateform&sa=webmail_select";

		$alist[] = "a=list&c=mailaccount";
	//	$alist[] = "a=addform&c=mailaccount";

		return $alist;
	}

	function isDomainVirtual()
	{
		return ($this->ttype === 'virtual');
	}
}
