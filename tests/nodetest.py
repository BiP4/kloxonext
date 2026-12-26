#!/usr/bin/env python3
# KloxoNext - Node.js and Composer: the pages of the administrator and of a client, the commands
# of a shell, what an application sees of the server, a suspended and a removed account.
# Run inside a test container with Internet access (makes and deletes the accounts nodeone, nodetwo):
#   docker cp tests/nodetest.py kn-e2e:/root/ && docker exec kn-e2e python3 /root/nodetest.py
import html, http.cookiejar, json, os, re, socket, ssl, subprocess, sys, time, urllib.error, urllib.parse, urllib.request
IP = subprocess.check_output(['hostname', '-I'], text=True).split()[0]
URL = 'https://%s:7777' % IP
CTX = ssl._create_unverified_context()
USER, DOM, OTHER, ODOM = 'nodeone', 'nodeone.test', 'nodetwo', 'nodetwo.test'
HOME = '/home/' + USER
ADMIN = '/display.php?frm_action=show&frm_o_o%5B0%5D%5Bclass%5D=pserver&frm_o_o%5B0%5D%5Bnname%5D=localhost&frm_o_o%5B1%5D%5Bclass%5D=devtools'
bad = 0


def sh(*a, **k):
    r = subprocess.run(list(a), capture_output=True, text=True, stdin=subprocess.DEVNULL, **k)
    return r.returncode, (r.stdout + r.stderr).strip()


def dev(*a): return sh('sh', '/script/kn-dev', *a)[1]
def sql(q): return subprocess.check_output(['mysql', '-N', '-B', '-e', q, 'kloxo'], text=True).strip()


def ok(name, cond, info=''):
    global bad
    bad += not cond
    print('  %-74s %s' % (name, 'OK' if cond else 'FAILED: %s' % (str(info)[-600:],)), flush=True)


def api(tok, method, path, body=None):
    q = urllib.request.Request(URL + '/api/v1' + path, method=method, data=json.dumps(body).encode() if body is not None else None,
                               headers={'Authorization': 'Bearer ' + tok, 'Content-Type': 'application/json'})
    try: r = urllib.request.urlopen(q, context=CTX, timeout=90)
    except urllib.error.HTTPError as e: r = e
    t = r.read().decode()
    return r.status, json.loads(t) if t.strip() else {}


class Panel:
    """a login of the panel, as a browser"""
    def __init__(self, link):
        self.o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=CTX), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.o.addheaders = [('User-Agent', 'Mozilla/5.0'), ('Referer', URL + '/')]
        self.home = self.get(link)

    def get(self, u, data=None):
        r = self.o.open(urllib.parse.urljoin(URL, u), data=urllib.parse.urlencode(data).encode() if data else None, timeout=120)
        return r.read().decode('utf-8', 'replace')

    def page(self, what, q=''): return self.get('/display.php?frm_action=show&frm_o_o%5B0%5D%5Bclass%5D=' + what + q)

    def post(self, what, do, q='', **kw):
        t = self.page(what, q)
        m = re.search(r'name="frm_token" value="(\w+)"', t)
        d = {'frm_token': m.group(1) if m else '', 'kn_av_do': do}
        d.update({'kn_av_' + k: v for k, v in kw.items()})
        self.last = self.get('/display.php?frm_action=show&frm_o_o%5B0%5D%5Bclass%5D=' + what + q, d)
        m = re.search(r'<div class="kn-av-msg( err)?" role="status">(.*?)</div>', self.last, re.S)
        return (not m.group(1), html.unescape(m.group(2))) if m else (False, 'no message: ' + re.sub(r'(?s)<style.*?</style>|<[^>]+>|\s+', ' ', self.last)[-500:])


def web(path, host=DOM, headers=(), method='GET'):
    for i in range(20):
        try:
            s = socket.create_connection((IP, 80), 20)
            break
        except ConnectionRefusedError:   # lighttpd closes its port for a moment when it is reloaded
            if i == 19: raise
            time.sleep(0.25)
    s.settimeout(20)
    s.sendall(('%s %s HTTP/1.1\r\nHost: %s\r\nConnection: close\r\n%s\r\n' % (method, path, host, ''.join(h + '\r\n' for h in headers))).encode())
    b = b''
    try:
        while True:
            x = s.recv(65536)
            if not x: break
            b += x
    except socket.timeout: pass
    return b.decode('utf-8', 'replace')


