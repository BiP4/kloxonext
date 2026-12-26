<?php

// KloxoNext - wildcard certificates (KnWild, lib/html/wildcardlib.php); usage: sh /script/kn-wildcard

include_once "lib/html/include.php";

initProgram('admin');

$do = isset($argv[1]) ? $argv[1] : '';
$zone = isset($argv[2]) ? strtolower($argv[2]) : '';

$end = function ($err, $ok = '') {
	print((($err === null) ? $ok : "ERROR={$err}") . "\n");
	exit(($err === null) ? 0 : 1);
};

switch ($do) {
	case 'txt-add':
		$err = KnWild::txtAdd($zone, isset($argv[3]) ? $argv[3] : '');

		if ($err !== null) {
			file_put_contents(KnWild::WHY, $err);
		}

		$end($err, 'added');
		break;
	case 'txt-rm':
		KnWild::txtForget($zone, isset($argv[3]) ? $argv[3] : '');
		$end(null, 'removed');
		break;
	case 'request':
		$err = KnWild::request($zone, 'root');

		while (($err === null) && ($s = KnWild::current($zone)) && ($s['state'] === 'issuing')) {
			sleep(2);
		}

		$end(($err !== null) ? $err : ($s['error'] ?? null), "{$zone} and *.{$zone}: done");
		break;
	case 'run':
		$end(KnWild::run($zone), "{$zone}: done");
		break;
	case 'remove':
		$end(KnWild::remove($zone), "{$zone}: being removed");
		break;
	case 'clean':
		$end(null, 'removed: ' . implode(' ', KnWild::clean()));
		break;
	case 'sync':
		$end(null, 'changed: ' . implode(' ', KnWild::sync()));
		break;
	case 'daily':
		foreach (KnWild::daily() as $z => $err) {
			print("{$z}: " . (($err === null) ? 'renewed' : $err) . "\n");
		}

		break;
	case 'list':
		foreach (KnWild::zones() as $z) {
			$s = KnWild::current($z);
			$i = KnWild::info(KnSsl::FILES . '/' . KnWild::PRE . $z);
			print("*.{$z}  " . strtolower(KnWild::$states[$s['state']][1]) . '  ' . ($i ? date('Y-m-d', $i['to']) : '-') . '  ' . implode(' ', $i ? KnWild::users($z) : array())
				. (empty($s['error']) ? '' : "\n    {$s['error']}") . "\n");
		}

		break;
	default:
		passthru("sed -n '4,13s/^#    //p' /script/kn-wildcard");
		exit(2);
}
