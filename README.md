# KloxoNext

A web hosting control panel based on [Kloxo Next Generation](https://github.com/KloxoNGCommunity/kloxo),
rebuilt for current Linux distributions and PHP.

## Supported systems

| Distribution            | Package manager | PHP source                         |
|-------------------------|-----------------|------------------------------------|
| AlmaLinux / Rocky 9.x   | dnf             | Remi (`phpXY-php-*`), 7.4 – 8.5    |
| AlmaLinux / Rocky 10.x  | dnf             | Remi (`phpXY-php-*`), 7.4 – 8.5    |
| Ubuntu 26.04 LTS        | apt             | Ubuntu archive (8.5), ondrej/php when it supports 26.04 |

Every service comes from the distribution repositories (plus EPEL/Remi on EL): MariaDB, nginx,
Apache, BIND, Pure-FTPd, Postfix, Dovecot. No custom Kloxo RPM repository is needed.

## Install

On a fresh server with a fully qualified hostname (`hostnamectl set-hostname server1.example.com`):

```bash
git clone https://github.com/BiP4/kloxonext.git /root/kloxonext
bash /root/kloxonext/kloxonext-install.sh
```

Options (passed through to `kloxo/install/setup.sh`):

| Option                    | Meaning                                                        |
|---------------------------|----------------------------------------------------------------|
| `--php="84 85"`           | PHP branches for websites (default: 8.4 + newest available)   |
| `--admin-password=...`    | password of `admin` (default: random, printed once at the end) |
| `--install-type=slave`    | install as a slave node                                        |
| `--yes`                   | do not ask for confirmation                                    |
| `--no-firewall`           | do not open the ports / switch on the firewall                 |
| `--with-postgresql`       | also install PostgreSQL (otherwise from the panel, see *Databases*) |
| `--with-clamav`           | also install the antivirus, needs 2 GB of RAM (otherwise from the panel, see *Antivirus*) |
| `--with-nodejs[=24]`      | also install Node.js, 22 or newer (otherwise from the panel, see *Node.js and Composer*) |
| `--with-composer`         | also install Composer (otherwise from the panel)               |

The panel listens on `https://<server>:7777` and `http://<server>:7778`.

Or from the RPM package (AlmaLinux / Rocky 9 and 10), out of the
[COPR repository](https://copr.fedorainfracloud.org/coprs/kloxong/kloxonext/):

```bash
dnf install dnf-plugins-core
dnf copr enable kloxong/kloxonext
dnf install kloxonext
journalctl -fu kloxonext-setup        # the installation runs once dnf has finished
```

The admin password is in `/var/log/kloxonext-setup.log`. On a server with Kloxo 8.x this starts the
migration described below: make a backup first. The packages are also attached to the GitHub releases.

The installer opens the ports of the services it sets up in the server firewall and switches
it on (firewalld on AlmaLinux/Rocky, ufw on Ubuntu, CSF when installed): web 80/443, FTP 20/21
plus the pure-ftpd passive range (45000-65000), mail 25/465/587/110/143/993/995, DNS 53 TCP/UDP,
SSH (its configured port) and the panel 7777/7778; a slave also gets 7779. Ports already open
stay open. On an installed server: `sh /script/firewall install-defaults master|slave`.
A provider firewall / security group must allow the same ports.

## Upgrading a Kloxo Next Generation server

A server running Kloxo Next Generation 8.x on AlmaLinux / Rocky Linux 9 or 10 is upgraded with
the KloxoNext package - from the COPR repository (as above; once it is enabled, a plain `dnf update`
starts the migration too), from a GitHub release (built by `.github/workflows/rpm.yml` for every
`v*` tag, `el9` and `el10`) or built locally with `bash rpm/build-rpm.sh`:

```bash
dnf install https://github.com/BiP4/kloxonext/releases/download/v9.2.2/kloxonext-9.2.2-1.el9.noarch.rpm
journalctl -fu kloxonext-setup        # the migration runs once dnf has finished
```

The package replaces `kloxo` and `kloxo-release`; the migration (`sh /script/kloxong-migrate`,
log in `/var/log/kloxong-migrate.log`) then:

* backs up the kloxo database, the panel's `etc/`, the service configurations and the package
  list to `/var/backups/kloxong-migrate/<date>`;
* copies every mailbox from vpopmail (`/home/lxadmin/mail/domains`) to `/home/vmail` - the
  passwords, forwards, catch-all and autoresponders of the panel are kept, the old mailboxes
  stay on disk; the DKIM keys of qmail move to OpenDKIM (same selector, the DNS records
  stay valid);
* removes qmail-toaster, vpopmail, spamdyke, courier / dovecot-toaster and the KloxoNG
  repositories;
* installs PHP 8 for the panel and keeps the PHP the sites ran on (default and every
  *PHP Selected* branch, from Remi), Postfix + Dovecot, OpenDKIM, the spam filter, the nginx
  panel server and the third-party applications; the web and DNS servers stay the same;
* rewrites the configuration of every domain (cleanup).

A failed step can be fixed and the migration started again: finished steps are skipped.
EL 7 / 8 servers are upgraded to EL 9 first (ELevate); the package refuses to install there.
`KLOXONEXT_NO_AUTO=1 dnf install ...` installs the package without starting the migration.
If dnf answers *No match for argument* for the downloaded package, an `exclude=` line of the old
panel (`/etc/dnf/dnf.conf`, `/etc/yum.conf`) hides it: `dnf install --disableexcludes=all <url>`.

## PHP

* **Panel** – PHP 8.4 (`/opt/php84s`, `lxphp.exe`). Where 8.4 is not packaged (Ubuntu 26.04)
  the oldest available branch newer than 8.4 is used.
* **Websites** – every installed branch is available as `phpXYm`; the per-domain
  *PHP Selected* option works as before. The default *php* branch follows the newest PHP
  installed on the server, unless one is chosen (`sh /script/php-branch-installer 80`: it
  stays the default through PHP updates; without a branch it follows the newest again).
  A server migrated from Kloxo Next Generation keeps the PHP its sites ran on.
* **Third-party apps served by the panel** (phpMyAdmin) run in their own php-fpm pool
  (`kloxo-apps`, user `lxlabs`) on the newest installed PHP.

`/opt/phpXY[m|s]` is a symlink layout over the native packages (see `pscript/php-native.inc`),
so every Kloxo driver, template and script keeps its historical paths.

| Command                                   | Purpose                                         |
|-------------------------------------------|-------------------------------------------------|
| `sh /script/phpm-installer php85m`        | add a PHP branch for websites                   |
| `sh /script/phpm-remover php81m --purge`  | remove a branch                                 |
| `sh /script/php-branch-installer 85`      | choose (pin) the default *php* branch           |
| `sh /script/phpm-updater`                 | update all PHP packages and refresh the layouts |

## Node.js and Composer

Neither is installed by default: *Server > Node.js & Composer* (admin) installs, updates and removes
them, or `sh /script/kn-dev node-install 24` and `sh /script/kn-dev composer-install`. Any Node.js
version from 22 on, several at the same time; the downloads come from nodejs.org and getcomposer.org
and their checksums are verified. New releases are installed weekly unless switched off on that page.

**Clients** (the administrator too, for its own account) find in their menu:

* *Node.js Applications* - programs that keep running: a folder of the account, its start file or
  `npm start`, the Node.js version, a domain with an optional path (`example.com/api`), environment
  variables, start / stop / restart and the log. The web server passes the requests on, WebSocket
  included. The application must listen on the port of the variable `PORT`.
* *Composer* - `composer` and `npm` commands in a folder of the account, without a shell, with the
  PHP version of the site.

**With shell access** `node`, `npm`, `npx`, `composer` and `nodeapp` work in SSH, jailed or not:

```bash
cd ~/apps/shop && npm ci
nodeapp create shop --domain=example.com --path=/ --start="npm start" --node=24 --env NODE_ENV=production
nodeapp list            # also: start, stop, restart, logs -f, set, delete
composer install        # KN_PHP=84 composer ... for another PHP version
```

`.nvmrc` (or `KN_NODE=22`) chooses the Node.js version of a folder. `touch tmp/restart.txt` restarts
an application. `npm install -g` installs into the home folder of the account.

* **Isolation.** Applications, and commands started from the panel, run as the user of the account,
  see only its home folder and read-only system programs, and have memory and CPU limits. Their ports
  answer only to the web server; another account can neither open nor take them.
* **Limits.** The number of applications is a limit of the plan and of the account (5 unless changed);
  memory and CPU are set by the administrator, who can also switch it all off for the clients.
* A suspended account has its applications stopped; a deleted one leaves nothing behind.
* MariaDB from an application: host `127.0.0.1`, not the socket.
* The files of an application are in the backup of the account when they are below its home; its
  settings (domain, variables) are not.

## Third-party applications

`sh /script/thirdparty-update` keeps these on their latest upstream release
(daily via `kloxo-thirdparty-update.timer`):

* phpMyAdmin → `/usr/local/lxlabs/kloxo/httpdocs/thirdparty/phpMyAdmin`
* Roundcube → `/home/kloxo/httpd/webmail/roundcube`
* SnappyMail (maintained successor of RainLoop) → `/home/kloxo/httpd/webmail/snappymail`
* Adminer (PostgreSQL databases; only once PostgreSQL is installed) → `/usr/local/lxlabs/kloxo/httpdocs/thirdparty/adminer`

Downloads are checked against the SHA-256 published by upstream; the previous copy is kept as
`<dir>.previous`. Flags in `/usr/local/lxlabs/kloxo/etc/flag/`:

* `no-auto-update-php.flg` – do not apply PHP package updates from the timer
* `auto-install-new-php.flg` – install a newly released PHP branch automatically

## Updating the panel

```bash
sh /script/upcp        # pulls the configured git repository and runs cleanup
```

The repository is recorded in `/usr/local/lxlabs/kloxo/etc/conf/update-source.conf`.
A server installed from COPR is updated with `dnf update kloxonext`, one installed from a
downloaded RPM with `dnf install <the RPM of the new release>` (the package runs cleanup once dnf has finished). `sh /script/cleanup` can be run at any time: it rewrites
the configuration of every domain and service from the panel database.

## Building the RPM

On AlmaLinux / Rocky Linux 9 or 10 (the package is made for the version it is built on):

```bash
dnf install git rpm-build tar gzip
git clone https://github.com/BiP4/kloxonext.git
cd kloxonext
bash rpm/build-rpm.sh                 # rpm/RPMS/kloxonext-<version>-<release>.el9.noarch.rpm
```

On any other system with docker (Windows: Git Bash) the same script builds the `el9` package in
an `almalinux:9` container. It packs the tracked files as they are now, uncommitted changes
included; new files must be added first (`git add`).

`bash rpm/build-rpm.sh --srpm` makes the source package instead (`rpm/SRPMS/`), one for all
versions: upload it to a COPR project (*Builds > New Build > Upload*), which builds and signs the
packages for `epel-9` and `epel-10`.

A new version:

1. `kloxo/bin/kloxoversion`: `<version>-<release>` (`--release=N` changes only the release);
2. `%changelog` of `rpm/kloxonext.spec` and `CHANGELOG.md`: what changed;
3. commit, push, then `git tag -a v<version> -m "KloxoNext <version>"` and
   `git push origin v<version>`: GitHub builds `el9` and `el10` and attaches them to the release.

## Interface

The default skin **nexus** is responsive (sidebar navigation that becomes a drawer on phones),
has light and dark modes, and keeps every menu entry and permission rule of the original panel.
It is the only skin: the old *simplicity* and *feather* skins were removed (accounts that used
them are switched to nexus).

With a client selected, the sidebar holds that client's pages under their usual names
(Domains, MySQL Databases, Cron Tasks ...) below a *Client: name* header with a link back to
your own account.

## Mail

Postfix + Dovecot from the distribution (qmail-toaster is not packaged for these systems):

* SMTP 25, submission 587 (STARTTLS) and 465 (TLS) with authentication through Dovecot
* IMAP/POP3 with TLS, delivery through Dovecot LMTP, Sieve, per-mailbox quota
* mailboxes in `/home/vmail/<domain>/<user>/Maildir` (user `vmail`)
* forwards, catch-all, alias domains and autoresponders from the panel
* DKIM through OpenDKIM (selector `private`), on or off per domain in *Mail > Authentication*,
  which also shows the DNS record; *domain key* in the server mail settings is the default for
  domains without their own choice. `sh /script/fixdomainkey` (run by cleanup) creates missing
  keys and records

Every change made in the panel regenerates `/etc/postfix/kloxo/*` and `/etc/dovecot/kloxo/users`
from the Kloxo database (see `httpdocs/lib/php/mailmapslib.php`). `sh /script/setup-mail`
re-applies the whole configuration; it adapts to Dovecot 2.3 (EL) and 2.4 (Ubuntu 26.04).

### Wildcard certificates

*Security > Wildcard Certificates* (administrator) asks Let's Encrypt for `example.com` and `*.example.com`.
Only the domains in that list have a wildcard; nothing is asked for by itself.

* All sites with a name that it covers use it: the domain, its subdomains, also those added later. So do
  `mail.example.com` in Postfix and Dovecot, and the panel. A wildcard covers one level:
  `blog.example.com`, not `www.blog.example.com`; a subdomain can have a wildcard of its own.
* A site keeps its own certificate when it was uploaded, or when it has names that the wildcard lacks.
* It is renewed by itself, 30 days before its end (`/etc/cron.d/kloxo_wildcard`). A renewal that fails keeps
  the certificate in use, shows the reason and is tried again every day.
* The proof for Let's Encrypt is a DNS record, which the panel adds and removes. The DNS of the domain has to be
  on this server, or at Cloudflare connected in the panel; the web site has to be on the main server.
* Command line: `sh /script/kn-wildcard list | request <domain> | remove <domain>`.

### mail.<domain> with the certificate of the domain

Clients may use `mail.<domain>` (or `<domain>`) as the IMAP/POP3/SMTP server: Postfix
(`tls_server_sni_maps`) and Dovecot (`local_name`) answer that name with the SSL certificate of
the domain (*Domain > SSL*; the Let's Encrypt form includes `mail.<domain>`), all the other
names with the certificate of the server. Only a certificate valid for the name, not expired and
matching its key is used (wildcards too). It follows the certificate: added, removed or renewed
(`fixssl`); `sh /script/fixmail-sni` rebuilds it, `--show` lists the names.
Outgoing mail always introduces itself with the server name (`smtp_helo_name = $myhostname`,
the name of the reverse DNS), whatever name the client used.

### Outgoing IPs and SPF

Mail leaves from every public IPv4 of the server, one at random per message (and over IPv6
from the server's public IPv6 when the receiving server has one), and the SPF
record of every domain lists all public IPv4 / IPv6 addresses (kept up to date by cleanup, the
daily maintenance and *Re-read IP Addresses*). New domains get SPF from the start; a domain
with its own SPF TXT record is left alone. Domains of a client with dedicated addresses send
only from them (see *Dedicated addresses*). *Mail Server Settings* shows the addresses and excludes some (each
sending IP needs a reverse DNS name). Behind NAT: `etc/flag/manualoutgoingips.flg` with
`public:internal` per line. `sh /script/mail-ips --show` shows what is used,
`sh /script/mail-ips --enable-spf` also switches SPF on for domains without one.

### Spam filter

*Mail > Spam Filter* chooses the engine: **SpamAssassin** (spamd: rules, DNS block lists,
Bayes; rules updated daily), **Bogofilter** (statistical, learns only from training, very light)
or none. Every message is checked while Dovecot delivers it (a global Sieve script passes it
through `spamc` / `bogofilter`, which only add headers); the mail account's own Sieve script
then applies its *Spam* page: on/off, score (SpamAssassin), subject tag, white / black list
(addresses or whole domains) and what to do with spam - Junk folder (default), keep in the
Inbox, or delete. Training: moving a message into *Junk* teaches "spam", moving it out teaches
"not spam" (IMAPSieve); *Train as spam / ham* in the panel does the same. One Bayes database /
word list for the server, owned by `vmail` (`/var/lib/kloxo-spam`).

The page also has the server-wide settings (largest message checked, DNS block lists, Bayes
auto-learn, daily rule updates, Bogofilter cutoffs) and tools (GTUBE test, update the rules now).
`sh /script/setup-spam [apply [spamassassin|bogofilter|none] | set KEY=VALUE | status | test]`
does the same from the shell.

## Web servers

| Driver        | AlmaLinux / Rocky | Ubuntu 26.04 |
|---------------|:-----------------:|:------------:|
| nginx         | ✓                 | ✓ (default)  |
| Apache        | ✓ (default)       | ✓            |
| nginx → Apache proxy | ✓          | ✓            |
| lighttpd      | ✓                 | ✓            |
| lighttpd → Apache proxy | ✓       | –            |

On Ubuntu, Apache runs on the same `/etc/httpd` tree as on EL (`sh /script/apache-debian-layout`
builds it and points the `apache2` service at it), so the driver and templates are shared;
lighttpd only loads the modules its build has (`/script/lighttpd-modules`). The driver is
switched in *Server > Switch Program*; cleanup installs and configures the new one.

Behind nginx or lighttpd, Apache gets every request over http: a `.htaccess` that leads to https has to use
`RewriteCond %{HTTP:X-Forwarded-Proto} !https` (`%{HTTPS}` is always off there). PHP sees `HTTPS` as usual.

Statistics (AWStats) are served on `stats.<domain>`, protected by the domain's stats password
on every web server. On AlmaLinux/Rocky 10, where EPEL has no package, the official release is
installed (pinned and checksummed).

## IP addresses

*Server > IP Addresses > Re-read IP Addresses* lists every public IPv4 and IPv6 address of the
server's interfaces, one row each (`eth0`, `eth0-1`, ..., `eth0-v6`) with its prefix and gateway.
Private, reserved, link-local, unique-local and temporary IPv6 addresses and container / VM
bridges are left out; a server without any public IPv4 (behind NAT) keeps its private IPv4.
The same reading on AlmaLinux / Rocky and Ubuntu. DNS templates and the IPs given to sites stay
IPv4; after a re-read the SPF records, the AAAA records of the domains and the outgoing mail
IPs follow.

### Dedicated addresses

*Exclusive Client* on an address gives it to one client: one IPv4 and / or one IPv6 per client
(a reseller's also serve its customers that have none). The client's domains then use only
them and no other domain does:

* **DNS** – the A records that point to the server point to the dedicated IPv4; the AAAA
  records to the dedicated IPv6;
* **websites** – nginx listens for them only on the dedicated addresses, and refuses their
  names on the shared ones (421, no TLS handshake); a dedicated address answers only for the
  client's domains. Apache (without nginx in front) uses vhosts on those addresses;
* **mail** – sent from the dedicated addresses (Postfix transport chosen by the sender
  domain).

A family without a dedicated address uses the shared ones (only an IPv4 given: the sites,
AAAA records and mail use the shared IPv6, and the other way round). Taking the address
back puts the domains on the shared addresses again. Applied by `sh /script/mail-ips`, which
the panel runs after every change.

## Cron tasks

The administrator manages the cron tasks of every client (client page, menu); a client has
them when its resource plan allows *Cron Manage*. A task is checked before it reaches the
crontab: the schedule (values in range), the command (one line, its program exists - full path
or found in the system PATH) and the e-mail of the results; a crontab refused by cron is shown
as an error. *All Cron Tasks* lists the tasks of every client.

## API

Billing platforms and other programs manage the accounts through the API of the panel, with tokens
made in *Security > API Access* (or `sh /script/kn-api create`). A token has its own permissions,
allowed addresses and expiry date, and is revoked with a click. The API creates, changes, suspends and
deletes accounts and domains, sets the PHP version of an account or a domain and turns on Let's
Encrypt certificates. **[Documentation](docs/API.md)**

- **WHMCS** and **FOSSBilling**: modules in [`integrations`](integrations).
- **Older Kloxo / LxAdmin modules**: they work with a token in their password field; the password of an account
  is no longer accepted.
- **Anything else**: REST API with JSON at `/api/v1/`, described in [`docs/openapi.yaml`](docs/openapi.yaml).

## Security

* **Firewall** – *Admin > Security > Firewall*: CSF when installed, otherwise firewalld/ufw.
  Open ports (with *Close* / *Open*), allow and deny lists with comments; every change is applied
  at once. SSH and the panel ports can never be closed (no lock-out).
* **CSF settings** – when CSF is installed, *Firewall > CSF Settings* edits every option of
  `csf.conf` (grouped by section, with the help text of the file, searchable), the csf lists
  (allow, deny, ignore, pignore, dyndns, blocklists ...) and offers the usual tools (restart,
  enable/disable, search an IP, allow/block, temporary bans, rules, lfd log), like the csf
  module of Webmin. Every change keeps a backup; if csf does not restart with it, the previous
  file is put back.
* **Jailed shell for clients** – SSH/SFTP access for a client is locked into a jail containing
  only its home directory and read-only system programs (`sh /script/kn-jail enable|disable|status <user>`).
  Jail mounts are private and never cover a host directory. Its login shell,
  `/usr/bin/lxjailshell`, refuses to start outside the jail.
* **Web terminal** – *Server > SSH Terminal* is a real terminal (ttyd behind the panel, one-time
  token per connection); a client gets its jailed shell.
* **Error pages** – one design for every HTTP error page of the panel and the websites;
  `cp.<domain>` only links to the panel and webmail, over https.

### Antivirus

*Security > Antivirus* installs ClamAV (packages of the distribution) and the KloxoNext service
`kloxo-clamav` (`sh /script/kn-clamav install`). The virus signatures keep more than 1 GB of
memory in use, so it is not part of the default installation; 2 GB (RAM + swap) are required.

- **Files**: everything written below `/home` and in the temporary folders (FTP, uploads of the
  sites, File Manager, SSH, mailboxes) is scanned as soon as it is closed, by one watch on the
  file system (fanotify). Where the kernel of a container does not allow it, new files are
  scanned every 5 minutes. What was written while the service was stopped is scanned at its start.
- **Mail**: Postfix passes every message, received or sent, to the service (a milter) before it
  accepts it. When the antivirus is stopped, mail is delivered without being scanned.
- **Full scan**: weekly, daily or never, and *Scan now* for everything, a client or a folder.
- **Infected**: files go to quarantine or are only reported; messages go to quarantine, are
  refused, or are delivered with a warning header (*Settings*). Quarantined files are deleted
  after 30 days.
- **Alerts**: the administrator sees every alert with what was done and by whom, and can
  restore / deliver, delete, quarantine or allow. A client sees in *Security > Virus Alerts*
  only the alerts about its own files and its own domains, without actions.

Files larger than 50 MB (*Settings*) are not scanned. ClamAV knows viruses and many web shells,
not every hacked PHP file. The alerts and the quarantine are in `/var/lib/kloxo-clamav`. Every
server (a slave too) has its own Antivirus page.

## DNS

* BIND driver; subdomains live in the parent domain's zone; MX priorities 0-4.
* IPv6: every A record that points to the server gets an AAAA record to the server's public
  IPv6 (kept up to date; a hand written AAAA wins; off with `etc/flag/no-auto-aaaa.flg`).
* **DNSSEC** – *DNSSEC* on the DNS page of a domain (admin and client) and on *Reverse DNS
  (custom zones)* for the reverse zones (generated and custom): BIND signs the zone itself
  (ECDSA P-256 key, signatures renewed automatically, every change signed at once). The page
  shows the DS record to give to the registrar (for a reverse zone: to the owner of the IP
  block). The key is kept when signing stops, so signing again (or adding the domain again)
  keeps the same DS. Remove the DS at the registrar before switching it off.
  `sh /script/dnssec list|zones|status|enable|disable <zone>`.
* **Custom zones** – *Admin > Server > Custom DNS Zones*: permanent zones written by hand (for example
  reverse zones with `$GENERATE`), validated with `named-checkzone` and kept across updates
  (`sh /script/dns-custom list|save|delete|apply`).
* **Cloudflare** – a client chooses, per domain, whether the DNS is served locally or by
  Cloudflare. With a Cloudflare API token (*Cloudflare account*) the domain's records are pushed
  to its Cloudflare zone through the API on every DNS change. The proxy (orange cloud) is chosen
  per record on the DNS page (column *Cloudflare proxy*, buttons *Proxy On* / *Proxy Off*, the
  record's edit form; subdomains too). A proxy change made in the Cloudflare dashboard is kept
  and shown on the DNS page; turning Cloudflare off puts the records back to *DNS only*.
  Manual push: `lxphp.exe ../bin/misc/cloudflare-sync.php <domain>|--all` (from `httpdocs`).

## Servers (master / slave)

Install the slave with `--install-type=slave`, then on the master *Servers > Add server*
with the slave's IP or hostname and its admin password. Port 7779 of the slave must be
reachable from the master. A slave recognises its own IP/hostname, so the objects the master
creates on it are handled locally.

## Databases

* *MySQL Databases* - the databases with their users (host), size and buttons: phpMyAdmin,
  Check, Optimize, Repair, Backup (.sql.gz), Add User (new or existing), Permissions. A new
  database takes a character set and, optionally, a new or existing user with chosen privileges
  and resource limits. The account's user may use every database.
* *MySQL Users* - users apart from the databases, given access to any database of the
  client with chosen privileges (several databases per user, several users per database);
  the database page shows who has access. phpMyAdmin opens with the user's login.

### PostgreSQL

PostgreSQL is not installed by default: *Databases > PostgreSQL Server* (admin) installs it
in the background, or `--with-postgresql` at install time, or `sh /script/pgsql-setup install`.
It sets up the server of the distribution (PostgreSQL 13 on AlmaLinux 9, 16 on 10, 18 on
Ubuntu 26.04) listening on localhost only, passwords with scram-sha-256 (unix socket,
127.0.0.1 and ::1; `postgres` by peer), the PHP extension `pgsql` for every PHP version and
Adminer. The original `pg_hba.conf` is kept as `pg_hba.conf.kloxonext-orig`.

Then every account has:

* *PostgreSQL Databases* - users, size and buttons: Adminer (signed in as a user of the
  database), Optimize (VACUUM ANALYZE), Reindex, Backup (.sql.gz), Add User (new or existing),
  Permissions. A new database takes an encoding and, optionally, a new or existing user.
* *PostgreSQL Users* - login roles with their password and connection limit, given access to
  any database of the client.

Each database is owned by a role `<database>__owner` that cannot log in. *All privileges* makes
a user a member of it (it creates and changes tables; what it creates belongs to the database,
so every owner can work on it). *Read / write*, *Read only* and *Custom* give the chosen
privileges on the tables, sequences and functions of the schema `public`, also on those created
later. Nobody else may connect to the database. The data goes with the panel's backups of the
client (`pg_dump` custom format).

* **Account user.** Like the main MySQL user, every account gets a PostgreSQL user named after
  it (`client1`), with all privileges on every database of the account, the new ones included.
  Its password is the one of the main MySQL user. It is created with the first database (for
  an existing account: with its next database or *Add User*); its privileges cannot be changed.
* **Quota.** *PostgreSQL Databases* is a quota of the resource plans and of every client
  (existing plans take the value of *MySQL Databases*).
* **Remote access.** *PostgreSQL Server > Allow remote connections* makes the server listen on
  every address and opens 5432/tcp in the firewall. Only the users with the host *Any host*
  may then connect from outside, and only over SSL (`hostssl`, scram-sha-256; on AlmaLinux the
  certificate of the panel). The others stay on localhost. The *Host* column of the databases
  gives the address to connect to.
* **Slave servers.** PostgreSQL is installed on every server from *Servers > (server) >
  PostgreSQL Server*. The *PostgreSQL Server* of a client (*Servers* form of the client, from
  the servers of its MySQL pool) says where its databases are made; changing it moves its
  databases (with their data) and users to the new server. A failed move leaves everything on
  the old server. The slave and the master must reach each other on 7779/tcp.

## Other panel pages

* *Server > Services* – the services KloxoNext actually runs, with their real systemd state.
* *FTP* – the accounts of the panel are Pure-FTPd virtual users (PureDB); the configuration is
  written by cleanup (passive ports, TLS from *Server > FTP*). Accounts of an older Kloxo known
  only by their password hash keep their password.
* *Mail Queue* – list, delete and flush messages (Postfix `postsuper`/`postqueue`).
* *Traceroute* – installed on demand, readable results.
* The nexus sidebar is task oriented; every other page of the panel stays under *More*.

## Project status

| Phase | Scope                                                                  | Status        |
|-------|------------------------------------------------------------------------|---------------|
| 1     | OS abstraction (dnf/apt), installer, PHP 8.4 panel, nginx panel server | done          |
| 2     | Modern responsive skin, login page                                     | done          |
| 3     | Automatic third-party updates on the newest PHP                        | done          |
| 4     | Postfix + Dovecot mail driver                                          | done          |
| 4b    | Apache/lighttpd web drivers on Ubuntu (RHEL paths)                     | done          |
| 5     | Firewall, custom/reverse DNS zones, Cloudflare DNS, jailed shell, web terminal | done  |
| 6     | KloxoNG upgrade (RPM), spam filter, DKIM per domain, MySQL users, cron for clients, IPv6 | done |
| 7     | Dedicated IPs, DNSSEC, PostgreSQL                                      | done          |

## Changes

See [CHANGELOG.md](CHANGELOG.md).

## Tests

`tests/container-phase1.sh` – smoke test run inside fresh AlmaLinux 9, AlmaLinux 10 and Ubuntu 26.04 containers.
`tests/e2e-install.sh <container>` – full install in a systemd container, then domains with per-domain PHP and mail (`tests/mailtest.sh`).
`tests/spamtest.sh <account@domain>` – spam filter end to end in such a container (both engines, Junk, IMAP learning).
`tests/clamavtest.sh files|mail|links|actions` – antivirus in such a container (harmless EICAR test file).
`tests/apitest.py <admin password>` – REST API, old API, tokens, PHP versions and certificates in such a container
(`tests/acmeserver.py` takes the place of Let's Encrypt). `tests/wildcardtest.py` – wildcard certificates;
`tests/webguardtest.py` – blocked IPs and protected directories.
`tests/webfeaturestest.py` – *Domain > Web Features* as a client, with normal and hostile values, in such a container.
`tests/webproxytest.py` – nginx or lighttpd in front of Apache: .htaccess, https, back-end / front-end, webmail and cp hosts.
`tests/nodetest.py` – Node.js applications, npm and Composer as the administrator, a client and in a shell, in such
a container.
`tests/apimodules.php whmcs|fossbilling ...` – the billing modules against such a container (WHMCS itself is simulated).

Example (smoke test in a fresh container):

```bash
docker run --rm -v "$PWD":/src almalinux:9 bash /src/tests/container-phase1.sh
```

## License

AGPLv3, like Kloxo.
