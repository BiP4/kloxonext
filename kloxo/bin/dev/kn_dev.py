#!/usr/bin/python3
"""KloxoNext - Node.js and Composer (sh /script/kn-dev).

Node.js versions and Composer live in /opt/kloxo-dev, which the jailed shells see read-only.
The applications of the clients are systemd services; they, and the npm / composer commands
started from the panel, run as the user of the account in a sandbox that shows only its home.

/var/lib/kloxo-dev (root only): conf.json, apps/<user>.json, env/<unit>.env
"""
import contextlib
import fcntl
import glob
import grp
import hashlib
import json
import os
import platform
import pwd
import re
import shlex
import shutil
import signal
import socket
import struct
import subprocess
import sys
import tempfile
import time
import urllib.request

KP = os.environ.get('KLOXO_PATH', '/usr/local/lxlabs/kloxo')
BASE = '/opt/kloxo-dev'
STATE = '/var/lib/kloxo-dev'
RUN = '/run/kloxo-dev'
UNITS = '/etc/systemd/system'
SLICE = 'kloxonode.slice'
BIN = '/usr/local/bin'
COMMANDS = {'node': 'kn-node', 'npm': 'kn-node', 'npx': 'kn-node', 'composer': 'composer', 'nodeapp': 'nodeapp'}
NODE_DIST = os.environ.get('KN_NODE_MIRROR', 'https://nodejs.org/dist')
COMPOSER_URL = 'https://getcomposer.org/download/latest-stable/composer.phar'
MIN_NODE = 22
PORTS = (31000, 32699)     # below the ports the kernel gives to outgoing connections (32768-)

DEFAULTS = {'CLIENTS': 'on', 'MEM_MB': '512', 'CPU': '100', 'TOTAL_PCT': '50', 'TASK_MEM_MB': '1024', 'AUTO_UPDATE': 'on'}
RULES = {
    'CLIENTS': r'on|off', 'AUTO_UPDATE': r'on|off', 'MEM_MB': (64, 65536), 'CPU': (10, 6400),
    'TOTAL_PCT': (5, 95), 'TASK_MEM_MB': (256, 65536),
}

RE_USER = re.compile(r'[a-z_][a-z0-9_.-]{0,31}')
RE_APP = re.compile(r'[a-z0-9][a-z0-9-]{0,30}')
RE_DOMAIN = re.compile(r'(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+')
RE_PATH = re.compile(r'/|(/[A-Za-z0-9_][A-Za-z0-9_.-]*)+')
RE_ENV = re.compile(r'[A-Za-z_][A-Za-z0-9_]{0,63}')
RE_CONTROL = re.compile(r'[\x00-\x1f\x7f]')
RE_NPM = re.compile(r'npm (?:start|run ([A-Za-z0-9][A-Za-z0-9:._-]{0,63}))')
RE_SECTION = re.compile(r'(?:\.\.?)?(?:/|$)')


class Error(Exception):
    """a message for the user"""


def out(data):
    print(json.dumps(data))


def sh(*cmd, **kw):
    kw.setdefault('timeout', 60)
    return subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, stdin=subprocess.DEVNULL,
                          universal_newlines=True, errors='replace', check=False, **kw)


def write(path, text, mode=0o644, gid=0):
    """atomic, never through a link"""
    fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path), prefix='.new.')
    with os.fdopen(fd, 'w', encoding='utf-8') as f:
        f.write(text)
        os.fchown(f.fileno(), 0, gid)
        os.fchmod(f.fileno(), mode)
    os.replace(tmp, path)


def read_json(path, default):
    try:
        with open(path, encoding='utf-8') as f:
            return json.load(f)
    except (OSError, ValueError):
        return default


@contextlib.contextmanager
def lock(name, wait=True):
    os.makedirs(STATE, 0o700, exist_ok=True)
    with open('%s/%s.lock' % (STATE, name), 'w', encoding='utf-8') as f:
        try:
            fcntl.flock(f, fcntl.LOCK_EX | (0 if wait else fcntl.LOCK_NB))
        except OSError:
            raise Error('another operation is running, try again in a moment') from None
        yield


def parse(text):
    """JSON, or @file with it (once): it has passwords, which "ps" would show"""
    try:
        if text.startswith('@'):
            if not re.fullmatch(re.escape(STATE) + r'/req\.[0-9a-f]+', text[1:]):
                raise ValueError
            with open(text[1:], encoding='utf-8') as f:
                d = json.load(f)
            os.unlink(text[1:])
        else:
            d = json.loads(text)
    except (OSError, ValueError):
        d = None
    if not isinstance(d, dict):
        raise Error('invalid data')
    return d


# ------------------------------------------------------------------------- settings

def conf():
    return {**DEFAULTS, **read_json(STATE + '/conf.json', {})}


def cmd_set(*args):
    c = conf()
    for a in args:
        k, _, v = a.partition('=')
        rule = RULES.get(k)
        if isinstance(rule, tuple):
            good = v.isascii() and v.isdigit() and rule[0] <= int(v) <= rule[1]
        else:
            good = rule and re.fullmatch(rule, v)
        if not good:
            raise Error('invalid value: ' + a)
        c[k] = v
    os.makedirs(STATE, 0o700, exist_ok=True)
    write(STATE + '/conf.json', json.dumps(c), 0o600)
    cmd_apply()


# ------------------------------------------------------------------------- Node.js versions

def fetch(url, limit=300 * 1024 * 1024):
    req = urllib.request.Request(url, headers={'User-Agent': 'kn-dev'})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            data = r.read(limit + 1)
    except (OSError, ValueError) as e:
        raise Error('%s could not be downloaded: %s' % (url, e)) from None
    if len(data) > limit:
        raise Error(url + ' is larger than expected')
    return data


def node_index(refresh=False):
    """[{major, version, lts, date}] of nodejs.org, newest major first; asked for once a day"""
    f = STATE + '/index.json'
    old = read_json(f, [])
    if old and not refresh and os.path.getmtime(f) > time.time() - 86400:
        return old
    try:
        rows = json.loads(fetch(NODE_DIST + '/index.json', 20 * 1024 * 1024).decode())
    except (Error, ValueError):
        if refresh or not old:
            raise
        return old
    got = {}
    for r in rows:
        m = re.fullmatch(r'v(\d+)\.\d+\.\d+', r['version'])
        if m and int(m.group(1)) >= MIN_NODE and int(m.group(1)) not in got:
            got[int(m.group(1))] = {'major': int(m.group(1)), 'version': r['version'][1:], 'lts': bool(r['lts']), 'date': r['date']}
    # the odd releases without long-term support end when the next one comes
    new = [got[k] for k in sorted(got, reverse=True) if got[k]['lts'] or k == max(got)]
    os.makedirs(STATE, 0o700, exist_ok=True)
    write(f, json.dumps(new), 0o600)
    return new


