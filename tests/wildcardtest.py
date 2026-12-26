#!/usr/bin/env python3
# KloxoNext - wildcard certificates: Security > Wildcard Certificates and sh /script/kn-wildcard, with
# tests/acmeserver.py in the place of Let's Encrypt and a small DNS server in the place of the public ones.
# Run inside a test container (makes and deletes the accounts wildone and wildtwo):
#   docker cp tests/wildcardtest.py kn-e2e:/root/ && docker cp tests/acmeserver.py kn-e2e:/root/
#   docker exec kn-e2e python3 /root/wildcardtest.py
import glob, html, http.cookiejar, json, os, re, secrets, shutil, socket, socketserver, ssl, struct, subprocess, sys, threading, time, urllib.error, urllib.parse, urllib.request, http.server
IP = subprocess.check_output(['hostname', '-I'], text=True).split()[0]
URL = 'https://%s:7777' % IP
CTX = ssl._create_unverified_context()
ZONE, FILES, ACME, STATE = 'wild.test', '/home/kloxo/ssl/', '/root/.acme.sh', '/var/lib/kloxo-ssl/'
ACMESERVER = 'http://127.0.0.1:14000'
def sh(*a, t=200):
    r = subprocess.run(list(a), capture_output=True, text=True, timeout=t); return r.returncode, (r.stdout + r.stderr).strip()
def kn(*a): return sh('sh', '/script/kn-wildcard', *a)
def sql(q): return subprocess.check_output(['mysql', '-N', '-B', '-e', q, 'kloxo'], text=True).strip()
def api(method, path, body=None):
    q = urllib.request.Request(URL + '/api/v1' + path, method=method, data=json.dumps(body).encode() if body is not None else None,
        headers={'Authorization': 'Bearer ' + tok, 'Content-Type': 'application/json'})
    try: r = urllib.request.urlopen(q, context=CTX, timeout=120)
    except urllib.error.HTTPError as e: r = e
    t = r.read().decode(); return r.status, json.loads(t) if t.strip() else {}
class Panel:
    def __init__(self, link):
        self.o = urllib.request.build_opener(urllib.request.HTTPSHandler(context=CTX), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.o.addheaders = [('User-Agent', 'Mozilla/5.0'), ('Referer', URL + '/')]
        self.home = self.get(link)
    def get(self, u, data=None):
        return self.o.open(urllib.parse.urljoin(URL, u), data=urllib.parse.urlencode(data).encode() if data else None, timeout=120).read().decode('utf-8', 'replace')
PAGE = '/display.php?frm_action=show&frm_o_o[0][class]=wildcardssl'
def form(p, do, domain):
    t = p.get(PAGE)
    t = p.get(PAGE, {'frm_token': re.search(r'name="frm_token" value="(\w+)"', t).group(1), 'kn_av_do': do, 'kn_av_domain': domain})
    m = re.search(r'<div class="kn-av-msg[^>]*>(.*?)</div>', t, re.S); return html.unescape(m.group(1)) if m else t[:300]
def admin():
    old, pw = sql("select password from client where nname='admin'"), secrets.token_hex(12)
    new = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_BCRYPT);', pw], capture_output=True, text=True).stdout
    try:
        sql("update client set password='%s' where nname='admin'" % new)
        p = Panel('/login/')
        m = re.search(r'name=.frm_token.[^>]*value=.(\w+)', p.home)
        p.get('/lib/php/', {'frm_clientname': 'admin', 'frm_password': pw, 'frm_class': 'client', 'frm_token': m.group(1) if m else ''})
    finally: sql("update client set password='%s' where nname='admin'" % old)
    return p
def served(host, port=443, starttls=False):
    """[names, serial] of the certificate that a server shows for a name"""
    s = socket.create_connection((IP, port), 15); s.settimeout(15)
    if starttls: s.recv(999); s.sendall(b'EHLO x\r\n'); s.recv(9999); s.sendall(b'STARTTLS\r\n'); s.recv(999)
    d = CTX.wrap_socket(s, server_hostname=host).getpeercert(True)
    return cert(ssl.DER_cert_to_PEM_cert(d))
