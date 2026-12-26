# KloxoNext - programs installed by "npm install -g" and "composer global require" of a user
if [ "$(id -u)" -ne 0 ] && [ -n "${HOME}" ] ; then
	for d in "${HOME}/.npm-global/bin" "${HOME}/.config/composer/vendor/bin" ; do
		case ":${PATH}:" in
			*":${d}:"*) ;;
			*) PATH="${PATH}:${d}" ;;
		esac
	done
	unset d
	export PATH
fi