def installed():
    """{major: version}"""
    d = {}
    for p in glob.glob(BASE + '/node/[0-9]*'):
        m = re.fullmatch(r'v(\d+\.\d+\.\d+)', os.path.basename(os.path.realpath(p)))
        if m and os.path.basename(p).isdigit() and os.access(p + '/bin/node', os.X_OK):
            d[int(os.path.basename(p))] = m.group(1)
    return d


def default_node():
    try:
        return int(os.readlink(BASE + '/node/default'))
    except (OSError, ValueError):
        return 0


def link(target, path):
    tmp = path + '.new'
    if os.path.lexists(tmp):
        os.unlink(tmp)
    os.symlink(target, tmp)
    os.replace(tmp, path)


def major_of(v):
    v = str(v)
    if not re.fullmatch(r'\d{1,3}', v) or int(v) < MIN_NODE:
        raise Error('Node.js %d or newer: %s is not valid' % (MIN_NODE, v))
    return int(v)


def node_install(major, version):
    arch = {'x86_64': 'x64', 'aarch64': 'arm64'}.get(platform.machine())
    if not arch:
        raise Error('no Node.js build for ' + platform.machine())
    m = re.fullmatch(r'(\d{1,3})\.(\d{1,4})\.(\d{1,4})', version)
    if not m:
        raise Error('invalid version: ' + version)
    version = '%d.%d.%d' % tuple(int(x) for x in m.groups())
    rel = '%s/releases/v%s' % (BASE, version)
    if not os.path.exists(rel + '/bin/node'):
        name = 'node-v%s-linux-%s.tar.gz' % (version, arch)
        url = '%s/v%s' % (NODE_DIST, version)
        print('- downloading ' + name, flush=True)
        sums = fetch(url + '/SHASUMS256.txt', 1024 * 1024).decode()
        want = re.search(r'^([0-9a-f]{64})  ' + re.escape(name) + '$', sums, re.M)
        data = fetch(url + '/' + name)
        if not want or hashlib.sha256(data).hexdigest() != want.group(1):
            raise Error('the checksum of %s is not the published one' % name)
        os.makedirs(BASE + '/releases', exist_ok=True)
        tmp = tempfile.mkdtemp(dir=BASE + '/releases', prefix='.new.')
        try:
            r = subprocess.run(['tar', '-xzf', '-', '-C', tmp, '--strip-components=1', '--no-same-owner'], input=data, check=False)
            if r.returncode:
                raise Error('%s could not be unpacked' % name)
            os.chmod(tmp, 0o755)  # NOSONAR - read by every account, written by root only
            t = sh(tmp + '/bin/node', '-v')
            if t.stdout.strip() != 'v' + version:
                raise Error('Node.js %s does not run on this server: %s' % (version, t.stdout.strip()[-300:]))
            shutil.rmtree(rel, ignore_errors=True)
            os.rename(tmp, rel)
        finally:
            shutil.rmtree(tmp, ignore_errors=True)
    os.makedirs(BASE + '/node', exist_ok=True)
    link('../releases/v' + version, '%s/node/%d' % (BASE, major))
    if default_node() not in installed():
        link(str(major), BASE + '/node/default')
    print('- Node.js %s installed' % version, flush=True)


def clean_releases():
    used = {os.path.realpath(p) for p in glob.glob(BASE + '/node/[0-9]*')}
    for d in glob.glob(BASE + '/releases/*') + glob.glob(BASE + '/releases/.new.*'):
        if os.path.realpath(d) not in used:
            shutil.rmtree(d, ignore_errors=True)


def cmd_node_install(major):
    major = major_of(major)
    with lock('install', False):
        for r in node_index(True):
            if r['major'] == major:
                node_install(major, r['version'])
                clean_releases()
                break
        else:
            raise Error('nodejs.org has no Node.js %d' % major)
    cmd_apply()


def cmd_node_default(major):
    if major_of(major) not in installed():
        raise Error('Node.js %s is not installed' % major)
    link(str(major_of(major)), BASE + '/node/default')


def cmd_node_remove(major):
    major = major_of(major)
    if major not in installed():
        raise Error('Node.js %d is not installed' % major)
    used = sorted('%s (%s)' % (a['name'], u) for u, apps in all_apps().items() for a in apps if a['node'] == major)
    if used:
        raise Error('Node.js %d is used by: %s' % (major, ', '.join(used)))
    with lock('install', False):
        os.unlink('%s/node/%d' % (BASE, major))
        left = installed()
        if left and default_node() not in left:
            link(str(max(left)), BASE + '/node/default')
        elif not left:
            with contextlib.suppress(OSError):
                os.unlink(BASE + '/node/default')
        clean_releases()
    cmd_apply()


# ------------------------------------------------------------------------- Composer

def composer_version():
    try:
        with open(BASE + '/composer/version', encoding='utf-8') as f:
            return f.read().strip() if os.path.exists(BASE + '/composer/composer.phar') else ''
    except OSError:
        return ''


def cmd_composer_install():
    with lock('install', False):
        print('- downloading Composer', flush=True)
        want = fetch(COMPOSER_URL + '.sha256', 4096).decode().split()[0]
        data = fetch(COMPOSER_URL, 50 * 1024 * 1024)
        if hashlib.sha256(data).hexdigest() != want:
            raise Error('the checksum of composer.phar is not the published one')
        os.makedirs(BASE + '/composer', exist_ok=True)
        tmp = BASE + '/composer/new.phar'
        with open(tmp, 'wb') as f:
            f.write(data)
        os.chmod(tmp, 0o644)  # NOSONAR - read by every account, written by root only
        cmd_apply()
        r = sh(BASE + '/bin/composer', '--version', '--no-ansi', env={
            'PATH': '/usr/local/bin:/usr/bin:/bin', 'HOME': '/root', 'COMPOSER_ALLOW_SUPERUSER': '1', 'KN_COMPOSER': tmp})
        m = re.search(r'Composer version (\d+\.\d+\.\d+)', r.stdout)
        if not m:
            os.unlink(tmp)
            raise Error('Composer does not run on this server: ' + r.stdout.strip()[-300:])
        os.replace(tmp, BASE + '/composer/composer.phar')
        write(BASE + '/composer/version', m.group(1) + '\n')
        print('- Composer %s installed' % m.group(1), flush=True)
    cmd_apply()


