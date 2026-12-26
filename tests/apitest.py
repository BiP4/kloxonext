#!/usr/bin/env python3
# KloxoNext - API tests, run inside a test container (makes and deletes the accounts apit*):
#   docker cp tests/apitest.py kn-e2e:/root/ && docker cp tests/acmeserver.py kn-e2e:/root/
#   docker exec kn-e2e python3 /root/apitest.py <admin password>
import glob, json, os, re, shutil, socket, ssl, subprocess, sys, time, urllib.error, urllib.parse, urllib.request

K = '/usr/local/lxlabs/kloxo'
IP = subprocess.check_output(['hostname', '-I'], text=True).split()[0]
URL = 'https://%s:7777' % IP
PASS = sys.argv[1] if len(sys.argv) > 1 else ''
CTX = ssl._create_unverified_context()   # the test container has a self-signed certificate
bad = 0


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a):
        return None


OPEN = urllib.request.build_opener(urllib.request.HTTPSHandler(context=CTX), NoRedirect)


def ok(name, cond, info=''):
    global bad
    bad += not cond
    print('  %-66s %s' % (name, 'OK' if cond else 'FAILED: %s' % (info,)))


def http(method, url, data=None, headers=None):
    req = urllib.request.Request(url, data=data, method=method, headers=headers or {})
    try:
        r = OPEN.open(req, timeout=90)
    except urllib.error.HTTPError as e:
        r = e
    return r.status, r.read().decode('utf-8', 'replace'), r.headers


def api(token, method, path, body=None, base=URL):
    s, t, h = http(method, base + '/api/v1' + path, None if body is None else (body if isinstance(body, bytes) else json.dumps(body).encode()),
                   {'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json'} if token else {})
    try:
        return s, json.loads(t) if t.strip() else {}
    except ValueError:
        return s, {'not json': t[:200]}


def err(r):
    return r[0], r[1].get('error', {}).get('code')


def old(user, pw, base=URL, **p):
    p = {k.replace('__', '-').replace('v_', 'v-', 1) if k.startswith('v_') else k.replace('__', '-'): v for k, v in p.items()}
    p.update({'login-class': 'client', 'login-name': user, 'login-password': pw, 'output-type': 'json'})
    t = http('POST', base + '/webcommand.php', urllib.parse.urlencode(p).encode())[1]
    try:
        return json.loads(t)
    except ValueError:
        return {'return': 'not json', 'message': t[:200]}


def cli(*a):
    return subprocess.run(['sh', '/script/kn-api'] + list(a), capture_output=True, text=True).stdout.strip()


def sql(q):
    return subprocess.check_output(['mysql', '-N', '-B', '-e', q, 'kloxo'], text=True).strip()


def unlock():
    for f in glob.glob('/var/lib/kloxo-api/*/*'):
        os.unlink(f)


made = []


def token(name, *a):
    t = cli('create', '--name=' + name, *a)
    made.append(t.split('_')[1] if t.startswith('kn_') else '')
    return t


unlock()
mode = cli('legacy').split(':')[1].split()[0]
full = token('test full')

for u in ('apitone', 'apittwo', 'apitres', 'apitold'):   # left by a run that was stopped
    api(full, 'DELETE', '/accounts/%s?recursive=1' % u)

