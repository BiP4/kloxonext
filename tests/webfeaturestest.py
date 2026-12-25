#!/usr/bin/env python3
# KloxoNext - Domain > Web Features used by a client, with normal and hostile values.
# Run inside a test container (makes and deletes the account webfone):
#   docker cp tests/webfeaturestest.py kn-e2e:/root/ && docker exec kn-e2e python3 /root/webfeaturestest.py
import glob, html, http.cookiejar, json, os, re, shutil, socket, ssl, subprocess, time, urllib.error, urllib.parse, urllib.request
IP = subprocess.check_output(['hostname', '-I'], text=True).split()[0]
URL = 'https://%s:7777' % IP
CTX = ssl._create_unverified_context()
USER, DOM = 'webfone', 'webfone.test'
def sh(*a): 
    r = subprocess.run(list(a), capture_output=True, text=True); return r.returncode, (r.stdout + r.stderr).strip()
def cli(*a): return sh('sh', '/script/kn-api', *a)[1]
def sql(q): return subprocess.check_output(['mysql', '-N', '-B', '-e', q, 'kloxo'], text=True).strip()
def api(tok, method, path, body=None):
    q = urllib.request.Request(URL + '/api/v1' + path, method=method, data=json.dumps(body).encode() if body is not None else None,
        headers={'Authorization': 'Bearer ' + tok, 'Content-Type': 'application/json'})
    try: r = urllib.request.urlopen(q, context=CTX, timeout=90)
    except urllib.error.HTTPError as e: r = e
    t = r.read().decode(); return r.status, json.loads(t) if t.strip() else {}
class Client:
    def __init__(self, link):
        self.jar = http.cookiejar.CookieJar()
        self.o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=CTX), urllib.request.HTTPCookieProcessor(self.jar))
        self.o.addheaders = [('User-Agent', 'Mozilla/5.0'), ('Referer', URL + '/')]
        self.get(link)
    def get(self, u, data=None):
        r = self.o.open(urllib.parse.urljoin(URL, u), data=urllib.parse.urlencode(data).encode() if data else None, timeout=120)
        return r.geturl(), r.read().decode('utf-8', 'replace')
FULL = '/home/%s/%s' % (USER, DOM)
FIELDS = 'web_selected php_selected general_header https_header static_files_expire time_out microcache_time microcache_insert_into'.split()
def page(c):
    q = 'frm_o_o[0][class]=domain&frm_o_o[0][nname]=%s&frm_o_o[1][class]=web&frm_action=updateform&frm_subaction=webfeatures' % DOM
    return c.get('/display.php?' + urllib.parse.quote(q, safe='=&'))[1]
def form(t):
    # like a browser, only what the form has: web_selected is there only with a proxy
    d = {k: v for k, v in (('web_selected', 'back-end'), ('php_selected', '--PHP Used--')) if 'frm_web_c_' + k in t}
    for k in ('general_header', 'https_header'):
        d[k] = html.unescape(re.search(r'name="frm_web_c_%s"[^>]*>(.*?)</textarea>' % k, t, re.S).group(1)).strip()
    for k in ('static_files_expire', 'time_out', 'microcache_time', 'microcache_insert_into'):
        d[k] = html.unescape(re.search(r'name="frm_web_c_%s" value="([^"]*)"' % k, t).group(1))
    return d
def save(c, **kw):
    """the form as the browser sends it; returns the error shown or ''"""
    t = page(c); d = form(t)
    if 'web_selected' not in d and kw.get('web_selected') in ('front-end', 'back-end'): del kw['web_selected']   # no proxy here
    d.update(kw)
    p = {'frm_web_c_' + k: v.replace('\r', '').replace('\n', '\r\n') for k, v in d.items() if v is not None}
    p.update({'frm_token': re.findall(r"name='frm_token' value='(\w+)'", t)[-1], 'frm_o_o[0][class]': 'domain', 'frm_o_o[0][nname]': DOM, 'frm_o_o[1][class]': 'web',
              'frm_web_c_disable_pagespeed_aaa_checkname': 'off', 'frm_action': 'update', 'frm_subaction': 'webfeatures', 'frm_change': 'update'})
    u, t = c.get('/display.php', p)
    m = re.search(r'frm_emessage=([^&]*)(?:.*?frm_m_emessage_data=([^&]*))?', u)
    save.page = t
    return ' | '.join(urllib.parse.unquote_plus(x or '') for x in m.groups()) if m else ''