def cmd_composer_remove():
    with lock('install', False):
        shutil.rmtree(BASE + '/composer', ignore_errors=True)
    cmd_apply()


def cmd_update(*_):
    """newest release of every installed version; the applications start again with it"""
    if composer_version():
        cmd_composer_install()
    have = installed()
    if not have:
        return
    with lock('install', False):
        new = {r['major']: r['version'] for r in node_index(True)}
        changed = [m for m, v in have.items() if m in new and new[m] != v]
        for m in changed:
            node_install(m, new[m])
        for user, apps in all_apps().items():
            for a in apps:
                if a['node'] in changed:
                    sh('systemctl', 'try-restart', unit(user, a['name']))
        clean_releases()
    if not changed:
        print('- Node.js: nothing newer')


def cmd_auto_update():
    if conf()['AUTO_UPDATE'] == 'on':
        cmd_update()


# ------------------------------------------------------------------------- accounts

def account(user):
    """the system user of an account"""
    try:
        if not RE_USER.fullmatch(user):
            raise KeyError
        p = pwd.getpwnam(user)
    except KeyError:
        raise Error('no such account: ' + str(user)) from None
    if p.pw_uid < 500 or not re.fullmatch(r'/home/[^/]+/?', p.pw_dir):
        raise Error('%s is not the user of an account' % user)
    return p


def home(p):
    return p.pw_dir.rstrip('/')


def as_user(p, fn, *args, timeout=20):
    """fn(*args) in a process of the user: nothing in a home folder is read or written as root"""
    r, w = os.pipe()
    pid = os.fork()
    if not pid:
        code = 1
        try:
            os.close(r)
            signal.alarm(timeout)
            os.setgid(p.pw_gid)
            os.initgroups(p.pw_name, p.pw_gid)
            os.setuid(p.pw_uid)
            os.umask(0o022)  # NOSONAR - as in a shell of the account: its files are served by the web server
            os.environ['HOME'] = home(p)
            try:
                res = {'ok': fn(*args)}
            except Error as e:
                res = {'error': str(e)}
            except OSError as e:
                res = {'error': '%s: %s' % (e.strerror, e.filename)}
            with os.fdopen(w, 'w', encoding='utf-8') as f:
                json.dump(res, f)
            code = 0
        finally:
            os._exit(code)
    os.close(w)
    with os.fdopen(r, encoding='utf-8') as f:
        data = f.read()
    os.waitpid(pid, 0)
    try:
        res = json.loads(data)
    except ValueError:
        raise Error('the folder could not be read in time') from None
    if 'error' in res:
        raise Error(res['error'])
    return res['ok']


def account_files(p):
    """what the commands of a shell and the sandbox need to know about the account; read-only for it"""
    d = '%s/accounts/%s' % (BASE, p.pw_name)
    os.makedirs(BASE + '/accounts', 0o711, exist_ok=True)
    os.chmod(BASE + '/accounts', 0o711)  # NOSONAR - read by every account, written by root only
    os.makedirs(d, 0o750, exist_ok=True)
    os.chown(d, 0, p.pw_gid)
    os.chmod(d, 0o750)  # NOSONAR - root writes, the group of the account reads
    root = pwd.getpwuid(0)
    line = '%s:x:%d:%d::%s:%s\n'
    write(d + '/passwd', ''.join(line % (x.pw_name, x.pw_uid, x.pw_gid, x.pw_dir, '/bin/bash') for x in (root, p)), 0o640, p.pw_gid)
    write(d + '/group', 'root:x:0:\n%s:x:%d:\n' % (grp.getgrgid(p.pw_gid).gr_name, p.pw_gid), 0o640, p.pw_gid)
    return d


def cmd_account(user, node):
    """the Node.js version of an account in its shell and for new applications; 0: the default of the server"""
    p = account(user)
    d = account_files(p)
    if node == '0':
        with contextlib.suppress(OSError):
            os.unlink(d + '/node')
        return
    if major_of(node) not in installed():
        raise Error('Node.js %s is not installed' % node)
    write(d + '/node', node + '\n', 0o640, p.pw_gid)


def cmd_site(user, docroot, php):
    """the PHP version of a site, for composer in its folder"""
    p = account(user)
    if not re.fullmatch(r'php(\d+m)?', php) or RE_CONTROL.search(docroot) or not docroot.startswith(home(p) + '/'):
        raise Error('invalid site')
    with lock('accounts'):
        f = account_files(p) + '/sites'
        rows = {}
        with contextlib.suppress(OSError), open(f, encoding='utf-8') as h:
            rows = dict(x.rstrip('\n').split('\t', 1) for x in h if '\t' in x)
        docroot = docroot.rstrip('/')
        if rows.get(docroot) != php:
            rows[docroot] = php
            write_sites(p, f, rows)


def write_sites(p, f, rows):
    write(f, ''.join('%s\t%s\n' % kv for kv in sorted(rows.items())), 0o640, p.pw_gid)


def cmd_sites(text):
    """all sites of this server: {user: {docroot: php}}"""
    for user, rows in parse(text).items():
        with contextlib.suppress(Error), lock('accounts'):
            p = account(user)
            good = {d: v for d, v in rows.items() if d.startswith(home(p) + '/') and not RE_CONTROL.search(d)}
            write_sites(p, account_files(p) + '/sites', good)


def account_node(user):
    try:
        with open('%s/accounts/%s/node' % (BASE, user), encoding='utf-8') as f:
            v = int(f.read())
            return v if v in installed() else 0
    except (OSError, ValueError):
        return 0


# ------------------------------------------------------------------------- applications

def apps_file(user):
    return '%s/apps/%s.json' % (STATE, user)


def apps_of(user):
    return read_json(apps_file(user), {'apps': []})['apps']


def all_apps():
    return {os.path.basename(f)[:-5]: read_json(f, {'apps': []})['apps'] for f in sorted(glob.glob(STATE + '/apps/*.json'))}


def is_suspended(user):
    return bool(read_json(apps_file(user), {}).get('suspended'))