print('- authentication')
ok('a good token', api(full, 'GET', '/ping')[0] == 200, api(full, 'GET', '/ping'))
ok('no token', err(api('', 'GET', '/ping')) == (401, 'invalid_token'))
ok('wrong secret', err(api(full[:-1] + ('0' if full[-1] != '0' else '1'), 'GET', '/ping')) == (401, 'invalid_token'))
ok('X-API-Key header', http('GET', URL + '/api/v1/ping', None, {'X-API-Key': full})[0] == 200)
ok('token in the address is not accepted', http('GET', URL + '/api/v1/ping?token=' + full)[0] == 401)
ok('plain http from outside refused', err(api(full, 'GET', '/ping', base='http://%s:7778' % IP)) == (403, 'https_required'))
t = token('test ip', '--ip=203.0.113.0/24,2001:db8::/64')
ok('another address refused', err(api(t, 'GET', '/ping')) == (403, 'address_not_allowed'))
t = token('test ip2', '--ip=%s/20' % IP)
ok('address inside the network', api(t, 'GET', '/ping')[0] == 200)
t = token('test old', '--days=1')
f = '%s/etc/conf/api/tokens/%s.json' % (K, t.split('_')[1])
d = json.load(open(f)); d['expires'] = 1000; json.dump(d, open(f, 'w'))
ok('expired token refused', err(api(t, 'GET', '/ping')) == (401, 'token_expired'))
ok('the secret is not stored', full.split('_')[2] not in open('%s/etc/conf/api/tokens/%s.json' % (K, full.split('_')[1])).read())
t = token('test read', '--permissions=accounts:read')
ok('missing permission', err(api(t, 'GET', '/plans')) == (403, 'missing_permission'))
ok('revoked token', cli('revoke', t.split('_')[1]) == '- Token revoked' and err(api(t, 'GET', '/ping')) == (401, 'invalid_token'))
unlock()

print('- accounts')
plans = api(full, 'GET', '/plans')[1]['data']
one, two = plans[0], plans[-1]
new = {'username': 'apitone', 'password': 'Api-Test-2026', 'plan': one['name'], 'email': 'a@apit.test', 'domain': 'apitone.test'}
ok('invalid JSON', err(api(full, 'POST', '/accounts', b'{')) == (400, 'invalid_json'))
ok('missing field', err(api(full, 'POST', '/accounts', {'username': 'apitone'})) == (422, 'missing_field'))
ok('unknown field', err(api(full, 'POST', '/accounts', dict(new, shell='x'))) == (422, 'unknown_field'))
for k, v, c in (('username', 'Apit;id', 'invalid_username'), ('username', 'apitone\n', 'invalid_username'), ('password', "a'b\"c$(id)", 'invalid_password'), ('password', 'Api-Test-26\n', 'invalid_password'),
                ('email', 'x', 'invalid_email'), ('domain', 'a b.test', 'invalid_domain'), ('plan', 'nope', 'unknown_plan'), ('type', 'admin', 'invalid_type')):
    ok('refused: %s %r' % (k, v), err(api(full, 'POST', '/accounts', dict(new, **{k: v}))) == (422, c), api(full, 'POST', '/accounts', dict(new, **{k: v})))
ok('system user name refused', err(api(full, 'POST', '/accounts', dict(new, username='postfix'))) == (409, 'username_taken'))
r = api(full, 'POST', '/accounts', new)
ok('created', r[0] == 201 and r[1]['data']['plan']['id'] == one['id'] and r[1]['data']['status'] == 'active', r)
ok('  home and domain exist', os.path.isdir('/home/apitone') and sql("select parent_clname from domain where nname='apitone.test'") == 'client-apitone')
ok('  its domain is shown', r[1].get('data', {}).get('domain') == 'apitone.test', r)
ok('created twice', err(api(full, 'POST', '/accounts', new)) == (409, 'username_taken'))
ok('domain already used', err(api(full, 'POST', '/accounts', dict(new, username='apittwo'))) == (409, 'domain_taken'))
r = api(full, 'GET', '/accounts?search=apit')
ok('listed', [a['username'] for a in r[1]['data']] == ['apitone'] and r[1]['meta']['total'] == 1, r)
ok('admin is never listed or changed', 'admin' not in [a['username'] for a in api(full, 'GET', '/accounts')[1]['data']]
   and err(api(full, 'PATCH', '/accounts/admin', {'password': 'Api-Test-2026'})) == (404, 'account_not_found'))
own = "select md5(concat_ws('|', password, contactemail, status, cpstatus, resourceplan_used)) from client where nname='admin'"
before = sql(own)
ok('a zero byte is stopped by the web server', api(full, 'GET', '/accounts/admin%00')[0] == 400)
for n in ('admin', 'ADMIN', 'Admin', 'admin%20', 'admin%0A', '%61dmin'):
    ok('own account refused: %s' % n, [err(api(full, *a)) for a in (('PATCH', '/accounts/%s' % n, {'email': 'x@apit.test'}), ('POST', '/accounts/%s/suspend' % n),
       ('POST', '/accounts/%s/login' % n), ('GET', '/accounts/%s' % n))] == [(404, 'account_not_found')] * 4)
