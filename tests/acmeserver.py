#!/usr/bin/env python3
# KloxoNext - a small ACME server for the tests, in the place of Let's Encrypt: it asks for the
# http-01 or dns-01 challenge like the real one (dns-01 of the name server on this machine) and signs with
# a CA of its own; the files 'days' (life of the certificates)
# and 'dns' (another name server to ask) in its folder change it. It does not check signatures: only for tests.
#   python3 acmeserver.py <port> <folder for its CA>
import base64, hashlib, http.server, json, os, ssl, subprocess, sys, urllib.request

PORT, DIR = int(sys.argv[1]), sys.argv[2]
URL = 'http://127.0.0.1:%d' % PORT
os.makedirs(DIR, exist_ok=True)
os.chdir(DIR)
subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', 'ca.key', '-out', 'ca.crt', '-days', '30',
                '-subj', '/O=KloxoNext Test CA/CN=KloxoNext Test CA'], check=True, stderr=subprocess.DEVNULL)
thumb, orders, tries = {}, [], []


def b64(s):
    return base64.urlsafe_b64decode(s + '=' * (-len(s) % 4))


def setting(name, other):
    return open(name).read().strip() if os.path.exists(name) else other


class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def log_message(self, *a):
        pass

    def answer(self, status, body=b'', location=None, kind='application/json'):
        body = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(status)
        self.send_header('Replay-Nonce', base64.urlsafe_b64encode(os.urandom(16)).decode().rstrip('='))
        self.send_header('Content-Type', kind)
        self.send_header('Content-Length', str(len(body)))
        if location:
            self.send_header('Location', URL + location)
        self.end_headers()
        if self.command != 'HEAD':
            self.wfile.write(body)

    def do_HEAD(self):
        self.answer(200)

    def do_GET(self):
        if self.path == '/orders':
            return self.answer(200, tries)
        self.answer(200, {'newNonce': URL + '/nonce', 'newAccount': URL + '/account', 'newOrder': URL + '/order',
                          'revokeCert': URL + '/revoke', 'keyChange': URL + '/key', 'meta': {}})

    def order(self, n):
        o = orders[n]
        d = {'status': o['status'], 'identifiers': [{'type': 'dns', 'value': x} for x in o['names']],
             'authorizations': ['%s/authz/%d/%d' % (URL, n, i) for i in range(len(o['names']))], 'finalize': '%s/finalize/%d' % (URL, n)}
        if o['status'] == 'valid':
            d['certificate'] = '%s/cert/%d' % (URL, n)
        return d

    def authz(self, n, i):
        o = orders[n]
        name = o['names'][i]
        chs = {}
        # a wildcard only with a DNS record, like Let's Encrypt
        for kind in ('dns',) if name.startswith('*.') else ('http', 'dns'):
            c = chs[kind] = {'type': kind + '-01', 'url': '%s/chall/%d/%d/%s' % (URL, n, i, kind), 'token': o['tokens'][i], 'status': o['auth'][i]}
            if o['auth'][i] == 'invalid':
                c['error'] = {'type': 'urn:ietf:params:acme:error:unauthorized', 'detail': o['why'], 'status': 403}
        d = {'identifier': {'type': 'dns', 'value': name.removeprefix('*.')}, 'status': o['auth'][i], 'challenges': list(chs.values())}
        return dict(d, wildcard=True) if name.startswith('*.') else d, chs

    def do_POST(self):
        jws = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        head, load = json.loads(b64(jws['protected'])), b64(jws['payload'])
        load = json.loads(load) if load else {}
        p = self.path.strip('/').split('/')
        n, i = ([int(x) for x in p[1:3]] + [0, 0])[:2]

        if p[0] == 'account':
            k = head['jwk']
            names = ('crv', 'kty', 'x', 'y') if k['kty'] == 'EC' else ('e', 'kty', 'n')
            t = hashlib.sha256(json.dumps({x: k[x] for x in names}, separators=(',', ':'), sort_keys=True).encode()).digest()
            thumb['key'] = base64.urlsafe_b64encode(t).decode().rstrip('=')
            self.answer(201, {'status': 'valid'}, '/account/1')
        elif p[0] == 'order' and len(p) == 1:
            names = [x['value'] for x in load['identifiers']]
            tries.append(names)
            orders.append({'names': names, 'status': 'pending', 'auth': ['pending'] * len(names), 'why': '',
                           'tokens': [base64.urlsafe_b64encode(os.urandom(24)).decode() for x in names]})
            self.answer(201, self.order(len(orders) - 1), '/order/%d' % (len(orders) - 1))
        elif p[0] == 'order':
            self.answer(200, self.order(n), '/order/%d' % n)
        elif p[0] == 'authz':
            self.answer(200, self.authz(n, i)[0])
        elif p[0] == 'chall':
            o = orders[n]
            want = '%s.%s' % (o['tokens'][i], thumb['key'])
            try:
                if p[3] == 'dns':
                    want = base64.urlsafe_b64encode(hashlib.sha256(want.encode()).digest()).decode().rstrip('=')
                    got = subprocess.run(['dig', '+short', '@' + setting('dns', '127.0.0.1'), 'TXT', '_acme-challenge.' + o['names'][i].removeprefix('*.')],
                                         capture_output=True, text=True, timeout=10).stdout.replace('"', '').split()
                    got = want if want in got else 'TXT %s' % got
                else:
                    # Let's Encrypt too follows a redirect to https without checking the certificate there
                    got = urllib.request.urlopen('http://%s/.well-known/acme-challenge/%s' % (o['names'][i], o['tokens'][i]), timeout=10,
                                                 context=ssl._create_unverified_context()).read().decode()
            except Exception as e:
                got = str(e)
            good = got.strip() == want
            o['auth'][i] = 'valid' if good else 'invalid'
            o['why'] = '%s: Invalid response from the site: %s <b>"$(id)"' % (o['names'][i], got[:80])
            o['status'] = 'invalid' if not good else 'ready' if set(o['auth']) == {'valid'} else o['status']
            self.answer(200, self.authz(n, i)[1][p[3]])
        elif p[0] == 'finalize':
            open('csr', 'wb').write(b64(load['csr']))
            subprocess.run(['openssl', 'x509', '-req', '-inform', 'DER', '-in', 'csr', '-CA', 'ca.crt', '-CAkey', 'ca.key', '-CAcreateserial',
                            '-days', setting('days', '90'), '-copy_extensions', 'copy', '-out', 'crt%d' % n], check=True, stderr=subprocess.DEVNULL)
            orders[n]['status'] = 'valid'
            self.answer(200, self.order(n), '/order/%d' % n)
        elif p[0] == 'cert':
            self.answer(200, open('crt%d' % n, 'rb').read() + open('ca.crt', 'rb').read(), kind='application/pem-certificate-chain')
        else:
            self.answer(404, {'type': 'urn:ietf:params:acme:error:malformed', 'detail': 'not here'})


http.server.ThreadingHTTPServer(('127.0.0.1', PORT), Handler).serve_forever()