def save_apps(user, apps, suspended=None):
    if suspended is None:
        suspended = is_suspended(user)
    os.makedirs(STATE + '/apps', 0o700, exist_ok=True)
    write(apps_file(user), json.dumps({'suspended': suspended, 'apps': apps}), 0o600)


def unit(user, name):
    if not RE_USER.fullmatch(user) or not RE_APP.fullmatch(name):
        raise Error('invalid name')
    # the name of an application has no dot: the last one separates it from the user
    return 'kloxo-app-%s.%s.service' % (user, name)


def find_app(user, name):
    for a in apps_of(user):
        if a['name'] == name:
            return a
    raise Error('no such application: ' + str(name))


def inside_home(p, path):
    """a folder of the account, as the user sees it (links resolved): its path below the home"""
    if not isinstance(path, str) or RE_CONTROL.search(path) or len(path) > 400:
        raise Error('invalid folder')
    h = home(p)
    path = path.strip()
    if path == h or path.startswith(h + '/'):
        path = path[len(h):]
    if '..' in path.split('/'):
        raise Error('invalid folder: ..')
    rel = os.path.normpath('/' + path).strip('/')
    if any(x.startswith('-') for x in rel.split('/')):
        raise Error('invalid folder')

    def resolve():
        real = os.path.realpath(h + '/' + rel)
        return real == os.path.realpath(h) or real.startswith(os.path.realpath(h) + '/')

    if not as_user(p, resolve):
        raise Error('the folder is outside the account')
    return rel


def check_app(p, d, old):
    a = {'name': str(d.get('name', '')).strip().lower()}
    if not RE_APP.fullmatch(a['name']):
        raise Error('the name has 1 to 31 small letters, digits or "-"')
    a['dir'] = inside_home(p, d.get('dir', ''))
    if not a['dir']:
        raise Error('choose a folder for the application, not the whole home folder')
    a['node'] = major_of(d.get('node') or account_node(p.pw_name) or default_node() or 0)
    if a['node'] not in installed():
        raise Error('Node.js %d is not installed' % a['node'])
    s = re.sub(r'\s+', ' ', str(d.get('start', '')).strip()) or 'app.js'
    if not RE_NPM.fullmatch(s):
        npm = s.startswith('npm ')
        s = os.path.normpath(s)
        if npm or RE_CONTROL.search(s) or len(s) > 200 or s[0] in '/-' or RE_SECTION.fullmatch(s.split('/')[0]):
            raise Error('the start is a file of the application (app.js), "npm start" or "npm run <script>"')
    a['start'] = s
    a['mode'] = d.get('mode') if d.get('mode') in ('production', 'development') else 'production'
    a['domain'] = str(d.get('domain', '')).strip().lower()
    a['path'] = '/' + str(d.get('path', '')).strip().strip('/')
    if a['domain'] and not RE_DOMAIN.fullmatch(a['domain']):
        raise Error('invalid domain')
    if not RE_PATH.fullmatch(a['path']) or len(a['path']) > 200 or a['path'].startswith('/.well-known'):
        raise Error('the path has only letters, digits and _ . - /')
    if not a['domain']:
        a['path'] = '/'
    env = d.get('env') or {}
    if not isinstance(env, dict) or len(env) > 100:
        raise Error('invalid variables')
    a['env'] = {}
    for k, v in env.items():
        v = str(v)
        if not RE_ENV.fullmatch(k) or k.startswith('KN_') or k == 'PORT':
            raise Error('invalid variable name: %s (PORT is given by the server)' % k)
        if RE_CONTROL.search(v) or len(v) > 8192:
            raise Error('the value of %s must be on one line (write \\n for a new line)' % k)
        a['env'][k] = v
    a['port'] = old['port'] if old else 0
    a['enabled'] = bool(old['enabled']) if old else True
    return a


def free_port(everything):
    used = {a['port'] for apps in everything.values() for a in apps}
    for port in range(PORTS[0], PORTS[1] + 1):
        if port not in used:
            return port
    raise Error('no free port for another application')


def make_sample(root, start):
    """an empty folder gets an application that answers, to start from"""
    os.makedirs(root, exist_ok=True)
    if RE_NPM.fullmatch(start):
        if start != 'npm start':
            return False
        start = 'app.js'
    if os.listdir(root):
        return False
    f = os.path.join(root, start)
    os.makedirs(os.path.dirname(f), exist_ok=True)
    with open(f, 'x', encoding='utf-8') as h:
        h.write("// The server gives the port: always listen on process.env.PORT\n"
                "const http = require('node:http');\n\n"
                "http.createServer((req, res) => {\n"
                "\tres.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });\n"
                "\tres.end(`Node.js ${process.version} works\\n`);\n"
                "}).listen(process.env.PORT);\n")
    with open(os.path.join(root, 'package.json'), 'x', encoding='utf-8') as h:
        json.dump({'name': 'app', 'version': '1.0.0', 'private': True, 'scripts': {'start': 'node ' + start}}, h, indent=2)
    return True


def cmd_app_save(user, text):
    """create or change an application: {name, dir, node, start, mode, domain, path, env, max, new}"""
    p = account(user)
    d = parse(text)
    with lock('apps'):
        everything = all_apps()
        apps = everything.get(user, [])
        old = next((a for a in apps if a['name'] == d.get('name')), None)
        if d.get('new') and old:
            raise Error('there is already an application with this name')
        if not d.get('new') and not old:
            raise Error('no such application')
        a = check_app(p, d, old)
        if not old and isinstance(d.get('max'), int) and len(apps) >= d['max']:
            raise Error('the plan of the account allows %d Node.js applications' % d['max'])
        for u, rows in everything.items():
            for b in rows:
                if a['domain'] and (b['domain'], b['path']) == (a['domain'], a['path']) and (u, b['name']) != (user, a['name']):
                    # the domain may have had another owner: his application no longer answers there
                    if u == user:
                        raise Error('%s%s is already served by the application %s' % (a['domain'], a['path'], b['name']))
        if not old:
            a['port'] = free_port(everything)
        sample = as_user(p, make_sample, home(p) + '/' + a['dir'], a['start'])
        save_apps(user, [a if b is old else b for b in apps] if old else apps + [a])
    account_files(p)
    write_app(p, a)
    systemd_reload()
    if a['enabled'] and not is_suspended(user):
        sh('systemctl', 'reset-failed', unit(user, a['name']))
        sh('systemctl', 'enable', unit(user, a['name']))
        sh('systemctl', 'restart', unit(user, a['name']))
        wait_app(user, a, 6)
    out({'app': states([(user, a)])[0], 'sample': sample, 'old': {'domain': old['domain'], 'path': old['path']} if old else None})


