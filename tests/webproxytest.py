#!/usr/bin/env python3
# KloxoNext - a web server in front of Apache (lighttpdproxy, nginxproxy): what goes to Apache and what does not.
# Run inside a test container that has such a web driver (makes and deletes the account proxone):
#   docker cp tests/webproxytest.py kn-a10:/root/ && docker exec kn-a10 python3 /root/webproxytest.py
import html, http.cookiejar, json, os, re, socket, ssl, subprocess, time, urllib.error, urllib.parse, urllib.request
IP = subprocess.check_output(['hostname', '-I'], text=True).split()[0]
URL = 'https://%s:7777' % IP
CTX = ssl._create_unverified_context()
USER, DOM = 'proxone', 'proxone.test'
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
    def choose(self, what):
        """Domain > Web Features, 'front-end' or 'back-end'; the other fields as they are"""
        o = {'frm_o_o[0][class]': 'domain', 'frm_o_o[0][nname]': DOM, 'frm_o_o[1][class]': 'web'}
        t = self.get('/display.php?' + urllib.parse.urlencode(dict(o, frm_action='updateform', frm_subaction='webfeatures')))[1]
        d = {k: html.unescape(re.search(r'name="frm_web_c_%s"[^>]*>(.*?)</textarea>' % k, t, re.S).group(1)).strip().replace('\n', '\r\n') for k in ('general_header', 'https_header')}
        d.update({k: html.unescape(re.search(r'name="frm_web_c_%s" value="([^"]*)"' % k, t).group(1)) for k in ('static_files_expire', 'time_out', 'microcache_time')})
        d.update(web_selected=what, php_selected='--PHP Used--')
        u = self.get('/display.php', dict(o, frm_token=re.findall(r"name='frm_token' value='(\w+)'", t)[-1], frm_web_c_disable_pagespeed_aaa_checkname='off',
            frm_action='update', frm_subaction='webfeatures', frm_change='update', **{'frm_web_c_' + k: v for k, v in d.items()}))[0]
        m = re.search(r'frm_emessage=([^&]*)', u)
        return urllib.parse.unquote_plus(m.group(1)) if m else ''
def fetch(path, tls=False, host=DOM, method='GET', body='', **head):
    """(status, headers as text, body)"""
    s = socket.create_connection((IP, 443 if tls else 80), 20)
    if tls: s = CTX.wrap_socket(s, server_hostname=host)
    if body: head['Content_Length'] = len(body)
    h = ''.join('%s: %s\r\n' % (k.replace('_', '-'), v) for k, v in head.items())
    s.sendall(('%s %s HTTP/1.0\r\nHost: %s\r\n%s\r\n%s' % (method, path, host, h, body)).encode()); b = b''
    while True:
        try: x = s.recv(65536)
        except ssl.SSLError: x = b''
        if not x: break
        b += x
    h, _, t = b.decode('utf-8', 'replace').partition('\r\n\r\n')
    return int(h.split()[1]) if h.startswith('HTTP') else 0, h, t
def info(tls=False, path='/info.php', **k):
    try: return json.loads(fetch(path, tls, **k)[2])
    except ValueError: return {}
def wait(cond, n=100):
    for _ in range(n):
        try:
            if cond(): return True
        except OSError: pass
        time.sleep(0.25)
    return False
def values(h, name): return re.findall(r'(?im)^%s:\s*(.*?)\r?$' % re.escape(name), h)
bad = 0
def ok(name, cond, info=''):
    global bad
    bad += not cond
    print('  %-74s %s' % (name, 'OK' if cond else 'FAILED: %s' % (info,)), flush=True)

