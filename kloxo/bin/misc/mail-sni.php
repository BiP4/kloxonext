<?php

// KloxoNext - Postfix / Dovecot answer mail.<domain> (and <domain>) with the SSL
// certificate of the domain (TLS SNI); mail still leaves with the server name.
// Usage: sh /script/fixmail-sni [--show]

include_once "lib/html/include.php";

initProgram('admin');

$opt = parse_opt($argv);
$plan = KnMail::sniPlan();

if (isset($opt['show'])) {
	print(($plan ? "- Names with the certificate of their domain:\n  " . implode("\n  ", array_keys($plan)) : "- No domain certificate valid for mail.<domain>") . "\n");
	exit;
}

KnMail::applySni(null, true);
KnPanelSsl::apply(true);

$pp = KnPanelSsl::plan();
print("- Panel SNI: " . count($pp) . " domain(s)" . ($pp ? ": " . implode(' ', array_keys($pp)) : '') . "\n");
print("- Mail SNI: " . count($plan) . " name(s)" . ($plan ? ": " . implode(' ', array_keys($plan)) : '') . "\n");
