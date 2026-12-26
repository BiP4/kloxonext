# Changelog

All KloxoNext changes over [Kloxo Next Generation](https://github.com/KloxoNGCommunity/kloxo).

## 2026-12-26 - version 9.3.0

### Node.js and Composer
- *Server > Node.js & Composer* installs Node.js (22 or newer, several versions) and Composer, for the
  administrator and the clients. Clients have *Node.js Applications* (programs behind a domain or a path
  of it, with variables, log, start and stop) and *Composer* (`composer` and `npm` commands without a
  shell). `node`, `npm`, `npx`, `composer` and `nodeapp` in SSH, in the jailed shell too.
- Applications run as the user of the account, see only its home folder and have memory and CPU limits.
  Their number is a limit of the plans and accounts (`nodeapp_num`, 5 for the existing ones).
- Installer options `--with-nodejs[=24]` and `--with-composer`; command line `sh /script/kn-dev`.

### Wildcard certificates
- *Security > Wildcard Certificates*: the administrator asks Let's Encrypt for a domain and all its
  subdomains. Their sites, their mail and the panel use it by themselves, new subdomains too; it is renewed
  by itself. Works with the DNS of the panel and with Cloudflare. Command line: `sh /script/kn-wildcard`.
- When Let's Encrypt refuses a certificate, the message has the reason that it gave.
- Fixed: on servers installed with the RPM no Let's Encrypt certificate could be made: acme.sh was installed
  in the wrong folder (`/.acme.sh`). The update puts it in the right one.

### API
- `GET .../ssl` has the field `wildcard`: the wildcard certificate that the site uses, or `null`.
- The list of the last requests shows which program asked (User-Agent), and tells an address that was only
  opened, without an account or a command, from a refused login.
- Removed `apilib.php`, an unused client of the old API that logged in with a password. Nothing else in
  the panel calls the API.

### Web server
- Fixed: where nginx serves the files itself (no Apache, or *front-end* chosen), `.htaccess` and `.htpasswd`
  could be read by the visitors.
- Fixed: Lighttpd ended at every reload since 9.2.1, because it may not read the keys of the certificates
  again, and was started again by systemd. It is now restarted, after a test of its configuration.
- Fixed: after a change from Apache to nginx (or another server in front of it) the new server did not start,
  because Apache still had port 80. The old web server gives its ports back first.
- Fixed: Lighttpd did not serve the files of Let's Encrypt validations (it does not follow the link
  `/var/run`).
- Fixed: Lighttpd in front of Apache (`lighttpdproxy`) never used Apache: it sent the files and ran PHP itself, so
  `.htaccess` was ignored. The sites now go to Apache; *Domain > Web Features > front-end* still keeps a
  site on Lighttpd. A `.htaccess` that leads to https has to look at `%{HTTP:X-Forwarded-Proto}`, not at
  `%{HTTPS}`, as behind nginx.
- Fixed on Lighttpd: Roundcube was refused (403), the webmail of parked and redirected domains did not open without
  a chosen program, visitors could read `.htaccess` and `.htpasswd`, and a domain that leads to a
  folder of a suspended site showed the files of the server.
- Fixed on nginx: the headers of *Web Features* (X-Frame-Options, Strict-Transport-Security ...) were missing on PHP
  pages and on what comes from Apache; each is now sent once, and one that the site sends itself wins.
- Fixed on nginx: for one second a PHP page made for http, or for another name of the site, was given to visitors
  with https; a redirect of Apache led from https to http; a domain that leads to a folder of a suspended
  site showed the configuration files of nginx.
- Hiawatha was removed. A server that used it continues with nginx (Hiawatha in front of Apache: nginx in
  front of Apache) after the update; its service and package are removed, own files in `conf/customs` and
  `custom.*` stay in `/opt/configs/hiawatha`. The field *Microcache Insert into*, only for Hiawatha, is gone.
- Fixed: *Blocked IPs* and *Protected Directories* did nothing on nginx, and little on Lighttpd. They now
  cover files, PHP, CGI and Node.js applications, also images that nginx sends itself with Apache behind it.
- Security: the addresses, folder names and texts of these two pages are checked; a client could write into
  the configuration of the web server with them.
- *Blocked IPs* accepts `203.0.113.0/24` and IPv6; ranges like `10.*.*.*` were written as wrong addresses.

## 2026-12-26 - version 9.2.2

### Logs
- Fixed: the daily rotation of the logs ended with an error. The log folder of Lighttpd was writable by
  everybody, so its logs were left out; on Ubuntu the log of PHP-FPM was listed twice, and so were the
  system logs on servers with rsyslog.

## 2026-12-26 - version 9.2.1

### API
- Redirect of a domain from `http` to `https` (`https_redirect`), for domains with a valid certificate.

