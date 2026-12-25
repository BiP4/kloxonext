<?php 

include_once "lib/html/include.php";

initProgram('admin');

// KloxoNext - unique per-server certificate (see /script/ssl-default-generate)
exec("sh /script/ssl-default-generate");
$kloxo_file_path = "{$sgbl->__path_program_root}/etc/ssl-default";
$kloxo_ssl_path = "/home/kloxo/ssl";
$kloxo_etc_path = "{$sgbl->__path_program_root}/etc";

$login->loadAllObjects('ipaddress');
$ilist = $login->getList('ipaddress');

foreach($ilist as $b) {
	if (strrpos($b->nname, '__localhost')) {
		$n = $b->nname;

		print("- Process for '{$n}' ssl files\n");

		if (!is_link("{$kloxo_ssl_path}/{$n}.pem")) {
			$list = array('key', 'crt', 'ca', 'pem');

			foreach ($list as $k => $v) {
				if (file_exists("{$kloxo_file_path}/default.{$v}")) {
					exec("'cp' -f {$kloxo_file_path}/default.{$v} {$kloxo_ssl_path}/$n.{$v}");
				}
			}
		}
	}
}

print("- Process for 'program' SSL files\n");

if ((!is_link("{$kloxo_etc_path}/program.pem")) ||
		((is_link("{$kloxo_etc_path}/program.pem")) && (!file_exists("{$kloxo_etc_path}/program.pem")))) {
	$list = array('key', 'crt', 'ca', 'pem');

	foreach ($list as $k => $v) {
		if (file_exists("{$kloxo_file_path}/default.{$v}")) {
			exec("'rm' -f {$kloxo_etc_path}/program.{$v}");
			exec("'cp' -f {$kloxo_file_path}/default.{$v} {$kloxo_etc_path}/program.{$v}");
		}
	}
}

print("- Process for Pure-FTPD SSL files\n");

$pureftp_path="/etc/pki/pure-ftpd";

if (file_exists("{$pureftp_path}/pure-ftpd.pem")) {
	exec("'mv' -f {$pureftp_path}/pure-ftpd.pem {$pureftp_path}/pure-ftpd.pem.old");
}

	exec("ln -sf {$kloxo_etc_path}/program.pem {$pureftp_path}/pure-ftpd.pem");

print("- Process for Qmail-toaster SSL files\n");

$qmail_path="/var/qmail/control";

if (file_exists("{$qmail_path}/servercert.pem") && !is_link("{$qmail_path}/servercert.pem")) {
	exec("'mv' -f {$qmail_path}/servercert.pem {$qmail_path}/servercert.pem.old");
	exec("'cp' -f {$kloxo_etc_path}/program.pem {$qmail_path}/servercert.pem; ".
		"chown -f root:qmail {$qmail_path}/servercert.pem");
}
$login->loadAllObjects('sslcert');
$slist = $login->getList('sslcert');

$sslpath = "/home/kloxo/ssl";
$lepath = "/etc/letsencrypt";

$spath = "/root/.startapi.sh";

print("- Update for 'domain' SSL files\n");

foreach($slist as $b) {
	if (csb($b->parent_clname, 'web-')) {
		$dom = $b->nname;
		$type = $b->add_type;

		if ($type === 'letsencrypt') {
			$adir = sslcert::acmeDir($dom, isset($b->ssl_data_b->key_bits_r) ? $b->ssl_data_b->key_bits_r : '');

			if (file_exists("{$adir}/ca.cer")) {
				print("  * Letsencrypt SSL file for '{$dom}'\n");
				$b->text_key_content = file_get_contents("{$adir}/{$dom}.key");
				$b->text_crt_content = file_get_contents("{$adir}/{$dom}.cer");
				$b->text_ca_content  = file_get_contents("{$adir}/ca.cer");
				$b->text_ca_content .= "\n" . file_get_contents("{$kloxo_file_path}/letsencryptauthorityx3.pem");
				$b->setUpdateSubaction();

				$b->write();
			}
		} elseif ($type === 'startapi') {
			if (file_exists("{$spath}/{$dom}/{$dom}.pem")) {
				print("  * StartAPI SSL file for '{$dom}'\n");
				$b->text_key_content = file_get_contents("{$spath}/{$dom}/{$dom}.key");
				$b->text_crt_content = file_get_contents("{$spath}/{$dom}/{$dom}.cer");
				$b->text_ca_content = file_get_contents("{$spath}/{$dom}/ca.cer");

				$b->setUpdateSubaction();

				$b->write();
			}
		}
	}

	$b->was();
}

print("- Process for 'domain' SSL files\n");

foreach($slist as $b) {
	if (csb($b->parent_clname, 'web-')) {
		$dom = $b->nname;

		// MR -- remove old data for domain in letsencrypt data
		exec("'rm' -rf {$lepath}/{live,archive,renewal}/{$dom}-*");

		foreach (array('key', 'crt', 'ca', 'pem') as $k) {
			@unlink("{$sslpath}/{$dom}.{$k}");
		}

		if ($b->parent_domain) {
			$par = $b->parent_domain;

			$list = array('key', 'crt', 'ca', 'pem');

			foreach ($list as $k => $v) {
				if ((strpos($par, '/') === false) && file_exists("{$sslpath}/{$par}.{$v}")) {
					print("  * SymLink SSL file for '{$dom}' from '{$par}'\n");
					symlink("{$sslpath}/{$par}.{$v}", "{$sslpath}/{$dom}.{$v}");
				}
			}
		} else {
			$keyc = $b->text_key_content;
			$crtc = $b->text_crt_content;
			$cac = ($b->text_ca_content) ? $b->text_ca_content : '';
			$pemc = "{$keyc}\n{$crtc}\n{$cac}";

			$list = array('key' => $keyc, 'crt' => $crtc, 'ca' => $cac);

			foreach($list as $k => $v) {
				if (strpos($v, '-----BEGIN') !== false) {
					// KloxoNext - the text comes from a client: never through a shell
					sslcert::saveFile("{$sslpath}/{$dom}.{$k}", "{$v}\n");
				}
			}

			print("  * SSL file for '{$dom}'\n");

		//	exec("echo '{$keyc}\n{$crtc}\n{$cac}' >{$sslpath}/{$dom}.pem");
			sslcert::saveFile("{$sslpath}/{$dom}.pem", $pemc);
		}
	/*
		// MR -- disabled till full implementing in web
		if (!file_exists("{$sslpath}/{$dom}.hpkp")) {
			exec("openssl rsa -in /home/kloxo/ssl/{$dom}.pem -outform der -pubout | " .
				"openssl dgst -sha256 -binary | " .
				"openssl enc -base64 >/home/kloxo/ssl/{$dom}.hpkp");
		}
	*/
	}

	$b->was();
}



// KloxoNext - renewed certificates for mail.<domain> (Postfix / Dovecot SNI)
print("- Process for mail (mail.<domain>) SSL files\n");
KnMail::applySni();

// KloxoNext - the same certificates for https://<domain>:<panel port>
print("- Process for panel (https://<domain>:<panel port>) SSL files\n");
KnPanelSsl::apply();
