#!/usr/bin/env python3
# KloxoNext - Domain > Blocked IPs and Protected Directories, set by a client and asked over HTTP and HTTPS.
# Run inside a test container (makes and deletes the account guardone), with any web server:
#   docker cp tests/webguardtest.py kn-e2e:/root/ && docker exec kn-e2e python3 /root/webguardtest.py
import base64, glob, html, http.cookiejar, json, os, re, shutil, socket, ssl, subprocess, time, urllib.error, urllib.parse, urllib.request
IP = subprocess.check_output(['hostname', '-I'], text=True).split()[0]
URL = 'https://%s:7777' % IP
CTX = ssl._create_unverified_context()
USER, DOM = 'guardone', 'guardone.test'
def sh(*a):
    r = subprocess.run(list(a), capture_output=True, text=True); return r.returncode, (r.stdout + r.stderr).strip()
def sql(q): return subprocess.check_output(['mysql', '-N', '-B', '-e', q, 'kloxo'], text=True).strip()
def api(tok, method, path, body=None):
    q = urllib.request.Request(URL + '/api/v1' + path, method=method, data=json.dumps(body).encode() if body is not None else None,
        headers={'Authorization': 'Bearer ' + tok, 'Content-Type': 'application/json'})
    try: r = urllib.request.urlopen(q, context=CTX, timeout=90)
    except urllib.error.HTTPError as e: r = e
    t = r.read().decode(); return r.status, json.loads(t) if t.strip() else {}
class Client:
    def __init__(self, link):
        self.o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=CTX), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.o.addheaders = [('User-Agent', 'Mozilla/5.0'), ('Referer', URL + '/')]
        self.get(link)
    def get(self, u, data=None):
        r = self.o.open(urllib.parse.urljoin(URL, u), data=urllib.parse.urlencode(data).encode() if data else None, timeout=120)
        return r.geturl(), r.read().decode('utf-8', 'replace')
    def send(self, objs, first, extra):
        """the page 'first' for its token, then the form"""
        o = {}
        for i, (c, n) in enumerate(objs):
            o['frm_o_o[%d][class]' % i] = c
            if n: o['frm_o_o[%d][nname]' % i] = n
        t = self.get('/display.php?' + urllib.parse.urlencode(dict(o, **first)))[1]
        u, t = self.get('/display.php', dict(o, frm_token=re.findall(r"name=['\"]frm_token['\"] value=['\"](\w+)", t)[-1], frm_change='update', **extra))
        m = re.search(r'frm_emessage=([^&]*)(?:.*?frm_m_emessage_data=([^&]*))?', u)
        return ' | '.join(urllib.parse.unquote_plus(x or '') for x in m.groups()) if m else ''
WEB = [('domain', DOM), ('web', None)]
def block(c, text): return c.send(WEB, {'frm_action': 'updateform', 'frm_subaction': 'blockip'}, {'frm_web_c_text_blockip': text, 'frm_action': 'update', 'frm_subaction': 'blockip'})
def protect(c, path, name): return c.send(WEB, {'frm_action': 'addform', 'frm_o_cname': 'dirprotect'}, {'frm_dirprotect_c_path': path, 'frm_dirprotect_c_authname': name, 'frm_action': 'add', 'frm_o_cname': 'dirprotect'})
def user(c, path, name, pw):
    return c.send(WEB + [('dirprotect', 'web-%s___%s' % (DOM, path))], {'frm_action': 'addform', 'frm_o_cname': 'diruser_a'},
        {'frm_diruser_a_c_nname': name, 'frm_diruser_a_c_param': pw, 'frm_action': 'add', 'frm_o_cname': 'diruser_a'})
def fetch(path, auth=None, to=IP, tls=False):
    s = socket.create_connection((to, 443 if tls else 80), 20)
    if tls: s = CTX.wrap_socket(s, server_hostname=DOM)
    h = 'Authorization: Basic %s\r\n' % base64.b64encode(auth.encode()).decode() if auth else ''
    s.sendall(('GET %s HTTP/1.0\r\nHost: %s\r\n%s\r\n' % (path, DOM, h)).encode()); b = b''
    while True:
        try: x = s.recv(65536)
        except ssl.SSLError: x = b''
        if not x: break
        b += x
    b = b.decode('utf-8', 'replace')
    return int(b.split()[1]) if b.startswith('HTTP') else 0, b
APACHE = ['httpd', '-t'] if shutil.which('httpd') else ['apache2', '-d', '/etc/httpd', '-f', '/etc/httpd/conf/httpd.conf', '-C', 'PidFile /run/httpd/httpd.pid', '-t']
def good():
    r = [sh('nginx', '-t')] + ([sh(*APACHE)] if shutil.which(APACHE[0]) else [])
    return [x for x in r if x[0]]