### Web server
- Changes of a site, a certificate, an account or its PHP settings no longer restart nginx, Apache and
  PHP-FPM: they read the new configuration (`sh /script/reload-web`, `sh /script/reload-php-fpm`), so
  downloads and requests in progress are not cut and no site is down meanwhile. A configuration with
  errors is not loaded, the services go on with the old one. The daily rotation of the logs does the
  same. Only another web server, web cache, PHP type or PHP branch still needs a restart.
- Fixed: with nginx in front of Apache, on a server without sites and on slaves, Apache stayed down
  after an update (it wanted port 80, which nginx has), until the first change of a site.

## 2026-12-26 - version 9.2.0

### API
- API tokens (*Security > API Access*, `sh /script/kn-api`) for the administrator and resellers:
  permissions, allowed addresses, expiry date, revocation and a list of the last requests. Only a
  hash of the token is stored; ten failed logins block the address for ten minutes.
- New REST API (JSON) at `/api/v1/`: accounts, plans, domains, usage, one-time login links.
  Documentation: [docs/API.md](docs/API.md), [docs/openapi.yaml](docs/openapi.yaml).
- PHP version of a domain, or of an account with the domains added to it later, and Let's Encrypt
  certificates (issue, state, delete) through the API.
- Modules for WHMCS 8 and FOSSBilling 0.8, in `integrations/`.
- Old API (`webcommand.php`): **accepts only tokens, on new and existing servers.** After the update
  a billing platform that logs in with the password of an account gets
  `__error_use_an_api_token_as_password` until a token is put in its password field. *Settings*
  can also turn the old API off.
- Old API, security: every request, with the passwords in it, was written to `log/web_command`
  (and to the web server log for GET requests); the passwords are now removed from that file and
  no longer logged. **Change the password of an account that was used with the old API.** Passwords
  can no longer be read with `getproperty`.
- Changing the plan of a client failed (`quota_exceeded`, `parent_does_not_have_permission_for`)
  when the plan had a limit that the administrator account did not have, e.g. inodes.
- Passwords may also contain `(`, `)` and `+`.

### SSL certificates
- **Security: a client could run commands as root** through the names and the e-mail address of a
  Let's Encrypt certificate, the fields of a self-signed one or the text of an uploaded one. All of
  them are now checked and never go through a shell. Update servers with clients you do not know.
- A certificate may only have names of domains of the same account: a client could get one for the
  site of another client of the server.
- The private keys in `/home/kloxo/ssl` are readable only by root.
- Only the administrator can make a certificate the one of the panel.
- Certificates with elliptic curve keys (`ec-256`, `ec-384`) were issued but not installed.
- A failed request shows the reason given by Let's Encrypt.
- Deleting a certificate could leave all sites down for a few seconds: its files were removed before
  the configuration of the site stopped using them.

### Web server
- **Security: a client could run commands as root, and read files of the server or stop nginx and
  Apache,** through the fields of *Domain > Web Features* (headers, timeout, microcache, static files
  expire). They are now checked when saved; a wrong value already in the database is replaced by the
  default, and of the headers only the wrong lines are left out. Update servers with clients you do
  not know, then **run `sh /script/fixweb` once**: the update does not write the configuration of the
  existing sites again.
