<?php

/**
 * KloxoNext - Domain > Blocked IPs and Domain > Protected Directories, as each web server wants them.
 * What a client wrote is never copied into a configuration: addresses are parsed and written again, the
 * characters of a path become \xHH in a regular expression.
 */
class KnWebGuard
{
	/** '1.2.3.4', '1.2.3.0/24', '1.2.3.*', '1.2.*.*', IPv6 (also /64): the network, null when not valid */
	static function net($s)
	{
		$s = trim((string)$s);

		if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){0,2})((?:\.\*)+)$/D', $s, $m)) {
			$n = substr_count($m[1], '.') + 1;

			if (($n + (strlen($m[2]) / 2)) !== 4) {
				return null;
			}

			$s = $m[1] . str_repeat('.0', 4 - $n) . '/' . ($n * 8);
		}

		if (!KnApi::validNet($s)) {
			return null;
		}

		list($a, $bits) = array_pad(explode('/', $s, 2), 2, null);
		$bin = inet_pton($a);

		if (($bits === null) || ((int)$bits === strlen($bin) * 8)) {
			return inet_ntop($bin);
		}

		// the address of the network: 1.2.3.4/24 is 1.2.3.0/24
		for ($i = 0; $i < strlen($bin); $i++) {
			$keep = max(0, min(8, (int)$bits - ($i * 8)));
			$bin[$i] = chr(ord($bin[$i]) & (0xff << (8 - $keep)) & 0xff);
		}

		return inet_ntop($bin) . '/' . (int)$bits;
	}

	/** the networks of a text; $bad gets what is not one */
	static function nets($text, &$bad = null)
	{
		$bad = $out = array();

		foreach (preg_split('/[\s,;]+/', is_array($text) ? implode(' ', $text) : (string)$text, -1, PREG_SPLIT_NO_EMPTY) as $s) {
			$n = self::net($s);

			if ($n === null) {
				$bad[] = $s;
			} else {
				$out[$n] = $n;
			}
		}

		return array_values($out);
	}

	static function validPath($path)
	{
		return is_string($path) && (strlen($path) < 200) && mb_check_encoding($path, 'UTF-8') && !preg_match('/[\x00-\x1f\x7f"\'\\\\]/', $path);
	}

	static function validRealm($s)
	{
		return is_string($s) && (strlen($s) < 100) && (preg_match('/^[\p{L}\p{N} ._()@,:!&+-]*$/uD', $s) === 1);
	}

	/** [regular expression, realm, password file], the shortest path first */
	private static function rules($domain, $list)
	{
		$out = array();

		foreach ((array)$list as $k) {
			$path = trim((string)$k['path'], '/');
			$re = '';

			for ($i = 0; $i < strlen($path); $i++) {
				$re .= (ctype_alnum($path[$i]) || ($path[$i] === '/')) ? $path[$i] : sprintf('\\x%02x', ord($path[$i]));
			}

			// the whole site: Let's Encrypt still has to reach its files
			$re = ($path === '') ? '^/(?!\\.well-known/acme-challenge/)' : "^/{$re}(/|$)";

			$realm = trim((string)$k['authname']);
			$realm = (self::validRealm($realm) && ($realm !== '')) ? $realm : 'Restricted';

			// nginx: "off" would open the folder
			$realm = (strtolower($realm) === 'off') ? 'Restricted' : $realm;

			// a name that cannot be written leads to no file: nobody gets in
			$file = preg_match('/^[\p{L}\p{N} ._~@+,=:()!&-]+$/uD', (string)$k['file']) ? $k['file'] : '.not-valid';

			$out[] = array($re, $realm, "/home/httpd/{$domain}/__dirprotect/{$file}", strlen($path));
		}

		usort($out, function ($a, $b) { return $a[3] <=> $b[3]; });

		return $out;
	}

	private static function nginxVar($domain)
	{
		return substr(md5($domain), 0, 12);
	}

	/** before the server blocks: what a request needs, by its address (so also for PHP, CGI and Node.js) */
	static function nginxMaps($domain, $list)
	{
		$auth = $file = '';

		// the first expression that matches decides: the longest path first
		foreach (array_reverse(self::rules($domain, $list)) as $r) {
			$auth .= "\t\"~{$r[0]}\" \"{$r[1]}\";\n";
			$file .= "\t\"~{$r[0]}\" \"{$r[2]}\";\n";
		}

		if ($auth === '') {
			return '';
		}

		$v = self::nginxVar($domain);

		// volatile: asked again after an internal redirect (index files, try_files)
		return "\n## protected directories of '{$domain}'\n"
			. "map \$uri \$kn_auth_{$v} {\n\tvolatile;\n\tdefault off;\n{$auth}}\n\n"
			. "map \$uri \$kn_authfile_{$v} {\n\tvolatile;\n\tdefault /dev/null;\n{$file}}\n";
	}

	/** in the server block of the site */
	static function nginxServer($domain, $list, $nets)
	{
		$out = '';

		if ($list) {
			$v = self::nginxVar($domain);
			$out .= "\n\tauth_basic \$kn_auth_{$v};\n\tauth_basic_user_file \$kn_authfile_{$v};\n";
		}

		foreach ((array)$nets as $n) {
			$out .= (($n === reset($nets)) ? "\n" : '') . "\tdeny {$n};\n";
		}

		return $out;
	}

	static function apache($domain, $list, $nets)
	{
		$out = '';

		foreach (self::rules($domain, $list) as $r) {
			$out .= "\n\t<LocationMatch \"{$r[0]}\">\n\t\tAuthType Basic\n\t\tAuthName \"{$r[1]}\"\n"
				. "\t\tAuthUserFile \"{$r[2]}\"\n\t\tRequire valid-user\n\t</LocationMatch>\n";
		}

		if ($nets) {
			// not 'Require not ip': it would replace what .htaccess and the folders above require
			$out .= "\n\t<Location \"/\">\n\t\tOrder deny,allow\n\t\tDeny from " . implode(' ', $nets) . "\n\t</Location>\n";
		}

		return $out;
	}

	static function lighttpd($domain, $list, $nets)
	{
		$out = '';

		foreach (self::rules($domain, $list) as $r) {
			$out .= "\n\t\$HTTP[\"url\"] =~ \"{$r[0]}\" {\n\t\tauth.backend = \"htpasswd\"\n"
				. "\t\tauth.backend.htpasswd.userfile = \"{$r[2]}\"\n"
				. "\t\tauth.require = ( \"/\" => (\n\t\t\t\"method\" => \"basic\",\n\t\t\t\"realm\" => \"{$r[1]}\",\n"
				. "\t\t\t\"require\" => \"valid-user\"\n\t\t))\n\t}\n";
		}

		foreach ((array)$nets as $n) {
			$out .= "\n\t\$HTTP[\"remoteip\"] == \"{$n}\" {\n\t\turl.access-deny = ( \"\" )\n\t}\n";
		}

		return $out;
	}
}