def conf(s, d='domains'): return open('/opt/configs/%s/conf/%s/%s.conf' % (s, d, DOM), errors='replace').read()
def db(f): return sql("select %s from web where nname='%s'" % (f, DOM))
def fetch(path, host=DOM):
    s = socket.create_connection((IP, 80), 20)
    s.sendall(('GET %s HTTP/1.0\r\nHost: %s\r\n\r\n' % (path, host)).encode()); b = b''
    while True:
        x = s.recv(65536)
        if not x: return b.decode('utf-8', 'replace')
        b += x
def login(tok): return Client(api(tok, 'POST', '/accounts/%s/login' % USER)[1]['data']['url'])


bad = 0


def ok(name, cond, info=''):
    global bad
    bad += not cond
    print('  %-70s %s' % (name, 'OK' if cond else 'FAILED: %s' % (info,)))


def fixweb(): return sh('sh', '/script/fixweb', '--domain=' + DOM)
def confs(): return ''.join(open(f, errors='replace').read() for f in glob.glob('/opt/configs/*/conf/*/%s.conf' % DOM))
# Ubuntu: apache2 with the configuration folder of httpd, as in its systemd unit
APACHE = ['httpd', '-t'] if shutil.which('httpd') else ['apache2', '-d', '/etc/httpd', '-f', '/etc/httpd/conf/httpd.conf', '-C', 'PidFile /run/httpd/httpd.pid', '-t']
def good(): return [x for x in (sh('nginx', '-t'), sh(*APACHE)) if x[0]]


def setdb(**kw):
    """as if saved before the checks; hex: no quoting"""
    sql('update web set %s where nname=\'%s\'' % (', '.join('%s=%s' % (k, 'null' if v is None else "convert(0x%s using utf8mb4)" % v.encode().hex() if v else "''") for k, v in kw.items()), DOM))


NONE = dict.fromkeys(FIELDS)
CSP = "default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.example.com; img-src * data:; frame-ancestors 'none'; report-uri /csp?a=1&b=2#x"
HSTS = 'max-age=31536000; includeSubDomains; preload'
DEF = 'X-Content-Type-Options "nosniff"\nX-XSS-Protection "1;mode=block"\nX-Frame-Options "SAMEORIGIN"\nAccess-Control-Allow-Origin "*"'