- Headers (CSP, HSTS and others) are lines like `Name "value"`, the value without `"`, `\`, `$` or `%`
  and with at most 4000 characters. An empty line no longer breaks the configuration.
- The line for the microcache of Hiawatha is written in `index.php` as the user of the site, not as
  root: through a link it could change files of others.
- *Web Features*: a timeout of 0 (reset) gave an error page.
- AlmaLinux 9: adding or changing a domain could leave all sites down for a few seconds (nginx
  restarted on a half-written `listen_ssl.conf`). A running nginx is no longer stopped when its new
  configuration has errors.
- Ubuntu: a change of a site could take more than a minute to reach the web server.

### Accounts
- The first site of a new account answered 503 for PHP pages until the next change in the account.
- Deleting an account with a PHP process still running left its system user, and the name could not
  be used again.

## 2026-12-25 - version 9.1.2

### Security
- Antivirus (*Security > Antivirus*, `sh /script/kn-clamav`, `setup.sh --with-clamav`): ClamAV
  scans every file as soon as it is written in the accounts, every message received or sent
  before it is accepted, and all accounts every week. Infected files and messages go to
  quarantine (or are only reported / refused, as set).
- The administrator has the list of all alerts with their history and can restore, deliver,
  delete, quarantine or allow, one by one or several at once. Clients see in *Security > Virus
  Alerts* only the alerts about their own files and domains.
- *Mail Server Settings*: the option *Enable Virus Scan* is gone, it had no effect with Postfix.

## 2026-12-25 - version 9.1.1

### Security
- Jailed shell (Client > Shell Access > `/usr/bin/lxjailshell`): the client could see the
  whole system. The *SSH Configuration* page wrote an `sshd_config` without the jail rule, and
  the user had a plain `/bin/bash`. The rule is put back after every save and by cleanup, and
  the login shell of these clients is now `/usr/bin/lxjailshell`, which only starts inside the
  jail: without the rule, SSH and SFTP are refused.
- A jail set from the panel was mounted in the private mount namespace of the panel PHP, where
  sshd did not see it (login failed until a reboot). `kn-jail` works in the namespace of the host.
- When the jail cannot be set, the panel says so and the account is left without a shell.
  Cleanup applies the jail to the clients set to it that did not have it.
- SSH Configuration on Ubuntu: path of `sftp-server` fixed.

### Panel
- *Login as*: the panel stays in the account of the client. The sidebar, the top bar, the
  buttons of the MySQL / PostgreSQL Databases pages, the file permissions / ownership forms
  and some redirects dropped the "Login as" mark, so the next page (or the change) was the
  administrator's. The sidebar shows *Logged in as <client>* with the way back; Logout ends
  only the session of the client and returns to the administrator.
- DNS: the *DNS Records* list and the page of a record keep the tabs of the zone (Manage DNS,
  Rebuild, Add A, ...). Lists without tabs of their own now show those of their object.
- `https://<domain>:<panel port>` answers with the SSL certificate of the domain (TLS SNI):
  the panel offered only its own certificate (the hostname), so any other domain got
  *ERR_CERT_COMMON_NAME_INVALID*. Every name of a domain certificate that belongs to the
  domain (`<domain>`, `www.`, `cp.`, `mail.`, `*.<domain>`, ...) gets a server block in
  `init/kloxo-nginx-sni.conf`; other names keep the panel certificate. Updated, with a
  graceful reload of the panel nginx, when a certificate is added / deleted, a domain is
  deleted, Let's Encrypt renews (fixssl) and by `sh /script/fixmail-sni`. The panel server
  body moved to `init/kloxo-nginx-panel.inc`, shared by all the blocks.

### Webmail
- SnappyMail: *Can't connect to host "ssl://127.0.0.1:993"* fixed. The domain settings were
  written as RainLoop `.ini` files; SnappyMail imported them with its global
  `verify_certificate = On`, and the certificate of the server is never valid for 127.0.0.1.
  KloxoNext now writes `<domain>.json` (IMAP 993 SSL, SMTP 587 STARTTLS, Sieve 4190 STARTTLS
  on 127.0.0.1, no certificate check on loopback) and applies it again after every SnappyMail
  install / update (daily timer): broken settings are repaired. A domain moved to another
  host in the SnappyMail admin is left alone.
- The copy kept by the updater is hidden (`webmail/.snappymail.previous`): `snappymail.previous`
  was offered as a webmail application. Existing copies are moved on the next run; the
  webmail chooser, its redirects and the panel's webmail list skip `*.previous` (and the
  internal `.roundcube` folder, listed by the panel until now).

## 2026-12-24 - version 9.1.0

### Mail: mail.<domain> over SSL/TLS
- IMAP/POP3/SMTP (25, 465, 587, 110, 143, 993, 995) answer `mail.<domain>` and `<domain>` with
  the SSL certificate of the domain (TLS SNI: Postfix `tls_server_sni_maps`, Dovecot
  `local_name`); the other names keep the certificate of the server. Rebuilt when a domain
  certificate is added, removed or renewed; `sh /script/fixmail-sni [--show]`.
- Outgoing mail keeps the server name in HELO (`smtp_helo_name = $myhostname`, the reverse DNS
  name).
- Cleanup (also the RPM update) applies both on servers set up before.
- Tested on AlmaLinux 9 (Postfix 3.5), AlmaLinux 10 (Postfix 3.8, lmdb) and Ubuntu 26.04
  (Dovecot 2.4).

### PostgreSQL: account user, quota, remote access, slave servers
- Account user: every account gets a PostgreSQL user with its name and the password of the
  main MySQL user, with all privileges on every database of the account (the new ones too);
  shown as *(account)*, its privileges cannot be changed.
- *PostgreSQL Databases* quota in the resource plans and the client limits (existing plans
  and clients take the MySQL value; `fixresourceplan` fills it).
- Remote access per server (`sh /script/pgsql-setup remote on|off`, or from *PostgreSQL
  Server*): listens on every address, opens 5432/tcp, `hostssl` with scram-sha-256 for the
  role `kn_remote`; a user with the host *Any host* is a member of it. SSL with the panel
  certificate on AlmaLinux. The *Host* column shows where to connect.