def until(fn, seconds=50):
    """the web server is reloaded from the queue of the panel"""
    end = time.time() + seconds
    while time.time() < end:
        if fn(): return True
        time.sleep(1)
    return False


def user(cmd, u=USER):
    """a login shell of the account"""
    return sh('runuser', '-u', u, '--', 'env', '-i', 'HOME=/home/' + u, 'PATH=/usr/local/bin:/usr/bin:/bin', 'bash', '-c', '. /etc/profile.d/kloxo-dev.sh; cd ~; ' + cmd)[1]


def jail(cmd):
    return sh('chroot', '--userspec=%s:%s' % (USER, USER), '/home/kloxo/jail/' + USER, '/usr/bin/env', '-i', 'HOME=' + HOME, 'TERM=dumb', '/bin/bash', '-lc', 'cd ~; ' + cmd)[1]


def put(path, text):
    subprocess.run(['runuser', '-u', USER, '--', 'bash', '-c', 'mkdir -p "$(dirname "$1")"; cat > "$1"', 'x', path], input=text, text=True, check=True)


def task(p, page, **kw):
    r = p.post(page, 'task', '&kn_av_tab=npm' if page == 'nodeapp' else '', **kw)
    if not r[0]: return r
    t = {}
    until(lambda: not t.update(json.loads(dev('task-status', USER).splitlines()[-1])) and not t['running'], 90)
    return t['exit'] == 0, t['log']


APP = r"""
const http = require('http'), fs = require('fs'), cp = require('child_process'), crypto = require('crypto');
const t = f => { try { return f() } catch (e) { return e.code || 'error' } };
const s = http.createServer((q, r) => r.end(JSON.stringify({ url: q.url, proto: q.headers['x-forwarded-proto'], base: process.env.BASE_PATH, secret: process.env.SECRET,
  home: t(() => fs.readdirSync('/home')), users: t(() => fs.readFileSync('/etc/passwd', 'utf8').trim().split('\n').length), shadow: t(() => fs.readFileSync('/etc/shadow', 'utf8')),
  panel: t(() => fs.readdirSync('/usr/local/lxlabs').length), configs: t(() => fs.readdirSync('/opt/configs').length), state: t(() => fs.readdirSync('/var/lib/kloxo-dev')),
  etc: t(() => fs.writeFileSync('/etc/x', 'x')), procs: t(() => fs.readdirSync('/proc').filter(x => /^\d+$/.test(x)).length), uid: process.getuid(), v: process.version,
  root: t(() => cp.execSync('sudo -n id -u 2>/dev/null || true').toString().trim()) }) + '\n'));
s.on('upgrade', (q, k) => { k.end('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nX-Path: ' + q.url + '\r\n\r\n') });
s.listen(process.env.PORT, process.env.HOST); console.log('ready');
"""


def cleanup(tok):
    for u in (USER, OTHER): api(tok, 'DELETE', '/accounts/' + u)


def main():
    out = sh('sh', '/script/kn-api', 'create', '--name=nodetest', '--permissions=all')[1]
    tok = re.search(r'kn_\S+|\b[A-Za-z0-9_-]{40,}\b', out).group(0)
    ident = [x.split()[0] for x in sh('sh', '/script/kn-api', 'list')[1].splitlines() if 'nodetest' in x]
    cleanup(tok)
    try:
        run(tok)
    finally:
        cleanup(tok)
        for i in ident: sh('sh', '/script/kn-api', 'revoke', i)
    ok('nothing is left of the account', USER not in dev('apps') and not os.path.exists('/opt/kloxo-dev/accounts/' + USER)
       and not [f for f in os.listdir('/etc/systemd/system') if f.startswith('kloxo-app-%s.' % USER)] and not [f for f in os.listdir('/var/lib/kloxo-dev/env') if USER in f], dev('apps'))
    print('ALL OK' if not bad else '%d FAILED' % bad)
    return 1 if bad else 0


