<?php

class Dns extends DnsBase
{
	// Core
	static $__desc = array("", "", "DNS");
	static $__desc_nname = array("", "", "domain_name", "a=show");
	static $__desc_webipaddress = array("", "", "web_ipaddress");
	static $__desc_mmailipaddress = array("", "", "mail_ipaddress");
	static $__acdesc_show = array("", "", "manage_dns");
	static $__acdesc_list = array("", "", "dns");
	static $__table = 'dns';

	// KloxoNext - records of the subdomains (shown read only on the domain's DNS page)
	static $__desc_dnssubrecord_l = array("v", "", "virtual");

	// KloxoNext - Cloudflare proxy of the selected records (DNS page buttons)
	static $__acdesc_update_cf_proxy_on = array("", "", "cloudflare_proxy_on");
	static $__acdesc_update_cf_proxy_off = array("", "", "cloudflare_proxy_off");

	// KloxoNext - DNSSEC of the zone (BIND signs it, /script/dnssec)
	static $__acdesc_update_dnssec = array("", "", "dnssec");
	static $__desc_dnssec_flag = array("f", "", "dnssec_sign_zone");
	static $__desc_dnssec_state_f = array("", "", "dnssec_state");
	static $__desc_dnssec_ds_f = array("", "", "dnssec_ds_record");
	static $__desc_dnssec_dnskey_f = array("", "", "dnssec_dnskey_record");

	/** KloxoNext - DNSSEC is offered for a zone of its own served by this server's BIND */
	function knDnssecAvailable()
	{
		return !$this->knSubdomainParent() && !kn_cf_zone_for($this->nname)
			&& in_array(slave_get_driver('dns'), array('bind'), true);
	}

	function updateDnssec($param)
	{
		global $gbl, $ghtml, $login;

		if (!$this->knDnssecAvailable()) {
			throw new lxException($login->getThrow("dnssec_error"), '', "DNSSEC needs a zone of its own served by BIND on this server");
		}

		$on = isset($param['dnssec_flag']) && ($param['dnssec_flag'] === 'on');
		$st = kn_dnssec_status($this->nname);

		if ($on !== ($st['ENABLED'] === 'yes')) {
			$out = kn_script_run('dnssec', array($on ? 'enable' : 'disable', $this->nname), $ok);

			if (!$ok) {
				kn_script_fail($out, 'dnssec_error');
			}
		}

		$gbl->__this_redirect = $ghtml->getFullUrl("a=updateform&sa=dnssec");

		return null;
	}

	function updateCf_proxy_on($param)
	{
		return $this->knSetCfProxy($param, 'on');
	}

	function updateCf_proxy_off($param)
	{
		return $this->knSetCfProxy($param, 'off');
	}

	function knSetCfProxy($param, $v)
	{
		global $login;

		if (!kn_cf_zone_for($this->nname)) {
			throw new lxException($login->getThrow("cloudflare_error"), '', "the DNS service of this domain is not Cloudflare");
		}

		foreach ((array)(isset($param['_accountselect']) ? $param['_accountselect'] : array()) as $k) {
			if (isset($this->dns_record_a[$k]) && kn_cf_proxyable_type($this->dns_record_a[$k]->ttype)) {
				$this->dns_record_a[$k]->cf_proxied = $v;
			}
		}

		// saved, zone re-rendered, Cloudflare synchronised after the request (createExtraVariables)
		$this->setUpdateSubaction('domain');

		return null;
	}

	/** KloxoNext - parent domain when this DNS belongs to a subdomain */
	function knSubdomainParent()
	{
		$dom = $this->getParentO();

		if (is_object($dom) && isset($dom->dtype) && ($dom->dtype === 'subdomain') && !empty($dom->subdomain_parent)) {
			return $dom->subdomain_parent;
		}

		return kn_dns_get_subdomain_parent($this->nname);
	}

	function createShowClist($subaction)
	{
		$clist = parent::createShowClist($subaction);

		// a domain with subdomains: their records too, as published in this zone
		if (!$this->knSubdomainParent() && kn_dns_get_subdomain_list($this->nname)) {
			$clist['dnssubrecord'] = null;
		}

		return $clist;
	}