tok = cli('create', '--name=test webfeatures')
try:
    if api(tok, 'GET', '/accounts/' + USER)[0] != 200:
        plan = api(tok, 'GET', '/plans')[1]['data'][0]['name']
        r = api(tok, 'POST', '/accounts', {'username': USER, 'password': 'Wf-Test-2026', 'plan': plan, 'email': 'a@' + DOM, 'domain': DOM})
        ok('account made', r[0] == 201, r)
    setdb(**NONE)
    fixweb()
    c = login(tok)

    print('- normal values, saved by the client')
    d = form(page(c))
    proxy, hiawatha = 'web_selected' in d, os.path.exists('/opt/configs/hiawatha/conf/domains/%s.conf' % DOM)
    if not (proxy and hiawatha): print('  (proxy: %s, hiawatha: %s: what needs them is not tested)' % (proxy, hiawatha))
    ok('the form has the defaults', d['general_header'] == DEF and d['time_out'] == '300' and d['microcache_insert_into'] == '/index.php', d)
    base = confs()
    ok('defaults saved', save(c) == '' and confs() == base and not good(), good())
    e = save(c, general_header='Content-Security-Policy "%s"\n\nReferrer-Policy strict-origin\n Permissions-Policy   "geolocation=(), camera=(self)" always\nX-Powered-By "me"' % CSP,
             https_header='Strict-Transport-Security "%s"' % HSTS, time_out='600', microcache_time='30', static_files_expire='30', microcache_insert_into='wp/index.php', web_selected='front-end')
    ok('CSP, HSTS and the others saved', e == '', e)
    ok('  as clean lines in the database', db('general_header').split('\\n')[1:3] == ['Referrer-Policy "strict-origin"', 'Permissions-Policy "geolocation=(), camera=(self)"'], db('general_header'))
    n, a, l = conf('nginx'), conf('apache'), conf('lighttpd')
    ok('  in nginx', all(x in n for x in ('add_header Content-Security-Policy "%s";' % CSP, 'add_header Strict-Transport-Security "%s";' % HSTS, 'expires 30d;') + (('proxy_read_timeout 600s;', 'proxy_cache_valid 200 30s;') if proxy else ('fastcgi_read_timeout 600s;',))))
    ok('  in apache', all(x in a for x in ('Header always set Content-Security-Policy "%s"\n' % CSP, 'timeout=600', 'plus 30 days')))
    ok('  in lighttpd', '"Permissions-Policy" => "geolocation=(), camera=(self)"' in l and 'var.timeout = "600"' in l)
    ok('  nginx -t, httpd -t', not good(), good())
    time.sleep(6)
    ok('  the site answers with them', 'Content-Security-Policy: ' + CSP in fetch('/'), fetch('/')[:600])
    ok('a value of 4000 characters', save(c, general_header='Content-Security-Policy "%s"' % ('a' * 4000)) == '' and not good(), good())
    ok('  4001 refused', 'line 1' in save(c, general_header='Content-Security-Policy "%s"' % ('a' * 4001)))
    ok('-1 turns off', save(c, microcache_time='-1', static_files_expire='-1', general_header=DEF) == '' and '# No static files expire' in conf('nginx') and 'proxy_cache_valid 200' not in conf('nginx') and not good(), good())
    e = save(c, time_out='0', microcache_time='0', static_files_expire='0', microcache_insert_into='', general_header='', https_header='', web_selected='back-end')
    ok('0 and blank reset', e == '' and confs() == base and db('time_out') == '300', (e, db('time_out')))

    print('- hostile values, saved by the client')
    before = sql("select md5(concat_ws('|', %s)) from web where nname='%s'" % (', '.join(FIELDS), DOM))
    lines = ['X-A "b"; location /leak/ { alias /etc/; } add_header X-B "c"', 'X-A "b', 'X-A b"', 'X-A', '; }', '}', 'X-A "b\\"', 'X-A "$document_root"', 'X-A "${PATH}"', 'X-A "%{UNIQUE_ID}e"', 'X-A "%q"',
             'X-A "expr=%{file:/etc/passwd}"', 'X-A "Expr=x"', 'X-A " expr=x"', 'X-A ";;; begin"', 'X-A "/// begin x"', 'X-A "### begin"', 'X-A "b" env=X', 'X-A: "b"', 'X-A b;', 'X-A {', 'X-A "\u00e9"', 'X-A "a\tb"', 'X-A " "',
             'X-A ""', '<?php "x"', 'X;Y "b"', "X-A 'a\"b'", '#x "b"', 'X-A "b"\x0b;']
    for k in ('general_header', 'https_header'):
        for v in lines:
            e = save(c, **{k: 'X-Good "1"\n' + v})
            ok('%s: %r' % (k, v), 'line 2' in e, e)
    nums = ['1s; } evil', '300; include /etc/passwd', '-5; x', '1.5', '1e3', '0x10', '99999999999', '\u0661', "1'", '$(id)', 'a']
    for k in ('time_out', 'microcache_time', 'static_files_expire'):
        for v in nums + (['-1', '86401'] if k == 'time_out' else ['3651'] if k == 'static_files_expire' else []):
            e = save(c, **{k: v})
            ok('%s: %r' % (k, v), k in e, e)
    for v in ('/../x.php', '/a/../../x', '/a/..', '/x;id;', '/$(id).php', '/`id`', '/a b', "/a'b", '/a|b', '/a>b', '/.htaccess', '/a/', '/a\nb', '/a&b', '/*', '/' + 'a' * 255):
        e = save(c, microcache_insert_into=v)
        ok('microcache_insert_into: %r' % v[:30], 'microcache_insert_into' in e, e)
    for k, v in (('web_selected', 'x; }'), ('php_selected', 'php84m.sock; }'), ('php_selected', '--PHP Used--;')):
        e = save(c, **{k: v})
        ok('%s: %r' % (k, v), k in e, e)
    ok('nothing was changed', before == sql("select md5(concat_ws('|', %s)) from web where nname='%s'" % (', '.join(FIELDS), DOM)) and confs() == base)

    print('- hostile values already in the database')
    for v in lines:
        setdb(general_header=v, https_header=v)
        fixweb()
        ok('header %r' % v, confs() == base)
    setdb(general_header='X-Keep "1"\r\n' + lines[0] + '\r\nX-Frame-Options SAMEORIGIN always\r', https_header=None)
    fixweb()
    n = conf('nginx')
    ok('only the wrong line is left out', 'add_header X-Keep "1";' in n and 'add_header X-Frame-Options "SAMEORIGIN";' in n and 'leak' not in confs() and not good(), good())
    setdb(**NONE)
    for v in [x for x in nums if x.isascii()]:   # the column has no other digits
        setdb(time_out=v, microcache_time=v, static_files_expire=v)
        fixweb()
        ok('number %r' % v, confs() == base)
    proof = '/usr/local/lxlabs/kloxo/httpdocs/knwf-proof'
    x = FULL + '/x;touch knwf-proof;'
    open(x, 'w').write('x')
    setdb(**dict(NONE, microcache_insert_into='/x;touch knwf-proof;', web_selected='x; }', php_selected='x; }'))
    fixweb()
    ok('a command in the path is not run', confs() == base and not os.path.exists(proof))
    os.unlink(x)

    print('- the file with the microcache line')
    shutil.rmtree('/root/wfdir', ignore_errors=True)
    os.mkdir('/root/wfdir'); open('/root/wfdir/index.php', 'w').write('root\n')
    os.symlink('/root/wfdir', FULL + '/d')
    setdb(**dict(NONE, microcache_insert_into='/d/index.php'))
    fixweb()
    ok('a file of root behind a link is not changed', open('/root/wfdir/index.php').read() == 'root\n', open('/root/wfdir/index.php').read())
    os.unlink(FULL + '/d'); shutil.rmtree('/root/wfdir')
    p = FULL + '/index.php'
    open(p, 'w').write('<?php echo 1;\n'); shutil.chown(p, USER, USER)
    setdb(**NONE)
    fixweb()
    ok('the one of the site is, once', not hiawatha or open(p).read() == '<?php header("X-Hiawatha-Cache: 5"); ?>\n<?php echo 1;\n' and shutil._get_uid(USER) == os.stat(p).st_uid, open(p).read())
    setdb(microcache_time='-1')
    fixweb()
    ok('and not with -1', open(p).read() == '<?php echo 1;\n', open(p).read())
    ok('nginx -t, httpd -t', not good(), good())
finally:
    setdb(**NONE)
    fixweb()
    api(tok, 'DELETE', '/accounts/%s?recursive=1' % USER)
    cli('revoke', tok.split('_')[1])
print('\n%s' % ('ALL OK' if not bad else '%d FAILED' % bad))
raise SystemExit(bool(bad))
