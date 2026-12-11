<?php

// KloxoNext - mail sent from every public IP of the server, SPF records listing them all,
// AAAA records (the server's public IPv6) next to the A records of the domains.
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

if (KnMail::applyOutgoing()) {
	log_cleanup("- Postfix: " . ((count($ips['send']) >= 2) ? count($ips['send']) . " addresses, one chosen at random for each message" : "single address"), $nolog);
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

// named answers on an address it saw at start: a new IPv6 (ns1 / ns2 AAAA) needs a rescan
if (trim((string)shell_exec("systemctl is-active named 2>/dev/null")) === 'active') {
	exec("rndc reconfig >/dev/null 2>&1");
}