	function createShowPropertyList(&$alist)
	{
		parent::createShowPropertyList($alist);

		// a subdomain has no NS records of its own (it lives in the parent zone)
		if ($this->knSubdomainParent() && isset($alist['property'])) {
			$alist['property'] = array_values(array_filter($alist['property'], function ($u) {
				return strpos($u, 'dta[val]=ns') === false;
			}));
		}

		if (!$this->knSubdomainParent() && kn_dns_get_subdomain_list($this->nname)) {
			$alist['property'][] = 'a=list&c=dnssubrecord';
		}

		if ($this->knDnssecAvailable()) {
			$alist['property'][] = 'a=updateform&sa=dnssec';
		}
	}

	function updateform($subaction, $param)
	{
		if ($subaction === 'dnssec') {
			$st = kn_dnssec_status($this->nname);
			$on = ($st['ENABLED'] === 'yes');

			$this->dnssec_flag = $on ? 'on' : 'off';
			$vlist['dnssec_flag'] = null;
			$vlist['dnssec_state_f'] = array('M', kn_dnssec_state_text($st));
			$vlist['dnssec_ds_f'] = array('M', $st['DS'] ? implode("  |  ", $st['DS']) : '-');
			$vlist['dnssec_dnskey_f'] = array('M', $st['DNSKEY'] ? implode("  |  ", $st['DNSKEY']) : '-');

			return $vlist;
		}

		return parent::updateform($subaction, $param);
	}

	function createShowAlist(&$alist, $subaction = null)
	{
		$alist = parent::createShowAlist($alist, $subaction);

		// KloxoNext - subdomains created before: drop the NS / ns1-ns4 records they never publish
		if ($this->knSubdomainParent() && kn_dns_strip_parent_only_records($this)) {
			$this->setUpdateSubaction();
			$this->write();
		}

		return $alist;
	}

	function createExtraVariablesHyperVM()
	{
		global $gbl, $sgbl, $login, $ghtml;

		$revc = $login->getObject('general')->reversedns_b;

		$this->syncserver = implode(",", $revc->dns_slave_list);
		$this->fixDateSerial();

		$dbaddon = new Sqlite(null, "dns");
		$addr = $dbaddon->getTable(array('nname'));
		$serverlist = explode(",", $this->syncserver);

		foreach ($serverlist as $server) {
			$dlistv = "__var_domainlist_$server";
			$this->$dlistv = $addr;
		}
	}

	function createExtraVariables()
	{
		// Not here. Two different extra variables are needed, so they are created in synctosystem.
		// Brought back here, since the secondary server concept has been abolished in favor of multiple primary servers.

		global $gbl, $sgbl, $login, $ghtml;

		if ($sgbl->isHyperVm()) {
			$this->createExtraVariablesHyperVM();

			return;
		}

		$db = new Sqlite($this->__masterserver, "dns");

		$gen = $login->getObject('general')->generalmisc_b;

		$serverlist = explode(",", $this->syncserver);
		$list = null;

		foreach ($serverlist as $server) {
			$string = "syncserver LIKE '%$server%'";
			$nlist = $db->getRowsWhere($string, array('nname'));
			$dlistv = "__var_domainlist_$server";
			$this->$dlistv = $nlist;
		}

		// FIXME: We should only get the addon domains for the domains configured on that particular server.
		// IN the case of single server system, it is not a problem, since that means we will have to get all the domains.
		// but in the case of distributed setup, we need to properly get only the add domains under the domains loaded above.
		$dbaddon = new Sqlite(null, "addondomain");
		$addr = $dbaddon->getTable(array('nname'));

		foreach ($serverlist as $server) {
			$dlistv = "__var_domainlist_$server";
			$this->$dlistv = lx_array_merge(array($this->$dlistv, $addr));
		}

		$this->fixDateSerial();

		$this->__var_addonlist = $this->getParentO()->getList('addondomain');

		// KloxoNext - a subdomain's records are rendered in its parent's zone: tell the
		// driver (it runs in the backend, without the parent object) and refresh the
		// parent zone once this request has saved everything
		$this->__var_subdomain_parent = null;
		$dom = $this->getParentO();

		// KloxoNext - DNS service Cloudflare: push the records once this request has saved them
		// (a subdomain's records live in the zone of its parent)
		$cfzone = kn_cf_zone_for($this->nname);

		if ($cfzone) {
			kn_cf_schedule_sync_after_request($cfzone);
		}

		if (is_object($dom) && isset($dom->dtype) && ($dom->dtype === 'subdomain') && !empty($dom->subdomain_parent)) {
			$this->__var_subdomain_parent = $dom->subdomain_parent;
			kn_dns_schedule_parent_refresh($dom->subdomain_parent);

			// only the records the subdomain publishes (the template also has NS / ns1, ns2)
			kn_dns_strip_parent_only_records($this);
		}

		$mydb = new Sqlite(null, "ipaddress");
		$string = "syncserver = '$this->syncserver'";
		$this->__var_ipssllist = $mydb->getRowsWhere($string, array('ipaddr', 'nname'));
	}

