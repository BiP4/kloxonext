#!/bin/bash
# KloxoNext - antivirus checks inside an installed test container with ClamAV (sh /script/kn-clamav install)
#   clamavtest.sh files|mail|links|actions   each part uses its own files; 'files', 'mail' and
#                                            'links' may run at the same time
# Uses the clients knca / kncb with the domains knca.test / kncb.test and box@ in each.

A="sh /script/kn-clamav"
U=${KN_U:-knca} ; D=${KN_D:-knca.test} ; W=/home/${U}/${D}
# the EICAR test file, in pieces: this script is not a virus
eicar() { printf '%s%s%s' 'X5O!P%@AP[4\PZX54(P^)7CC)7}$' 'EICAR-STANDARD-ANTIVIRUS' '-TEST-FILE!$H+H*' ; }
ok() { printf '  %-62s %s\n' "$1" "$([[ "$2" == "$3" ]] && echo OK || echo "FAILED: '$2' instead of '$3'")" ; }
# status of the newest event whose path/subject contains $1
st() { ${A} list "{\"q\":\"$1\"}" | python3 -c 'import json,sys; r=json.load(sys.stdin)["rows"]; print(r[0][sys.argv[1]] if r else "none")' "${2:-status}" ; }
gone() { [[ -e "$1" ]] && echo there || echo gone ; }
wait_st() { for i in $(seq 1 40) ; do [[ "$(st "$1")" != none ]] && break ; sleep 0.5 ; done ; sleep 0.3 ; st "$1" ; }

t_files() {
	runuser -u ${U} -- bash -c "$(declare -f eicar); eicar > ${W}/kt-ssh.txt; echo clean > ${W}/kt-clean.txt"
	ok "file written by the account" "$(wait_st kt-ssh)" quarantined
	ok "  removed from the site" "$(gone ${W}/kt-ssh.txt)" gone
	ok "clean file stays" "$(gone ${W}/kt-clean.txt)" there

	cat > ${W}/kt-up.php <<-'EOF'
	<?php echo move_uploaded_file($_FILES['f']['tmp_name'], __DIR__ . '/' . basename($_FILES['f']['name'])) ? 'moved' : 'refused';
	EOF
	chown ${U}:${U} ${W}/kt-up.php
	eicar > /root/kt-php.bin
	r="$(curl -s -H "Host: ${D}" -F "f=@/root/kt-php.bin" http://127.0.0.1/kt-up.php)"
	ok "PHP upload answered by the site" "$([[ "${r}" =~ ^(moved|refused)$ ]] && echo yes || echo "${r:0:60}")" yes
	sleep 3
	ok "  uploaded file is not in the site" "$(gone ${W}/kt-php.bin)" gone

	# three levels of archive
	(mkdir -p /root/kt && cd /root/kt && eicar > a.txt && zip -q a.zip a.txt && tar czf b.tgz a.zip && cp b.tgz ${W}/kt-arch.tgz)
	ok "virus in a zip in a tar.gz" "$(wait_st kt-arch)" quarantined

	head -c 60000000 /dev/zero > ${W}/kt-big.bin
	for i in $(seq 1 300) ; do echo "x${i}" > ${W}/kt-many-${i}.txt ; done
	eicar > ${W}/kt-aftermany.txt
	ok "found after 300 other files" "$(wait_st kt-aftermany)" quarantined
	ok "owner is the account" "$(st kt-aftermany owners | grep -o "'${U}'")" "'${U}'"
	rm -rf ${W}/kt-* /root/kt /root/kt-php.bin
}

mailbox() { grep -rl --exclude="dovecot*" "$1" /home/vmail/$2/box/Maildir 2>/dev/null | head -1 ; }