def remove_units(user, name):
    u = unit(user, name)
    base = u[:-len('.service')]
    sh('systemctl', 'disable', '--now', base + '.path', u)
    for f in (u, base + '.path', base + '-restart.service'):
        with contextlib.suppress(OSError):
            os.unlink('%s/%s' % (UNITS, f))
    with contextlib.suppress(OSError):
        os.unlink('%s/env/%s.env' % (STATE, base))
    sh('systemctl', 'reset-failed', u)


def cmd_app_delete(user, name):
    a = find_app(user, name)
    remove_units(user, name)
    with lock('apps'):
        save_apps(user, [b for b in apps_of(user) if b['name'] != name])
    systemd_reload()
    ports()
    out({'app': a})


def systemd_reload():
    sh('systemctl', 'daemon-reload')


def sandbox(p):
    """systemd: the user sees the programs, its own home and nothing of the other accounts"""
    etc = ('resolv.conf hosts host.conf localtime ld.so.cache ld.so.conf ld.so.conf.d nsswitch.conf mime.types protocols services '
           'os-release pki ssl ca-certificates crypto-policies alternatives opt php php.d php.ini my.cnf my.cnf.d mysql gitconfig').split()
    ro = ['-/etc/%s' % x for x in etc]
    d = '%s/accounts/%s' % (BASE, p.pw_name)
    ro += ['%s/%s:/etc/%s' % (d, x, x) for x in ('passwd', 'group')]
    # MariaDB on this server (EL: /var/lib/mysql/mysql.sock, Ubuntu: /run/mysqld)
    ro += ['-/var/lib/mysql/mysql.sock', '-/run/mysqld', '-/run/postgresql', '-/run/systemd/resolve']
    return [
        ('User', p.pw_name), ('Group', grp.getgrgid(p.pw_gid).gr_name), ('Slice', SLICE), ('UMask', '0022'),
        ('NoNewPrivileges', 'yes'), ('CapabilityBoundingSet', ''), ('PrivateTmp', 'yes'), ('PrivateDevices', 'yes'),
        ('ProtectSystem', 'strict'), ('ProtectProc', 'invisible'), ('ProtectKernelTunables', 'yes'),
        ('ProtectKernelModules', 'yes'), ('ProtectKernelLogs', 'yes'), ('ProtectControlGroups', 'yes'),
        ('ProtectClock', 'yes'), ('ProtectHostname', 'yes'), ('RestrictSUIDSGID', 'yes'), ('RestrictRealtime', 'yes'),
        ('RestrictNamespaces', 'yes'), ('LockPersonality', 'yes'),
        ('RestrictAddressFamilies', 'AF_INET AF_INET6 AF_UNIX AF_NETLINK'),
        ('TemporaryFileSystem', '/home:ro /var:ro /run:ro /etc:ro /opt/configs:ro /usr/local/lxlabs:ro /mnt:ro /media:ro /srv:ro'),
        ('BindPaths', home(p)), ('BindReadOnlyPaths', ' '.join(ro)),
        ('TasksMax', '256'), ('CPUQuota', conf()['CPU'] + '%'),
    ]


def quote_unit(v):
    return '"%s"' % str(v).replace('\\', '\\\\').replace('"', '\\"').replace('%', '%%')


def write_app(p, a):
    user, h = p.pw_name, home(p)
    u = unit(user, a['name'])
    base = u[:-len('.service')]
    os.makedirs(STATE + '/env', 0o700, exist_ok=True)
    # systemd reads this file as root and "systemctl show" does not print it: it has passwords
    env = {'HOST': '127.0.0.1', 'HOSTNAME': '127.0.0.1', 'NODE_ENV': a['mode'], 'BASE_PATH': a['path'], **a['env'], 'PORT': a['port']}
    write('%s/env/%s.env' % (STATE, base), ''.join(
        '%s="%s"\n' % (k, re.sub(r'(["\\$`])', r'\\\1', str(v))) for k, v in env.items()), 0o600)
    lines = ['[Unit]', 'Description=Node.js application %s of %s (KloxoNext)' % (a['name'], user), 'After=network-online.target',
             'Wants=network-online.target', 'StartLimitIntervalSec=300', 'StartLimitBurst=10', '', '[Service]', 'Type=exec',
             'EnvironmentFile=%s/env/%s.env' % (STATE, base)]
    for k, v in (('HOME', h), ('USER', user), ('LOGNAME', user), ('KN_NODE', a['node']), ('KN_APP', a['name']),
                 ('KN_APP_DIR', h + '/' + a['dir']), ('KN_APP_START', a['start'])):
        lines.append('Environment=' + quote_unit('%s=%s' % (k, v)))
    lines += ['ExecStartPre=-+/usr/bin/python3 %s/bin/dev/kn_dev.py ports' % KP, 'ExecStart=/bin/bash %s/bin/run-app' % BASE,
              'Restart=always', 'RestartSec=3', 'TimeoutStopSec=15', 'MemoryMax=%sM' % conf()['MEM_MB']]
    lines += ['%s=%s' % kv for kv in sandbox(p)] + ['', '[Install]', 'WantedBy=multi-user.target', '']
    write('%s/%s' % (UNITS, u), '\n'.join(lines))
    # tmp/restart.txt: the usual sign for "start again", after files were put there by FTP or git
    write('%s/%s.path' % (UNITS, base), '\n'.join([
        '[Unit]', 'Description=Restart sign of the Node.js application %s of %s' % (a['name'], user), '', '[Path]',
        'PathChanged=' + quote_unit('%s/%s/tmp/restart.txt' % (h, a['dir']))[1:-1], 'Unit=%s-restart.service' % base, '',
        '[Install]', 'WantedBy=multi-user.target', '']))
    write('%s/%s-restart.service' % (UNITS, base), '\n'.join([
        '[Unit]', 'Description=Restart the Node.js application %s of %s' % (a['name'], user), '', '[Service]', 'Type=oneshot',
        'ExecStart=/usr/bin/systemctl try-restart ' + u, '']))
    ports()
    systemd_reload()
    sh('systemctl', 'enable', base + '.path')
    sh('systemctl', 'restart', base + '.path')