- Slave servers: PostgreSQL installed and managed on every server; *PostgreSQL Server* of a
  client chooses where its databases are made; changing it moves the databases (with their
  data), users and grants; a failed move rolls back. Optimize, Reindex, Backup and Adminer
  work on the server of the database. The server page shows the log of `pgsql-setup`.
- Deleting a user also revokes its database privileges (a role with database ACLs could not
  be dropped).
- Tested on AlmaLinux 10 (PostgreSQL 16, master + slave), AlmaLinux 9 and Ubuntu 26.04.

### PostgreSQL
- Not part of the default installation: *Databases > PostgreSQL Server* installs it in the
  background (`sh /script/pgsql-setup install|status|restart|remove`), or
  `setup.sh --with-postgresql`. Packages of the distribution, localhost only, scram-sha-256
  for every role but `postgres` (peer), PHP extension `pgsql` for every installed PHP (and the
  PHP versions installed later), Adminer.
- *PostgreSQL Databases* and *PostgreSQL Users* for every account, like the MySQL pages:
  databases with an encoding, users (password, connection limit), a user on several databases
  and several users on a database, privilege sets (all / read-write / read only / custom) per
  database, Optimize (VACUUM ANALYZE), Reindex, Backup download, Adminer with single sign-on.
- A database belongs to a NOLOGIN role `<db>__owner`; users with all privileges work as it,
  the others get their privileges on the existing and on the future objects (default
  privileges); `CONNECT` only for the users of the database.
- Passwords reach PostgreSQL as SCRAM-SHA-256 verifiers; the SQL is run as `postgres` through
  the standard input of psql.
- Included in the panel's client backups (`pg_dump -Fc`, restored as the owner role).
- The MySQL / PostgreSQL add forms no longer ask for the password confirmation with an
  existing user.

## 2026-12-11

### DNSSEC for domains and reverse zones
- *DNSSEC* action on the DNS page of a domain (admin and its client) and a DNSSEC section on
  *Reverse DNS (custom zones)* for every reverse zone BIND serves (generated and custom).
- BIND signs the zone (`dnssec-policy default`: one ECDSA P-256 CSK, NSEC, inline signing -
  the panel still writes the plain zone, each change is signed at once); the form shows the
  state, the DS record (SHA-256) and the DNSKEY.
- Keys in `/opt/configs/bind/keys`, kept when signing stops: signing again keeps the DS.
- `sh /script/dnssec`; the settings are written again with every DNS rebuild
  (`dns-custom apply`). `bind-dnssec-utils` installed on AlmaLinux / Rocky.
- Not for subdomains (they live in the parent zone), Cloudflare-hosted zones (Cloudflare signs
  them) or other DNS drivers.

### Dedicated IPv4 / IPv6 per client
- *Exclusive Client* gives an address to one client: one IPv4 and one IPv6 at most (a second
  of the same family is refused); a reseller's addresses also serve its customers.
- Its domains use only them: A / AAAA records, nginx `listen` on the dedicated addresses (their
  names refused on the shared ones with 421 / no TLS handshake, a default server on each
  dedicated address for other names), Apache vhosts on them, outgoing mail through a Postfix
  transport bound to them (`kn_dedN`, sender map `kn_sender_ip`).
- The family without a dedicated address keeps the shared ones; the domains of other clients
  move off a dedicated address.
- IPv6 for every domain's mail: `smtp_bind_address6` (first shared public IPv6) next to the
  IPv4 rotation; addresses given to clients are left out of the rotation.
- Applied by `sh /script/mail-ips` (run by the panel after the change, cleanup, daily, re-read).

### DNS - IPv6 (AAAA) for every domain
- Every A record of a domain that points to an IPv4 of the server gets an AAAA record to the
  server's public IPv6 (the domain, www, mail, ns1/ns2, ftp, cp, stats ...). New domains get
  them when added; the others with cleanup, the daily maintenance and *Re-read IP Addresses*
  (`sh /script/mail-ips`). They follow the server's address and are removed when it has no
  public IPv6 (or with `etc/flag/no-auto-aaaa.flg`). An AAAA record written by hand for the
  same name is never touched.
- A CNAME the zone writes as the A record of its target (www) gets the target's AAAA too.
- named rescans its interfaces afterwards (`rndc reconfig`): it answers on a new IPv6.

### IP addresses of the server
- *Re-read IP Addresses* lists every public IPv4 and IPv6 address of the interfaces, each
  with its own name (`eth0`, `eth0-1`, ..., `eth0-v6`), prefix and gateway. Before, every
  address of one interface was named after it and they overwrote each other (only one was
  kept), IPv6 was never read, and private addresses were listed. Private, reserved,
  link-local, unique-local, temporary / deprecated IPv6 and container / VM bridge addresses
  are left out; a server without any public IPv4 (behind NAT) keeps its private IPv4.