def cert(pem):
    t = subprocess.run(['openssl', 'x509', '-noout', '-serial', '-ext', 'subjectAltName'], input=pem, capture_output=True, text=True).stdout
    return sorted(re.findall(r'DNS:([^,\s]+)', t)), re.search(r'serial=(\w+)', t).group(1)
def disk(name): return cert(open(FILES + name + '.crt').read())
WILD, BOTH = '_wildcard.' + ZONE, ['*.' + ZONE, ZONE]
def uses(*hosts): return all(served(h) == disk(WILD) for h in hosts)
def wait(cond, n=60):
    end = time.time() + n
    while True:
        try:
            if cond(): return True
        except (OSError, AttributeError, ValueError): pass
        if time.time() > end: return False
        time.sleep(1)
bad = 0
def ok(name, cond, info=''):
    global bad
    bad += not cond
    print('  %-78s %s' % (name, 'OK' if cond else 'FAILED: %s' % (info,)), flush=True)
def orders(): return json.loads(urllib.request.urlopen(ACMESERVER + '/orders', timeout=10).read())
def txt(name='_acme-challenge.' + ZONE): return sh('dig', '+short', '@127.0.0.1', 'TXT', name)[1]
def state(): return json.load(open(STATE + 'wildcard/%s.json' % ZONE))
class Dns(socketserver.BaseRequestHandler):
    """what the public DNS would say: NS of the zone, address of the name server"""
    ns, a, zone, cf = ['ns1.' + ZONE], IP, ZONE, []
    def handle(self):
        q, s = self.request; i = 12; name = []
        while q[i]: name.append(q[i + 1:i + 1 + q[i]].decode().lower()); i += q[i] + 1
        kind = struct.unpack('>H', q[i + 1:i + 3])[0]; name = '.'.join(name); out = []
        if kind == 2 and name == Dns.zone: out = [(2, b''.join(bytes([len(x)]) + x.encode() for x in n.split('.')) + b'\0') for n in Dns.ns]
        if kind == 1 and name in Dns.ns: out = [(1, socket.inet_aton(Dns.a))]
        if kind == 16: out = [(16, bytes([len(r['content'])]) + r['content'].encode()) for r in Dns.cf if r['type'] == 'TXT' and r['name'] == name]
        s.sendto(q[:2] + struct.pack('>HHHHH', 0x8180, 1, len(out), 0, 0) + q[12:i + 5] + b''.join(b'\xc0\x0c' + struct.pack('>HHIH', t, 1, 5, len(d)) + d for t, d in out), self.client_address)
class Cloudflare(http.server.BaseHTTPRequestHandler):
    """the part of its API that the panel uses, for one zone; the records are served by the class Dns"""
    def log_message(self, *a): pass
    def do(self):
        n = int(self.headers.get('Content-Length') or 0); d = json.loads(self.rfile.read(n)) if n else {}
        rid = self.path.split('/')[-1]; z = {'id': 'z1', 'name': 'wildtwo.test', 'status': 'active', 'name_servers': ['ns.cloud.test']}
        if '/dns_records' not in self.path: r = [z] if '?' in self.path else z
        elif self.command == 'GET': r = Dns.cf
        elif self.command == 'POST': r = dict(d, id='r%d' % time.time_ns()); Dns.cf.append(r)
        elif self.command == 'PATCH': r = next(x for x in Dns.cf if x['id'] == rid); r.update(d)
        else: r = {'id': rid}; Dns.cf[:] = [x for x in Dns.cf if x['id'] != rid]
        b = json.dumps({'success': True, 'errors': [], 'result': r, 'result_info': {'total_pages': 1}}).encode()
        self.send_response(200); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    do_GET = do_POST = do_PATCH = do_DELETE = do