FILES = {
    'info.php': '<?php header("Content-Type: application/json"); echo json_encode(array_intersect_key($_SERVER, array_flip(array("REMOTE_ADDR", "HTTPS", "SERVER_SOFTWARE", "REQUEST_URI", "QUERY_STRING", "HTTP_HOST", "HTTP_X_FORWARDED_PROTO", "CONTENT_LENGTH", "HTTP_AUTHORIZATION", "HTTP_PROXY"))) + array("post" => strlen(file_get_contents("php://input")), "user" => posix_getpwuid(posix_geteuid())["name"]));',
    'frame.php': '<?php header("X-Frame-Options: DENY"); echo "frame";', 'where.php': '<?php echo empty($_SERVER["HTTPS"]) ? "http" : "https", $_SERVER["HTTP_HOST"];',
    'index.php': '<?php echo "front:" . $_SERVER["REQUEST_URI"];',
    'plain.txt': 'plain', 'pic.png': 'png', 'own.php': '<?php http_response_code(404); echo "own page";',
    'deny/x.txt': 'denied', 'deny/.htaccess': 'Require all denied\n',
    'https/x.txt': 'at https', 'https/.htaccess': 'RewriteEngine On\nRewriteCond %{HTTP:X-Forwarded-Proto} !https\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=302,L]\n',
    'sub/index.php': '<?php echo "in the folder";', 'my dir/a b.txt': 'spaces',
    '.htaccess': 'RewriteEngine On\nRewriteRule ^old$ /plain.txt [R=302,L]\nRewriteRule ^other$ http://other.example/x [R=302,L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule ^nice/(.*)$ /info.php?p=$1 [L,QSA]\nHeader set X-Ht "yes"\n',
}
tok = sh('sh', '/script/kn-api', 'create', '--name=test webproxy')[1]
try:
    driver = re.search(r's:3:"web";s:\d+:"(\w+)"', open('/usr/local/lxlabs/kloxo/etc/slavedb/driver').read()).group(1)
    print('- web driver: ' + driver)
    ok('there is Apache behind it', driver.endswith('proxy'))
    if api(tok, 'GET', '/accounts/' + USER)[0] != 200:
        plan = api(tok, 'GET', '/plans')[1]['data'][0]['name']
        r = api(tok, 'POST', '/accounts', {'username': USER, 'password': 'Px-Test-2026', 'plan': plan, 'email': 'a@' + DOM, 'domain': DOM})
        ok('account made', r[0] == 201, r)
    root = '/home/%s/%s' % (USER, DOM)
    for f, t in FILES.items():
        os.makedirs(os.path.dirname(root + '/' + f), exist_ok=True); open(root + '/' + f, 'w').write(t)
    sh('chown', '-R', '%s:%s' % (USER, USER), root)
    # a parked domain, one that leads to the site and one that leads to a folder of it
    for n, kind, to in (('proxpark.test', 'parked', ''), ('proxred.test', 'redirect', ''), ('proxdir.test', 'redirect', 'sub')):
        sql("replace into addondomain (nname, parent_clname, ttype, destinationdir, mail_flag) values ('%s', 'domain-%s', '%s', '%s', 'on')" % (n, DOM, kind, to))
    sh('sh', '/script/fixweb', '--domain=' + DOM)
    c = Client(api(tok, 'POST', '/accounts/%s/login' % USER)[1]['data']['url'])

    for what in ('back-end', 'front-end', 'back-end'):
        back = what == 'back-end'
        print('- ' + what)
        e = c.choose(what)
        ok('chosen in Web Features', e == '' and sql("select web_selected from web where nname='%s'" % DOM) == what, e)
        ok('PHP answers through the right server', wait(lambda: ('Apache' in info().get('SERVER_SOFTWARE', '')) == back and info().get('SERVER_SOFTWARE')), info())
        for tls in (False, True):
            t = 'https ' if tls else 'http  '
            i = info(tls)
            ok(t + 'PHP: server, user, address of the visitor', ('Apache' in i.get('SERVER_SOFTWARE', '')) == back and i.get('user') == USER and i.get('REMOTE_ADDR') == IP, i)
            ok(t + 'PHP knows whether it is https', (i.get('HTTPS', '') not in ('', 'off')) == tls, i)
            i = info(tls, X_Forwarded_For='1.2.3.4', X_Real_IP='1.2.3.4', X_Forwarded_Proto='http' if tls else 'https', Proxy='http://evil/')
            ok(t + 'a visitor cannot invent address, https or proxy', not i or (i.get('REMOTE_ADDR') == IP and (i.get('HTTPS', '') not in ('', 'off')) == tls and 'HTTP_PROXY' not in i), i)
            i = info(tls, '/info.php/more?x=1&y=%20', Authorization='Basic YTpi')
            ok(t + 'address and query arrive (front-end: Authorization too)', i.get('REQUEST_URI') == '/info.php/more?x=1&y=%20' and (back or i.get('HTTP_AUTHORIZATION') == 'Basic YTpi') and i.get('HTTP_HOST') == DOM, i)
            ok(t + 'POST of 3 MB', info(tls, method='POST', body='x' * 3000000).get('post') == 3000000)
            ok(t + 'files', fetch('/plain.txt', tls)[2] == 'plain' and fetch('/my%20dir/a%20b.txt', tls)[2] == 'spaces' and fetch('/sub/', tls)[2] == 'in the folder', fetch('/my%20dir/a%20b.txt', tls))
            r = fetch('/plain.txt', tls)
            ok(t + '.htaccess is %s' % ('used' if back else 'not used'), bool(values(r[1], 'X-Ht')) == back, r)
            if back:
                r = fetch('/old', tls)
                ok(t + '  redirect', r[0] == 302 and values(r[1], 'Location') == ['http%s://%s/plain.txt' % ('s' if tls else '', DOM)], r)
                r = fetch('/other', tls)
                ok(t + '  redirect to another site is not changed', values(r[1], 'Location') == ['http://other.example/x'], r)
                ok(t + '  rewrite', info(tls, '/nice/abc?z=1').get('QUERY_STRING') == 'p=abc&z=1', fetch('/nice/abc?z=1', tls))
                ok(t + '  Require all denied', fetch('/deny/x.txt', tls)[0] == 403, fetch('/deny/x.txt', tls))
                r = fetch('/https/x.txt', tls)
                ok(t + '  X-Forwarded-Proto leads to https, once', (r[0] == 200 and r[2] == 'at https') if tls else (r[0] == 302 and values(r[1], 'Location') == ['https://%s/https/x.txt' % DOM]), r)
                ok(t + '  the page of the site for an error', fetch('/own.php', tls)[0] == 404, fetch('/own.php', tls))
            ok(t + '.htaccess cannot be read', 'Rewrite' not in fetch('/.htaccess', tls)[2], fetch('/.htaccess', tls))
            r = fetch('/nothing.txt', tls)
            ok(t + 'a file that does not exist', r[0] == 404 or r[2].startswith('front:'), r)
            for p in ('/info.php', '/pic.png'):
                h = fetch(p, tls)[1]
                ok(t + '%s: each header once' % p, all(len(values(h, n)) == 1 and ',' not in values(h, n)[0] for n in ('X-Frame-Options', 'Access-Control-Allow-Origin', 'X-Content-Type-Options')), h)
            ok(t + 'Strict-Transport-Security only with https', len(values(fetch('/info.php', tls)[1], 'Strict-Transport-Security')) == int(tls), fetch('/info.php', tls)[1])
            for h, mark in (('cp', 'cp'), ('webmail', 'webmail'), ('mail', 'webmail')):
                r = fetch('/', tls, h + '.' + DOM)
                ok(t + h + ' host', r[0] == 200 and '<html' in r[2].lower() and '<?php' not in r[2], (r[0], r[2][:200]))
            r = [fetch(p, tls, 'webmail.' + DOM) for p in ('/roundcube/', '/snappymail/')]
            ok(t + '  Roundcube and SnappyMail', all(x[0] == 200 and len(x[2]) > 1000 and '<?php' not in x[2] for x in r), [(x[0], x[2][:100]) for x in r])
        r = [fetch('/where.php', t, h)[2] for t, h in ((False, DOM), (True, DOM), (False, 'proxpark.test'), (True, 'proxpark.test'), (False, DOM))]
        ok('a page is not given to another address by a cache', r == ['http' + DOM, 'https' + DOM, 'httpproxpark.test', 'httpsproxpark.test', 'http' + DOM], r)
        h = fetch('/info.php', method='POST', body='a=1')[1]
        ok('POST has the headers too', len(values(h, 'X-Frame-Options')) == 1, h)
        if driver.startswith('nginx') and not back:
            h = fetch('/frame.php')[1]
            ok('a header of the site itself wins', values(h, 'X-Frame-Options') == ['DENY'], h)
        r = fetch('/', host='proxpark.test')
        ok('parked domain', r[0] == 200 and r[2] == 'front:/', r)
        r = fetch('/', host='proxred.test')
        ok('domain that leads to the site', r[0] in (301, 302) and DOM in values(r[1], 'Location')[0], r)
        r = fetch('/', host='proxdir.test')
        ok('domain that leads to a folder', r[2] == 'in the folder' or (back and r[0] in (301, 302) and DOM in values(r[1], 'Location')[0]), r)
        for h in ('proxpark.test', 'proxred.test'):
            r = fetch('/', host='webmail.' + h)
            ok('webmail of ' + h, (r[0] == 200 and '<html' in r[2].lower() and '<?php' not in r[2]) or driver == 'nginxproxy', (r[0], r[2][:200]))
        p = '/var/run/letsencrypt/.well-known/acme-challenge/kn-proxy'
        os.makedirs(os.path.dirname(p), exist_ok=True); open(p, 'w').write('acme')
        ok("files of Let's Encrypt", all(fetch('/.well-known/acme-challenge/kn-proxy', host=h)[2] == 'acme' for h in (DOM, 'webmail.' + DOM, 'cp.' + DOM, 'proxpark.test')), fetch('/.well-known/acme-challenge/kn-proxy'))
        os.unlink(p)

    print('- suspended account, front-end')
    c.choose('front-end')
    ok('suspended', api(tok, 'POST', '/accounts/%s/suspend' % USER)[0] in (200, 204))
    ok('the site is closed', wait(lambda: fetch('/plain.txt')[2] != 'plain'), fetch('/plain.txt'))
    for h in (DOM, 'proxdir.test', 'proxred.test', 'webmail.' + DOM):
        r = [fetch(p, tls, h)[2] for tls in (False, True) for p in ('/etc/passwd', '/nginx.conf', '/plain.txt')]
        ok('  %s: no files of the server or of the site' % h, not any('root:' in x or 'worker_' in x or x == 'plain' for x in r), r)
finally:
    sql("delete from addondomain where parent_clname='domain-%s'" % DOM)
    api(tok, 'DELETE', '/accounts/%s?recursive=1' % USER)
    sh('sh', '/script/kn-api', 'revoke', tok.split('_')[1])
print('ALL OK' if not bad else '%d FAILED' % bad)
raise SystemExit(bool(bad))