- Ubuntu: the addresses are read the same way as on EL (`/etc/network/interfaces`, read
  before, is not used by current releases).
- DNS templates and the IPs given to clients for their sites stay IPv4 (A records,
  `IP:port`); IPv6 goes into the SPF records. After a re-read the SPF records and the
  outgoing mail IPs follow.

## 2026-12-03

### MySQL Databases page
- The list shows, for every database, the users that may use it with their host (the
  account's user marked; *No associated user* when there is no other), its size and the
  buttons phpMyAdmin, Check, Optimize, Repair, Backup (full `.sql.gz`: structure, data,
  routines, triggers, events) and Permissions, plus *Add New User* / *Use an existing user*.
- Adding a database: character set (utf8mb4, latin1 ...) and *Select or create a new user*:
  none, a new user (host localhost or any, password, privileges: all / data only / read only
  / custom with Data and Structure groups, resource limits per hour) or an existing one.
- The page of a database has *Add User* (new or existing, privileges) and *Permissions* (the
  users with access: their privileges changed or the access removed).
- The account's user gets every new database (also those created without a user).
- MySQL users: host (localhost / any) and resource limits (MAX_QUERIES_PER_HOUR ...).
- The separate *Manage My Databases* page is removed (everything is on MySQL Databases).

## 2026-11-28

### Mail - sent from every IP of the server, SPF lists them all
- Postfix sends from every public IPv4 of the server, one chosen at random for each message
  (a transport per address, `smtp_bind_address`, `randmap`). LAN addresses and container /
  VM bridges are never used; behind NAT the KloxoNG map `etc/flag/manualoutgoingips.flg`
  (`public:internal`) is followed. *Mail Server Settings* shows the addresses and takes the
  IPs never to send from (e.g. without reverse DNS); with one address left among several,
  Postfix binds to it.
- SPF: *Automatic IPs* (now the default) lists every public IPv4 and IPv6 of the server and
  follows changes - after cleanup, the daily maintenance and *Mail Server Settings*, every
  domain with SPF on is brought up to date. A domain with its own SPF TXT record is left
  alone (two SPF records would invalidate both). New domains get SPF from the start.
- `sh /script/mail-ips [--show] [--enable-spf]`: apply now; `--enable-spf` also switches
  SPF on for domains that never had it (not for mail hosted elsewhere).
- SPF `redirect` is written as `redirect=domain` (it was `redirect:domain`, not valid).
- Saving *Mail Server Settings* applies the domain keys again (the step never ran: the
  form calls postUpdate() without its subaction).

## 2026-11-05

### Menu - a client looked at
- With a client selected, the sidebar holds that client's pages under their usual names
  (Domains, Cron Tasks, ...) and says whose they are (*Client: name*, link back to your own
  account). Before, every entry came twice, named after the login and after the client, and
  *More > Other* was a column of the client's name.

### Cron tasks
- Cron tasks of a client: for the administrator always (client page, menu), for a client
  when its resource plan has *Cron Manage*. The server-wide *enable cron for all* switch is
  gone; until now it hid cron from the administrator too, on the client's pages.
- Checked when added or changed: the schedule (values in range), the command (one line,
  its program exists - absolute path, or found in the system PATH), the e-mail of the
  results. A crontab refused by cron is an error of the form (it was a task that never ran).
- *All Cron Tasks* (administrator): the tasks of every client.

### MySQL - Manage My Databases (one page, like cPanel; replaced on 2026-12-03 by MySQL Databases)
- *Databases > Manage My Databases* (also on the client's page): create a database with a user
  of the same name or alone, check / repair a database (every table), the databases with their
  size and the users that may use them (remove a user from a database), phpMyAdmin, delete;
  add a user (password strength, generator), add a user to a database with all or chosen
  privileges (again on the same database: its privileges change), the users with their
  databases, change password, phpMyAdmin logged in as that user, delete. The user of a
  database is listed too (its password can be changed, it goes with its database).

### MySQL - users apart from databases
- New *MySQL Users* (client page, menu *Databases*): users created on their own (prefixed
  with the client's name), each given access to any of the client's databases with the
  privileges chosen (all, or SELECT / INSERT / UPDATE / ...). A user may use several
  databases, a database several users; the database page lists who has access.
- A database can be created without its own user (*Create a user with the same name* off).
- Deleting a database removes the access of the users to it; deleting a user removes the
  user from MySQL.
- The password of a database's user can be changed again: MariaDB 10.4+ ignored the old
  `UPDATE mysql.user` (now `ALTER USER`).
- Classes added after a server was installed get their only possible driver (they had none).

## 2026-10-24

### Upgrade from Kloxo Next Generation (RPM)
- New package `kloxonext` (`bash rpm/build-rpm.sh`): installed on a Kloxo Next Generation 8.x
  server (AlmaLinux / Rocky 9 or 10) it replaces `kloxo` / `kloxo-release` and migrates the
  server once dnf has finished (`sh /script/kloxong-migrate`, see README). On a KloxoNext
  server it is an update (cleanup), on a new server an installation. EL 7 / 8: refused.
- Mail moves from qmail-toaster / vpopmail to Postfix + Dovecot: mailboxes copied (old ones
  kept), passwords, forwards, catch-all, autoresponders and DKIM keys kept.
- The sites keep their PHP version (installed from Remi, stays the default).
- `install/setup.sh --migrate`, `--php-add`, `--php-default`; the database server already
  installed (MariaDB from mariadb.org, MySQL) is kept.

### FTP
- FTP accounts of the panel were refused on new servers: `pure-ftpd.conf` (PureDB users,
  passive ports) was written only when *Server > FTP* settings were saved. Cleanup writes it.
- An FTP account known only by its password hash (older Kloxo) keeps that password.

## 2026-10-21

### Resource plans
- Adding a plan named with capitals (`Unlimited`) failed with *Invalid plan name*: only
  lower case was accepted. A plan name starts with a letter and may have letters, digits,
  spaces, `_`, `-` and `.` (stored with `_` instead of spaces), up to 31 characters.
- `sh /script/add --class=resourceplan` no longer stops on PHP 8 (no IP list yet).

### Lists - paging
- Every list of the panel (domains, mail accounts, clients, ...) showed one page only: the
  row count query had become `select lx_count(*)` (a PHP helper name, not SQL) and failed, so
  the total was empty. Fixed there, in the count of database rows and in the LxGuard hit
  totals.

### Mail - DKIM per domain
- Mail of domains added or restored while *domain key* was off in the server mail settings
  went out unsigned (OpenDKIM: `no signing table match`): only a new domain, or saving that
  server page, created a key. The cleanup now creates the missing keys and DNS records.
- *Mail > Authentication* of a domain has *Sign outgoing mail with DKIM* and shows the DKIM
  record published in DNS (`private._domainkey`). Off: the domain's mail is no longer signed
  and the record leaves the zone; the key is kept, so switching it on again publishes the
  same key. The server setting is the default for domains without their own choice.
- The zone of a domain is rewritten only when its DKIM records change.

## 2026-10-18

### DNS - Cloudflare proxy per record
- The proxy (orange cloud) is chosen per record on the DNS page of a domain whose DNS service
  is Cloudflare: new column *Cloudflare proxy*, buttons *Proxy On* / *Proxy Off* for the
  selected records, a check box in the record's edit form (A, AAAA, CNAME). Subdomains too:
  their records are in the zone of the parent domain.
- The proxy state set in Cloudflare is kept: a record changed in the Cloudflare dashboard keeps
  that state at the next synchronisation and the DNS page shows it; a change on the DNS page
  is sent to Cloudflare. (Before, every sync put the proxy back to the panel's name list.)
- The name list of the domain's Cloudflare page is now only the default for records without
  their own choice.
- Turning Cloudflare off for a domain puts the panel records of the zone back to *DNS only*.

## 2026-10-17

### Webmail - Roundcube 1.7 behind nginx
- Roundcube 1.7 serves its scripts, styles and images as `static.php/...`. The nginx PHP
  location only matched paths ending in `.php`, so those requests fell through to the webmail
  index page: Roundcube showed an unstyled page that did not work. The PHP location now also
  takes `script.php/extra/path` (PATH_INFO), and runs only PHP files that exist.

### Web - nginx: random 500 on images / JS / CSS
- nginx builds of the distributions patched for CVE-2026-42533 evaluate a `root` given by a
  variable twice and, depending on memory contents, fail with `[alert] no buffer space in
  script copy` and HTTP 500 (mostly static files over HTTP/2). The generated configurations
  write the document root literally (`root '/home/user/domain';`) instead of
  `root $var_rootdir;` - except wildcard domains, whose root follows the host name; the static
  files location inherits the server's root.

### Web - nginx-proxy over HTTPS
- Pages loaded only partly (`ERR_HTTP2_SERVER_REFUSED_STREAM`): the proxy configuration had
  `keepalive_timeout 0`, so nginx closed the HTTP/2 connection after the first answer and the
  other files of the page, sent on the same connection, were refused. Now 15 seconds.

### File operations
- Remove in Backup / Restore (and every recursive delete, move and copy of the panel: file
  manager trash, temporary backup folders, cleanup of old directories) failed with
  `'rm': command not found` since the shell quoting hardening: the program name, written
  `'rm'` by the callers, was quoted a second time. Fixed in `getShellCommand()`.
- The cleanup removes the old configuration folders `/home/<driver>` (nginx, bind, ...) only
  when they look like one and are nobody's home directory (a client or system user named like
  a driver keeps theirs).

### Fresh installs (found on AlmaLinux 10.2)
- The side menu was empty: the nexus menu was built from `menu.php` of the removed simplicity
  skin; existing servers still had the file, new installs did not. The menu is part of the
  nexus skin now.
- Apache (httpd) did not start: the installer enabled `conf.d/fastcgi.conf`, which loads
  `mod_fastcgi`, a module not packaged on EL9+ (PHP runs through php-fpm / mod_proxy_fcgi).
  It is enabled only when the module exists; the cleanup disables it on servers installed
  before.

## 2026-10-15

### Site preview (`/sitepreview/<domain>/`)
- Every preview answered 404: it was served as the panel's 404 error page. It has its own
  route in the panel web server now and keeps the status of the site (200, or the site's 404).
- Sites that redirect (http -> https, -> www.) showed an empty page: redirects of the site
  itself are followed, a redirect to another host is shown and not followed.
- The page is fetched from this server's IP directly; nothing is written to `/etc/hosts` any
  more (every preview of a file added a line there and most were never removed - the cleanup
  removes them).
- Links written as `https://domain/` or `//domain/` stay inside the preview; the content type
  comes from the site; an unknown domain answers 404.

## 2026-10-11

### Web - nginx cache
- nginx-proxy: an edited page or file is served on the next reload. Apache sent
  `Expires`/`Cache-Control: max-age` of 7 days for every answer (also HTML pages,
  `ExpiresDefault`) and nginx kept them that long; it also served the old copy while
  refreshing an expired one. The micro cache is now really 1 second (Apache's headers
  still reach the browser for static files), an expired copy is fetched again.
- Apache sends `Expires` for static files only (images, CSS, JS, fonts), no longer for pages;
  typo `accesss` for GIF fixed.
- nginx + PHP-FPM: answers that set a cookie (a login, a session) were cached and the same
  cookie went to the next visitors within that second - never cached now. Visitors logged in
  to a site (WordPress, Joomla, shops, PHP sessions, HTTP authentication) bypass the cache;
  answers marked private / no-store are not stored.
- nginx on AlmaLinux 9 (1.20) did not start: `http2 on;` needs nginx 1.25.1; older versions
  get `listen 443 ssl http2`.
- The nginx caches are emptied once after the update (pages stored under the old rules).

### DNS - subdomains
- A subdomain added from the panel is published in its domain's zone again (it answered after
  about 10 seconds in the tests; before, not at all). The parent zone is rewritten at the end
  of the request, and PHP-FPM runs that step in `/`: the driver list (`../file/driver/...`)
  was not found and no zone file was written. The same affected the mail maps rebuild and the
  Cloudflare sync; all three now run in the panel's directory.
- The DNS page of a domain also lists the records of its subdomains, read only, as they are
  published in the zone (`www.blog`, `mail.blog`, ...), with a link to each subdomain.
- The DNS page of a subdomain shows only its own records: NS and ns1-ns4 (never published for
  a subdomain, the domain's zone has them) are removed, also from older subdomains, and the
  NS record can no longer be added there.

### Mail - spam filter
- SpamAssassin and Bogofilter are now wired into the Postfix + Dovecot mail: every delivered
  message is checked (global Sieve filter at delivery), the account's Sieve script applies its
  settings - on/off, score, subject tag, white / black list, Junk folder / keep / delete.
- New page *Mail > Spam Filter*: engine (SpamAssassin / Bogofilter / none, same as
  *Switch Programs*), status (service, rule date, how much was learned, accounts with the
  filter on), settings (largest message, DNS block lists, Bayes auto-learn, daily rule
  updates, Bogofilter cutoffs, learning from Junk) and tools (GTUBE test, update rules now).
- Learning: moving a message into / out of *Junk* in any mail program trains the filter
  (IMAPSieve); *Train as spam / ham* in the panel runs as the mail user (it ran as root and
  could leave the Bayes database unreadable for delivery).
- A mail account's *Spam* page: what to do with spam, links to its white and black lists
  (addresses or domains, validated). Spam goes to *Junk* unless chosen otherwise.
- `sh /script/setup-spam` configures everything (called by `setup-mail`); Dovecot 2.3 (EL)
  and 2.4 (Ubuntu 26.04); the panel adds the subject tag, so SpamAssassin's own `[SPAM]`
  rewrite of AlmaLinux is turned off.
- The panel's message list for training also reads the Dovecot 2.4 Inbox (`.INBOX`).

### Security
- An object name that is not below the current parent in a panel URL (for example another
  client's mail account) is refused. The panel used to build an empty stand-in for it, and
  saving or deleting that stand-in overwrote or deleted the real record (and its files) of the
  other owner.

## 2026-10-10 (later)

- Firewall > CSF Settings: every csf.conf option, the csf lists and the csf/lfd tools from the
  panel (backup and automatic rollback, SSH/panel ports always kept open).
- Server page: Firewall button in the Security group.
- nexus is the skin of every account (clients, domains, mail accounts).
- The old feather and simplicity skins are removed; nexus is the only skin.
- Panel backup and restore work again on PHP 8 / Postfix / Ubuntu (SonarCloud follow-up).
- Security hardening: SQL escaping everywhere, shell argument quoting, file manager kept inside
  its root, stricter document root validation.
- Adding a domain to a client: usage counters no longer break on PHP 8.
- New design for the page of a new domain (quick links, publishing steps, mail settings),
  the "account suspended" page and the "site not configured" page; existing domains still
  showing the untouched KloxoNG placeholder get the new page once.
- LxGuard: no TypeError on PHP 8, no qmail commands on Postfix servers.

## 2026-10-10

### Installation
- The installer opens the ports of the services it sets up in the firewall (web, FTP with the
  passive range, mail, DNS, SSH, panel; 7779 on a slave) and switches the firewall on.
  Ports already open stay open; `--no-firewall` skips the step.

### Web servers
- Ubuntu: Apache (also behind nginx as proxy) and lighttpd drivers. Apache runs on the Red Hat
  `/etc/httpd` tree through an `apache2` service drop-in; lighttpd loads only the modules its
  build has.
- AWStats scripts are copied (not linked) to the stats folder, so lighttpd/Hiawatha serve them.
- lighttpd: the stats password now protects the whole `stats.<domain>` host (it was open).
- AWStats on AlmaLinux/Rocky 10: the official release is installed when there is no package.

### Security
- Firewall page (*Admin > Security > Firewall*): CSF when installed, otherwise firewalld/ufw;
  open ports with *Close* / *Open*, allow/deny lists, every change applied immediately.
- Turning the firewall on while firewalld is stopped now keeps the panel ports open.
- Jailed shell for client users (SSH, SFTP, panel terminal) and a real web terminal (ttyd).
- Jail mounts no longer propagate to the host (they could hide `/usr/local/lxlabs`).

### DNS
- Permanent custom DNS zones, e.g. reverse zones with `$GENERATE`.
- Cloudflare DNS/proxy per domain, managed through the Cloudflare API from the panel.
- A stray zone named `cfdomain` no longer stops BIND (fixed and repaired by cleanup).

### Servers
- Slave servers: a slave recognises its own IP/hostname ("Machine does not exist in DB" fixed).
- The slave backend no longer crashes when the master deletes objects on it (PHP 8).

### Panel
- `cp.<domain>` page in the webmail design (https only); one design for every error page.
- nexus sidebar: task-oriented sections, everything else under *More*; logo no longer squeezed.
- *Server > Services* lists the services KloxoNext runs, with their real state.
- Mail Queue: *Delete* and *Flush* work with Postfix.
- Traceroute installed when missing, safer command, readable results.
- PHP 8: dates read from the database no longer break `getdate()`/`date()`.
- `rc.local` is executable: no "not marked executable" flood, panel boot commands run.

## 2026-10-09

### Panel
- PHP 8 fixes: client creation, new-domain blank page, in-panel phpinfo.
- Queued service restarts run again; web/mail drivers kept across cleanup.
- Panel port changes are applied (kloxo-web restarted outside the panel process).
- phpMyAdmin single sign-on: working logout, client/database links sign in.
- nexus skin: dark theme covers legacy inline colours, resizable textareas, home page layout,
  collapsed sidebar flyouts.
- Update from GitHub (`sh /script/upcp`).

### DNS
- Subdomains live in the parent domain's zone; MX priorities 0-4.

### Mail (phase 4)
- Postfix + Dovecot mail driver (SMTP 25/465/587, IMAP/POP3 with TLS, LMTP, Sieve, quota,
  forwards, catch-all, autoresponders, DKIM) on AlmaLinux 9/10 and Ubuntu 26.04.
- Roundcube 1.7 layout, SnappyMail, webmail chooser page.

### Websites
- Per-domain PHP selection on Apache (proxy_fcgi), the default *php* follows the newest branch.

### Base (phases 1-3)
- Multi-OS support (dnf/apt): AlmaLinux/Rocky 9-10 and Ubuntu 26.04, services from the
  distribution repositories.
- Panel on PHP 8.4 with its own nginx server; SHA-512 passwords.
- Native PHP packages (Remi / Ubuntu) behind the historical `/opt/phpXY` paths.
- Automatic updates of phpMyAdmin, Roundcube and SnappyMail on the newest PHP.
- nexus skin (responsive, light/dark) and new login page.