def nft_text(everything):
    rows = [(a['port'], pwd.getpwnam(u).pw_uid) for u, apps in everything.items() for a in apps if known(u)]
    text = 'table inet kloxo_apps\ndelete table inet kloxo_apps\n'
    if not rows:
        return text
    return text + '''table inet kloxo_apps {
	set ports { type inet_service; elements = { %s } }
	set owner { type inet_service . uid; elements = { %s } }
	chain out {
		type filter hook output priority 0; policy accept;
		oifname "lo" tcp sport @ports tcp sport . meta skuid != @owner drop
	}
	chain in {
		type filter hook input priority 0; policy accept;
		tcp dport @ports iifname != "lo" drop
	}
}
''' % (', '.join(str(r[0]) for r in rows), ', '.join('%d . %d' % r for r in rows))


def known(user):
    with contextlib.suppress(KeyError):
        return bool(pwd.getpwnam(user))
    return False


def ports():
    """only the user of an application answers on its port, and only this server reaches it: while an
    application is stopped, another account could take its port and get its visitors"""
    if not shutil.which('nft'):
        return False
    with lock('nft'):
        r = subprocess.run(['nft', '-f', '-'], input=nft_text(all_apps()), universal_newlines=True, stdout=subprocess.PIPE,
                           stderr=subprocess.STDOUT, timeout=20, check=False)
    if r.returncode:
        print('- the ports of the applications are not protected: ' + r.stdout.strip()[:300], file=sys.stderr)
    return not r.returncode


def listening():
    got = set()
    for f in ('/proc/net/tcp', '/proc/net/tcp6'):
        with contextlib.suppress(OSError), open(f, encoding='ascii') as h:
            for x in h.read().splitlines()[1:]:
                c = x.split()
                if c[3] == '0A':
                    got.add(int(c[1].rsplit(':', 1)[1], 16))
    return got


def states(rows):
    """[(user, app)] with what systemd knows about them"""
    if not rows:
        return []
    keys = 'Id,ActiveState,SubState,MemoryCurrent,ActiveEnterTimestamp,NRestarts,Result'
    r = sh('systemctl', 'show', '-p', keys, '--timestamp=unix', *[unit(u, a['name']) for u, a in rows])
    info = {}
    for block in r.stdout.strip().split('\n\n'):
        d = dict(x.split('=', 1) for x in block.splitlines() if '=' in x)
        info[d.get('Id')] = d
    port = listening()
    res = []
    for u, a in rows:
        d = info.get(unit(u, a['name']), {})
        st = d.get('ActiveState', 'inactive')
        mem = d.get('MemoryCurrent', '')
        since = d.get('ActiveEnterTimestamp', '').lstrip('@')
        state = 'stopped'
        if is_suspended(u):
            state = 'suspended'
        elif st == 'active':
            state = 'running' if a['port'] in port else 'silent'
        elif st == 'activating':
            state = 'crashing' if int(d.get('NRestarts') or 0) else 'starting'
        elif st == 'failed':
            state = 'failed'
        res.append({**a, 'user': u, 'state': state, 'memory': int(mem) if mem.isdigit() and st == 'active' else 0,
                    'since': int(since) if since.isdigit() and st == 'active' else 0, 'result': d.get('Result', '')})
    return res


def cmd_apps(user=''):
    rows = [(u, a) for u, apps in all_apps().items() for a in apps if not user or u == user]
    out({'apps': states(rows)})


def wait_app(user, a, seconds=12):
    s = {}
    for _ in range(seconds * 2):
        s = states([(user, a)])[0]
        if s['state'] in ('running', 'failed', 'crashing', 'stopped'):
            break
        time.sleep(0.5)
    return s


def cmd_app_do(user, name, action):
    p = account(user)
    a = find_app(user, name)
    if action not in ('start', 'stop', 'restart'):
        raise Error('unknown action')
    if is_suspended(user):
        raise Error('the account is suspended')
    u = unit(user, name)
    if a['enabled'] != (action != 'stop'):
        with lock('apps'):
            apps = apps_of(user)
            for b in apps:
                if b['name'] == name:
                    b['enabled'] = action != 'stop'
            save_apps(user, apps)
    if action == 'stop':
        sh('systemctl', 'disable', '--now', u)
        out({'app': states([(user, a)])[0]})
        return
    if not os.path.exists('%s/%s' % (UNITS, u)):
        account_files(p)
        write_app(p, a)
    sh('systemctl', 'reset-failed', u)
    sh('systemctl', 'enable', u)
    r = sh('systemctl', 'restart', u)
    if r.returncode:
        raise Error('the application did not start: ' + r.stdout.strip()[:300])
    out({'app': wait_app(user, a)})


def tail(path, limit=64 * 1024):
    if not os.path.isfile(path) or os.path.islink(path):
        return ''
    with open(path, 'rb') as f:
        size = f.seek(0, 2)
        f.seek(max(0, size - limit))
        return f.read().decode('utf-8', 'replace')


def cmd_app_log(user, name):
    p = account(user)
    find_app(user, name)
    out({'log': as_user(p, tail, '%s/logs/nodeapp-%s.log' % (home(p), name))})


def cmd_suspend(user, on='on'):
    """the applications of a suspended account are stopped, and started again with it"""
    if not RE_USER.fullmatch(user) or not os.path.exists(apps_file(user)):
        return
    apps = apps_of(user)
    with lock('apps'):
        save_apps(user, apps, on == 'on')
    if on == 'on':
        sh('systemctl', 'stop', 'kloxo-task-%s.service' % user)
    for a in apps:
        if a['enabled'] or on == 'on':
            sh('systemctl', 'disable' if on == 'on' else 'enable', '--now', unit(user, a['name']))


def cmd_forget(user):
    """the account is removed"""
    if not RE_USER.fullmatch(user):
        return
    if os.path.exists('/run/systemd/transient/kloxo-task-%s.service' % user):
        sh('systemctl', 'stop', 'kloxo-task-%s.service' % user)
    if os.path.exists(apps_file(user)):
        for a in apps_of(user):
            remove_units(user, a['name'])
        with lock('apps'):
            os.unlink(apps_file(user))
        systemd_reload()
        ports()
    shutil.rmtree('%s/accounts/%s' % (BASE, user), ignore_errors=True)


# ------------------------------------------------------------------------- npm / composer from the panel

def task_unit(user):
    return 'kloxo-task-%s.service' % user