HELP = '''<?php include_once "lib/html/include.php"; initProgram('admin'); $c = new Client(null, 'localhost', $argv[2]); $c->get();
if ($argv[1] === 'sub') { do_desc_add($c, 'subdomain', array('nname' => $argv[3], 'subdomain_parent' => $argv[4], 'docroot' => "{$argv[3]}.{$argv[4]}")); $c->was(); }
if ($argv[1] === 'dns') { $d = new Dns(null, null, $argv[4]); $d->get(); if ($argv[3] === 'add') { $o = new dns_record_a(null, null, 'kntest'); $o->ttype = $argv[5]; $o->hostname = $argv[6]; $o->param = $argv[7]; $d->dns_record_a['kntest'] = $o; } else { unset($d->dns_record_a['kntest']); } $d->setUpdateSubaction('full_update'); $d->was(); }
'''
def php(*a): return sh('bash', '-c', 'cd /usr/local/lxlabs/kloxo/httpdocs && lxphp.exe /root/knwild.php "$@"', 'x', *a)
def confs(): return [f for f in glob.glob('/opt/configs/*/conf/domains/*.conf') if WILD in open(f, errors='replace').read()]


tok = sh('sh', '/script/kn-api', 'create', '--name=test wildcard')[1]
saved = open(ACME + '/account.conf').read()
hadres = os.path.exists(STATE + 'resolver')
os.makedirs('/root/wildacme', exist_ok=True)
CA = STATE + 'acme/ca/127.0.0.1'   # the account at a server that forgets it
shutil.rmtree(CA, ignore_errors=True)
srv = subprocess.Popen([sys.executable, os.path.dirname(os.path.abspath(__file__)) + '/acmeserver.py', '14000', '/root/wildacme'])
udp = socketserver.ThreadingUDPServer(('127.0.0.5', 53), Dns); threading.Thread(target=udp.serve_forever, daemon=True).start()
try:
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    open(STATE + 'resolver', 'w').write('127.0.0.5\n')
    open(ACME + '/account.conf', 'a').write("\nDEFAULT_ACME_SERVER='%s/directory'\n" % ACMESERVER)
    open('/root/knwild.php', 'w').write(HELP)
    plan = api('GET', '/plans')[1]['data'][0]['name']
    for u, d in (('wildone', ZONE), ('wildtwo', 'wildtwo.test')):
        if api('GET', '/accounts/' + u)[0] != 200:
            r = api('POST', '/accounts', {'username': u, 'password': 'Wild-Test-2026', 'plan': plan, 'email': 'a@' + d, 'domain': d}); ok('account ' + u, r[0] == 201, r)
    r = php('sub', 'wildone', 'blog', ZONE)
    ok('a subdomain', sql("select dtype from domain where nname='blog.%s'" % ZONE) == 'subdomain', r)
    wait(lambda: 'admin' in sh('dig', '+short', '@127.0.0.1', 'SOA', ZONE)[1], 30)
    adm, cli = admin(), Panel(api('POST', '/accounts/wildone/login')[1]['data']['url'])

    print('- the page')
    t = adm.get(PAGE)
    ok('the administrator has it, empty', 'No wildcard certificate yet' in t and 'value="%s"' % ZONE in t and 'value="wildtwo.test"' in t, t[:300])
    ok('  and in the menu', 'wildcardssl' in adm.home or 'wildcardssl' in adm.get('/display.php?frm_action=show'))
    t = cli.get(PAGE)
    ok('a client does not', 'administrator only' in t and 'kn_av_do' not in t, t[:300])
    for d in ('nope.test', 'a;id', '../../x', '*.' + ZONE, '', '$(id).' + ZONE): ok('refused: %r' % d, 'is not a domain' in form(adm, 'request', d))
    ok('nothing was asked for', kn('list')[1] == '' and orders() == [], kn('list'))
    ok('nothing to remove', 'no wildcard' in form(adm, 'remove', ZONE).lower())

    print('- reasons that stop a request')
    Dns.ns = []
    r = kn('request', ZONE); ok('a domain without public name servers', r[0] == 1 and 'no name servers in the public DNS' in r[1], r)
    Dns.ns = ['ns1.' + ZONE]
    php('dns', 'wildone', 'add', ZONE, 'fcname', '_acme-challenge', 'x.example.com')
    r = kn('request', ZONE); ok('a CNAME in the place of the record', r[0] == 1 and 'FCNAME record for _acme-challenge' in r[1], r)
    php('dns', 'wildone', 'del', ZONE)
    ok('  the web server and the sites were not touched', not confs() and not glob.glob(FILES + WILD + '*'))

    print('- the certificate')
    php('dns', 'wildone', 'add', ZONE, 'txt', '_acme-challenge', 'mine')
    ok('asked for on the page', 'Asking' in form(adm, 'request', ZONE))
    ok('  a second request waits', 'running already' in form(adm, 'request', ZONE))
    ok('  shown as working', 'Working' in adm.get(PAGE))
    ok('issued', wait(lambda: state()['state'] == 'active', 100), open(STATE + 'wildcard/%s.json' % ZONE).read())
    if state()['state'] != 'active': raise SystemExit(1)
    ok('  for the domain and *.domain', disk(WILD)[0] == BOTH and sorted(orders()[-1]) == BOTH, disk(WILD))
    ok('  the key is only for root', [os.stat(FILES + WILD + x).st_mode & 0o777 for x in ('.key', '.pem')] == [0o600] * 2)
    ok('  the record of the client stays, those of the validation are gone', wait(lambda: txt() == '"mine"', 20), txt())
    php('dns', 'wildone', 'del', ZONE)
    ok('used by the domain and the subdomain', wait(lambda: uses(ZONE, 'www.' + ZONE, 'webmail.' + ZONE, 'blog.' + ZONE), 30), [served(ZONE), served('blog.' + ZONE), confs()])
    ok('  not by another account', served('wildtwo.test')[0] != BOTH)
    ok('  by the panel', wait(lambda: all(served(h, 7777) == disk(WILD) for h in (ZONE, 'cp.' + ZONE, 'blog.' + ZONE)), 15), served('blog.' + ZONE, 7777))
    ok('  by the mail server', wait(lambda: served('mail.' + ZONE, 25, True) == disk(WILD) and served('mail.' + ZONE, 993) == disk(WILD), 15), served('mail.' + ZONE, 25, True))
    t = adm.get(PAGE); ok('  shown on the page', 'Active' in t and '2 sites' in t and 'blog.' + ZONE in t)
    r = api('GET', '/accounts/wildone/domains/%s/ssl' % ZONE)[1]['data']
    ok('  and by the API', r['wildcard'] == '*.' + ZONE and r['certificate'] is None, r)
    r = php('sub', 'wildone', 'shop', ZONE)
    ok('a new subdomain has it at once', wait(lambda: uses('shop.' + ZONE), 25), r)
    ok('daily: nothing to do', (n := len(orders())) and kn('daily') == (0, '') and len(orders()) == n)
    ok('  the job is there', re.match(r'\d+ \d+ \* \* \* root sh /script/kn-wildcard daily', open('/etc/cron.d/kloxo_wildcard').read()))
    acmecron = sh(ACME + '/acme.sh', '--list')[1]; ok('  the weekly job of the others does not see it', ZONE not in acmecron, acmecron)

    print('- certificates that a site has of its own')
    def own(site, names, days=30, issuer=True):
        """as uploaded: signed by another authority, or by itself"""
        d = '/root/wildacme/'
        ext = 'subjectAltName=' + ','.join('DNS:' + n for n in names)
        if issuer:
            sh('openssl', 'req', '-new', '-newkey', 'rsa:2048', '-nodes', '-keyout', d + 'o.key', '-out', d + 'o.csr', '-subj', '/CN=' + names[0], '-addext', ext)
            sh('openssl', 'x509', '-req', '-in', d + 'o.csr', '-CA', d + 'ca.crt', '-CAkey', d + 'ca.key', '-CAcreateserial', '-copy_extensions', 'copy', '-days', str(days), '-out', d + 'o.crt')
        else: sh('openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', d + 'o.key', '-out', d + 'o.crt', '-days', str(days), '-subj', '/CN=' + names[0], '-addext', ext)
        shutil.copy(d + 'o.crt', FILES + site + '.crt'); shutil.copy(d + 'o.key', FILES + site + '.key'); open(FILES + site + '.pem', 'w').write(open(d + 'o.key').read() + open(d + 'o.crt').read())
        kn('sync')
    B = 'blog.' + ZONE
    own(B, [B]); ok('an uploaded one stays', wait(lambda: served(B) == disk(B), 20) and uses(ZONE), served(B))
    own(B, [B], issuer=False); ok('a self-signed one does not', wait(lambda: uses(B), 20), served(B))
    own(B, ['other.example.com']); ok('nor one for other names', wait(lambda: uses(B), 20), served(B))
    os.makedirs('%s/%s' % (ACME, B), exist_ok=True)
    own(B, [B, 'www.' + B]); shutil.copy(FILES + B + '.crt', '%s/%s/%s.cer' % (ACME, B, B)); kn('sync')
    ok("one of Let's Encrypt with more names stays", wait(lambda: served(B) == disk(B), 20), served(B))
    own(B, [B, 'x.' + ZONE]); shutil.copy(FILES + B + '.crt', '%s/%s/%s.cer' % (ACME, B, B)); kn('sync')
    ok('  without them it is not needed', wait(lambda: uses(B), 20), served(B))
    shutil.rmtree('%s/%s' % (ACME, B)); [os.unlink(f) for f in glob.glob(FILES + B + '.*')]; kn('sync')

    print('- renewal')
    open('/root/wildacme/days', 'w').write('20')
    first = disk(WILD)[1]
    ok('renewed when asked', 'Asking' in form(adm, 'request', ZONE) and wait(lambda: disk(WILD)[1] != first and state()['state'] == 'active', 100), state())
    ok('  the sites have the new one', wait(lambda: uses(ZONE, B, 'shop.' + ZONE), 25))
    ok('  a short one waits for its last third', kn('daily') == (0, ''))
    open('/root/wildacme/days', 'w').write('90')
    # 20 days of life, 5 left
    crt = FILES + WILD; first = disk(WILD)[1]
    b = time.strftime('%y%m%d%H%M%SZ', time.gmtime(time.time() - 15 * 86400)); e = time.strftime('%y%m%d%H%M%SZ', time.gmtime(time.time() + 5 * 86400))
    d = '/root/wildacme/'; open(d + 'index', 'w').close(); open(d + 'serial', 'w').write('77\n')
    open(d + 'ca.cnf', 'w').write('[ca]\ndefault_ca=c\n[c]\ndatabase=%sindex\nserial=%sserial\nnew_certs_dir=%s\ndefault_md=sha256\npolicy=p\ncopy_extensions=copy\nunique_subject=no\n[p]\ncommonName=optional\n' % (d, d, d))
    sh('openssl', 'req', '-new', '-key', crt + '.key', '-out', d + 'w.csr', '-subj', '/CN=' + ZONE, '-addext', 'subjectAltName=DNS:%s,DNS:*.%s' % (ZONE, ZONE))
    r = sh('openssl', 'ca', '-batch', '-config', d + 'ca.cnf', '-cert', d + 'ca.crt', '-keyfile', d + 'ca.key', '-in', d + 'w.csr', '-out', d + 'w.crt', '-startdate', b, '-enddate', e, '-notext')
    shutil.copy(d + 'w.crt', crt + '.crt'); open(crt + '.pem', 'w').write(open(crt + '.key').read() + open(d + 'w.crt').read())
    ok('one close to its end is in use', disk(WILD)[1] == '77', r)
    Dns.a = '127.0.0.6'   # nothing answers there, and the resolver has no record
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM); sock.bind(('127.0.0.6', 53))
    Dns.ns = []
    r = kn('daily'); ok('  a renewal that fails keeps it', 'no name servers' in r[1] and disk(WILD)[1] == '77' and state()['state'] == 'failed' and 'last renewal failed' in adm.get(PAGE), r)
    Dns.ns, Dns.a = ['ns1.' + ZONE], IP; sock.close()
    r = kn('daily'); ok('  the next day it is renewed', r[1] == ZONE + ': renewed' and disk(WILD)[1] != '77' and disk(WILD)[0] == BOTH, r)
    ok('  the sites have the new one', wait(lambda: uses(ZONE, B, 'shop.' + ZONE), 25))
    ok('  and so do the mail server and the panel', wait(lambda: served('mail.' + ZONE, 993) == disk(WILD) and served(B, 7777) == disk(WILD), 15))

    print('- a domain with its DNS at Cloudflare')
    CF = '/usr/local/lxlabs/kloxo/etc/conf/cloudflare/'
    for k in ('accounts', 'domains'): os.makedirs(CF + k, mode=0o700, exist_ok=True)
    api_cf = http.server.ThreadingHTTPServer(('127.0.0.1', 14001), Cloudflare); threading.Thread(target=api_cf.serve_forever, daemon=True).start()
    if os.path.exists(CF + 'api_base'): raise SystemExit('there is an api_base already')
    try:
        open(CF + 'api_base', 'w').write('http://127.0.0.1:14001')
        json.dump({'token': 'x'}, open(CF + 'accounts/wildtwo.json', 'w')); json.dump({'provider': 'cloudflare', 'client': 'wildtwo'}, open(CF + 'domains/wildtwo.test.json', 'w'))
        Dns.zone, Dns.ns, Dns.a = 'wildtwo.test', ['ns.cloud.test'], '127.0.0.5'; open('/root/wildacme/dns', 'w').write('127.0.0.5')
        r = kn('request', 'wildtwo.test')
        ok('issued', r[0] == 0 and wait(lambda: served('wildtwo.test') == disk('_wildcard.wildtwo.test'), 25), r)
        ok('  the record is gone, the others are there', not [x for x in Dns.cf if 'acme' in x['name']] and len(Dns.cf) > 5, Dns.cf)
        ok('removed', kn('remove', 'wildtwo.test')[0] == 0 and wait(lambda: not glob.glob(FILES + '_wildcard.wildtwo*'), 40))
    finally:
        for f in ('api_base', 'accounts/wildtwo.json', 'domains/wildtwo.test.json'): os.unlink(CF + f)
        os.unlink('/root/wildacme/dns'); api_cf.shutdown()
        Dns.zone, Dns.ns, Dns.a = ZONE, ['ns1.' + ZONE], IP

    print('- removal')
    ok('removed on the page', 'being removed' in form(adm, 'remove', ZONE) and wait(lambda: not glob.glob(FILES + WILD + '*') and not glob.glob(STATE + 'wildcard/%s*' % ZONE), 60), glob.glob(FILES + WILD + '*'))
    ok('  no configuration names it, the web server is fine', not confs() and wait(lambda: served(ZONE)[0] != BOTH and served(B)[0] != BOTH, 25), confs())
    ok('  nor the panel and the mail server', served(B, 7777)[0] != BOTH and served('mail.' + ZONE, 993)[0] != BOTH)
    r = kn('request', B); ok('a wildcard of a subdomain', r[0] == 0 and disk('_wildcard.' + B)[0] == ['*.' + B, B] and wait(lambda: served('www.' + B) == disk('_wildcard.' + B), 25) and served(ZONE)[0] != ['*.' + B, B], r)
    r = kn('request', ZONE); ok('and one of the domain, next to it', r[0] == 0 and wait(lambda: uses(ZONE, 'shop.' + ZONE), 25) and served(B) == disk('_wildcard.' + B), r)
    r = api('DELETE', '/accounts/wildone?recursive=1')
    ok('the account is deleted: nothing is left', r[0] == 204 and wait(lambda: not glob.glob(FILES + '_wildcard.*wild.test*') and not glob.glob(STATE + 'wildcard/*wild.test*') and not glob.glob(STATE + 'acme/*wild.test*'), 60), (r, glob.glob(FILES + '_wildcard*'), glob.glob(STATE + '*/*')))
    ok('  the web server runs', served('wildtwo.test')[0] is not None)
finally:
    open(ACME + '/account.conf', 'w').write(saved)
    for u in ('wildone', 'wildtwo'): api('DELETE', '/accounts/%s?recursive=1' % u)
    wait(lambda: not glob.glob(STATE + 'wildcard/*wild.test*'), 30)
    sh('sh', '/script/kn-api', 'revoke', tok.split('_')[1])
    srv.terminate(); udp.shutdown()
    shutil.rmtree('/root/wildacme', ignore_errors=True); shutil.rmtree(CA, ignore_errors=True)
    if not hadres: os.unlink(STATE + 'resolver')
    os.unlink('/root/knwild.php')
print('ALL OK' if not bad else '%d FAILED' % bad)
raise SystemExit(bool(bad))