def conf(): return ''.join(open(f, errors='replace').read() for f in glob.glob('/opt/configs/*/conf/*/%s.conf' % DOM))
def wait(cond, n=25):
    for _ in range(n):
        try:
            if cond(): return True
        except OSError: pass
        time.sleep(1)
    return False
bad = 0
def ok(name, cond, info=''):
    global bad
    bad += not cond
    print('  %-74s %s' % (name, 'OK' if cond else 'FAILED: %s' % (info,)))


tok = sh('sh', '/script/kn-api', 'create', '--name=test webguard')[1]
try:
    if api(tok, 'GET', '/accounts/' + USER)[0] != 200:
        plan = api(tok, 'GET', '/plans')[1]['data'][0]['name']
        r = api(tok, 'POST', '/accounts', {'username': USER, 'password': 'Wg-Test-2026', 'plan': plan, 'email': 'a@' + DOM, 'domain': DOM})
        ok('account made', r[0] == 201, r)
    root = '/home/%s/%s' % (USER, DOM)
    for f, t in (('t.txt', 'open'), ('t.php', '<?php echo "ph"."p";'), ('sec/s.txt', 'secret'), ('sec/s.php', '<?php echo "sec"."ret";'), ('sec/index.php', '<?php echo "sec"."ret";'),
                 ('sec/in/s.txt', 'secret'), ('second/s.txt', 'open'), ('my dir/\u0103.txt', 'secret'), ('sec/in/s.png', 'secret')):
        os.makedirs(os.path.dirname(root + '/' + f), exist_ok=True); open(root + '/' + f, 'w').write(t)
    sh('chown', '-R', '%s:%s' % (USER, USER), root + '/sec', root + '/second', root + '/my dir', root + '/t.txt', root + '/t.php')
    c = Client(api(tok, 'POST', '/accounts/%s/login' % USER)[1]['data']['url'])
    ok('the site answers', wait(lambda: fetch('/t.txt')[1].endswith('open') and fetch('/t.php')[1].endswith('php')), fetch('/t.php'))

    print('- protected directories')
    ok('a folder', protect(c, '/sec', 'Members only (1)') == '')
    ok('a user', user(c, 'sec', 'ana', 'Parola-1') == '')
    ok('a folder with a space', protect(c, '/my dir', '') == '')
    ok('  and its user', user(c, 'my dir', 'dan', 'Parola-2') == '')
    ok('nginx -t, httpd -t', not good(), good())
    ok('nobody gets in without a password', wait(lambda: fetch('/sec/s.txt')[0] == 401), fetch('/sec/s.txt'))
    time.sleep(3)
    for tls in (False, True):
        for p in ('/sec/s.txt', '/sec/s.php', '/sec/', '/sec/index.php', '/sec/in/s.txt', '/sec/in/s.png', '/s%65c/s.txt', '//sec/s.php', '/./sec/s.txt', '/x/../sec/s.txt', '/sec/s.php/more', '/sec/nothing', '/my%20dir/%C4%83.txt'):
            r = fetch(p, tls=tls)
            ok('%s %s: 401' % ('https' if tls else 'http ', p), r[0] == 401 and 'secret' not in r[1], r)
    ok('the name is shown', 'realm="Members only (1)"' in fetch('/sec/s.txt')[1], fetch('/sec/s.txt')[1][:400])
    for p in ('/sec/s.txt', '/sec/s.php', '/sec/', '/sec/in/s.txt'):
        ok('%s with the password' % p, fetch(p, 'ana:Parola-1')[1].endswith('secret'), fetch(p, 'ana:Parola-1'))
        ok('  not after it, without', fetch(p)[0] == 401, fetch(p))
    ok('a wrong password', fetch('/sec/s.txt', 'ana:x')[0] == 401 and fetch('/sec/s.txt', 'dan:Parola-2')[0] == 401)
    ok('the other folder has its own', fetch('/my%20dir/%C4%83.txt', 'dan:Parola-2')[1].endswith('secret') and fetch('/my%20dir/%C4%83.txt', 'ana:Parola-1')[0] == 401)
    ok('the rest is open', all(fetch(p)[0] == 200 for p in ('/t.txt', '/t.php', '/second/s.txt')))
    for p, n in (('/a"b', ''), ("/a'; }", ''), ('/a\\x', ''), ('/ok', 'x"; }'), ('/ok', '$document_root'), ('/ok', 'a\nb')):
        e = protect(c, p, n)
        ok('refused: %r %r' % (p, n), ('directory' in e or 'visitors' in e) and sql("select count(*) from dirprotect where nname like '%%%s%%'" % DOM) == '2', e or sql("select nname, authname from dirprotect where nname like '%%%s%%'" % DOM))
    # already in the database
    sql("update dirprotect set authname='x\"; } evil' where nname='web-%s___sec'" % DOM)
    sh('sh', '/script/fixweb', '--domain=' + DOM)
    ok('a hostile name in the database is not written', 'evil' not in conf() and 'Restricted' in conf() and not good(), good())

    print('- the whole site')
    ok('protected', protect(c, '/', 'All') == '' and user(c, '', 'eva', 'Parola-3') == '')
    ok('  asks everywhere', wait(lambda: fetch('/t.txt')[0] == 401) and fetch('/t.php')[0] == 401 and fetch('/')[0] == 401, fetch('/t.php'))
    ok('  the password opens it', fetch('/t.php', 'eva:Parola-3')[1].endswith('php'), fetch('/t.php', 'eva:Parola-3'))
    ok('  the folder keeps its own', fetch('/sec/s.txt', 'ana:Parola-1')[1].endswith('secret') and fetch('/sec/s.txt', 'eva:Parola-3')[0] == 401)
    os.makedirs('/var/run/letsencrypt/.well-known/acme-challenge', exist_ok=True); open('/var/run/letsencrypt/.well-known/acme-challenge/kn-guard', 'w').write('acme')
    ok("  Let's Encrypt gets in", fetch('/.well-known/acme-challenge/kn-guard')[1].endswith('acme'), fetch('/.well-known/acme-challenge/kn-guard'))
    os.unlink('/var/run/letsencrypt/.well-known/acme-challenge/kn-guard')

    print('- blocked addresses')
    sql("delete from dirprotect where nname like 'web-%s___%%'" % DOM); sh('sh', '/script/fixweb', '--domain=' + DOM)
    ok('the protection is removed', wait(lambda: fetch('/t.txt')[0] == 200 and fetch('/t.php')[0] == 200 and fetch('/sec/s.php')[0] == 200 and fetch('/sec/in/s.png')[0] == 200))
    for f in ('.htaccess', 'sec/.htpasswd'): open('%s/%s' % (root, f), 'w').write('# kn-secret\n')
    for f in ('/.htaccess', '/sec/.htpasswd', '/%2ehtaccess', '/sec//.htpasswd'):
        ok('  %s is refused' % f, all(fetch(f, tls=t)[0] in (401, 403, 404) and 'kn-secret' not in fetch(f, tls=t)[1] for t in (False, True)), fetch(f))
    for f in ('.htaccess', 'sec/.htpasswd'): os.unlink('%s/%s' % (root, f))
    net = IP.rsplit('.', 1)[0]
    for text, me in ((IP, True), (net + '.*', True), ('.'.join(IP.split('.')[:2]) + '.*.*', True), (IP.split('.')[0] + '.*.*.*', True), (IP + '/20', True),
                     ('198.51.100.7\n%s\n2001:db8::/32' % IP, True), ('198.51.100.7', False), ('203.0.113.*', False)):
        e = block(c, text)
        ok('%r saved' % text, e == '' and not good(), (e, good()))
        ok('  %s' % ('refused' if me else 'let in'), wait(lambda: all((fetch(p, tls=t)[0] == 403) == me for p in ('/t.txt', '/t.php', '/', '/sec/s.php') for t in (False, True))), fetch('/t.php'))
        ok('  the others are let in', fetch('/t.txt', to='127.0.0.1')[1].endswith('open') and fetch('/t.php', to='127.0.0.1')[1].endswith('php'), fetch('/t.txt', to='127.0.0.1'))
    before = sql("select text_blockip from web where nname='%s'" % DOM)
    for v in ('1.2.3.4; }', '300.1.1.1', '1.2.3', '1.2.*', '1.2.3.4/33', '1.2.3.4/x', 'all', '::/129', '*.*.*.*', '1.2.3.4 { evil', '$remote_addr'):
        e = block(c, v)
        ok('refused: %r' % v, 'Not an IP address' in e and sql("select text_blockip from web where nname='%s'" % DOM) == before, e)
    sql("update web set text_blockip='1.2.3.4; } location /evil { alias /etc/; }' where nname='%s'" % DOM); sh('sh', '/script/fixweb', '--domain=' + DOM)
    ok('hostile text in the database is not written', 'evil' not in conf() and '1.2.3.4' in conf() and not good(), good())
    ok('removed', block(c, '') == '' and '1.2.3.4' not in conf())
finally:
    api(tok, 'DELETE', '/accounts/%s?recursive=1' % USER)
    sh('sh', '/script/kn-api', 'revoke', tok.split('_')[1])
print('ALL OK' if not bad else '%d FAILED' % bad)
raise SystemExit(bool(bad))
