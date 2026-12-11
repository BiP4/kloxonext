<?php

// KloxoNext - Admin > Resource > Reverse DNS (custom zones)
//
// Hand-written BIND zones (typically reverse zones with $GENERATE) that the panel
// keeps permanently: stored in etc/conf/dns-custom, validated with named-checkzone,
// re-rendered on every DNS rebuild (see /script/dns-custom).

class Dnscustom extends lxClass
{
	static $__ttype = "permanent";
	static $__desc = array("S", "", "dnscustom");

	static $__desc_nname = array("n", "", "dnscustom", "a=show");

	static $__desc_rzone_select_f = array("", "", "dnscustom_select");
	static $__desc_rzone_name_f = array("", "", "dnscustom_zone");
	static $__desc_rzone_content_f = array("t", "", "dnscustom_content");
	static $__desc_rzone_delete_flag = array("f", "", "dnscustom_delete");

	static $__acdesc_update_zones = array("", "", "dnscustom_zones");
	static $__acdesc_update_edit = array("", "", "dnscustom_edit");

	// KloxoNext - DNSSEC of the reverse zones (generated and custom)
	static $__desc_dzone_select_f = array("", "", "dnssec_reverse_zone");
	static $__desc_dzone_name_f = array("", "", "dnssec_zone");
	static $__desc_dnssec_flag = array("f", "", "dnssec_sign_zone");
	static $__desc_dnssec_state_f = array("", "", "dnssec_state");
	static $__desc_dnssec_ds_f = array("", "", "dnssec_ds_record");
	static $__acdesc_update_dnssec_zones = array("", "", "dnssec_reverse_zones");
	static $__acdesc_update_dnssec = array("", "", "dnssec");

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'dnscustom';
	}

	function createShowPropertyList(&$alist)
	{
		$alist['property'][] = 'a=show';
	}

	function createShowUpdateform()
	{
		$uflist['zones'] = null;
		$uflist['edit'] = null;
		$uflist['dnssec_zones'] = null;
		$uflist['dnssec'] = null;

		return $uflist;
	}

	static function run($args, &$ok = null)
	{
		return kn_script_run('dns-custom', $args, $ok);
	}

	static function zones()
	{
		$ret = array();

		foreach (self::run('list') as $z) {
			if (self::validZone($z)) {
				$ret[] = $z;
			}
		}

		return $ret;
	}

	static function validZone($z)
	{
		return (bool)preg_match('/^([0-9a-f]+(-[0-9]+)?\.)+(in-addr|ip6)\.arpa$/i', (string)$z);
	}

	/** every reverse zone BIND serves: generated (Reverse DNS) and custom */
	static function reverseZones()
	{
		$ret = array();

		foreach (kn_script_run('dnssec', array('zones', 'reverse')) as $z) {
			if (self::validZone($z)) {
				$ret[] = $z;
			}
		}

		return $ret;
	}

	/** Zone whose DNSSEC is shown, from ?frm_dzone= */
	static function currentDnssec()
	{
		$z = isset($_REQUEST['frm_dzone']) ? strtolower(trim((string)$_REQUEST['frm_dzone'])) : '';

		return (self::validZone($z) && in_array($z, self::reverseZones(), true)) ? $z : '';
	}

	/** Zone being edited, from ?frm_rzone= */
	static function current()
	{
		$z = isset($_REQUEST['frm_rzone']) ? strtolower(trim((string)$_REQUEST['frm_rzone'])) : '';

		return self::validZone($z) ? $z : '';
	}

	static function checkAccess()
	{
		kn_admin_only();
	}

	static function fail($out)
	{
		kn_script_fail($out, 'dnscustom_error');
	}

	function redirectTo($zone)
	{
		global $gbl, $ghtml;

		$gbl->__this_redirect = $ghtml->getFullUrl("a=show") . ($zone ? "&frm_rzone=" . urlencode($zone) : "");
	}

	function updateform($subaction, $param)
	{
		self::checkAccess();

		switch ($subaction) {
			case "zones":
				$vlist['rzone_select_f'] = array('s', array_merge(array('-- new zone --'), self::zones()));

				return $vlist;

			case "edit":
				$z = self::current();
				$content = '';

				if ($z && in_array($z, self::zones(), true)) {
					$content = (string)@file_get_contents("../etc/conf/dns-custom/{$z}.zone");
				} else {
					$z = '';
				}

				$vlist['rzone_name_f'] = array('m', array('value' => $z));
				$vlist['rzone_content_f'] = array('t', $content);

				// always declared: on submit the panel only keeps fields of this form
				$this->rzone_delete_flag = 'off';
				$vlist['rzone_delete_flag'] = null;

				return $vlist;

			case "dnssec_zones":
				$list = self::reverseZones();
				$vlist['dzone_select_f'] = array('s', $list ? $list : array('-- no reverse zone --'));

				return $vlist;

			case "dnssec":
				// the same fields on display and on submit (the zone comes from the form then)
				$z = self::currentDnssec();
				$st = ($z !== '') ? kn_dnssec_status($z) : null;

				$vlist['dzone_name_f'] = array('m', array('value' => $z));
				$this->dnssec_flag = ($st && ($st['ENABLED'] === 'yes')) ? 'on' : 'off';
				$vlist['dnssec_flag'] = null;
				$vlist['dnssec_state_f'] = array('M', $st ? kn_dnssec_state_text($st) : 'choose a reverse zone above');
				$vlist['dnssec_ds_f'] = array('M', ($st && $st['DS']) ? implode("  |  ", $st['DS']) : '-');

				return $vlist;
		}
	}

	function updateDnssec_zones($param)
	{
		global $gbl, $ghtml;

		self::checkAccess();

		$z = isset($param['dzone_select_f']) ? strtolower(trim((string)$param['dzone_select_f'])) : '';
		$gbl->__this_redirect = $ghtml->getFullUrl("a=show") . (self::validZone($z) ? "&frm_dzone=" . urlencode($z) : '');

		return null;
	}

	function updateDnssec($param)
	{
		global $gbl, $ghtml, $login;

		self::checkAccess();

		$z = strtolower(trim(isset($param['dzone_name_f']) ? (string)$param['dzone_name_f'] : ''));

		if (!self::validZone($z) || !in_array($z, self::reverseZones(), true)) {
			throw new lxException($login->getThrow("dnssec_error"), '', "choose a reverse zone served by this server");
		}

		$on = isset($param['dnssec_flag']) && ($param['dnssec_flag'] === 'on');
		$st = kn_dnssec_status($z);

		if ($on !== ($st['ENABLED'] === 'yes')) {
			$out = kn_script_run('dnssec', array($on ? 'enable' : 'disable', $z), $ok);

			if (!$ok) {
				kn_script_fail($out, 'dnssec_error');
			}
		}

		$gbl->__this_redirect = $ghtml->getFullUrl("a=show") . "&frm_dzone=" . urlencode($z);

		return null;
	}

	function updateZones($param)
	{
		self::checkAccess();

		$z = isset($param['rzone_select_f']) ? $param['rzone_select_f'] : '';
		$this->redirectTo(self::validZone($z) ? $z : '');

		return null;
	}

	function updateEdit($param)
	{
		global $login;

		self::checkAccess();

		$z = strtolower(trim(isset($param['rzone_name_f']) ? $param['rzone_name_f'] : ''));

		if (!self::validZone($z)) {
			throw new lxException($login->getThrow("dnscustom_error"), '', "the zone must be a reverse zone, e.g. 207.180.81.in-addr.arpa");
		}

		if (isset($param['rzone_delete_flag']) && ($param['rzone_delete_flag'] === 'on')) {
			$out = self::run(array('delete', $z), $ok);

			if (!$ok) {
				self::fail($out);
			}

			$this->redirectTo('');

			return null;
		}

		$content = str_replace("\r", '', isset($param['rzone_content_f']) ? (string)$param['rzone_content_f'] : '');

		if (trim($content) === '') {
			throw new lxException($login->getThrow("dnscustom_error"), '', "the zone content is empty");
		}

		$tmp = tempnam(sys_get_temp_dir(), 'kndz');
		file_put_contents($tmp, rtrim($content) . "\n");

		$out = self::run(array('save', $z, $tmp), $ok);
		@unlink($tmp);

		if (!$ok) {
			self::fail($out);
		}

		$this->redirectTo($z);

		return null;
	}
}
