<?php
	$req = '';
	$dom = '';

	// MR -- this is for testing
//	$req .= "--staging ";

	$req .= "--keylength {$key_bits} ";

	if ($emailAddress === 'N/A') {
		$req .= '';
	} else {
		$req .= "--accountemail {$emailAddress} ";
	}

	$doms = explode(" ", $subjectAltName);

	$count = 1;

	foreach ($doms as $k => $v) {
		if ($count === 1) {
			$basedom = $v;
		}

		$dom .= "\t--domain $v  \\\n";

		$count++;
	}
?>
#!/bin/sh

logdir="/var/log/acme.sh"
rootpath="/root/.acme.sh"
sslpath="/home/kloxo/ssl"
maindom="<?php echo $basedom; ?>"
<?php // KloxoNext - acme.sh keeps certificates with elliptic curve keys in a folder of their own ?>
certdir="${rootpath}/${maindom}<?php echo (strpos($key_bits, 'ec-') === 0) ? '_ecc' : ''; ?>"
<?php // KloxoNext - always --issue: --renew would keep the old list of names ?>
action="--force --issue"

${rootpath}/acme.sh ${action} --webroot /var/run/letsencrypt \
<?php echo $dom; ?>
	<?php echo $req; ?> > ${logdir}/acme.sh_tmp.log 2>&1

RETVAL=$?

cat ${logdir}/acme.sh_tmp.log >> ${logdir}/acme.sh.log
'rm' -f ${logdir}/acme.sh_tmp.log

if [ ${RETVAL} -eq 0 ] ; then
	if [ -f ${certdir}/ca.cer ] ; then
		cd ${certdir}

		merge="cat ${maindom}.key ${maindom}.cer ca.cer > ${maindom}.pem"
		echo "[$(date)] Merge with '${merge}'" >> ${logdir}/acme.sh.log
		cat ${maindom}.key ${maindom}.cer ca.cer > ${maindom}.pem

		for i in .ca .crt .key .pem ; do
			case "${i}" in
				.ca) src="ca.cer" ;;
				.crt) src="${maindom}.cer" ;;
				*) src="${maindom}${i}" ;;
			esac

			## KloxoNext - a linked certificate is a link to the files of another domain: replace it, do not write through it
			cp -f --remove-destination ${certdir}/${src} ${sslpath}/${maindom}${i}
			echo "[$(date)] Copy '${certdir}/${src}' to '${sslpath}/${maindom}${i}'" >> ${logdir}/acme.sh.log
		done

		chmod 600 ${sslpath}/${maindom}.key ${sslpath}/${maindom}.pem
	fi
fi

exit ${RETVAL}