	function fixDateSerial()
	{
		$ddate = @ date("Ymd");

		// MR -- error for create new domain
		$this->serial = (isset($this->serial)) ? $this->serial + 1 : 0;

		if ($this->serial > 99) {
			$this->serial = 0;
		}

		$v = $this->serial;

		if ($v < 10) {
			$v = "0$v";
		}

		$ddate = "$ddate{$v}";

		$this->__var_ddate = $ddate;

		$p = $this->getClientParentO();

	/*
		// MR -- move to hostmaster param
		if ($p->contactemail) {
			$this->__var_email = str_replace("@", ".", $p->contactemail);
		} else {
			$this->__var_email = "admin.{$this->nname}";
		}
	*/
	}

	static function switchProgramPre($old, $new)
	{
		// issue #589 - Change httpd config structure

		// MR -- and then make a simple
		exec_class_method("dns__{$old}", "uninstallMe");
		exec_class_method("dns__{$new}", "installMe");
	}

	static function switchProgramPost($old, $new)
	{
	//	createRestartFile($new);
		createRestartFile("restart-dns");
	}

	static function removeOtherDriver()
	{
		// MR -- and then make a simple
	//	removeOtherDrivers($class = 'dns', $nolog = true);
	}

	function inheritSynserverFromParent() { return false; }

	function oldsyncToSystem()
	{
		global $gbl, $sgbl, $login, $ghtml;

		//Clients who do not have dns permission should be able to create domains.
		if (!$login->priv->isOn('dns_manage_flag')) {
			if ($this->dbaction === 'update') {
				throw new lxException($login->getThrow('no_dns_permission'));
			}
		}
	}

	static function add($parent, $class, $param)
	{
		global $gbl, $sgbl, $login, $ghtml;
		$revc = null;

	//	$revc = $login->getObject('general')->reversedns_b;
		validate_domain_name($param['nname']);

		$param['nameserver_f'] = $revc->primarydns;
		$param['secnameserver_f'] = $revc->secondarydns;

		return $param;
	}

	static function addform($parent, $class, $typetd = null)
	{
		global $gbl, $sgbl, $login, $ghtml;

		$revc = $login->getObject('general')->reversedns_b;

		$res = get_namelist_from_objectlist($parent->vmipaddress_a);

		if (!$res) {
			throw new lxException($login->getThrow('no_ip_address'));
		}

		$vlist['nname'] = null;
		$vlist['webipaddress'] = array('s', $res);
		$vlist['mmailipaddress'] = array('s', $res);
		$vlist['nameserver_f'] = array('M', $revc->primarydns);
		$vlist['secnameserver_f'] = array('M', $revc->secondarydns);
		$ret['action'] = 'add';
		$ret['variable'] = $vlist;

		return $ret;
	}
}

class all_dns extends dns
{

	static $__desc = array("n", "", "all_dns");
	static $__acdesc_list = array("", "", "all_dns");
	static $__desc_parent_name_f = array("n", "", "owner");
	static $__desc_parent_clname = array("n", "", "owner");

	function isSelect() { return false; }

	static function initThisListRule($parent, $class)
	{
		global $login;

		if (!$parent->isAdmin()) {
			throw new lxException($login->getThrow("only_admin_can_access"));
		}

		return "__v_table";
	}

	static function createListAlist($parent, $class)
	{
		global $gbl, $sgbl, $login, $ghtml;

	//	$alist[] = "a=list&c=reversedns";

		if ($login->isAdmin()) {
			$alist[] = "o=general&a=updateform&sa=reversedns";
			$alist[] = "a=list&c=all_dns";
			$alist[] = "a=list&c=all_reversedns";
		}

		return $alist;
	}

	static function createListSlist($parent)
	{
		$nlist['nname'] = null;
		$nlist['parent_clname'] = null;

		return $nlist;
	}

	static function createListNlist($parent, $view)
	{
		$nlist['nname'] = '50%';
		$nlist['parent_name_f'] = '50%';

		return $nlist;
	}
}