for k, n in (('name', 'admin'), ('name', 'ADMIN'), ('name', 'admin '), ('nname', 'admin'), ('name', 'admin\0')):
    o = old('admin', full, action='update', subaction='information', v_contactemail='x@apit.test', **{'class': 'client', k: n})
    ok('  and through the old API: %s=%r' % (k, n), o['return'] == 'error', o)
o = old('admin', full, action='update', subaction='information', v_contactemail='x@apit.test', **{'class': 'client', 'name': 'apitone', 'nname': 'admin'})
ok('  and with two names', o['return'] == 'error', o)
ok('  the administrator is unchanged', sql(own) == before)
r = api(full, 'POST', '/accounts/apitone/suspend')
ok('suspended', r[1].get('data', {}).get('status') == 'suspended' and sql("select status from client where nname='apitone'") == 'off', r)
ok('  no login link', err(api(full, 'POST', '/accounts/apitone/login')) == (409, 'account_suspended'))
r = api(full, 'POST', '/accounts/apitone/unsuspend')
ok('active again', r[1].get('data', {}).get('status') == 'active' and sql("select status from client where nname='apitone'") == 'on', r)
for p in plans[1:] + [one]:
    r = api(full, 'PATCH', '/accounts/apitone', {'plan': p['id']})
    ok('plan %s' % p['name'], r[0] == 200 and r[1]['data']['plan']['id'] == p['id'], r)
r = api(full, 'PATCH', '/accounts/apitone', {'email': 'b@apit.test', 'password': 'Api-Test-2027'})
ok('e-mail changed', r[0] == 200 and r[1]['data']['email'] == 'b@apit.test', r)

print('- domains')
ok('added', api(full, 'POST', '/accounts/apitone/domains', {'domain': 'apit2.test'})[0] == 201)
ok('bad document root', api(full, 'POST', '/accounts/apitone/domains', {'domain': 'apit3.test', 'docroot': '../x'})[0] == 422)
r = api(full, 'GET', '/accounts/apitone/domains')
ok('listed', [x['domain'] for x in r[1]['data']] == ['apit2.test', 'apitone.test'], r)
ok('deleted', api(full, 'DELETE', '/accounts/apitone/domains/apit2.test')[0] == 204 and sql("select count(*) from domain where nname='apit2.test'") == '0')
ok('domain of nobody', err(api(full, 'DELETE', '/accounts/apitone/domains/x.test')) == (404, 'domain_not_found'))
ok('wrong method, wrong address', api(full, 'PUT', '/accounts')[0] == 405 and api(full, 'GET', '/nothing')[0] == 404)

print('- PHP version')
KP = '/opt/configs/php-fpm/sock/'


def site(name, path='/v.php', port=80):
    """the answer of the web server of the container for a site ('' while it restarts)"""
    try:
        s = socket.create_connection((IP, port), 30)
        return ask(s, name, path, port)
    except OSError:
        return b'' if port == 443 else ''


def web(url):
    """status, text and redirect of a page (0 while the web server restarts)"""
    try:
        s, t, h = http('GET', url)
    except OSError:
        return 0, '', None
    return s, t.strip(), h.get('Location')


def ask(s, name, path, port):
    if port == 443:
        c = ssl._create_unverified_context()
        s = c.wrap_socket(s, server_hostname=name)
        return s.getpeercert(True)
    s.sendall(('GET %s HTTP/1.0\r\nHost: %s\r\n\r\n' % (path, name)).encode())
    b = b''
    while True:
        x = s.recv(65536)
        if not x:
            return b.partition(b'\r\n\r\n')[2].decode('utf-8', 'replace').strip()
        b += x


def wait(f, seconds=60):
    end = time.time() + seconds
    # asked once: during a reload a server that ends may still give the old answer after a new one
    while not f():
        if time.time() > end:
            return False
        time.sleep(1)
    return True


