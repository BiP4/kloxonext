if [ "$1" == "--help" ] || [ "$1" == "-h" ] ; then
	echo ""
	echo " ------------------------------------------------------------------------------"
	echo "  format: sh $0 [--force|-y]"
	echo " ------------------------------------------------------------------------------"
	echo "  --force or -y"
	echo "      - example: running 'service httpd restart' instead custom 'restart'"
	echo "        declare inside /etc/local/lxlabs/kloxo/etc/process"
	echo "      - use it if trouble restart without '--force' or '-y'"
	echo ""
	exit
else
	ppath="/usr/local/lxlabs/kloxo/etc/process"
	fpath="/usr/local/lxlabs/kloxo/etc/flag"
	
	ASQMAIL=""

	stype=$(ps --no-headers -o comm 1)

	units=""
	if [ "${stype}" == "systemd" ] ; then
		units="$(systemctl list-unit-files --type=service 2>/dev/null)"
	fi

	## KloxoNext - another web server was chosen: the old one gives its ports back first, otherwise
	## the new one cannot start (Apache too, when it goes behind nginx, lighttpd or hiawatha)
	svc_enabled() {
		[ "$(systemctl is-enabled "$1" 2>/dev/null)" == "enabled" ] || [ "$(chkconfig --list "$1" 2>/dev/null|grep ':on')" != "" ]
	}

	if [ "${stype}" == "systemd" ] && [[ " ${list[*]} " == *" nginx "* ]] ; then
		front_waits=""
		for item in lighttpd nginx hiawatha httpd ; do
			if svc_enabled "${item}" ; then
				[ "${item}" != "httpd" ] && ! systemctl is-active -q "${item}" && front_waits="yes"
			elif systemctl is-active -q "${item}" ; then
				systemctl stop "${item}"
			fi
		done
		if [ "${front_waits}" != "" ] && systemctl is-active -q httpd ; then
			systemctl stop httpd
		fi
	fi

	for item in ${list[*]} ; do
		svc_ok='no'
		## KloxoNext - only this service: the whole list for each of them took over a minute on Ubuntu
		if [ "$(chkconfig --list ${item} 2>/dev/null)" != "" ] ; then
			svc_ok='yes'
		fi
		#if [ "$(command -v systemctl)" != "" ] ; then
		#if [ "$(ps --no-headers -o comm 1)" == "systemd" ] ; then
		if [ "${stype}" == "systemd" ] ; then
			if [ "$(echo "${units}"|grep ^${item})" != "" ] ; then

				svc_ok='yes'
			fi
		fi

		if [ "${svc_ok}" == 'yes' ] ; then
			svc_on='no'
			if [ "$(chkconfig --list ${item} 2>/dev/null|grep ':on')" != "" ] ; then
				svc_on='yes'
			fi
			#if [ "$(command -v systemctl)" != "" ] ; then
			#if [ "$(ps --no-headers -o comm 1)" == "systemd" ] ; then
			if [ "${stype}" == "systemd" ] ; then
				if [ "$(systemctl is-enabled ${item} 2>/dev/null)" == "enabled" ] ; then
					svc_on='yes'
				fi
			fi

			## KloxoNext - the configuration may be in the middle of a change: a running nginx is not
			## stopped for one that it cannot start with (the end of the change asks for a restart too)
			if [ "${svc_on}" == 'yes' ] && [ "${item}" == "nginx" ] && [ "$(pgrep -x nginx)" != "" ] ; then
				for try in 1 2 3 4 5 6 ; do
					nginx -t >/dev/null 2>&1 && break
					if [ "${try}" == "6" ] ; then
						echo "- nginx left running: its new configuration has errors, see 'nginx -t'"
						continue 2
					fi
					sleep 1
				done
			fi

			if [ "${svc_on}" == 'yes' ] ; then
					echo ""
					if [ "$1" == "--force" ] || [ "$1" == "-y" ] ; then
						if [ "${item}" == "qmail" ] ; then
							ASQMAIL="qmail"
							sh /script/restart-mail
						elif [ "${item}" == "nsd" ] ; then
							service ${item} restart
						elif [ "${item}" == "spawn-fcgi" ] ; then
							'rm' -f /run/kloxo-fcgiwrap/fcgiwrap.sock
							service ${item} restart
						else
							service ${item} restart
						fi
					else
						if [ -f ${ppath}/custom.${item} ] ; then
							sh ${ppath}/custom.${item}
						elif [ -f ${ppath}/${item} ] ; then
							sh ${ppath}/${item}
						else
							service ${item} restart
						fi
					fi

					## KloxoNext - it did not start: a site was deleted while it read the configuration
					if [ "${item}" == "nginx" ] ; then
						for try in 1 2 3 ; do
							[ "$(pgrep -x nginx)" != "" ] && break
							sleep 1
							service nginx start
						done
					fi

					echo "-------------------------------------------------------------------"
			else
				if [ "$(pgrep ^${item})" != "" ] ; then
					service ${item} stop
				fi
			fi
		fi
	done

	if [ "${ASQMAIL}" != "qmail" ] ; then
		echo ""
		echo "- For help, type '$0 [--help|-h]'"
	fi
fi

