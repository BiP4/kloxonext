#!/usr/bin/env python3
# KloxoNext - API tests, run inside a test container (makes and deletes the accounts apit*):
#   docker cp tests/apitest.py kn-e2e:/root/ && docker exec kn-e2e python3 /root/apitest.py <admin password>
import glob, json, os, re, ssl, subprocess, sys, time, urllib.error, urllib.parse, urllib.request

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
for m, p, b in (('GET', '', None), ('PATCH', '', {'password': 'Api-Test-2028'}), ('DELETE', '', None), ('POST', '/suspend', None), ('POST', '/login', None), ('GET', '/domains', None)):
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
        v_send_welcome_f='off', v_domain_name='apitold.test', v_dnstemplate_name='default.dnst.dnst', **c)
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
ok('account deleted', api(full, 'DELETE', '/accounts/apitone')[0] == 204 and not os.path.exists('/home/apitone')
   and sql("select count(*) from domain where nname like 'apit%'") == '0')
cli('legacy', mode)
for i in made:
    cli('revoke', i)
logs = ''.join(open(f, errors='replace').read() for f in glob.glob(K + '/log/api.log*') + [K + '/log/web_command', K + '/log/nginx-access.log'] if os.path.exists(f))
ok('no token, password or link code in the logs', not [x for x in (full, 'Api-Test-20', link[-48:], 'wrong1') if x in logs])
print('\n%s' % ('ALL OK' if not bad else '%d FAILED' % bad))
sys.exit(bool(bad))