def task_running(user):
    return sh('systemctl', 'is-active', task_unit(user)).stdout.strip() in ('active', 'activating')


def cmd_task(user, text):
    """start npm or composer in a folder of the account: {tool, dir, args, node, php}"""
    p = account(user)
    d = parse(text)
    tool = d.get('tool')
    if tool not in ('npm', 'npx', 'composer'):
        raise Error('unknown command')
    if is_suspended(user):
        raise Error('the account is suspended')
    if (tool == 'composer' and not composer_version()) or (tool != 'composer' and not installed()):
        raise Error('not installed on this server')
    rel = inside_home(p, d.get('dir', ''))
    args = str(d.get('args', ''))
    if len(args) > 1000 or RE_CONTROL.search(args):
        raise Error('invalid arguments')
    try:
        argv = shlex.split(args)
    except ValueError as e:
        raise Error('invalid arguments: %s' % e) from None
    env = {'HOME': home(p), 'USER': user, 'LOGNAME': user, 'LANG': 'C.UTF-8', 'NO_COLOR': '1', 'COMPOSER_NO_INTERACTION': '1',
           'npm_config_yes': 'true', 'npm_config_progress': 'false', 'npm_config_fund': 'false', 'KN_TASK_DIR': home(p) + '/' + rel}
    if d.get('node'):
        env['KN_NODE'] = str(major_of(d['node']))
    if d.get('php'):
        if not re.fullmatch(r'php(\d+m)?', str(d['php'])):
            raise Error('invalid PHP version')
        env['KN_PHP'] = str(d['php'])
    with lock('task-' + user):
        if task_running(user):
            raise Error('another command of this account is still running')
        account_files(p)
        sh('systemctl', 'reset-failed', task_unit(user))
        cmd = ['systemd-run', '--quiet', '--collect', '--unit=' + task_unit(user), '--description=%s of %s (KloxoNext)' % (tool, user),
               '-p', 'Type=exec', '-p', 'RuntimeMaxSec=1800', '-p', 'MemoryMax=%sM' % conf()['TASK_MEM_MB'], '-p', 'Nice=5']
        for k, v in sandbox(p):
            cmd += ['-p', '%s=%s' % (k, v)]
        for k, v in env.items():
            cmd += ['-E', '%s=%s' % (k, v)]
        r = sh(*cmd, '--', '/bin/bash', BASE + '/bin/run-task', tool, *argv)
    if r.returncode:
        raise Error('the command could not be started: ' + r.stdout.strip()[-300:])


def cmd_task_status(user):
    p = account(user)
    running = task_running(user)
    log = as_user(p, tail, home(p) + '/logs/kloxo-task.log')
    m = re.search(r'^=== finished, exit (\d+)\s*$', log[-200:], re.M)
    out({'running': running, 'log': log, 'exit': int(m.group(1)) if m and not running else None})


def cmd_task_stop(user):
    account(user)
    sh('systemctl', 'stop', task_unit(user))


def find_projects(root):
    """folders with a package.json or a composer.json"""
    res = []
    end = time.time() + 6
    for d, dirs, files in os.walk(root):
        depth = d[len(root):].count('/')
        dirs[:] = sorted(x for x in dirs if x not in ('node_modules', 'vendor', 'logs', 'mail') and x[0] not in '._') if depth < 5 else []
        kinds = [k for k in ('package.json', 'composer.json') if k in files]
        if kinds:
            item = {'dir': d[len(root):].strip('/'), 'kinds': kinds, 'scripts': []}
            if 'package.json' in kinds and os.path.getsize(d + '/package.json') < 1024 * 1024:
                try:
                    with open(d + '/package.json', encoding='utf-8') as f:
                        s = json.load(f).get('scripts')
                    item['scripts'] = sorted(x for x in s if RE_NPM.fullmatch('npm run ' + x))[:50] if isinstance(s, dict) else []
                except (OSError, ValueError, AttributeError):
                    item['broken'] = True
            res.append(item)
        if len(res) >= 200 or time.time() > end:
            break
    return res


def cmd_projects(user):
    p = account(user)
    out({'projects': as_user(p, find_projects, home(p))})


# ------------------------------------------------------------------------- the command nodeapp of the shells

def cmd_control():
    """one request of /usr/local/bin/nodeapp, on the socket systemd gives as stdin"""
    s = socket.socket(fileno=os.dup(0))
    uid = struct.unpack('3i', s.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize('3i')))[1]
    s.settimeout(10)
    try:
        data = b''
        while not data.endswith(b'\n') and len(data) < 65536:
            x = s.recv(65536)
            if not x:
                break
            data += x
        res = control(pwd.getpwuid(uid).pw_name, json.loads(data.decode()))
    except Error as e:
        res = {'error': str(e)}
    except (KeyError, ValueError, TypeError, OSError):
        res = {'error': 'invalid request'}
    with contextlib.suppress(OSError):
        s.sendall(json.dumps(res).encode() + b'\n')


def control(user, req):
    account(user)
    if conf()['CLIENTS'] != 'on':
        raise Error('Node.js applications are not enabled for the accounts of this server')
    do, name = req.get('do'), str(req.get('name', ''))
    if do == 'list':
        return {'apps': states([(user, a) for a in apps_of(user)])}
    if do in ('start', 'stop', 'restart'):
        find_app(user, name)
        cmd = [sys.executable, os.path.abspath(__file__), 'app-do', user, name, do]
    elif do in ('create', 'set', 'delete'):
        # the domains and the plan are in the database of the panel
        if not os.path.exists(KP + '/etc/conf/kloxo.pass') or os.path.exists(KP + '/etc/conf/slave-db.db'):
            raise Error('on this server applications are created, changed and deleted in the panel')
        f = '%s/req.%s' % (STATE, os.urandom(8).hex())
        write(f, json.dumps(req), 0o600)
        cmd = ['sh', '/script/kn-dev', 'panel', user, do, '@' + f]
    else:
        raise Error('unknown command')
    r = sh(*cmd, timeout=100)
    last = r.stdout.strip().splitlines()[-1] if r.stdout.strip() else ''
    if last.startswith('ERROR='):
        raise Error(last[6:])
    try:
        return json.loads(last)
    except ValueError:
        raise Error('no answer from the panel, try again') from None


# ------------------------------------------------------------------------- setup

def any_installed():
    return bool(installed() or composer_version())


