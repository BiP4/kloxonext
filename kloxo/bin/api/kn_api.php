<?php

// KloxoNext - sh /script/kn-api: API tokens from the command line

include_once "lib/html/include.php";

initProgram('admin');

exit(kn_api_cli(array_slice($argv, 1)));

function kn_api_cli($args)
{
	$do = (string)array_shift($args);
	$opt = array();

	foreach ($args as $a) {
		if (preg_match('/^--([a-z]+)=(.*)$/s', $a, $m)) {
			$opt[$m[1]] = trim($m[2]);
		}
	}

	$get = function ($k, $d = '') use ($opt) { return isset($opt[$k]) ? $opt[$k] : $d; };

	switch ($do) {
		case 'list':
			foreach (KnApi::tokens() as $t) {
				printf("%s  %-14s %-24s %s\n    last used: %s, expires: %s, addresses: %s\n", $t['id'], $t['owner'], $t['name'],
					implode(',', $t['scopes']), $t['last'][0] ? date('Y-m-d H:i', (int)$t['last'][0]) . ' from ' . $t['last'][1] : 'never',
					$t['expires'] ? date('Y-m-d', $t['expires']) : 'never', $t['ips'] ? implode(',', $t['ips']) : 'any');
			}

			return 0;

		case 'create':
			$perm = $get('permissions', 'all');
			list($token, $err) = apiaccess::make($get('account', 'admin'), $get('name'),
				($perm === 'all') ? array_keys(KnApi::$scopes) : explode(',', $perm), $get('ip'), $get('days', '0'), 'command line');

			if ($err) {
				fwrite(STDERR, "ERROR: {$err}\n");

				return 1;
			}

			print("{$token}\n");

			return 0;

		case 'revoke':
			$ok = KnApi::revoke(isset($args[0]) ? $args[0] : '');
			print($ok ? "- Token revoked\n" : "- There is no such token\n");

			return $ok ? 0 : 1;

		case 'legacy':
			// the installer: only on a server without accounts and without this setting
			if (in_array('--if-new', $args, true) && (is_file(KnApi::DIR . '/settings.json') || (count(KnApiV1::rows('select nname from client')) > 1))) {
				$args = array();
			}

			if (isset($args[0]) && !KnApi::setLegacyMode($args[0])) {
				fwrite(STDERR, "ERROR: password, token or off\n");

				return 1;
			}

			$m = KnApi::legacyMode();
			print("- webcommand.php (old API): {$m} - " . KnApi::$legacyModes[$m] . "\n");

			return 0;
	}

	print("Usage: sh /script/kn-api list|create|revoke|legacy   (see the head of /script/kn-api)\n");

	return 2;
}