t_mail() {
	msg() { printf 'From: a@%s\nTo: box@%s\nSubject: %s\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=b1\n\n--b1\nContent-Type: text/plain\n\nhello\n--b1\nContent-Type: application/octet-stream; name=x.txt\nContent-Transfer-Encoding: base64\n\n%s\n--b1--\n' "$3" "$4" "$1" "$2" ; }
	V="$(eicar | base64 -w0)" ; C="$(echo clean | base64)"
	N=$$
	msg "ktm-in-${N}" "${V}" out.test ${D} | sed 's/$/\r/' > /root/ktm1
	msg "ktm-clean-${N}" "${C}" out.test ${D} | sed 's/$/\r/' > /root/ktm2
	curl -s smtp://127.0.0.1:25 --mail-from a@out.test --mail-rcpt box@${D} --mail-rcpt box@kncb.test -T /root/ktm1
	curl -s smtp://127.0.0.1:25 --mail-from a@out.test --mail-rcpt box@${D} -T /root/ktm2
	msg "ktm-php-${N}" "${V}" ${D} kncb.test | sendmail -f box@${D} box@kncb.test
	ok "infected message received by SMTP" "$(wait_st ktm-in-${N})" quarantined
	ok "infected message sent by a local program" "$(wait_st ktm-php-${N})" quarantined
	sleep 2
	ok "infected message not delivered" "$(mailbox ktm-in-${N} ${D})" ""
	ok "clean message delivered" "$([[ -n "$(mailbox ktm-clean-${N} ${D})" ]] && echo yes)" yes
	ok "client B sees only its own address" "$(${A} list "{\"q\":\"ktm-in-${N}\",\"accounts\":[\"kncb\"],\"domains\":[\"kncb.test\"]}" | grep -c "box@${D}")" 0

	id="$(st ktm-in-${N} id)"
	ok "deliver from quarantine" "$(${A} act ${id} restore admin)" '{"done": 1, "errors": []}'
	for i in $(seq 1 20) ; do [[ -n "$(mailbox ktm-in-${N} ${D})" && -n "$(mailbox ktm-in-${N} kncb.test)" ]] && break ; sleep 0.5 ; done
	sleep 4      # the monitor has looked at it too
	ok "  delivered to both recipients and kept" "$([[ -n "$(mailbox ktm-in-${N} ${D})" && -n "$(mailbox ktm-in-${N} kncb.test)" ]] && echo yes)" yes
	ok "  status" "$(st ktm-in-${N})" released
	# the released message sent again by somebody who has it: scanned as any other
	sed 's/$/\r/' "$(mailbox ktm-in-${N} ${D})" | sed "s/ktm-in-${N}/ktm-again-${N}/" > /root/ktm3
	curl -s smtp://127.0.0.1:25 --mail-from a@out.test --mail-rcpt box@${D} -T /root/ktm3
	ok "its mark cannot be used twice" "$(wait_st ktm-again-${N})" quarantined
	# a message put in the mailbox without the mail server (IMAP upload, webmail)
	runuser -u vmail -- bash -c "$(declare -f eicar); eicar > /home/vmail/${D}/box/Maildir/tmp/ktimap${N}; mv /home/vmail/${D}/box/Maildir/tmp/ktimap${N} /home/vmail/${D}/box/Maildir/cur/ktimap${N}:2,S"
	ok "infected message stored in a mailbox" "$(wait_st ktimap${N})" quarantined
	rm -f /root/ktm[123] ; grep -rl "ktm-.*-${N}" /home/vmail/{${D},kncb.test}/box/Maildir | xargs -r rm -f
}

t_links() {
	# root must never remove or write a file outside the folder of the account
	mkdir -p /root/ktl ; echo secret > /root/ktl/victim.txt
	runuser -u ${U} -- bash -c "$(declare -f eicar); mkdir -p ${W}/ktl/d; eicar > ${W}/ktl/d/victim.txt"
	ok "found" "$(wait_st ktl/d/victim)" quarantined
	id="$(st ktl/d/victim id)"
	rm -rf ${W}/ktl/d ; ln -s /root/ktl ${W}/ktl/d ; rm -f /root/ktl/victim.txt
	ok "restore through a link is refused" "$(${A} act ${id} restore admin | grep -c '"done": 0')" 1
	ok "  nothing written there" "$(gone /root/ktl/victim.txt)" gone
	ok "  still in quarantine" "$(st ktl/d/victim)" quarantined
	rm -f ${W}/ktl/d ; mkdir ${W}/ktl/d ; chown ${U}:${U} ${W}/ktl/d
	ok "restore in the real folder" "$(${A} act ${id} restore admin)" '{"done": 1, "errors": []}'
	sleep 3
	ok "  stays, with its owner" "$(stat -c %U ${W}/ktl/d/victim.txt 2>&1)" ${U}
	ok "  status" "$(st ktl/d/victim)" restored
	# quarantined again on request: the folder is a link now
	mv ${W}/ktl/d ${W}/ktl/e ; ln -s ${W}/ktl/e ${W}/ktl/d
	${A} act ${id} quarantine admin >/dev/null
	ok "quarantine through a link does nothing" "$(gone ${W}/ktl/e/victim.txt)" there
	rm -rf ${W}/ktl /root/ktl
	ok "scan outside /home is refused" "$(${A} scan-bg /etc | grep -c ERROR)" 1
	ok "bad settings are refused" "$(${A} set 'EXCLUDE=/a;rm' MAX_MB=x | grep -c ERROR)" 1
}