def server_php():
    """the PHP the sites use by default, for composer outside of a site"""
    f = sorted(glob.glob(KP + '/etc/flag/use_php*m.flg'))
    m = re.fullmatch(r'use_(php\d+m)\.flg', os.path.basename(f[0])) if f else None
    return m.group(1) if m else 'php'


def cmd_apply():
    """commands, units and applications as the settings say; also after an update of the panel"""
    if not any_installed() and not os.path.exists(BASE + '/composer/new.phar'):
        remove_commands()
        return
    os.makedirs(STATE, 0o700, exist_ok=True)
    os.makedirs(BASE + '/bin', exist_ok=True)
    os.chmod(BASE, 0o755)  # NOSONAR - read by every account, written by root only
    for f in filter(os.path.isfile, glob.glob(KP + '/file/devtools/bin/*')):
        with open(f, encoding='utf-8') as h:
            write(BASE + '/bin/' + os.path.basename(f), h.read(), 0o755)
    write(BASE + '/php-default', server_php() + '\n')
    have = {'node': bool(installed()), 'composer': bool(composer_version())}
    for name, target in COMMANDS.items():
        want = have['composer'] if name == 'composer' else have['node']
        path = '%s/%s' % (BIN, name)
        ours = os.path.islink(path) and os.readlink(path).startswith(BASE + '/')
        if want and (ours or not os.path.lexists(path)):
            link('%s/bin/%s' % (BASE, target), path)
        elif want:
            print('- %s is not from KloxoNext and was kept' % path)
        elif ours:
            os.unlink(path)
    with open(KP + '/file/devtools/profile.sh', encoding='utf-8') as h:
        write('/etc/profile.d/kloxo-dev.sh', h.read())
    c = conf()
    write('%s/%s' % (UNITS, SLICE), '[Unit]\nDescription=Node.js applications and npm / composer of the accounts (KloxoNext)\n\n'
          '[Slice]\nMemoryMax=%s%%\n' % c['TOTAL_PCT'])
    write(UNITS + '/kloxo-dev.socket', '[Unit]\nDescription=KloxoNext - the command nodeapp\n\n[Socket]\n'
          'ListenStream=%s/control.sock\nSocketMode=0666\nDirectoryMode=0755\nAccept=yes\nMaxConnections=32\n\n'
          '[Install]\nWantedBy=sockets.target\n' % RUN)
    write(UNITS + '/kloxo-dev@.service', '[Unit]\nDescription=KloxoNext - the command nodeapp\nCollectMode=inactive-or-failed\n\n'
          '[Service]\nExecStart=/usr/bin/python3 %s/bin/dev/kn_dev.py control\nStandardInput=socket\n'
          'StandardOutput=journal\nStandardError=journal\nRuntimeMaxSec=130\n' % KP)
    write(UNITS + '/kloxo-dev-update.service', '[Unit]\nDescription=KloxoNext - new releases of Node.js and Composer\n'
          'After=network-online.target\n\n[Service]\nType=oneshot\nExecStart=/bin/bash /script/kn-dev auto-update\n')
    write(UNITS + '/kloxo-dev-update.timer', '[Unit]\nDescription=KloxoNext - new releases of Node.js and Composer\n\n[Timer]\n'
          'OnCalendar=Sun 04:00\nRandomizedDelaySec=2h\nPersistent=true\n\n[Install]\nWantedBy=timers.target\n')
    for user, apps in all_apps().items():
        with contextlib.suppress(Error):
            p = account(user)
            account_files(p)
            for a in apps:
                write_app(p, a)
    systemd_reload()
    sh('systemctl', 'enable', '--now', 'kloxo-dev.socket', 'kloxo-dev-update.timer')
    # limits of what runs already
    sh('systemctl', 'set-property', '--runtime', SLICE, 'MemoryMax=%s%%' % c['TOTAL_PCT'])
    sh('sh', '/script/kn-jail', 'refresh')


def remove_commands():
    sh('systemctl', 'disable', '--now', 'kloxo-dev.socket', 'kloxo-dev-update.timer')
    for f in ('kloxo-dev.socket', 'kloxo-dev@.service', 'kloxo-dev-update.service', 'kloxo-dev-update.timer'):
        with contextlib.suppress(OSError):
            os.unlink('%s/%s' % (UNITS, f))
    for name in COMMANDS:
        path = '%s/%s' % (BIN, name)
        if os.path.islink(path) and os.readlink(path).startswith(BASE + '/'):
            os.unlink(path)
    with contextlib.suppress(OSError):
        os.unlink('/etc/profile.d/kloxo-dev.sh')
    systemd_reload()


def cmd_status(*_):
    have = installed()
    try:
        index, error = node_index(), ''
    except Error as e:
        index, error = [], str(e)
    rows = {r['major']: dict(r, installed='') for r in index}
    for m, v in have.items():
        rows.setdefault(m, {'major': m, 'version': v, 'lts': False, 'date': ''})['installed'] = v
    apps = states([(u, a) for u, x in all_apps().items() for a in x])
    out({'node': [rows[k] for k in sorted(rows, reverse=True)], 'default': default_node(), 'composer': composer_version(),
         'enabled': any_installed(), 'conf': conf(), 'apps': apps, 'error': error, 'nft': bool(shutil.which('nft')),
         'commands': [n for n in COMMANDS if os.path.lexists(BIN + '/' + n)
                      and not (os.path.islink(BIN + '/' + n) and os.readlink(BIN + '/' + n).startswith(BASE + '/'))]})


def cmd_versions(user=''):
    """for the pages of the clients, without asking nodejs.org"""
    out({'node': sorted(installed(), reverse=True), 'default': default_node(), 'account': account_node(user) if user else 0,
         'composer': composer_version(), 'clients': conf()['CLIENTS'] == 'on'})


def cmd_ports():
    ports()


COMMAND = re.compile(r'[a-z]+(-[a-z]+)*')


def main(argv):
    fn = globals().get('cmd_' + argv[0].replace('-', '_')) if argv and COMMAND.fullmatch(argv[0]) else None
    if not fn:
        print('ERROR=unknown command')
        return 2
    try:
        fn(*argv[1:])
        return 0
    except Error as e:
        print('ERROR=%s' % e)
    except TypeError as e:
        if 'positional argument' not in str(e):
            raise
        print('ERROR=wrong number of arguments')
    except subprocess.TimeoutExpired:
        print('ERROR=the server did not answer in time')
    return 1


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
