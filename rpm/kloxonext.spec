#    KloxoNext - RPM package (AlmaLinux / Rocky Linux 9 and 10)
#
#    Replaces the Kloxo Next Generation package 'kloxo' (8.x): installing it on a KloxoNG
#    server starts the migration (sh /script/kloxong-migrate) once dnf has finished:
#    PHP, mail (qmail-toaster -> Postfix + Dovecot), configurations, third-party apps.
#    On a KloxoNext server it is an update (cleanup); on a new server it installs.
#
#    Build: bash rpm/build-rpm.sh   (rpm/RPMS/kloxonext-<version>-<release>.<dist>.noarch.rpm)

%global kloxopath /usr/local/lxlabs/kloxo

# shell, PHP and Python files of the panel must not turn into package dependencies
%global __requires_exclude_from ^%{kloxopath}/.*$
%global __provides_exclude_from ^%{kloxopath}/.*$
%global __brp_python_bytecompile %{nil}
%global __brp_mangle_shebangs %{nil}
%global debug_package %{nil}

Name:           kloxonext
Version:        %{kn_version}
Release:        %{kn_release}%{?dist}
Summary:        KloxoNext web hosting control panel
License:        AGPLv3
URL:            https://github.com/BiP4/kloxonext
Source0:        kloxonext-%{version}.tar.gz
BuildArch:      noarch

# the KloxoNG / Kloxo-MR panel package
Obsoletes:      kloxo < 9
Obsoletes:      kloxomr < 9
Obsoletes:      kloxomr7 < 9
Provides:       kloxo = %{version}-%{release}
# their /etc/yum.repos.d/kloxo.repo (KloxoNG copr, qmail, nginx.org ...): not used any more
Obsoletes:      kloxo-release < 9
Obsoletes:      kloxong-release < 9
Obsoletes:      kloxong-testing < 9

Requires:       bash
Requires:       coreutils
Requires:       findutils
Requires:       rsync
Requires:       systemd
Requires:       tar
Requires:       which
Requires(pre):  shadow-utils

%description
KloxoNext is a web hosting control panel based on Kloxo Next Generation, rebuilt for
current distributions: PHP 8 panel, native PHP packages for the websites, nginx / Apache,
BIND (DNSSEC), Postfix + Dovecot (SpamAssassin / Bogofilter, OpenDKIM), Pure-FTPd,
MariaDB, optional PostgreSQL. Dedicated IPv4 / IPv6 addresses per client, Let's Encrypt
certificates (wildcard too) for the websites, mail.<domain> and the panel, jailed shell for
the clients. Optional Node.js 22+ and Composer for the administrator and the clients.
Optional antivirus (ClamAV) for the files of the accounts and the mail, with quarantine and
alerts in the panel. REST API with tokens, and modules for WHMCS and FOSSBilling.

Installed over Kloxo Next Generation it migrates the server (sh /script/kloxong-migrate).

%prep
%setup -q -n kloxonext-%{version}

%build

%install
%{__mkdir_p} %{buildroot}%{kloxopath}
%{__cp} -a kloxo/. %{buildroot}%{kloxopath}/
# runtime folders: created by the panel, never owned by the package
%{__rm} -rf %{buildroot}%{kloxopath}/log %{buildroot}%{kloxopath}/session %{buildroot}%{kloxopath}/pid
%{__ln_s} -f %{kloxopath}/pscript %{buildroot}/script
%{__mkdir_p} %{buildroot}%{kloxopath}/etc/conf
echo '%{version}-%{kn_release}' > %{buildroot}%{kloxopath}/etc/conf/package-version

%pretrans -p <lua>
-- /script was a directory on very old Kloxo versions: the package installs a symlink
local st = posix.stat("/script")
if st and st.type == "directory" then
  os.rename("/script", "/script.rpmold." .. os.time())
end

%pre
. /etc/os-release 2>/dev/null
major="${VERSION_ID%%%%.*}"

if [ -n "${major}" ] && [ "${major}" -lt 9 ] 2>/dev/null ; then
	echo "*** KloxoNext needs AlmaLinux / Rocky Linux 9 or 10 (this is ${PRETTY_NAME})."
	echo "*** Upgrade the system first (ELevate: https://wiki.almalinux.org/elevate/),"
	echo "*** then install this package again. Nothing was changed."
	exit 1
fi

# what was installed before: decides migration / update / install in %%post
mkdir -p /var/lib/kloxonext
if rpm -q kloxo >/dev/null 2>&1 ; then
	rpm -q --qf '%%{VERSION}\n' kloxo | head -1 > /var/lib/kloxonext/previous-kloxo
fi

getent group lxlabs >/dev/null || groupadd -r lxlabs
getent passwd lxlabs >/dev/null || useradd -r -M -d /home/lxlabs -g lxlabs -s /sbin/nologin \
	-c "Kloxo Website Control Panel" lxlabs