def run(tok):
    print('server')
    if '24' not in [str(n['major']) for n in json.loads(dev('status').splitlines()[-1])['node'] if n['installed']]: print(dev('node-install', '24'))
    if not json.loads(dev('versions').splitlines()[-1])['composer']: print(dev('composer-install'))
    st = json.loads(dev('status').splitlines()[-1])
    ok('Node.js 24 and Composer are installed', st['composer'] and any(n['major'] == 24 and n['installed'] for n in st['node']), st)
    ok('Node.js older than 22 is refused', 'ERROR=' in dev('node-install', '20'))
    plan = api(tok, 'GET', '/plans')[1]['data'][0]['name']
    for u, d in ((USER, DOM), (OTHER, ODOM)):
        r = api(tok, 'POST', '/accounts', {'plan': plan, 'username': u, 'domain': d, 'email': 'x@' + d, 'password': 'Nd-%s-2026x' % u})
        ok('account ' + u, r[0] in (200, 201), r)
    sql("update client set priv_q_nodeapp_num='2' where nname='%s'" % USER)
    link = api(tok, 'POST', '/accounts/%s/login' % USER)
    p = Panel(link[1]['data']['url'])

    print('pages of a client')
    ok('the menu has both pages', 'Node.js Applications' in p.home and 'phpcomposer' in p.home)
    t = p.page('nodeapp')
    ok('Node.js Applications', 'No application yet' in t and 'allows 2 Node.js applications' in t, t[-800:])
    ok('the page of the administrator is refused', 'kn_av_do' not in p.get(ADMIN))
    put(HOME + '/apps/one/app.js', APP)
    put(HOME + '/%s/hello.php' % DOM, '<?php echo "php works";')
    secret = 'a "b" $HOME `id` \\ %n #x'
    form = dict(name='one', dir='apps/one', start='app.js', node='24', mode='production', domain=DOM, path='api', env='# comment\nSECRET=' + secret + '\n')
    r = p.post('nodeapp', 'create', '&kn_av_tab=new', **form)
    ok('create an application', r[0], r)
    for k, v, why in (('domain', ODOM, 'the domain of another client'), ('dir', '../%s/x' % OTHER, 'a folder of another client'), ('dir', '/etc', 'dir'), ('start', '../../x.js', 'a start outside'),
                      ('start', 'npm run a;id', 'a command'), ('path', 'a{}b;', 'a path for the configuration'), ('env', 'A B=1', 'a bad variable'), ('env', 'PORT=1', 'the port'),
                      ('name', 'x.service', 'a bad name'), ('node', '21', 'an old version'), ('name', 'one', 'a used name')):
        r = p.post('nodeapp', 'create', '&kn_av_tab=new', **dict(form, **dict({'name': 'evil', 'path': 'evil'}, **{k: v})))
        ok('refused: ' + why, not r[0] or (v == '/etc' and os.path.isdir(HOME + '/etc')), r)
        if r[0]: p.post('nodeapp', 'delete', name='evil')
    ok('it answers on the domain', until(lambda: '"url"' in web('/api/x?y=1')), web('/api/x?y=1')[:300])
    a = json.loads(web('/api/x?y=1').split('\r\n\r\n', 1)[1].split('\n')[0 if not re.match(r'[0-9a-f]+\r', web('/api/x?y=1').split('\r\n\r\n', 1)[1]) else 1])
    ok('the path, the address and the variables', (a['url'], a['proto'], a['base'], a['secret']) == ('/api/x?y=1', 'http', '/api', secret), a)
    ok('it sees only its own home folder', a['home'] == [USER] and a['users'] == 2, a)
    ok('no panel, no web server configuration, no secrets, no writing', a['panel'] == 0 and a['configs'] == 0 and a['shadow'] == 'ENOENT' and a['state'] == 'ENOENT' and a['etc'] == 'EROFS', a)
    ok('it is the user of the account, never root', a['uid'] >= 500 and a['root'] != '0' and a['procs'] < 6, a)
    h = web('/api/x').split('\r\n\r\n')[0].lower()
    ok('its answers have the headers of the site, once', h.count('\nx-frame-options:') == 1, h)
    ok('the site still works', 'php works' in web('/hello.php'), web('/hello.php')[:200])
    ok('only the whole name of the path', '"url"' not in web('/apix'))
    ws = web('/api/ws', headers=('Upgrade: websocket', 'Connection: Upgrade', 'Sec-WebSocket-Version: 13', 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ=='))
    ok('WebSocket', ws.startswith('HTTP/1.1 101') and '/api/ws' in ws, ws[:300])
    port = json.loads(dev('apps', USER).splitlines()[-1])['apps'][0]['port']
    try: socket.create_connection((IP, port), 3).recv(1); seen = True
    except OSError: seen = False
    ok('its port is not open to the network', not seen)
    r = p.post('nodeapp', 'stop', name='one')
    ok('stop', r[0] and 'stopped' in r[1], r)
    ok('a stopped application: an error, not the site', web('/api').split()[1] in ('502', '503'), web('/api')[:100])
    thief = subprocess.Popen(['runuser', '-u', OTHER, '--', 'python3', '-m', 'http.server', '--bind', '127.0.0.1', str(port)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    time.sleep(1.5)
    r = sh('curl', '-s', '-m', '2', '-o', '/dev/null', '-w', '%{http_code}', 'http://127.0.0.1:%d/' % port)
    thief.terminate(); thief.wait()
    ok('another account cannot answer on its port', r[1] == '000', r)
    r = p.post('nodeapp', 'start', name='one')
    ok('start', r[0] and 'running' in r[1], r)
    ok('its log', 'ready' in p.page('nodeapp', '&kn_av_tab=log&kn_av_name=one'))
    t = p.page('nodeapp', '&kn_av_tab=edit&kn_av_name=one')
    ok('the form keeps the variables', html.escape('SECRET=' + secret, quote=True).replace('&#x27;', '&#039;') in t, t[-1500:])
    r = p.post('nodeapp', 'change', '&kn_av_tab=edit&kn_av_name=one', **dict(form, path=''))
    ok('the whole domain', r[0] and until(lambda: '"url":"/hello.php"' in web('/hello.php')), web('/hello.php')[:200])
    os.makedirs('/run/letsencrypt/.well-known/acme-challenge', exist_ok=True)
    with open('/run/letsencrypt/.well-known/acme-challenge/nodetest', 'w') as f: f.write('token-nodetest')
    r = web('/.well-known/acme-challenge/nodetest')
    os.unlink('/run/letsencrypt/.well-known/acme-challenge/nodetest')
    ok("Let's Encrypt files are not the application's", 'token-nodetest' in r, r[:300])
    r = p.post('nodeapp', 'create', '&kn_av_tab=new', **dict(form, name='two', dir='apps/two', path='two', start='npm start'))
    ok('a second one, from an empty folder', r[0] and 'small example' in r[1], r)
    ok('both answer', until(lambda: 'works' in web('/two')) and '"url":"/twox"' in web('/twox'), web('/two')[:300])
    r = p.post('nodeapp', 'create', '&kn_av_tab=new', **dict(form, name='three', path='three'))
    ok('the limit of the plan', not r[0], r)
    ok('the number of applications is in the panel', sql("select used_q_nodeapp_num from client where nname='%s'" % USER) == '2')
    r = p.post('nodeapp', 'account', node='24')
    ok('the version of the account', r[0], r)

    print('npm and Composer from the panel')
    r = task(p, 'nodeapp', dir='apps/one', cmd='other', args='init -y', node='')
    ok('npm init', r[0], r)
    r = task(p, 'nodeapp', dir='apps/one', cmd='install', args='is-odd', node='24')
    ok('npm install', r[0] and os.path.isdir(HOME + '/apps/one/node_modules/is-odd'), r)
    r = task(p, 'nodeapp', dir='apps/one', cmd='install', args='; touch /tmp/nodetest-pwn $(touch /tmp/nodetest-pwn)', node='')
    ok('the arguments are not a shell', not os.path.exists('/tmp/nodetest-pwn') and not os.path.exists(HOME + '/nodetest-pwn'), r)
    r = task(p, 'phpcomposer', dir=DOM, cmd='require', args='psr/log', php='')
    ok('composer require', r[0] and os.path.isdir(HOME + '/%s/vendor/psr/log' % DOM), r)
    ok('the files are of the account', os.stat(HOME + '/%s/vendor' % DOM).st_uid == os.stat(HOME + '/%s' % DOM).st_uid)
    ok('its project is on the page', DOM in p.page('phpcomposer'))

    print('shell')
    ok('node, npm, npx, composer', re.search(r'^v24\..*\n\d+\.\d+.*\n\d+\.\d+', user('node -v; npm -v; npx -v')) and 'Composer version' in user('composer --version --no-ansi'), user('node -v; npm -v; npx -v; composer --version'))
    ok('npm install -g', 'hello' in user('npm install -g --silent cowsay; cowsay hello'))
    phps = [d for d in os.listdir('/opt') if re.fullmatch(r'php\d+m', d) and os.path.exists('/opt/%s/usr/bin/php' % d)]
    if len(phps) > 1:
        want = {v: '%s.%s' % (v[3], v[4:-1]) for v in phps}
        good = all('PHP version ' + want[v] in (sql("update web set php_selected='%s' where nname='%s'" % (v, DOM)) or sh('sh', '/script/fixweb', '--domain=' + DOM)[1] and user('cd %s && composer --version --no-ansi' % DOM)) for v in phps)
        ok('composer uses the PHP version of the site', good, user('cd %s && composer --version --no-ansi' % DOM))
    ok('nodeapp list', 'running' in user('nodeapp') and 'two' in user('nodeapp'), user('nodeapp'))
    ok('nodeapp restart, logs', 'running' in user('nodeapp restart one') and 'ready' in user('nodeapp logs one'), user('nodeapp restart one'))
    ok("another account's application", 'no such application' in user('nodeapp stop one', OTHER), user('nodeapp stop one', OTHER))
    ok('nodeapp set, delete', 'running' in user('nodeapp set two --path=/deux --env K=V') and 'deleted' in user('nodeapp delete two'), user('nodeapp'))
    user('mkdir -p apps/one/tmp')
    before = sh('systemctl', 'show', '-p', 'MainPID', 'kloxo-app-%s.one.service' % USER)[1]
    user('touch apps/one/tmp/restart.txt')
    ok('tmp/restart.txt', until(lambda: sh('systemctl', 'show', '-p', 'MainPID', 'kloxo-app-%s.one.service' % USER)[1] != before, 15))
    sh('sh', '/script/kn-jail', 'enable', USER)
    r = jail('node -v; composer --version --no-ansi; nodeapp; ls /home; ls /usr/local/lxlabs')
    ok('the same in the jailed shell', re.match(r'v24', r) and 'Composer version' in r and 'running' in r and OTHER not in r, r)
    sh('sh', '/script/kn-jail', 'disable', USER)

    print('administrator')
    r = api(tok, 'POST', '/accounts/admin/login')
    if r[0] == 200:
        t = Panel(r[1]['data']['url']).get(ADMIN)
        ok('Node.js & Composer', 'Node.js 24' in t and 'Long-term support' in t, t[-500:])
    r = api(tok, 'POST', '/accounts/%s/suspend' % USER)
    st = lambda: json.loads(dev('apps', USER).splitlines()[-1])['apps'][0]['state']
    ok('a suspended account: the application stops', r[0] == 200 and st() == 'suspended' and sh('systemctl', 'is-active', 'kloxo-app-%s.one.service' % USER)[1] != 'active', (r, st()))
    ok('and its domain does not lead to it', until(lambda: '"url"' not in web('/x') and web('/x').split()[1] not in ('502', '503')), web('/x')[:200])
    r = api(tok, 'POST', '/accounts/%s/unsuspend' % USER)
    ok('enabled again: it runs', r[0] == 200 and until(lambda: st() == 'running', 20) and until(lambda: '"url"' in web('/x')), (r, st(), web('/x')[:200]))
    dev('set', 'CLIENTS=off')
    ok('switched off for the clients', 'not enabled' in p.page('nodeapp') and 'not enabled' in user('nodeapp'), user('nodeapp'))
    dev('set', 'CLIENTS=on')


sys.exit(main())