t_actions() {
	N=$$      # new names and content in every run (allowed content stays allowed)
	${A} set FILE_ACTION=alert MAIL_ACTION=reject ; sleep 3
	# EICAR allows only blanks after it, 128 bytes in all: the run number in spaces and tabs
	pad() { local n=${N} ; eicar ; while (( n )) ; do (( n % 2 )) && printf ' ' || printf '\t' ; n=$(( n / 2 )) ; done ; head -c "$1" /dev/zero | tr '\0' '\n' ; }
	pad 0 > ${W}/kta1-${N}.txt ; pad 1 > ${W}/kta2-${N}.txt ; pad 2 > ${W}/kta3-${N}.txt
	ok "alert only" "$(wait_st kta1-${N})$(wait_st kta2-${N})$(wait_st kta3-${N})" alertalertalert
	ok "  the file stays" "$(gone ${W}/kta1-${N}.txt)" there
	i1=$(st kta1-${N} id) ; i2=$(st kta2-${N} id) ; i3=$(st kta3-${N} id)
	${A} act ${i1} quarantine admin >/dev/null ; ${A} act ${i2} delete admin >/dev/null ; ${A} act ${i3} ignore admin >/dev/null
	ok "quarantine / delete / allow" "$(st kta1-${N}) $(st kta2-${N}) $(st kta3-${N})" "quarantined deleted ignored"
	ok "  files" "$(gone ${W}/kta1-${N}.txt) $(gone ${W}/kta2-${N}.txt) $(gone ${W}/kta3-${N}.txt)" "gone gone there"
	touch ${W}/kta3-${N}.txt ; cat ${W}/kta3-${N}.txt > /root/x3 ; cat /root/x3 > ${W}/kta3-${N}.txt ; rm -f /root/x3 ; sleep 12
	ok "allowed content is not reported again" "$(st kta3-${N})" ignored
	ok "delete of the quarantined copy" "$(${A} act ${i1} delete admin ; ls /var/lib/kloxo-clamav/quarantine/${i1} 2>/dev/null)" '{"done": 1, "errors": []}'

	(printf 'Subject: kta-rej\r\n\r\n' ; eicar) > /root/kta4
	ok "refused by SMTP" "$(curl -sv smtp://127.0.0.1:25 --mail-from a@out.test --mail-rcpt box@${D} -T /root/kta4 2>&1 | grep -c '550 5.7.1 Message rejected: virus')" 1
	${A} set MAIL_ACTION=alert ; sleep 3
	sed -i "s/kta-rej/kta-warn-${N}/" /root/kta4
	curl -s smtp://127.0.0.1:25 --mail-from a@out.test --mail-rcpt box@${D} -T /root/kta4 ; sleep 5
	f="$(mailbox kta-warn-${N} ${D})"
	ok "delivered with a warning" "$(grep -c '^X-Virus-Status: Infected' "${f}")" 1
	ok "  one alert only" "$(${A} list "{\"q\":\"kta-warn-${N}\"}" | grep -o '"total": [0-9]*')" '"total": 1'
	mv "${f}" "$(dirname "$(dirname "${f}")")/cur/$(basename "${f}"):2,S"      # read by its owner
	${A} act "$(st kta-warn-${N} id)" delete admin
	ok "  deleted from the mailbox by the administrator" "$(st kta-warn-${N}) [$(mailbox kta-warn-${N} ${D})]" "deleted []"
	rm -f /root/kta4 ${W}/kta*.txt

	${A} set FILE_ACTION=quarantine MAIL_ACTION=quarantine
	# written while the service is stopped: caught up at its start
	sleep 12 ; systemctl stop kloxo-clamav ; eicar > ${W}/kta-off-${N}.txt
	curl -s smtp://127.0.0.1:25 --mail-from a@out.test --mail-rcpt box@${D} -T <(printf "Subject: kta-noav-${N}\r\n\r\nclean\r\n") ; sleep 1
	ok "mail passes when the antivirus is stopped" "$([[ -n "$(mailbox kta-noav-${N} ${D})" ]] && echo yes)" yes
	rm -f "$(mailbox kta-noav-${N} ${D})"
	systemctl start kloxo-clamav
	ok "written while it was stopped" "$(wait_st kta-off-${N})" quarantined
}

"t_$1"