exit 0

%post
echo 'kloxo' > /script/programname
mkdir -p %{kloxopath}/log %{kloxopath}/session %{kloxopath}/pid %{kloxopath}/etc/flag
chmod 777 %{kloxopath}/session

prev="$(cat /var/lib/kloxonext/previous-kloxo 2>/dev/null)"

if [ -n "${prev}" ] && [ "${prev%%%%.*}" -lt 9 ] 2>/dev/null && [ ! -f %{kloxopath}/etc/flag/kloxonext-migrated.flg ] ; then
	mode=migrate
elif [ -d /var/lib/mysql/kloxo ] ; then
	mode=update
else
	mode=install
fi

# the work needs dnf (PHP, Postfix, Dovecot ...): it runs as its own service once this
# transaction has ended; KLOXONEXT_NO_AUTO=1 leaves it to the administrator
if [ -n "${KLOXONEXT_NO_AUTO}" ] || ! command -v systemd-run >/dev/null 2>&1 || [ ! -d /run/systemd/system ] ; then
	echo
	echo "  KloxoNext installed. Finish with:  sh /script/kloxonext-rpm-setup ${mode}"
	echo
else
	systemctl reset-failed kloxonext-setup.service >/dev/null 2>&1
	systemd-run --unit=kloxonext-setup --description="KloxoNext ${mode}" --no-block \
		--property=Type=oneshot --property=TimeoutStartSec=infinity \
		/bin/bash %{kloxopath}/pscript/kloxonext-rpm-setup "${mode}" >/dev/null 2>&1

	echo
	echo "  KloxoNext: ${mode} started in the background (it waits for dnf to finish)."
	echo "  Follow it:   journalctl -fu kloxonext-setup"
	echo "  Log:         /var/log/kloxonext-setup.log"
	echo
fi
exit 0

%files
%defattr(-,root,root,-)
%license LICENSE.txt
%{kloxopath}
/script

%changelog
* Sat Dec 26 2026 KloxoNext <noreply@github.com> - 9.3.0-1
- Security: a client could write into the configuration of the web server through Blocked IPs and
  Protected Directories; the values are checked now
- Security: nginx gave .htaccess and .htpasswd to the visitors where it serves the files itself;
  Lighttpd did so too
- Removed: Hiawatha. A server that used it continues with nginx (in front of Apache, if it was so)
  after this update
- SSL: wildcard certificates of Let's Encrypt (Security > Wildcard Certificates), only for the
  domains that the administrator asks for; used by the subdomains, their mail and the panel, and
  renewed by themselves. DNS of the panel or Cloudflare
- Fixed: no Let's Encrypt certificate on servers installed with the RPM (acme.sh was in the
  wrong folder)
- Node.js 22+ and Composer (optional), for the administrator and the clients, in the panel and
  in the shell; Node.js applications behind a domain, with limits per account
- Fixed: Blocked IPs and Protected Directories did nothing on nginx without Apache, and little on
  Lighttpd
- Fixed on nginx: the headers of Web Features were missing on PHP pages; a page made for http was
  given for one second to visitors with https; redirects of Apache led from https to http
- Fixed: Lighttpd in front of Apache never used Apache, so .htaccess was ignored; Lighttpd ended at
  every reload since 9.2.1; after a change of the web server the new one could not start
- API: field wildcard of a certificate; the list of requests shows which program asked

* Sat Dec 26 2026 KloxoNext <noreply@github.com> - 9.2.2-1
- Fixed: the daily rotation of the logs ended with an error; the log folder of Lighttpd was
  writable by everybody

* Sat Dec 26 2026 KloxoNext <noreply@github.com> - 9.2.1-1
- Web server: changes of a site, a certificate, an account or its PHP settings no longer restart
  nginx, Apache and PHP-FPM; they read the new configuration (sh /script/reload-web) and requests
  in progress are not cut. A configuration with errors is not loaded
- Fixed: behind nginx, on a server without sites and on slaves, Apache stayed down after an update
- API: redirect of a domain from http to https (https_redirect)

* Sat Dec 26 2026 KloxoNext <noreply@github.com> - 9.2.0-1
- Security: a client could run commands as root through the forms of the SSL certificates and
  through the fields of Web Features. They are checked now. Update servers with clients you do
  not know, then run once: sh /script/fixweb
- Security: certificates only for names of domains of the same account; private keys readable
  only by root; the old API no longer writes passwords in its log
- API: tokens (Security > API Access, sh /script/kn-api) for the administrator and resellers,
  with permissions, allowed addresses, expiry date and a list of the last requests
- API: REST API at /api/v1/ for accounts, plans, domains, PHP versions, Let's Encrypt
  certificates, usage and login links; modules for WHMCS 8 and FOSSBilling 0.8