def page(name):
    d = '/home/apitone/%s' % sql("select docroot from web where nname='%s'" % name)
    open(d + '/v.php', 'w').write('<?php echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
    shutil.chown(d + '/v.php', 'apitone', 'apitone')


r = api(full, 'GET', '/php-versions')
vers = [x['id'] for x in r[1].get('data', [])]
default = r[1]['data'][0]['version']
other = [x for x in vers if x not in ('default', default)]
ok('versions: %s, default %s' % (', '.join(vers), default), vers[0] == 'default' and re.match(r'\d\.\d+$', default), r)
ok('a new account has the default one', api(full, 'GET', '/accounts/apitone')[1]['data']['php'] == 'default'
   and api(full, 'GET', '/accounts/apitone/domains/apitone.test')[1]['data'] == {'domain': 'apitone.test', 'status': 'active', 'php': 'default', 'https_redirect': False})
for v in ('9.9', 'php84m', "8.4'; return 200; #", ''):
    ok('refused: %r' % v, api(full, 'PATCH', '/accounts/apitone/domains/apitone.test', {'php': v})[0] == 422)
ok('refused for the account and for new ones', err(api(full, 'PATCH', '/accounts/apitone', {'php': '9.9'})) == (422, 'unknown_php_version')
   and err(api(full, 'POST', '/accounts/apitone/domains', {'domain': 'apit4.test', 'php': '9.9'})) == (422, 'unknown_php_version')
   and err(api(full, 'POST', '/accounts', dict(new, username='apittwo', domain='apit5.test', php='9.9'))) == (422, 'unknown_php_version')
   and sql("select count(*) from domain where nname in ('apit4.test', 'apit5.test')") == '0')
ok('domain of nobody', err(api(full, 'PATCH', '/accounts/apitone/domains/x.test', {'php': 'default'})) == (404, 'domain_not_found'))
page('apitone.test')
ok('the site runs with %s' % default, wait(lambda: site('apitone.test') == default), site('apitone.test')[:200])
if other:
    v = other[-1]
    r = api(full, 'PATCH', '/accounts/apitone/domains/apitone.test', {'php': v})
    ok('domain changed to %s' % v, r[0] == 200 and r[1]['data']['php'] == v, r)
    ok('  the site runs with it', wait(lambda: site('apitone.test') == v), site('apitone.test')[:200])
    r = api(full, 'POST', '/accounts/apitone/domains', {'domain': 'apit4.test', 'php': v})
    ok('new domain with it', r[0] == 201 and r[1]['data']['php'] == v, r)
    r = api(full, 'PATCH', '/accounts/apitone/domains/apitone.test', {'php': 'default'})
    ok('back to the default one', r[1]['data']['php'] == 'default' and wait(lambda: site('apitone.test') == default), r)
    r = api(full, 'PATCH', '/accounts/apitone', {'php': v})
    ok('the whole account', r[0] == 200 and r[1]['data']['php'] == v
       and [x['php'] for x in api(full, 'GET', '/accounts/apitone/domains')[1]['data']] == [v, v], r)
    r = api(full, 'POST', '/accounts/apitone/domains', {'domain': 'apit5.test'})
    ok('  and the domains added later', r[1].get('data', {}).get('php') == v, r)
    page('apit5.test')
    ok('  their sites run with it', wait(lambda: (site('apitone.test'), site('apit5.test')) == (v, v)), site('apit5.test')[:200])
    sql("update web set php_selected='x$(id)' where nname='apit5.test'")
    subprocess.run(['sh', '/script/fixweb', '--domain=apit5.test'], capture_output=True)
    ok('a bad value never reaches the web server', 'x$(id)' not in ''.join(open(f, errors='replace').read() for f in glob.glob('/opt/configs/*/conf/domains/apit5.test.conf')))
    api(full, 'PATCH', '/accounts/apitone', {'php': 'default'})
    api(full, 'DELETE', '/accounts/apitone/domains/apit4.test')
else:
    print('  (only one PHP version here: changing it is not tested)')
    api(full, 'POST', '/accounts/apitone/domains', {'domain': 'apit5.test'})
unlock()

print('- SSL certificate (tests/acmeserver.py instead of Let\'s Encrypt)')
ACME = '/root/.acme.sh'
S = '/accounts/apitone/domains/apitone.test/ssl'
own = [f for f in ('/etc/hosts', ACME + '/account.conf')]
saved = {f: open(f).read() for f in own}
hadca = os.path.isdir(ACME + '/ca')
srv = subprocess.Popen([sys.executable, os.path.dirname(os.path.abspath(__file__)) + '/acmeserver.py', '14000', '/root/acmetest'])
try:
    open('/etc/hosts', 'a').write('\n%s apitone.test www.apitone.test mail.apitone.test apit5.test\n203.0.113.9 stats.apitone.test\n' % IP)
    open(ACME + '/account.conf', 'a').write("\nDEFAULT_ACME_SERVER='http://127.0.0.1:14000/directory'\n")
    wait(lambda: not socket.socket().connect_ex(('127.0.0.1', 14000)), 20)
    tries = lambda: json.loads(http('GET', 'http://127.0.0.1:14000/orders')[1])

    def done(p=S):
        wait(lambda: api(full, 'GET', p)[1]['data']['request']['state'] != 'issuing', 120)
        return api(full, 'GET', p)[1]['data']

    ok('none yet', api(full, 'GET', S) == (200, {'data': {'certificate': None, 'wildcard': None, 'request': None}}), api(full, 'GET', S))
    ok('nothing to delete', err(api(full, 'DELETE', S)) == (404, 'no_certificate'))
    D = S[:-4]
    ok('no redirect to https without a certificate', err(api(full, 'PATCH', D, {'https_redirect': True})) == (409, 'certificate_needed')
       and err(api(full, 'PATCH', D, {'https_redirect': 'on'})) == (422, 'invalid_field') and err(api(full, 'PATCH', D, {})) == (422, 'missing_field'))
    for n in ('knca.test', 'apitone.test.example.com', 'example.com', 'test', '*.apitone.test', 'a;id.apitone.test', 'a$(id).apitone.test', '-x.apitone.test', 'www.apitone.test\n'):
        r = api(full, 'POST', S, {'names': ['apitone.test', n]})
        ok('name refused: %r' % n, err(r) == (422, 'invalid_name') or (n.endswith('\n') and r[0] == 202), r)
        if r[0] == 202:
            done()
            api(full, 'DELETE', S)
    ok('names that are not text', err(api(full, 'POST', S, {'names': [1]})) == (422, 'invalid_field') and err(api(full, 'POST', S, {'names': 'x'})) == (422, 'invalid_field'))
    r = api(full, 'POST', S, {'names': ['stats.apitone.test']})
    ok('request accepted', r[0] == 202 and r[1]['data']['request']['state'] == 'issuing', r)
    ok('  not deleted while it runs', err(api(full, 'DELETE', S)) == (409, 'ssl_request_running'))
    r = done()
    ok('a name that leads elsewhere: failed, with the reason', r['certificate'] is None and r['request']['state'] == 'failed'
       and 'stats.apitone.test' in str(r['request']['error']) and not re.search(r'[<>"$]', r['request']['error']), r)
    print('      %s' % r['request']['error'])
    r = api(full, 'POST', S)
    ok('usual names', r[0] == 202, r)
    r = done()
    c = r['certificate'] or {}
    ok('issued for the names that lead here', r['request']['state'] == 'issued' and c.get('type') == 'letsencrypt' and c['valid']
       and sorted(c['names']) == ['apitone.test', 'mail.apitone.test', 'www.apitone.test'], r)
    der = lambda n: ssl.DER_cert_to_PEM_cert(site(n, port=443)).split()
    disk = lambda n: open('/home/kloxo/ssl/%s.crt' % n).read().split()
    ok('  the site answers with it', wait(lambda: der('apitone.test') == disk('apitone.test')))
    ok('  the key is only for root', [os.stat('/home/kloxo/ssl/apitone.test.' + k).st_mode & 0o777 for k in ('key', 'pem')] == [0o600, 0o600])
    n = len(tries())
    ok('not asked again while it is good', api(full, 'POST', S)[0] == 200 and api(full, 'POST', S, {'names': ['www.apitone.test']})[0] == 200 and len(tries()) == n)
    old1 = disk('apitone.test')
    api(full, 'POST', S, {'names': ['stats.apitone.test']})
    r = done()
    ok('a request that fails keeps the certificate', r['request']['state'] == 'failed' and r['certificate']['valid'] and disk('apitone.test') == old1
       and der('apitone.test') == old1, r)
    api(full, 'POST', S, {'names': ['mail.apitone.test'], 'force': True})
    r = done()
    ok('replaced, with other names', r['request']['state'] == 'issued' and sorted(r['certificate']['names']) == ['apitone.test', 'mail.apitone.test']
       and disk('apitone.test') != old1 and wait(lambda: der('apitone.test') == disk('apitone.test')), r)
    first = disk('apitone.test')
    ok('  saved in the panel too', sql("select text_crt_content from sslcert where nname='apitone.test'").replace('\\n', '\n').split() == first)
    subprocess.run(['sh', '/script/fixssl'], capture_output=True)
    ok('  the weekly job keeps it', disk('apitone.test') == first and os.stat('/home/kloxo/ssl/apitone.test.key').st_mode & 0o777 == 0o600)

    U = 'apitone.test/v.php?a=1'
    r = api(full, 'PATCH', D, {'https_redirect': True})
    ok('redirect to https', r[0] == 200 and r[1]['data']['https_redirect'] is True
       and wait(lambda: web('http://' + U)[0] in (301, 302) and web('http://' + U)[2] == 'https://' + U), (r, web('http://' + U)))
    ok('  the https site answers itself', wait(lambda: web('https://apitone.test/v.php') == (200, default, None)), web('https://apitone.test/v.php'))
    api(full, 'POST', S, {'names': ['mail.apitone.test'], 'force': True})
    r = done()
    ok('  the certificate can still be renewed', r['request']['state'] == 'issued' and disk('apitone.test') != first, r)
    first = disk('apitone.test')
    r = api(full, 'PATCH', D, {'https_redirect': False, 'php': 'default'})
    ok('  turned off', r[0] == 200 and r[1]['data']['https_redirect'] is False and wait(lambda: web('http://' + U)[:2] == (200, default)), (r, web('http://' + U)))

    # a certificate made in another way: a link to the one above
    T = '/accounts/apitone/domains/apit5.test/ssl'
    for k in ('key', 'crt', 'ca', 'pem'):
        os.symlink('/home/kloxo/ssl/apitone.test.' + k, '/home/kloxo/ssl/apit5.test.' + k)
    sql("insert into sslcert (nname, parent_clname, certname, add_type, parent_domain, syncserver) values ('apit5.test', 'web-apit5.test', 'apit5.test', 'link', 'apitone.test', 'localhost')")
    r = api(full, 'GET', T)
    ok('a linked certificate is shown', r[1]['data']['certificate']['type'] == 'linked', r)
    ok('  and not replaced without force', err(api(full, 'POST', T)) == (409, 'has_certificate'))
    r = api(full, 'POST', T, {'force': True})
    r = done(T)
    ok('  replaced with force, the other domain keeps its own', r['request']['state'] == 'issued' and r['certificate']['names'] == ['apit5.test']
       and disk('apitone.test') == first and not os.path.islink('/home/kloxo/ssl/apit5.test.key'), r)
    ok('deleted', api(full, 'DELETE', S)[0] == 204 and api(full, 'GET', S)[1]['data'] == {'certificate': None, 'wildcard': None, 'request': None}
       and not glob.glob('/home/kloxo/ssl/apitone.test.*') and not os.path.exists(ACME + '/apitone.test'))
    t = token('test noscope', '--permissions=domains:read')
    ok('permission needed', err(api(t, 'POST', S)) == (403, 'missing_permission') and err(api(t, 'PATCH', S[:-4], {'php': 'default'})) == (403, 'missing_permission')
       and api(t, 'GET', S)[0] == 200)
finally:
    for f in own:
        open(f, 'w').write(saved[f])
    srv.terminate()
    shutil.rmtree('/root/acmetest', ignore_errors=True)
    for f in glob.glob(ACME + '/ca/127.0.0.1*') + ([] if hadca else [ACME + '/ca']):
        shutil.rmtree(f, ignore_errors=True)
api(full, 'DELETE', '/accounts/apitone/domains/apit5.test')
ok('its certificate is deleted with the domain', not glob.glob('/home/kloxo/ssl/apit5.test.*') and not os.path.exists(ACME + '/apit5.test')
   and sql("select count(*) from sslcert where nname like 'apit%'") == '0')
unlock()

print('- login link')
r = api(full, 'POST', '/accounts/apitone/login')
link = r[1].get('data', {}).get('url', '')
ok('made', r[0] == 201 and link.startswith(URL + '/api/login.php?code='), r)
s, t, h = http('GET', link)
ck = '; '.join(c.split(';')[0] for c in h.get_all('Set-Cookie') or [])
s2, t2, h2 = http('GET', URL + '/display.php?frm_action=show', None, {'Cookie': ck})
ok('logs in as the client', 'clientname=apitone' in ck and s2 == 200 and 'apitone' in t2, (s, h.get('Location'), ck, s2, t2[:200]))
s, t, h = http('GET', link)
ok('works only once', 'login_error' in t + str(h.get('Location')) and not any('session-id' in c for c in h.get_all('Set-Cookie') or []), (s, t[:200]))
unlock()

print('- reseller')
ok('created', api(full, 'POST', '/accounts', dict(new, username='apitres', type='reseller', domain='apitres.test'))[0] == 201)
res = token('test reseller', '--account=apitres')
ok('sees no account of others', api(res, 'GET', '/accounts')[1].get('data') == [], api(res, 'GET', '/accounts'))
for m, p, b in (('GET', '', None), ('PATCH', '', {'password': 'Api-Test-2028'}), ('DELETE', '', None), ('POST', '/suspend', None), ('POST', '/login', None), ('GET', '/domains', None),
                ('PATCH', '/domains/apitone.test', {'php': 'default'}), ('POST', '/domains/apitone.test/ssl', None), ('DELETE', '/domains/apitone.test/ssl', None)):
    ok('not an account of others: %s %s' % (m, p), err(api(res, m, '/accounts/apitone' + p, b)) == (404, 'account_not_found'))
ok('not its own account', err(api(res, 'PATCH', '/accounts/apitres', {'plan': two['id']})) == (404, 'account_not_found'))
o = old('apitres', res, action='update', **{'class': 'client', 'name': 'apitres', 'subaction': 'limit', 'v_priv_s_client_num': '9999'})
ok('not its own limits through the old API', o['return'] == 'error', o)
ok('no token for a customer', not cli('create', '--name=x', '--account=apitone').startswith('kn_'))
sql("update client set parent_clname='client-apitres' where nname='apitone'")
ok('sees its own account', [a['username'] for a in api(res, 'GET', '/accounts')[1]['data']] == ['apitone'])
ok('deleting a reseller with accounts', err(api(full, 'DELETE', '/accounts/apitres')) == (409, 'has_accounts'))
sql("update client set parent_clname='client-admin' where nname='apitone'")
api(full, 'POST', '/accounts/apitres/suspend')
ok('token of a suspended reseller', err(api(res, 'GET', '/ping')) == (403, 'account_disabled'))
ok('deleted, with its token', api(full, 'DELETE', '/accounts/apitres')[0] == 204 and err(api(res, 'GET', '/ping')) == (401, 'invalid_token'))
unlock()

print('- old API, token as password')
ok('list of plans', old('admin', full, action='simplelist', resource='resourceplan')['result'] == {p['id']: p['name'] for p in plans})
c = {'class': 'client', 'name': 'apitold'}
o = old('admin', full, action='add', v_type='customer', v_password='Api-Test-2026', v_plan_name=one['id'], v_contactemail='a@apit.test',
        v_send_welcome_f='off', v_domain_name='apitold.test', v_dnstemplate_name=api(full, 'GET', '/dns-templates')[1]['data'][0], **c)
ok('add', o == {'message': '__success_add_successful_on_client_apitold', 'return': 'success'}, o)
for sub, v in (('disable', {}), ('enable', {}), ('change_plan', {'v_resourceplan_name': two['id']}), ('password', {'v_password': 'Api-Test-2029(+)'})):
    o = old('admin', full, action='update', subaction=sub, **dict(c, **v))
    ok(sub, o['return'] == 'success', o)
o = old('admin', full, action='getproperty', v_status='', v_password='', v_realpass='', **c)
ok('properties, without passwords', o.get('result') == {'v-status': 'on'}, o)
ok('not another class', 'missing_permission' in old('admin', full, action='update', subaction='x', **{'class': 'pserver', 'name': 'localhost'})['message'])
ok('not another account name', old('apitone', full, action='simplelist', resource='client')['return'] == 'error')
ok('delete', old('admin', full, action='delete', **c)['return'] == 'success' and sql("select count(*) from client where nname='apitold'") == '0')

print('- old API, never with a password')
settings = K + '/etc/conf/api/settings.json'
use = '__error_use_an_api_token_as_password'
for text in (None, '{"legacy":"password"}', '{"legacy":"token"}'):
    if text is None:
        os.path.exists(settings) and os.unlink(settings)
    else:
        open(settings, 'w').write(text)
    o = [old('admin', p, action='simplelist', resource='client')['message'] for p in (PASS, 'wrong1', '')]
    ok('passwords refused, right or wrong; settings: %s' % text, o == [use] * 3, o)
    ok('  a token works', old('admin', full, action='simplelist', resource='client')['return'] == 'success')
ok('refused through every address of the old API', all(use in http('POST', URL + p, urllib.parse.urlencode({'login-class': c, 'login-name': 'admin',
   'login-password': PASS, 'output-type': 'json', 'action': 'simplelist', 'resource': 'client'}).encode())[1]
   for p in ('/webcommand.php', '/bin/webcommand.php', '/lbin/webcommand.php', '/api/index.php') for c in ('client', 'auxiliary')))
ok('password mode cannot be set', 'password' not in cli('legacy', 'password') and json.load(open(settings))['legacy'] == 'token')
for u in ('/webcommand.php', '/api/'):
    http('GET', URL + u, None, {'User-Agent': 'opened-only'})
    l = json.loads(open('/usr/local/lxlabs/kloxo/log/api.log').read().splitlines()[-1])
    ok('%s only opened: the log says so, and by what' % u, l['agent'] == 'opened-only' and l['error'].startswith('empty request'), l)
ok('unknown class', old('admin', full, action='add', **{'class': 'domain', 'name': 'x.test', 'parent-class': 'Exception', 'parent-name': 'x'})['message'] == '__error_unknown_class')
cli('legacy', 'off')
ok('refused when off', old('admin', full, action='simplelist', resource='client')['message'] == '__error_old_api_is_disabled')
cli('legacy', 'token')
unlock()
for i in range(10):
    old('admin', 'kn_%012x_%048x' % (i, i), action='simplelist', resource='client')
ok('10 wrong tokens: locked', old('admin', full, action='simplelist', resource='client')['message'] == '__error_too_many_attempts')
ok('  the new API too', err(api(full, 'GET', '/ping')) == (429, 'too_many_attempts'))
unlock()

print('- the end')
os.makedirs('/var/lib/kloxo-ssl', exist_ok=True)
open('/var/lib/kloxo-ssl/apitone.test.json', 'w').write('{}')
ok('account deleted', api(full, 'DELETE', '/accounts/apitone')[0] == 204 and not os.path.exists('/home/apitone')
   and sql("select count(*) from domain where nname like 'apit%'") == '0')
ok('  with the state of its certificate requests', not glob.glob('/var/lib/kloxo-ssl/apit*'), glob.glob('/var/lib/kloxo-ssl/apit*'))
cli('legacy', mode)
for i in made:
    cli('revoke', i)
logs = ''.join(open(f, errors='replace').read() for f in glob.glob(K + '/log/api.log*') + [K + '/log/web_command', K + '/log/nginx-access.log'] if os.path.exists(f))
ok('no token, password or link code in the logs', not [x for x in (full, 'Api-Test-20', link[-48:], 'wrong1') if x in logs])
print('\n%s' % ('ALL OK' if not bad else '%d FAILED' % bad))
sys.exit(bool(bad))
