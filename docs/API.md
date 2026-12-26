# KloxoNext API

Billing platforms and other programs manage hosting accounts through the API of the panel: they
create, suspend and delete accounts, change plans and passwords, choose the PHP version, turn on SSL
certificates, read the usage and log clients in.

| You have | Use |
|---|---|
| WHMCS 8 | [the WHMCS module](#whmcs) |
| FOSSBilling | [the FOSSBilling server manager](#fossbilling) |
| a module made for Kloxo or LxAdmin | the module you have, [with a token instead of the password](#older-kloxo-modules) |
| another program | the [REST API](#rest-api), also described in [openapi.yaml](openapi.yaml) |

- [Tokens](#tokens)
- [Certificate of the panel](#certificate-of-the-panel)
- [WHMCS](#whmcs), [FOSSBilling](#fossbilling), [Older Kloxo modules](#older-kloxo-modules)
- [REST API](#rest-api)
- [Security](#security)
- [Problems](#problems)

## Tokens

A program logs in with a token, not with the password of an account. Make one for each program in
the panel, **Security > API Access** (the administrator and resellers have this page):

1. **Name**: the program that will use it.
2. **Allowed addresses**: the address of the server where the program runs. IPv4, IPv6 and networks
   (`203.0.113.0/24`) are accepted. When the field is empty, the token works from anywhere.
3. **Expires after**: a number of days, `0` for never.
4. **Permissions**: only what the program needs.
5. Copy the token (`kn_...`). It is shown once; the panel keeps only a hash of it.

| Permission | Allows |
|---|---|
| `accounts:read` | see the accounts, their plan, status and usage |
| `accounts:write` | create, suspend and unsuspend accounts, change plan, password, e-mail and PHP version |
| `accounts:delete` | delete accounts, with their sites and mail |
| `accounts:login` | make one-time links that log in to an account |
| `domains:read` | see the domains of the accounts, their PHP version, SSL certificate and HTTPS redirect |
| `domains:write` | add and delete domains, set their PHP version, SSL certificate and HTTPS redirect |
| `plans:read` | see the resource plans and the DNS templates |

A token of a reseller reaches only the accounts under that reseller. No token can change the account
that made it, or the administrator. Customers have no tokens.

**Revoke** stops a token at once. The tokens of a suspended reseller do not work, and those of a
deleted one are deleted.

From the command line of the server:

```bash
sh /script/kn-api create --name=WHMCS --ip=203.0.113.5            # all permissions
sh /script/kn-api create --name=Stats --permissions=accounts:read --days=365
sh /script/kn-api create --name=Shop --account=myreseller
sh /script/kn-api list
sh /script/kn-api revoke <id>
```

## Certificate of the panel

The modules check the certificate of the panel, so the token cannot be read or stolen on the way. Use
as host name a name that the certificate covers.

A panel with a self-signed certificate works too: copy the **key pin** from *Security > API Access >
Connect a platform* and write it after the token, separated by a space, in the access hash field:

```
kn_0123456789ab_...  sha256//AbCd...=
```

The module then accepts only that key. When the certificate of the panel is replaced with a new key,
the pin has to be replaced too.

## WHMCS

Made for WHMCS 8, with PHP 7.2 or newer.

1. Copy `integrations/whmcs/modules/servers/kloxonext` from this repository to `modules/servers/`
   of WHMCS.
2. In the panel, make a token with all the permissions except the two for domains, which the module
   does not need, and with the address of the WHMCS server.
3. In WHMCS, *System Settings > Servers > Add New Server*:

   | Field | Value |
   |---|---|
   | Hostname | host name of the panel |
   | Module | KloxoNext |
   | Username, Password | empty |
   | Access Hash | the token (and the key pin, if needed) |
   | Port | 7777 |

   *Test Connection* also says which permission is missing.
4. In the product, *Module Settings*: choose KloxoNext, then the plan of the panel and the account
   type (customer or reseller).

| WHMCS | Panel |
|---|---|
| Create | account with its domain, plan and e-mail |
| Suspend / Unsuspend | the account with its sites and mail |
| Terminate | deletes the account; for a reseller product also the accounts under it |
| Change Password, Change Package | password, plan |
| Log in to the panel (client area, admin area) | one-time link, no password |
| Usage update (daily) | disk and traffic of every account |
| Server Sync | list of the accounts |

WHMCS may make a username or password that the panel does not accept. The module then makes a valid
one and saves it in the service, so the welcome e-mail has the right one.

Errors are in *System Logs > Module Log*, without passwords and tokens.

## FOSSBilling

Made for FOSSBilling 0.8.

1. Copy `integrations/fossbilling/library/Server/Manager/Kloxonext.php` to `library/Server/Manager/`
   of FOSSBilling.
2. In the panel, make a token with the address of the FOSSBilling server.
3. In FOSSBilling, *System > Hosting plans and servers > New server*: manager **KloxoNext**, the
   host name of the panel, the token (and the key pin, if needed), port 7777.
4. Add hosting plans with the **same names** as the resource plans of the panel.

The panel cannot change the username of an account. The main domain and the IP address of an account
are changed in the panel.

## Older Kloxo modules

Modules written for Kloxo, Kloxo-MR or LxAdmin send their requests to `webcommand.php`, which still
works. Nothing has to be installed:

- **Username**: the account that made the token (`admin` or the reseller)
- **Password**: the token
- **Port**: 7777, with SSL turned on

The password of an account is not accepted, on any server. A module that still has one gets
`__error_use_an_api_token_as_password` and changes nothing: put a token in its password field.

When no program uses the old API, turn it off in *Security > API Access > Settings* or with
`sh /script/kn-api legacy off`.

`webcommand.php` accepts:

| Request | Permission |
|---|---|
| `action=simplelist`, `resource=resourceplan`, `dnstemplate`, `pserver` | `plans:read` |
| `action=simplelist`, `resource=client` / `domain` | `accounts:read` / `domains:read` |
| `action=getproperty`, `class=client` / `domain` | `accounts:read` / `domains:read` |
| `action=add`, `class=client` / `domain` | `accounts:write` / `domains:write` |
| `action=update`, `class=client`, `subaction=enable`, `disable`, `toggle_status`, `change_plan`, `password`, `information`, `limit` | `accounts:write` |
| `action=delete`, `class=client` / `domain` | `accounts:delete` / `domains:write` |

Differences from the older versions: only tokens are accepted, auxiliary logins do not work,
`getproperty` no longer returns passwords, and ten wrong tokens block the address for ten minutes.

The list in *Security > API Access > Activity* shows refused requests too, with the address and the
program they came from. The panel itself never calls the API: a line `webcommand.php`, *empty request*,
is somebody (a browser, a monitor, a scanner) that only opened the address, and nothing was done.

```bash
curl https://panel.example.com:7777/webcommand.php \
  -d login-class=client -d login-name=admin -d login-password=kn_... -d output-type=json \
  -d action=update -d subaction=disable -d class=client -d name=john
# {"return":"success","message":"__success_update_successful_on_client_john"}
```

## REST API

The address is `https://<panel>:7777/api/v1`. Requests and answers are JSON. Send the token in a
header; a token in the address is not accepted:

```
Authorization: Bearer kn_...
```

`X-API-Key: kn_...` does the same, for programs that cannot set the first one.

```bash
curl -H "Authorization: Bearer $TOKEN" https://panel.example.com:7777/api/v1/ping
```
```json
{"data":{"panel":"KloxoNext","version":"9.2.2","api":1,"account":"admin","token":"WHMCS",
 "permissions":["accounts:read","accounts:write"],"expires":null}}
```

| Request | Permission | Answer |
|---|---|---|
| `GET /ping` | - | 200, what the token is and may do |
| `GET /plans` | `plans:read` | 200, resource plans: `id`, `name` |
| `GET /dns-templates` | `plans:read` | 200, names of the DNS templates |
| `GET /php-versions` | `domains:read` | 200, PHP versions that sites can use |
| `GET /accounts` | `accounts:read` | 200, accounts |
| `POST /accounts` | `accounts:write` | 201, the new account |
| `GET /accounts/{username}` | `accounts:read` | 200, the account |
| `PATCH /accounts/{username}` | `accounts:write` | 200, the changed account |
| `DELETE /accounts/{username}` | `accounts:delete` | 204 |
| `POST /accounts/{username}/suspend` | `accounts:write` | 200, the account |
| `POST /accounts/{username}/unsuspend` | `accounts:write` | 200, the account |
| `POST /accounts/{username}/login` | `accounts:login` | 201, one-time link |
| `GET /accounts/{username}/domains` | `domains:read` | 200, domains |
| `POST /accounts/{username}/domains` | `domains:write` | 201, the new domain |
| `GET /accounts/{username}/domains/{domain}` | `domains:read` | 200, the domain |
| `PATCH /accounts/{username}/domains/{domain}` | `domains:write` | 200, the changed domain |
| `DELETE /accounts/{username}/domains/{domain}` | `domains:write` | 204 |
| `GET /accounts/{username}/domains/{domain}/ssl` | `domains:read` | 200, the certificate and the last request |
| `POST /accounts/{username}/domains/{domain}/ssl` | `domains:write` | 202, a Let's Encrypt certificate is being issued |
| `DELETE /accounts/{username}/domains/{domain}/ssl` | `domains:write` | 204 |

### Create an account

```bash
curl -X POST https://panel.example.com:7777/api/v1/accounts \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"username":"john","password":"Example-2026","plan":"Basic_10GB","email":"john@example.com","domain":"example.com"}'
```

| Field | |
|---|---|
| `username` | required; 2 to 31 lower case letters, digits or `_`, starting with a letter |
| `password` | required; 8 to 64 letters, digits or `! @ # $ % & * ? _ - . ( ) +` |
| `plan` | required; `id` or name from `/plans` |
| `email` | required; contact address |
| `domain` | first domain, without `www.`; international names in the `xn--` form |
| `type` | `customer` (default) or `reseller` |
| `dns_template` | from `/dns-templates`; without it, the default one |
| `php` | from `/php-versions`; without it, the one of the server |
| `send_welcome` | `true`: the panel sends its welcome message |

```json
{"data":{"username":"john","type":"customer","status":"active","email":"john@example.com",
 "plan":{"id":"basic_10gb___client-admin","name":"Basic_10GB"},"domain":"example.com",
 "php":"default","parent":"admin","created":"2026-12-25T19:02:33Z",
 "usage":{"disk_mb":0,"disk_limit_mb":10240,"traffic_mb":0,"traffic_limit_mb":null}}}
```

A limit that is `null` means unlimited. Creating an account takes a few seconds: use a timeout of at
least 60 seconds.

### Change an account

`PATCH /accounts/{username}` with one or more of `plan`, `email`, `password`, [`php`](#php-version).

### List accounts

`GET /accounts?page=1&per_page=100&status=active&search=example`. `per_page` is at most 500, `status`
is `active` or `suspended`, `search` looks in username, e-mail and domain. The answer also has
`"meta":{"total":120,"page":1,"per_page":100}`.

### Delete an account

The sites, databases and mail of the account are deleted with it. A reseller that still has accounts
is refused (`has_accounts`); `?recursive=1` deletes those too.

### Log a client in

`POST /accounts/{username}/login` answers `{"data":{"url":"https://...","expires_in":60}}`. Redirect
the browser of the client to `url` right away: it works once, for 60 seconds.

### Domains

`POST /accounts/{username}/domains` with `domain`, and optionally `docroot` (folder of the site),
`dns_template` and `php`.

```json
{"data":{"domain":"example.com","status":"active","php":"8.4","https_redirect":false}}
```

### PHP version

`GET /php-versions` lists the versions installed on the server. `default` is the version of the
server: a site set to it changes when the administrator changes that one.

```json
{"data":[{"id":"default","version":"8.5"},{"id":"8.4","version":"8.4"},{"id":"8.5","version":"8.5"}]}
```

Only `default` is there while *Multiple PHP* is off in the settings of the web server.

```bash
# one domain
curl -X PATCH https://panel.example.com:7777/api/v1/accounts/john/domains/example.com \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"php":"8.4"}'

# all the domains of an account, and those added to it later
curl -X PATCH https://panel.example.com:7777/api/v1/accounts/john \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"php":"8.4"}'
```

A domain can be changed on its own afterwards, here or in the panel (*Domain > Web Features*).
`php` of an account is the version for new domains; each domain shows its own. The change takes
effect in a few seconds, when the web server has read its new configuration.

### SSL certificate

`POST /accounts/{username}/domains/{domain}/ssl` asks Let's Encrypt for a certificate and installs it for
the site, the mail names and the panel. The body may be empty:

```bash
curl -X POST https://panel.example.com:7777/api/v1/accounts/john/domains/example.com/ssl \
  -H "Authorization: Bearer $TOKEN"
```

| Field | |
|---|---|
| `names` | names in the certificate besides the domain: subdomains of it, or other domains of the same account. Without it: `www`, `cp`, `stats`, `webmail` and `mail` of the domain and of its parked domains, those that lead to the same address as the domain |
| `force` | `true`: issue it again, or replace a certificate that was uploaded or linked |

The domain must already lead to the server (DNS) and port 80 must be open. Issuing takes from a few
seconds to a few minutes, so the answer is `202`; ask with `GET` every few seconds until `state` is no
longer `issuing`:

```json
{"data":{
 "certificate":{"type":"letsencrypt","issuer":"Let's Encrypt","names":["example.com","www.example.com"],
  "valid_from":"2026-12-25T18:00:00Z","valid_until":"2027-03-25T18:00:00Z","valid":true},
 "wildcard":null,
 "request":{"state":"issued","names":["example.com","www.example.com"],
  "started":"2026-12-25T18:59:40Z","error":null}}}
```

- `certificate` is the one installed now, or `null`. Its `type` is `letsencrypt`, `uploaded`, `linked`
  or `self-signed`.
- `wildcard` is the wildcard certificate that the site uses in its place, as `*.example.com`, or `null`. Only
  the administrator asks for one, in the panel (*Security > Wildcard Certificates*).
- `request` is the last request made through the API, or `null`: `issuing`, `issued` or `failed`, with
  the reason in `error`. A request that fails leaves the old certificate in place.
- When the domain already has a Let's Encrypt certificate with those names, valid for more than 30
  days, the answer is `200` and nothing is issued. Let's Encrypt limits how often it issues the same
  certificate, so use `force` only when it is needed.
- The server renews the certificates by itself.

`DELETE` removes the certificate, whatever its type; the site goes back to the one of the server. If the
domain redirects to HTTPS, turn that off first.

### Redirect to HTTPS

Once the domain has a certificate, its visitors can be sent from `http://` to `https://`, the same setting
as in the panel (*Domain > Web Basics*):

```bash
curl -X PATCH https://panel.example.com:7777/api/v1/accounts/john/domains/example.com \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"https_redirect":true}'
```

Without a valid certificate the answer is `certificate_needed`: visitors would only see a warning of their
browser. Renewing the certificate works with the redirect on. Lighttpd has no such redirect
(`redirect_not_available`).

### Errors

```json
{"error":{"code":"username_taken","message":"This username is already in use on the server"}}
```

Decide by `code`; `message` is for people and may change.

| Status | `code` |
|---|---|
| 400 | `invalid_json` |
| 401 | `invalid_token`, `token_expired` |
| 403 | `address_not_allowed`, `missing_permission`, `account_disabled`, `https_required` |
| 404 | `not_found`, `account_not_found`, `domain_not_found`, `no_certificate` |
| 405 | `method_not_allowed` |
| 409 | `username_taken`, `domain_taken`, `has_accounts`, `account_suspended`, `quota_exceeded`, `php_not_selectable`, `has_certificate`, `ssl_request_running`, `ssl_not_available`, `certificate_needed`, `redirect_not_available` |
| 413 | `too_large` |
| 422 | `missing_field`, `unknown_field`, `invalid_field`, `invalid_username`, `invalid_password`, `invalid_email`, `invalid_domain`, `invalid_type`, `invalid_page`, `invalid_status`, `unknown_plan`, `unknown_dns_template`, `no_dns_template`, `unknown_php_version`, `invalid_name`, or another reason of the panel |
| 429 | `too_many_attempts`, `rate_limited` |
| 500 | `internal_error`, details in `log/php-exceptions.log` on the server |
| 503 | `slave_server`: use the API of the master |

An account that belongs to someone else gives the same `account_not_found` as one that does not exist.

### PHP

`integrations/whmcs/modules/servers/kloxonext/lib/KloxoNextClient.php` works without WHMCS and has no
dependencies:

```php
require 'KloxoNextClient.php';

$api = new KloxoNextClient('panel.example.com', 'kn_...');

try {
    $account = $api->request('POST', '/accounts', [
        'username' => 'john', 'password' => KloxoNextClient::password(),
        'plan' => 'Basic_10GB', 'email' => 'john@example.com', 'domain' => 'example.com',
    ]);
} catch (KloxoNextException $e) {
    echo $e->slug, ': ', $e->getMessage();
}
```

## Security

- Only a SHA-256 hash of a token is stored, in files that only root reads.
- Requests over `http://` are refused, except from the server itself.
- Neither API accepts the password of an account.
- Ten wrong tokens from an address in ten minutes block it until the ten minutes are over.
- A token may send 300 requests a minute.
- Every request is in *Security > API Access > Activity* and in `/usr/local/lxlabs/kloxo/log/api.log`:
  date, address, token, request and result, never passwords or tokens.
- The old API used to write the passwords it received to `log/web_command`. The update removes them
  from that file. If a program used an account password with the old API, change that password.

## Problems

| Message | What to do |
|---|---|
| The panel did not answer: ... certificate | use a host name that the certificate covers, or add the [key pin](#certificate-of-the-panel) |
| The API token may not be used from ... | add that address to a new token; behind NAT it is the public address of the program |
| This token does not have the permission ... | make a token with that permission |
| Too many failed logins | wait ten minutes, then check the token |
| `__error_use_an_api_token_as_password` | the old API accepts tokens only: put a token in the password field |
| `create certificate failed` ... in `error` of a certificate | the reason of Let's Encrypt follows; most often a name does not lead to this server yet, or port 80 is closed. All of it is in `/var/log/acme.sh/acme.sh.log` |
| no answer at all | open port 7777 in the firewall for the address of the program |