- API: the old one (webcommand.php) accepts only tokens. A billing platform that logs in with
  the password of an account needs a token in its password field after this update
- SSL: certificates with elliptic curve keys are installed; a failed request shows the reason
- Web server: a running nginx is not stopped for a configuration it cannot start with; the
  first site of an account no longer answers 503 for PHP pages
- Accounts: a deleted account no longer leaves its system user when its PHP was still running

* Fri Dec 25 2026 KloxoNext <noreply@github.com> - 9.1.2-1
- Antivirus (optional, installed from Security > Antivirus or setup.sh --with-clamav, needs
  2 GB of RAM + swap): ClamAV scans every file as soon as it is written in the accounts, every
  message received or sent before it is accepted, and all accounts every week
- Antivirus: infected files and messages go to quarantine, or are only reported / refused
- Antivirus: the administrator sees all alerts with their history and can restore, deliver,
  delete, quarantine or allow; also for the slave servers
- Antivirus: clients see in Security > Virus Alerts only the alerts about their own files
  and domains
- Mail Server Settings: the option Enable Virus Scan removed (no effect with Postfix)

* Fri Dec 25 2026 KloxoNext <noreply@github.com> - 9.1.1-1
- Security: jailed shell (Shell Access, /usr/bin/lxjailshell) really locks the client into
  its home directory over SSH, SFTP and the panel terminal; saving the SSH Configuration page
  removed the rule and the client saw the whole system. The rule is put back after every save
  and by cleanup; without it these clients are refused. Existing jailed clients are repaired
- Security: a jail that cannot be set is reported and leaves the account without a shell
- Panel: Login as stays in the account of the client in the sidebar, top bar, database pages,
  file permissions / ownership and redirects; the sidebar shows the client and the way back
- Panel: https://<domain>:<panel port> served with the SSL certificate of the domain (SNI)
- DNS: the DNS Records list and the page of a record keep the tabs of the zone
- Webmail: SnappyMail no longer fails with "Can't connect to host ssl://127.0.0.1:993" after
  an update; its previous copy is hidden and not offered as a webmail application
- SSH Configuration on Ubuntu: path of sftp-server fixed
- Tested on AlmaLinux 9, AlmaLinux 10 and Ubuntu 26.04

* Thu Dec 24 2026 KloxoNext <noreply@github.com> - 9.1.0-1
- Mail: mail.<domain> and <domain> served with the SSL certificate of the domain on
  25/465/587/110/143/993/995 (TLS SNI: Postfix tls_server_sni_maps, Dovecot local_name),
  rebuilt when a certificate or a domain is added, removed or renewed (fixmail-sni)
- Mail: outgoing mail always uses the server name in HELO (smtp_helo_name = $myhostname)
- Mail: sent from every public IPv4 of the server (random per message) and over IPv6;
  addresses to skip in Mail Server Settings; NAT map honoured
- Mail: SPF Automatic IPs lists every public IPv4/IPv6 and follows changes; SPF redirect
  syntax fixed; Mail Server Settings re-applies the domain keys
- PostgreSQL (optional, installed from the admin panel or setup.sh --with-postgresql):
  databases, users, privilege sets, Optimize / Reindex / Backup, Adminer single sign-on,
  client backups
- PostgreSQL: account user with access to every database of the account, PostgreSQL
  Databases quota in resource plans, remote access over SSL per server, slave servers
  (install, choose per client, move databases with data, rollback on failure)
- MySQL Databases page like cPanel: users per database with host, size, phpMyAdmin,
  Check / Optimize / Repair / Backup / Permissions, Add User, privilege sets, resource
  limits; MySQL users apart from databases; account user gets every new database
- MySQL: password change of a database user works on MariaDB 10.4+ (ALTER USER)
- IP addresses: every public IPv4 and IPv6 of the server read, one row each (private,
  temporary and bridge addresses left out; Ubuntu read like EL)
- DNS: automatic AAAA records with the server's public IPv6 for every domain
- Dedicated IPv4 / IPv6 per client (Exclusive Client): A/AAAA, nginx/Apache and outgoing
  mail on the client's own addresses
- DNSSEC for domains and reverse zones (BIND inline signing, DS / DNSKEY shown)
- Cron tasks: for the administrator and for clients with Cron Manage, values and commands
  checked, delete fixed, All Cron Tasks page
- Sidebar menu in a client's context without duplicated entries
- Security: script arguments from forms checked (kn_script_run), sha256 state files,
  GitHub actions pinned to commit SHAs
- Tested on AlmaLinux 9, AlmaLinux 10 and Ubuntu 26.04

* Sat Oct 24 2026 KloxoNext <noreply@github.com> - 9.0.0-1
- First KloxoNext package: replaces Kloxo Next Generation 8.x (migration to KloxoNext)
