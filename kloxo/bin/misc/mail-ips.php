<?php

// KloxoNext - mail sent from every public IP of the server, SPF records listing them all,
// AAAA records (the server's public IPv6) next to the A records of the domains; the
// addresses given to a client (Exclusive Client) used only by its domains: websites, DNS
// records and outgoing mail.
//
//   sh /script/mail-ips                 Postfix rotation + SPF of the domains (changes only)
//   sh /script/mail-ips --show          what would be used, nothing changed
//   sh /script/mail-ips --enable-spf    also switch SPF on for domains that never had it
//                                       (not for mail hosted elsewhere, nor a domain with its
//                                       own SPF TXT record)
//
// Excluded IPs: /usr/local/lxlabs/kloxo/etc/conf/mail-outgoing-exclude (Mail Server Settings)
// Behind NAT:  /usr/local/lxlabs/kloxo/etc/flag/manualoutgoingips.flg ('public:internal')

include_once "lib/html/include.php";

initProgram('admin');

$opt = parse_opt($argv);
$nolog = isset($opt['nolog']) ? $opt['nolog'] : null;

$ips = KnMail::serverIps();

log_cleanup("Mail - outgoing IPs and SPF", $nolog);
log_cleanup("- sending from: " . ($ips['send'] ? implode(' ', array_map(function ($b, $p) { return ($b === $p) ? $b : "{$b} (public {$p})"; }, array_keys($ips['send']), $ips['send'])) : 'the default address (no public IPv4 found)'), $nolog);
log_cleanup("- SPF lists: " . trim(implode(' ', $ips['spf4']) . ' ' . implode(' ', $ips['spf6'])), $nolog);

if (isset($opt['show'])) {
	exit;
}

$ded = kn_dedicated_ips('localhost', true);

foreach ($ded['client'] as $c => $a) {
	log_cleanup("- dedicated to client '{$c}': " . trim($a['v4'] . ' ' . $a['v6']), $nolog);
}

if (KnMail::applyOutgoing()) {
	$plan = KnMail::outgoingPlan();
	log_cleanup("- Postfix: " . ($plan['out'] ? count($plan['out']) . " shared IPv4, one chosen at random for each message" : "single IPv4")
		. ($ips['send6'] ? ", IPv6 " . ($plan['bind6'] ? $plan['bind6'] : $ips['send6'][0]) : '')
		. ($plan['ded'] ? ", " . count($plan['dom']) . " domains on dedicated addresses" : ''), $nolog);
}

// websites of the clients whose dedicated addresses changed: written again
$dedState = '/usr/local/lxlabs/kloxo/etc/conf/dedicated-ips.state';
$old = (array)json_decode((string)@file_get_contents($dedState), true);
$touched = array();

foreach (array_unique(array_merge(array_keys($old), array_keys($ded['client']))) as $c) {
	if (!isset($old[$c], $ded['client'][$c]) || ($old[$c] != $ded['client'][$c])) {
		$touched[] = $c;
	}
}

// customers of a reseller use its addresses
foreach ((array)(new Sqlite(null, 'client'))->getTable(array('nname', 'parent_clname')) as $r) {
	if (in_array(preg_replace('/^client-/', '', (string)$r['parent_clname']), $touched, true)) {
		$touched[] = (string)$r['nname'];
	}
}

$login->loadAllObjects('client');
$changed = 0;
$enabled = 0;
$aaaa = 0;

foreach ((array)$login->getList('client') as $c) {
	foreach ((array)$c->getList('domaina') as $d) {
		$domain = new Domain(null, null, $d->nname);
		$domain->get();

		if ($domain->dbaction === 'add') {
			continue;
		}

		$mmail = $domain->getObject('mmail');

		// SPF never set for this domain: switched on when asked (its mail is hosted here)
		if (isset($opt['enable-spf']) && is_object($mmail) && ((string)$mmail->enable_spf_flag === '')
			&& !$mmail->isOn('remotelocalflag') && ($mmail->ttype !== 'forward')) {
			$mmail->enable_spf_flag = 'on';
			$mmail->enable_spf_autoip = 'on';
			$mmail->setUpdateSubaction('authentication');
			$mmail->dbaction = 'update';
			$mmail->write();
			$enabled++;
		}

		// AAAA records next to the A records of the server's IPv4 (its public IPv6)
		try {
			$dns = $domain->getObject('dns');

			if (is_object($dns) && $dns->knSyncAaaa()) {
				$dns->setUpdateSubaction('domain');
				$dns->was();
				$aaaa++;
				log_cleanup("- IPv6 (AAAA) of {$domain->nname} updated", $nolog);
			}
		} catch (Exception $e) {
			log_cleanup("- IPv6 (AAAA) of {$domain->nname}: " . $e->getMessage(), $nolog);
		}

		try {
			if (Mmail::knRefreshSpf($domain)) {
				$changed++;
				log_cleanup("- SPF of {$domain->nname} updated", $nolog);
			}
		} catch (Exception $e) {
			log_cleanup("- SPF of {$domain->nname}: " . $e->getMessage(), $nolog);
		}
	}
}

log_cleanup("- " . ($enabled ? "SPF switched on for {$enabled} domains, " : '') . "{$changed} SPF records, {$aaaa} zones with IPv6 (AAAA) updated", $nolog);

if ($touched) {
	$touched = array_values(array_unique($touched));
	log_cleanup("- websites of " . implode(', ', $touched) . " written again (dedicated addresses changed)", $nolog);
	exec("sh /script/fixweb --client=" . escapeshellarg(implode(',', $touched)) . " --nolog >/dev/null 2>&1");
}

@file_put_contents($dedState, json_encode($ded['client']) . "
");

// nginx: the default server of each dedicated address
if (kn_nginx_dedicated_defaults() && (trim((string)shell_exec("systemctl is-active nginx 2>/dev/null")) === 'active')) {
	exec("nginx -t >/dev/null 2>&1 && systemctl reload nginx >/dev/null 2>&1");
	log_cleanup("- nginx: default server of the dedicated addresses updated", $nolog);
}

// named answers on an address it saw at start: a new IPv6 (ns1 / ns2 AAAA) needs a rescan
if (trim((string)shell_exec("systemctl is-active named 2>/dev/null")) === 'active') {
	exec("rndc reconfig >/dev/null 2>&1");
}
