#!/usr/bin/python3
"""KloxoNext - antivirus of the server (Admin > Security > Antivirus).

ClamAV (clamd) finds the viruses; this program decides what is scanned and what happens:

  daemon   the service kloxo-clamav:
             - file monitor: every file written below /home (FTP, uploads of the sites, File
               Manager, SSH, mailboxes) and in the temporary folders is scanned as soon as it
               is closed (fanotify on the whole file system, no per-directory watches)
             - mail filter (milter of Postfix): every message, received or sent, is scanned
               before it is accepted
             - scheduled scans, removal of the old quarantined files
  scan     one full scan (or of one folder), started by the panel or by the schedule
  list / act / status / forget   used by the panel, JSON on one line

Everything found is an event in /var/lib/kloxo-clamav/events.db with its owners (the hosting
account of a file, the domains of a message), so a client sees only what is about it.

The folders belong to the clients while this runs as root: a path is always walked without
following links, and a file is removed only when it is still the one that was scanned.

Use 'sh /script/kn-clamav' instead of calling this file.
"""

import array
import ctypes
import glob
import hashlib
import heapq
import json
import os
import pwd
import re
import secrets
import shutil
import signal
import socket
import sqlite3
import stat
import struct
import subprocess
import sys
import tempfile
import threading
import time

KLOXO = '/usr/local/lxlabs/kloxo'
CONF = KLOXO + '/etc/conf/clamav.conf'
DATA = '/var/lib/kloxo-clamav'
DB = DATA + '/events.db'
QDIR = DATA + '/quarantine'
TMP = DATA + '/tmp'
SCANF = DATA + '/scan.json'
DAEMONF = DATA + '/daemon.json'
MILTER_SOCK = '/var/spool/postfix/kloxo-av/milter.sock'
TOKEN_HEADER = 'X-KN-Virus-Id'

HOME = '/home'
HOME_REAL = os.path.realpath(HOME)
VMAIL = HOME + '/vmail'
CLIENTS = HOME + '/kloxo/client'
PANEL_TMP = KLOXO + '/init/tmp'

# folders everybody may write to: only watched, this program never creates files there
PUBLIC_TMP = ('/tmp', '/var/tmp')  # NOSONAR

# what the monitor looks at; the first item is also what a full scan walks
ROOTS = (HOME,) + PUBLIC_TMP + (PANEL_TMP,)

DEFAULTS = {
    'FILES': 'on',               # file monitor
    'MAIL': 'on',                # mail filter
    'FILE_ACTION': 'quarantine',  # quarantine | alert
    'MAIL_ACTION': 'quarantine',  # quarantine | reject | alert
    'SCHEDULE': 'weekly',        # off | daily | weekly
    'SCAN_HOUR': '3',
    'KEEP_DAYS': '30',
    'MAX_MB': '50',
    'EXCLUDE': '',               # paths, comma separated
}

RECORD_DAYS = 365      # the records themselves (the files: KEEP_DAYS)
COOLDOWN = 10          # seconds between two scans of a file written again and again
MAX_PENDING = 30000

# status of an event -> what may be done with it
ACTIONS = {
    'quarantined': ('restore', 'delete'),
    'alert': ('quarantine', 'delete', 'ignore'),
    'failed': ('quarantine', 'delete', 'ignore'),
    'restored': ('quarantine',),
    'ignored': ('quarantine',),
}


class ClamdDown(Exception):
    pass


class ActionError(Exception):
    pass


def log(msg):
    print(msg, flush=True)


def load_conf():
    conf = dict(DEFAULTS)

    try:
        with open(CONF) as f:
            for line in f:
                k, sep, v = line.strip().partition('=')

                if sep and k in conf:
                    conf[k] = v
    except OSError:
        pass

    return conf


def conf_int(conf, key):
    try:
        return int(conf[key])
    except ValueError:
        return int(DEFAULTS[key])


def write_json(path, data):
    tmp = '%s.%d' % (path, os.getpid())

    with open(tmp, 'w') as f:
        json.dump(data, f)

    os.replace(tmp, path)


def read_json(path):
    try:
        with open(path) as f:
            d = json.load(f)

        return d if isinstance(d, dict) else {}
    except (OSError, ValueError):
        return {}


# ---------------------------------------------------------------------- clamd


def clamd_sockets():
    return ('/run/clamd.scan/clamd.sock', '/run/clamav/clamd.ctl')


def clamd_connect(timeout=120):
    for path in clamd_sockets():
        s = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        s.settimeout(timeout)

        try:
            s.connect(path)

            return s
        except OSError:
            s.close()

    raise ClamdDown('clamd does not answer')


def clamd_reply(s):
    buf = b''

    while not buf.endswith(b'\0'):
        part = s.recv(4096)

        if not part:
            break

        buf += part

    return buf.rstrip(b'\0').decode('utf-8', 'replace').strip()


def clamd_command(cmd, timeout=5):
    s = clamd_connect(timeout)

    try:
        s.sendall(b'z' + cmd.encode() + b'\0')

        return clamd_reply(s)
    except OSError as e:
        raise ClamdDown(str(e))
    finally:
        s.close()


def parse_reply(r):
    """signature, '' when clean, None when clamd could not read the file"""
    if r.endswith(' FOUND'):
        sig = r[:-6].split(': ', 1)[-1]

        return re.sub(r'[^A-Za-z0-9._()/ -]', '_', sig)[:120] or 'unknown'

    return '' if r.endswith('OK') else None


def scan_fd(fd, max_bytes):
    """signature found in the open file, '' when clean"""
    r = None
    s = clamd_connect()

    try:
        # the open file itself: clamd needs no rights on the folders of the clients
        s.sendall(b'zFILDES\0')
        s.sendmsg([b'\0'], [(socket.SOL_SOCKET, socket.SCM_RIGHTS, array.array('i', [fd]))])
        r = parse_reply(clamd_reply(s))
    except OSError:
        r = None
    finally:
        s.close()

    if r is not None:
        return r

    # refused (AppArmor, SELinux): send the content
    s = clamd_connect()

    try:
        s.sendall(b'zINSTREAM\0')
        off = 0

        while off < max_bytes:
            part = os.pread(fd, 1 << 18, off)

            if not part:
                break

            s.sendall(struct.pack('!I', len(part)) + part)
            off += len(part)

        s.sendall(struct.pack('!I', 0))
        r = parse_reply(clamd_reply(s))
    except OSError as e:
        raise ClamdDown(str(e))
    finally:
        s.close()

    return r or ''


# ---------------------------------------------------------------------- events


SCHEMA = """
CREATE TABLE IF NOT EXISTS event (
    id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, first_ts INTEGER NOT NULL,
    hits INTEGER NOT NULL DEFAULT 1, kind TEXT NOT NULL, source TEXT NOT NULL,
    path TEXT NOT NULL DEFAULT '', signature TEXT NOT NULL, size INTEGER, sha256 TEXT,
    status TEXT NOT NULL, uid INTEGER, gid INTEGER, mode INTEGER, mtime INTEGER,
    sender TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
    token TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '');
CREATE INDEX IF NOT EXISTS event_ts ON event (ts);
CREATE INDEX IF NOT EXISTS event_sha ON event (sha256, path);
CREATE INDEX IF NOT EXISTS event_token ON event (token);
CREATE TABLE IF NOT EXISTS owner (
    event_id INTEGER NOT NULL, type TEXT NOT NULL, name TEXT NOT NULL,
    addr TEXT NOT NULL DEFAULT '', role TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '',
    UNIQUE (event_id, type, name, addr, role));
CREATE INDEX IF NOT EXISTS owner_name ON owner (type, name);
CREATE TABLE IF NOT EXISTS history (
    event_id INTEGER NOT NULL, ts INTEGER NOT NULL, who TEXT NOT NULL, action TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '');
CREATE INDEX IF NOT EXISTS history_event ON history (event_id);
CREATE TABLE IF NOT EXISTS allowed (sha256 TEXT PRIMARY KEY, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT);
"""

_local = threading.local()


def db():
    if getattr(_local, 'db', None) is None:
        for d in (DATA, QDIR, TMP):
            os.makedirs(d, 0o700, exist_ok=True)

        c = sqlite3.connect(DB, timeout=30)
        c.row_factory = sqlite3.Row
        c.execute('PRAGMA journal_mode=WAL')
        c.executescript(SCHEMA)
        os.chmod(DB, 0o600)
        _local.db = c

    return _local.db


def meta_get(k):
    r = db().execute('SELECT v FROM meta WHERE k = ?', (k,)).fetchone()

    return r['v'] if r else ''


def meta_set(k, v):
    with db() as c:
        c.execute('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)', (k, str(v)))


def add_history(c, eid, who, action, note=''):
    c.execute('INSERT INTO history (event_id, ts, who, action, note) VALUES (?, ?, ?, ?, ?)',
              (eid, int(time.time()), who, action, note))


def add_owners(c, eid, owners):
    for o in owners:
        c.execute('INSERT OR IGNORE INTO owner (event_id, type, name, addr, role) VALUES (?, ?, ?, ?, ?)',
                  (eid, o[0], o[1], o[2], o[3]))


def is_allowed(sha):
    return db().execute('SELECT 1 FROM allowed WHERE sha256 = ?', (sha,)).fetchone() is not None


def allow(c, sha):
    if sha:
        c.execute('INSERT OR REPLACE INTO allowed (sha256, ts) VALUES (?, ?)', (sha, int(time.time())))


def qfile(eid):
    return '%s/%d' % (QDIR, eid)


def insert_event(c, **f):
    now = int(time.time())
    f.setdefault('ts', now)
    f.setdefault('first_ts', now)
    # the column names are the keyword arguments of the calls below, never outside data
    cols = ', '.join(f)
    marks = ', '.join('?' * len(f))

    return c.execute('INSERT INTO event (%s) VALUES (%s)' % (cols, marks), tuple(f.values())).lastrowid


# ---------------------------------------------------------------------- paths


def norm(path):
    """/home/... also where /home is a link to another disk"""
    if HOME_REAL != HOME and (path == HOME_REAL or path.startswith(HOME_REAL + '/')):
        return HOME + path[len(HOME_REAL):]

    return path


def below(path, root):
    return path == root or path.startswith(root + '/')


def wanted(path, conf):
    """scan this path?"""
    p = norm(path)

    if not any(below(p, r) for r in ROOTS):
        return False

    if below(p, VMAIL) and not re.search(r'/(cur|new|tmp)/[^/]+$', p):
        return False      # indexes and filters of Dovecot

    for x in conf['EXCLUDE'].split(','):
        x = x.strip().rstrip('/')

        if x and below(p, x):
            return False

    return True


def open_parent(path):
    """open the folder of path without following a link below the trusted root"""
    p = norm(path)

    for root in ROOTS:
        if below(p, root) and p != root:
            break
    else:
        raise ActionError('outside the scanned folders')

    parts = p[len(root) + 1:].split('/')

    if any(x in ('', '.', '..') for x in parts):
        raise ActionError('invalid path')

    fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)

    try:
        for x in parts[:-1]:
            n = os.open(x, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=fd)
            os.close(fd)
            fd = n
    except OSError:
        os.close(fd)

        raise

    return fd, parts[-1]


def same_file(dfd, name, st):
    n = os.stat(name, dir_fd=dfd, follow_symlinks=False)

    return stat.S_ISREG(n.st_mode) and (n.st_dev, n.st_ino) == (st.st_dev, st.st_ino)


def unlink_scanned(fd, st):
    """remove the open file; False when it is gone already"""
    for _ in range(5):
        path = os.readlink('/proc/self/fd/%d' % fd)

        if os.fstat(fd).st_nlink == 0:
            return False

        cand = [path]

        # /tmp of a service with PrivateTmp is seen as /tmp from inside only
        for t in PUBLIC_TMP:
            if below(path, t):
                cand += [d + path[len(t):] for d in glob.glob(t + '/systemd-private-*/tmp')]

        for p in cand:
            try:
                dfd, name = open_parent(p)
            except (OSError, ActionError):
                continue

            try:
                if same_file(dfd, name, st):
                    os.unlink(name, dir_fd=dfd)

                    return True
            except FileNotFoundError:
                pass
            finally:
                os.close(dfd)

        time.sleep(0.2)      # renamed meanwhile

    raise ActionError('the file could not be removed')


def account_of_uid(uid):
    try:
        p = pwd.getpwuid(uid)
    except KeyError:
        return ''

    h = norm(p.pw_dir)

    return h.split('/')[2] if h.startswith(HOME + '/') and h != HOME + '/' else ''


def owners_of(path, uid):
    p = norm(path)
    parts = p.split('/')      # '', 'home', x, y ...

    if below(p, VMAIL) and len(parts) > 4:
        return [('domain', parts[3].lower(), '%s@%s' % (parts[4], parts[3]), 'mailbox')]

    if below(p, CLIENTS) and len(parts) > 4:
        return [('account', parts[4], '', '')]

    if below(p, HOME + '/httpd') and len(parts) > 3:
        return [('domain', parts[3].lower(), '', '')]

    if below(p, HOME) and len(parts) > 3:
        return [('account', parts[2], '', '')]

    a = account_of_uid(uid) if uid else ''

    return [('account', a, '', '')] if a else []


def sha_of(fd):
    h = hashlib.sha256()
    off = 0

    while True:
        part = os.pread(fd, 1 << 20, off)

        if not part:
            return h.hexdigest()

        h.update(part)
        off += len(part)


def copy_to_quarantine(fd, eid):
    out = os.open(qfile(eid), os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600)

    try:
        off = 0

        while True:
            part = os.pread(fd, 1 << 20, off)

            if not part:
                break

            off += os.write(out, part)

        os.fsync(out)
    finally:
        os.close(out)


# ---------------------------------------------------------------------- an infected file


def mail_token(fd):
    """the mark of this program in the headers of a delivered message"""
    head = os.pread(fd, 1 << 17, 0)
    m = re.search(rb'^' + TOKEN_HEADER.encode() + rb':[ \t]*([0-9a-f]{40})\r?$',
                  head.replace(b'\r\n', b'\n').split(b'\n\n', 1)[0], re.M | re.I)

    return m.group(1).decode() if m else ''


def known_mail(fd, path):
    """a message delivered on purpose (released, or 'deliver and alert'): no new alert"""
    tok = mail_token(fd)

    if not tok:
        return False

    c = db()
    e = c.execute("SELECT id, status FROM event WHERE token = ? AND source = 'mail'", (tok,)).fetchone()

    if not e or e['status'] not in ('released', 'alert', 'ignored', 'restored'):
        return False

    if e['status'] == 'alert':
        # remember where the copy is, for the actions of the administrator
        o = owners_of(path, 0)

        if o:
            with c:
                add_owners(c, e['id'], o)
                c.execute('UPDATE owner SET path = ? WHERE event_id = ? AND name = ? AND addr = ? AND role = ?',
                          (norm(path), e['id'], o[0][1], o[0][2], o[0][3]))

    return True


def handle_infected(fd, path, sig, source, conf):
    st = os.fstat(fd)
    sha = sha_of(fd)
    is_mail = below(norm(path), VMAIL)

    if is_allowed(sha) or (is_mail and known_mail(fd, path)):
        return False

    action = conf['MAIL_ACTION' if is_mail else 'FILE_ACTION']
    quarantine = (action != 'alert')
    path = norm(path)
    c = db()
    now = int(time.time())

    # the same file at the same place again: one line with a counter, not hundreds
    old = c.execute("SELECT id, status FROM event WHERE sha256 = ? AND path = ? AND source <> 'mail'"
                    " AND ((status IN ('alert', 'failed')) OR (status = 'quarantined' AND ts > ?))"
                    ' ORDER BY id DESC LIMIT 1', (sha, path, now - 86400)).fetchone()

    with c:
        if old:
            eid = old['id']
            c.execute('UPDATE event SET ts = ?, hits = hits + 1 WHERE id = ?', (now, eid))
        else:
            eid = insert_event(c, kind='mail' if is_mail else 'file', source=source, path=path,
                               signature=sig, size=st.st_size, sha256=sha, status='alert', uid=st.st_uid,
                               gid=st.st_gid, mode=stat.S_IMODE(st.st_mode), mtime=int(st.st_mtime))
            add_owners(c, eid, owners_of(path, st.st_uid))
            add_history(c, eid, 'antivirus', 'found')

    log('FOUND %s in %s (event %d)' % (sig, path, eid))

    if quarantine:
        try:
            quarantine_open_file(eid, fd, st, 'antivirus', log_it=not old)
        except (OSError, ActionError) as e:
            with c:
                c.execute("UPDATE event SET status = 'failed', note = ? WHERE id = ?", (str(e), eid))
                add_history(c, eid, 'antivirus', 'failed', str(e))

    return True


def quarantine_open_file(eid, fd, st, who, log_it=True):
    copy_to_quarantine(fd, eid)

    try:
        gone = not unlink_scanned(fd, st)
    except (OSError, ActionError):
        os.unlink(qfile(eid))

        raise

    c = db()

    with c:
        c.execute("UPDATE event SET status = 'quarantined', note = '', uid = ?, gid = ?, mode = ?, mtime = ?"
                  ' WHERE id = ?', (st.st_uid, st.st_gid, stat.S_IMODE(st.st_mode), int(st.st_mtime), eid))

        if log_it:
            add_history(c, eid, who, 'quarantined', 'its owner had removed it already' if gone else '')


def scan_open_file(fd, source, conf):
    """scan an open file of the watched folders; True when infected"""
    st = os.fstat(fd)
    limit = conf_int(conf, 'MAX_MB') << 20

    if not stat.S_ISREG(st.st_mode) or st.st_size == 0 or st.st_size > limit or st.st_nlink == 0:
        return False

    sig = scan_fd(fd, limit)

    if not sig or os.fstat(fd).st_nlink == 0:
        return False

    path = os.readlink('/proc/self/fd/%d' % fd)

    return handle_infected(fd, path, sig, source, conf) if wanted(path, conf) else False


# ---------------------------------------------------------------------- file monitor


FAN_CLOEXEC, FAN_NONBLOCK, FAN_UNLIMITED_QUEUE = 0x1, 0x2, 0x10
FAN_MARK_ADD, FAN_MARK_MOUNT, FAN_MARK_FILESYSTEM = 0x1, 0x10, 0x100
FAN_CLOSE_WRITE, FAN_Q_OVERFLOW = 0x8, 0x4000
O_LARGEFILE = 0o100000
O_NOATIME = 0o1000000
AT_FDCWD = -100


def scanner_uids():
    out = set()

    for n in ('clamscan', 'clamav', 'clamupdate'):
        try:
            out.add(pwd.getpwnam(n).pw_uid)
        except KeyError:
            pass

    return out


class Monitor:
    def __init__(self, daemon):
        self.d = daemon
        self.scanner = scanner_uids()      # clamd unpacks archives in /tmp: not files of the users
        self.fd = -1
        self.error = ''
        self.marked = set()
        self.pending = {}      # (dev, inode) -> open file
        self.heap = []
        self.last = {}
        self.cond = threading.Condition()
        self.scanned = 0

    def start(self):
        libc = ctypes.CDLL(None, use_errno=True)
        self.mark_call = libc.fanotify_mark
        self.mark_call.argtypes = [ctypes.c_int, ctypes.c_uint, ctypes.c_uint64, ctypes.c_int, ctypes.c_char_p]
        self.fd = libc.fanotify_init(FAN_CLOEXEC | FAN_UNLIMITED_QUEUE,
                                     os.O_RDONLY | os.O_CLOEXEC | O_LARGEFILE | O_NOATIME)

        if self.fd < 0:
            self.error = os.strerror(ctypes.get_errno())

            return False

        self.refresh()

        if not self.marked:
            return False

        # A process of its own reads the events: each one is an open file, also of our own
        # database, and closing any handle of it in this process would drop the locks of SQLite.
        # Only the files to scan are passed on.
        here, there = socket.socketpair(socket.AF_UNIX, socket.SOCK_SEQPACKET)
        me = os.getpid()

        if os.fork() == 0:
            here.close()

            try:
                self.read_loop(there, (me, os.getpid()))
            except Exception as e:      # noqa: the parent sees the closed socket
                log('monitor: %s: %s' % (type(e).__name__, e))

            os._exit(1)

        there.close()
        threading.Thread(target=self.receive_loop, args=(here,), daemon=True).start()

        return True

    def receive_loop(self, sock):
        while True:
            data, fds, _, _ = socket.recv_fds(sock, 16, 4)

            if not data:
                log('monitor: the reader stopped, the service starts again')
                os._exit(1)

            if data == b'missed':
                self.d.missed()

            for fd in fds:
                try:
                    keep = self.add(fd, os.readlink('/proc/self/fd/%d' % fd))
                except OSError:
                    keep = False

                if not keep:
                    os.close(fd)

    def refresh(self):
        """the file systems below the watched folders (also disks mounted later)"""
        paths = [os.path.realpath(r) for r in ROOTS if os.path.isdir(r)]

        try:
            with open('/proc/self/mountinfo') as f:
                for line in f:
                    f1 = line.split(' - ')
                    mp = f1[0].split()[4].encode().decode('unicode_escape')
                    fs = f1[1].split()[0]

                    if below(mp, HOME_REAL) and fs not in ('proc', 'sysfs', 'devtmpfs', 'devpts', 'cgroup2'):
                        paths.append(mp)
        except (OSError, IndexError, UnicodeDecodeError):
            pass

        for p in paths:
            try:
                dev = os.stat(p).st_dev
            except OSError:
                continue

            if dev in self.marked:
                continue

            for how in (FAN_MARK_FILESYSTEM, FAN_MARK_MOUNT):
                if self.mark_call(self.fd, FAN_MARK_ADD | how, FAN_CLOSE_WRITE, AT_FDCWD, os.fsencode(p)) == 0:
                    self.marked.add(dev)

                    break
            else:
                self.error = '%s: %s' % (p, os.strerror(ctypes.get_errno()))

    def read_loop(self, sock, own):
        meta = struct.Struct('=IBBHQii')

        while True:
            try:
                buf = os.read(self.fd, 1 << 18)
            except InterruptedError:
                continue
            except OSError as e:      # e.g. no free file handle: catch up by date
                log('monitor: %s' % e)
                sock.send(b'missed')
                time.sleep(1)

                continue

            off = 0

            while off + meta.size <= len(buf):
                size, _, _, _, mask, fd, pid = meta.unpack_from(buf, off)
                off += size

                if mask & FAN_Q_OVERFLOW:
                    sock.send(b'missed')

                if fd < 0:
                    continue

                try:
                    if pid not in own and wanted(os.readlink('/proc/self/fd/%d' % fd), self.d.conf):
                        socket.send_fds(sock, [b'file'], [fd])
                except FileNotFoundError:
                    pass
                finally:
                    os.close(fd)

    def add(self, fd, path):
        st = os.fstat(fd)

        if not stat.S_ISREG(st.st_mode) or st.st_size == 0 or st.st_nlink == 0 or st.st_uid in self.scanner:
            return False

        key = (st.st_dev, st.st_ino)
        now = time.time()

        with self.cond:
            if key in self.pending:
                return False

            if len(self.pending) >= MAX_PENDING:
                self.d.missed()

                return False

            # a message is renamed from tmp/ to new/ right after it is written
            when = max(now + (1 if below(norm(path), VMAIL) else 0), self.last.get(key, 0) + COOLDOWN)
            self.pending[key] = fd
            heapq.heappush(self.heap, (when, key))
            self.cond.notify()

        return True

    def take(self):
        with self.cond:
            while True:
                wait = 60

                if self.heap:
                    wait = self.heap[0][0] - time.time()

                    if wait <= 0:
                        _, key = heapq.heappop(self.heap)

                        if len(self.last) > 50000:
                            old = time.time() - COOLDOWN
                            self.last = {k: t for k, t in self.last.items() if t > old}

                        self.last[key] = time.time()

                        return self.pending.pop(key)

                self.cond.wait(min(wait, 60))

    def worker(self):
        while True:
            fd = self.take()

            try:
                while True:
                    try:
                        scan_open_file(fd, 'monitor', self.d.conf)
                        self.scanned += 1

                        break
                    except ClamdDown:      # starting, or loading new signatures
                        time.sleep(3)
            except Exception as e:      # noqa: one bad file never stops the monitor
                log('monitor: %s: %s' % (type(e).__name__, e))
            finally:
                os.close(fd)


# ---------------------------------------------------------------------- mail filter (milter)


SMFIF_ADDHDRS = 0x1
SMFIP_NOHELO, SMFIP_NOUNKNOWN, SMFIP_NODATA = 0x2, 0x100, 0x200


class MailSession:
    def __init__(self, conn, daemon):
        self.c = conn
        self.d = daemon
        self.local = False
        self.reset()

    def reset(self):
        self.sender = ''
        self.rcpts = []
        self.auth = ''
        self.subject = ''
        self.token = ''
        self.body = None
        self.size = 0
        self.skip = False

    def close(self):
        if self.body:
            self.body.close()
            self.body = None

    def recv(self, n):
        buf = b''

        while len(buf) < n:
            part = self.c.recv(min(n - len(buf), 1 << 16))

            if not part:
                raise EOFError

            buf += part

        return buf

    def send(self, cmd, data=b''):
        self.c.sendall(struct.pack('!I', len(data) + 1) + cmd + data)

    def write(self, data):
        if self.skip:
            return

        if self.body is None:
            self.body = tempfile.TemporaryFile(dir=TMP)

        self.size += len(data)

        if self.size > conf_int(self.d.conf, 'MAX_MB') << 20:
            self.skip = True      # over the limit of the scanner

            return

        self.body.write(data)

    @staticmethod
    def addr(b):
        return b.split(b'\0', 1)[0].decode('utf-8', 'replace').strip().strip('<>')[:320]

    def run(self):
        while True:
            n = struct.unpack('!I', self.recv(4))[0]

            if n < 1 or n > 1 << 24:
                return

            data = self.recv(n)
            cmd, data = data[:1], data[1:]

            if cmd == b'Q':
                return

            if cmd == b'O':
                ver, act, proto = struct.unpack('!III', data[:12])
                self.send(b'O', struct.pack('!III', min(ver, 6), act & SMFIF_ADDHDRS,
                                            proto & (SMFIP_NOHELO | SMFIP_NOUNKNOWN | SMFIP_NODATA)))
            elif cmd == b'D':
                self.macros(data)
            elif cmd in (b'A', b'K'):
                self.close()
                self.reset()
            elif cmd == b'E':
                if data:
                    self.write(data)

                self.finish()
                self.close()
                self.reset()
            else:
                self.collect(cmd, data)
                self.send(b'c')

    def macros(self, data):
        if data[:1] == b'M':
            p = data[1:].split(b'\0')

            for k, v in zip(p[::2], p[1::2]):
                if k == b'{auth_authen}':
                    self.auth = v.decode('utf-8', 'replace')

    def collect(self, cmd, data):
        if cmd == b'C':
            # host \0 family port(2) address \0
            rest = data.split(b'\0', 1)[-1]
            a = rest[3:].rstrip(b'\0').decode('ascii', 'replace') if rest[:1] in (b'4', b'6') else ''
            self.local = a in ('127.0.0.1', '::1', 'IPv6:::1') or rest[:1] in (b'L', b'U')
        elif cmd == b'M':
            auth = self.auth
            self.close()
            self.reset()
            self.auth = auth
            self.sender = self.addr(data)
        elif cmd == b'R':
            self.rcpts.append(self.addr(data))
        elif cmd == b'L':
            name, value = (data.split(b'\0') + [b''])[:2]
            low = name.lower()

            if low == b'subject':
                self.subject = value.decode('utf-8', 'replace').strip()[:300]
            elif low == TOKEN_HEADER.lower().encode():
                self.token = value.decode('ascii', 'replace').strip()

            self.write(name + b': ' + value.lstrip(b' ').replace(b'\r\n', b'\n').replace(b'\n', b'\r\n') + b'\r\n')
        elif cmd == b'N':
            self.write(b'\r\n')
        elif cmd == b'B':
            self.write(data)

    def released(self):
        """a message the administrator let go: accepted once"""
        if not re.match(r'^[0-9a-f]{40}$', self.token):
            return False

        with db() as c:
            return c.execute("UPDATE event SET note = '' WHERE token = ? AND status = 'released' AND note = 'sending'",
                             (self.token,)).rowcount == 1

    def finish(self):
        if self.body is None or self.skip or self.released():
            self.send(b'a')

            return

        self.body.flush()

        try:
            sig = scan_fd(self.body.fileno(), self.size)
        except ClamdDown as e:
            # mail never waits for the scanner; the monitor checks the mailbox later
            log('mail: not scanned (%s)' % e)
            self.send(b'a')

            return

        self.d.mails += 1

        if not sig:
            self.send(b'a')

            return

        self.infected(sig)

    def owners(self):
        out = []

        for r in self.rcpts:
            if '@' in r:
                out.append(('domain', r.rsplit('@', 1)[1].lower(), r, 'to'))

        # the sender is known only when it signed in, or sends from this server
        s = self.auth if '@' in self.auth else (self.sender if self.local else '')

        if '@' in s:
            out.append(('domain', s.rsplit('@', 1)[1].lower(), s, 'from'))

        return out

    def infected(self, sig):
        action = self.d.conf['MAIL_ACTION']
        fd = self.body.fileno()
        token = secrets.token_hex(20)
        c = db()

        with c:
            eid = insert_event(c, kind='mail', source='mail', signature=sig, size=self.size, sha256=sha_of(fd),
                               status={'reject': 'rejected'}.get(action, 'alert'), sender=self.auth or self.sender,
                               subject=self.subject, token=token)
            add_owners(c, eid, self.owners())
            add_history(c, eid, 'antivirus', 'found')

        log('FOUND %s in a message from <%s> to %s (event %d)' % (sig, self.sender, ','.join(self.rcpts), eid))

        if action == 'reject':
            with c:
                add_history(c, eid, 'antivirus', 'rejected')

            self.send(b'y', b'550 5.7.1 Message rejected: virus found (' + sig.encode() + b')\0')
        elif action == 'alert':
            with c:
                add_history(c, eid, 'antivirus', 'delivered')

            self.send(b'h', b'X-Virus-Status\0Infected (' + sig.encode() + b')\0')
            self.send(b'h', TOKEN_HEADER.encode() + b'\0' + token.encode() + b'\0')
            self.send(b'a')
        else:
            try:
                copy_to_quarantine(fd, eid)
            except OSError as e:
                with c:
                    c.execute("UPDATE event SET status = 'rejected', note = ? WHERE id = ?", (str(e), eid))
                    add_history(c, eid, 'antivirus', 'failed', 'the sender will try again: %s' % e)

                self.send(b't')

                return

            with c:
                c.execute("UPDATE event SET status = 'quarantined' WHERE id = ?", (eid,))
                add_history(c, eid, 'antivirus', 'quarantined')

            self.send(b'd')


def mail_server(daemon):
    d = os.path.dirname(MILTER_SOCK)
    gid = pwd.getpwnam('postfix').pw_gid
    os.makedirs(d, exist_ok=True)
    os.chown(d, 0, gid)
    os.chmod(d, 0o750)

    if os.path.exists(MILTER_SOCK):
        os.unlink(MILTER_SOCK)

    s = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    s.bind(MILTER_SOCK)
    os.chown(MILTER_SOCK, 0, gid)
    os.chmod(MILTER_SOCK, 0o660)
    s.listen(128)

    def serve(conn):
        conn.settimeout(3600)
        m = MailSession(conn, daemon)

        try:
            m.run()
        except (EOFError, OSError, struct.error):
            pass
        except Exception as e:      # noqa: Postfix accepts the message when the filter fails
            log('mail: %s: %s' % (type(e).__name__, e))
        finally:
            m.close()
            conn.close()

            if getattr(_local, 'db', None):
                _local.db.close()
                _local.db = None

    while True:
        conn, _ = s.accept()
        threading.Thread(target=serve, args=(conn,), daemon=True).start()


# ---------------------------------------------------------------------- daemon


class Daemon:
    def __init__(self):
        self.conf = load_conf()
        self.mails = 0
        self.missed_ts = 0
        self.monitor = Monitor(self)
        self.started = int(time.time())
        self.mode = 'off'

    def missed(self):
        if not self.missed_ts:
            self.missed_ts = int(time.time()) - 5

    def run(self):
        # before the database is opened and before any thread: it forks
        if self.conf['FILES'] == 'on':
            self.mode = 'live' if self.monitor.start() else 'periodic'

        db()

        if self.conf['FILES'] == 'on':
            for _ in range(2):
                threading.Thread(target=self.monitor.worker, daemon=True).start()

            # what was written while the service was stopped
            last = meta_get('alive')

            if last.isdigit():
                self.missed_ts = int(last) - 60

        if self.conf['MAIL'] == 'on':
            threading.Thread(target=self.mail_loop, daemon=True).start()

        log('started: files %s %s, mail %s' % (self.mode, self.monitor.error, self.conf['MAIL']))
        signal.signal(signal.SIGTERM, lambda *a: sys.exit(0))
        n = 0

        while True:
            try:
                self.tick(n)
            except Exception as e:      # noqa: the service goes on
                log('service: %s: %s' % (type(e).__name__, e))

            n += 1
            time.sleep(10)

    def mail_loop(self):
        while True:
            try:
                mail_server(self)
            except (OSError, KeyError) as e:
                log('mail filter: %s' % e)
                time.sleep(10)

    def tick(self, n):
        now = int(time.time())
        write_json(DAEMONF, {'pid': os.getpid(), 'ts': now, 'started': self.started, 'files': self.mode,
                             'error': self.monitor.error, 'mail': self.conf['MAIL'],
                             'queue': len(self.monitor.pending), 'scanned': self.monitor.scanned,
                             'mails': self.mails})

        if self.conf['FILES'] == 'on':
            if self.mode == 'periodic' and n and n % 30 == 0:
                self.missed_ts = self.missed_ts or now - 330

            if self.missed_ts and clamd_ready() and start_scan('', self.missed_ts):
                self.missed_ts = 0

            if not self.missed_ts:
                meta_set('alive', now)

        if n % 30 == 0 and self.mode == 'live':
            self.monitor.refresh()

        if n % 360 == 0:
            cleanup(self.conf)

        self.schedule(now)

    def schedule(self, now):
        t = time.localtime(now)
        day = time.strftime('%Y-%m-%d', t)
        mode = self.conf['SCHEDULE']

        if mode == 'off' or t.tm_hour != conf_int(self.conf, 'SCAN_HOUR') or (mode == 'weekly' and t.tm_wday != 6):
            return

        if meta_get('scheduled') != day and clamd_ready() and start_scan(HOME, 0, 'schedule'):
            meta_set('scheduled', day)


def clamd_ready():
    try:
        return clamd_command('PING') == 'PONG'
    except ClamdDown:
        return False


def cleanup(conf):
    """quarantined files older than KEEP_DAYS, records older than RECORD_DAYS"""
    now = int(time.time())
    c = db()

    for e in c.execute("SELECT id FROM event WHERE status = 'quarantined' AND ts < ?",
                       (now - conf_int(conf, 'KEEP_DAYS') * 86400,)).fetchall():
        drop_copy(e['id'])

        with c:
            c.execute("UPDATE event SET status = 'deleted' WHERE id = ?", (e['id'],))
            add_history(c, e['id'], 'antivirus', 'deleted', 'kept %s days' % conf['KEEP_DAYS'])

    with c:
        old = "SELECT id FROM event WHERE ts < %d AND status <> 'quarantined'" % (now - RECORD_DAYS * 86400)
        c.execute('DELETE FROM owner WHERE event_id IN (%s)' % old)
        c.execute('DELETE FROM history WHERE event_id IN (%s)' % old)
        c.execute('DELETE FROM event WHERE id IN (%s)' % old)


def drop_copy(eid):
    try:
        os.unlink(qfile(eid))
    except FileNotFoundError:
        pass


# ---------------------------------------------------------------------- full scan


def scan_state():
    s = read_json(SCANF)
    pid = s.get('pid')

    if s.get('state') == 'running':
        try:
            with open('/proc/%d/cmdline' % int(pid), 'rb') as f:
                if b'kn_clamav' not in f.read():
                    raise OSError
        except (OSError, TypeError, ValueError):
            s['state'] = 'interrupted'

    return s


def start_scan(path, since=0, why='panel'):
    if not since and scan_state().get('state') == 'running':
        return False

    # a scope of its own: a restart of the service or of the panel does not stop it
    cmd = ['nice', '-n', '15', 'ionice', '-c3', sys.executable, os.path.abspath(__file__), 'scan',
           path or HOME, str(int(since)), why]

    if shutil.which('systemd-run'):
        cmd = ['systemd-run', '--quiet', '--collect', '--unit=kloxo-clamav-' + ('recent' if since else 'scan')] + cmd

        return subprocess.call(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) == 0

    subprocess.Popen(cmd, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                     stderr=subprocess.DEVNULL, start_new_session=True)

    return True


class Scan:
    def __init__(self, path, since, why):
        self.root = norm(os.path.realpath(path))
        self.since = since
        self.conf = load_conf()
        self.lock = threading.Lock()
        self.state = {'state': 'running', 'pid': os.getpid(), 'path': self.root, 'why': why, 'since': since,
                      'started': int(time.time()), 'files': 0, 'infected': 0, 'skipped': 0, 'errors': 0}
        self.written = 0
        self.stop = False

    def save(self, force=False):
        if force or time.time() - self.written > 2:
            self.written = time.time()
            # a scan of the recent files is a detail of the monitor: it never replaces the last real scan
            write_json(SCANF if not self.since else SCANF + '.recent', self.state)

    def files(self):
        seen = set()
        stack = [self.root]
        limit = conf_int(self.conf, 'MAX_MB') << 20

        while stack and not self.stop:
            d = stack.pop()

            try:
                st = os.stat(d, follow_symlinks=False)

                if not stat.S_ISDIR(st.st_mode) or (st.st_dev, st.st_ino) in seen:
                    continue

                seen.add((st.st_dev, st.st_ino))

                with os.scandir(d) as it:
                    for e in it:
                        if e.is_symlink():
                            continue

                        if e.is_dir(follow_symlinks=False):
                            stack.append(e.path)
                        elif e.is_file(follow_symlinks=False) and wanted(e.path, self.conf):
                            s = e.stat(follow_symlinks=False)

                            if s.st_size == 0 or (self.since and s.st_ctime < self.since):
                                continue

                            if s.st_size > limit:
                                self.state['skipped'] += 1

                                continue

                            yield e.path
            except OSError:
                self.state['errors'] += 1

    def one(self, path):
        try:
            fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC | O_NOATIME)
        except FileNotFoundError:
            return
        except OSError:
            with self.lock:
                self.state['errors'] += 1

            return

        try:
            for _ in range(100):
                try:
                    bad = scan_open_file(fd, 'scan', self.conf)

                    break
                except ClamdDown:
                    time.sleep(3)
            else:
                bad = False
                self.stop = True

            with self.lock:
                self.state['files'] += 1
                self.state['infected'] += 1 if bad else 0
                self.save()
        except Exception as e:      # noqa: the scan goes on with the next file
            log('scan: %s: %s: %s' % (path, type(e).__name__, e))

            with self.lock:
                self.state['errors'] += 1
        finally:
            os.close(fd)

    def run(self):
        if not any(below(self.root, r) for r in ROOTS[:1]):
            raise ActionError('only folders below %s are scanned' % HOME)

        db()
        self.save(True)
        signal.signal(signal.SIGTERM, lambda *a: setattr(self, 'stop', True))
        todo = self.files()
        pick = threading.Lock()

        def work():
            while not self.stop:
                with pick:
                    p = next(todo, None)

                if p is None:
                    return

                self.one(p)

        ts = [threading.Thread(target=work) for _ in range(2)]

        for t in ts:
            t.start()

        for t in ts:
            t.join()

        self.state['state'] = 'stopped' if self.stop else 'finished'
        self.state['finished'] = int(time.time())
        self.save(True)


# ---------------------------------------------------------------------- actions of the administrator


def get_event(eid):
    e = db().execute('SELECT * FROM event WHERE id = ?', (eid,)).fetchone()

    if not e:
        raise ActionError('no such alert')

    return e


def set_status(eid, status, who, action, note=''):
    c = db()

    with c:
        c.execute("UPDATE event SET status = ?, note = '' WHERE id = ?", (status, eid))
        add_history(c, eid, who, action, note)


def find_file(path):
    """open a file of an event; a message may have moved between folders or got flags"""
    try:
        dfd, name = open_parent(path)

        try:
            return os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC, dir_fd=dfd)
        finally:
            os.close(dfd)
    except OSError:
        pass

    p = norm(path)
    parts = p.split('/')

    if not below(p, VMAIL) or len(parts) < 6:
        return -1

    base = parts[-1].split(':', 1)[0]
    box = glob.escape('/'.join(parts[:5])) + '/Maildir'

    for pat in (box + '/*/', box + '/.*/*/'):
        for f in glob.glob(pat + glob.escape(base) + '*'):
            if f.rsplit('/', 1)[1].split(':', 1)[0] == base:
                dfd, name = open_parent(f)

                try:
                    return os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC, dir_fd=dfd)
                except OSError:
                    continue
                finally:
                    os.close(dfd)

    return -1


def event_paths(e):
    if e['source'] != 'mail':
        return [e['path']]

    return [o['path'] for o in db().execute("SELECT path FROM owner WHERE event_id = ? AND path <> ''", (e['id'],))]


def take_away(e, who, keep):
    """quarantine (keep) or delete the file of an alert, when it still is the infected one"""
    conf = load_conf()
    done = False

    for path in event_paths(e):
        fd = find_file(path)

        if fd < 0:
            continue

        try:
            st = os.fstat(fd)

            if not stat.S_ISREG(st.st_mode):
                continue

            # changed since: only what is infected now is removed
            if sha_of(fd) != e['sha256'] and not scan_fd(fd, conf_int(conf, 'MAX_MB') << 20):
                continue

            if keep and not done:
                quarantine_open_file(e['id'], fd, st, who, log_it=False)
            else:
                unlink_scanned(fd, st)

            done = True
        finally:
            os.close(fd)

    c = db()

    with c:
        if e['sha256']:
            c.execute('DELETE FROM allowed WHERE sha256 = ?', (e['sha256'],))

    if not done:
        set_status(e['id'], 'gone', who, 'gone')
    elif keep:
        set_status(e['id'], 'quarantined', who, 'quarantined')
    else:
        set_status(e['id'], 'deleted', who, 'deleted')


def restore_file(e, who):
    src = os.open(qfile(e['id']), os.O_RDONLY | os.O_CLOEXEC)

    try:
        try:
            dfd, name = open_parent(e['path'])
        except OSError:
            raise ActionError('the folder of the file does not exist any more')

        try:
            c = db()

            # first: the monitor looks at the file as soon as it is written
            with c:
                allow(c, e['sha256'])
                c.execute("UPDATE event SET status = 'restored' WHERE id = ?", (e['id'],))

            try:
                out = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600, dir_fd=dfd)
            except FileExistsError:
                raise ActionError('another file with this name exists now')

            try:
                off = 0

                while True:
                    part = os.pread(src, 1 << 20, off)

                    if not part:
                        break

                    off += os.write(out, part)

                os.fchown(out, e['uid'], e['gid'])
                os.fchmod(out, e['mode'] & 0o777)
                os.utime(out, (time.time(), e['mtime']))
            except OSError:
                os.unlink(name, dir_fd=dfd)

                raise
            finally:
                os.close(out)
        except (OSError, ActionError):
            with c:
                c.execute("UPDATE event SET status = 'quarantined' WHERE id = ?", (e['id'],))
                c.execute('DELETE FROM allowed WHERE sha256 = ?', (e['sha256'],))

            raise
        finally:
            os.close(dfd)
    finally:
        os.close(src)

    set_status(e['id'], 'restored', who, 'restored')
    drop_copy(e['id'])


def release_mail(e, who):
    """send a quarantined message to its recipients"""
    c = db()
    rcpts = [o['addr'] for o in c.execute("SELECT addr FROM owner WHERE event_id = ? AND role = 'to'", (e['id'],))]
    rcpts = [r for r in rcpts if re.match(r'^[^\s<>,;|-][^\s<>,;|]*@[A-Za-z0-9.-]+$', r)]

    if not rcpts:
        raise ActionError('the message has no recipients')

    with open(qfile(e['id']), 'rb') as f:
        body = f.read().replace(b'\r\n', b'\n')

    with c:
        c.execute("UPDATE event SET status = 'released', note = 'sending' WHERE id = ?", (e['id'],))

    env = e['sender'] if re.match(r'^[^\s<>,;|-][^\s<>,;|]*@[A-Za-z0-9.-]+$', e['sender']) else ''
    r = subprocess.run(['/usr/sbin/sendmail', '-i', '-f', env, '--'] + rcpts,
                       input=('%s: %s\n' % (TOKEN_HEADER, e['token'])).encode() + body,
                       stdout=subprocess.PIPE, stderr=subprocess.STDOUT)

    if r.returncode != 0:
        with c:
            c.execute("UPDATE event SET status = 'quarantined', note = '' WHERE id = ?", (e['id'],))

        raise ActionError('sendmail: ' + r.stdout.decode('utf-8', 'replace').strip()[:200])

    with c:
        add_history(c, e['id'], who, 'released')

    drop_copy(e['id'])


def act(eid, action, who):
    e = get_event(eid)

    if action not in ACTIONS.get(e['status'], ()):
        raise ActionError('not possible for this alert (%s)' % e['status'])

    if action == 'restore':
        if not os.path.exists(qfile(eid)):
            raise ActionError('the quarantined copy does not exist any more')

        if e['source'] == 'mail' and not event_paths(e):
            release_mail(e, who)
        elif e['source'] == 'mail':
            restore_file(dict(e, path=event_paths(e)[0]), who)
        else:
            restore_file(e, who)
    elif action == 'ignore':
        with db() as c:
            allow(c, e['sha256'])

        set_status(eid, 'ignored', who, 'ignored')
    elif action == 'delete' and e['status'] == 'quarantined':
        drop_copy(eid)
        set_status(eid, 'deleted', who, 'deleted')
    else:
        take_away(e, who, action == 'quarantine')


def forget(kind, name):
    """an account or a domain was removed: a new one with its name must not see its alerts"""
    c = db()
    name = name.lower() if kind == 'domain' else name

    for r in c.execute('SELECT DISTINCT event_id FROM owner WHERE type = ? AND name = ?', (kind, name)).fetchall():
        eid = r['event_id']

        with c:
            c.execute('DELETE FROM owner WHERE event_id = ? AND type = ? AND name = ?', (eid, kind, name))

            if c.execute("SELECT 1 FROM owner WHERE event_id = ?", (eid,)).fetchone():
                continue

            if c.execute("UPDATE event SET status = 'deleted' WHERE id = ? AND status = 'quarantined'",
                         (eid,)).rowcount:
                add_history(c, eid, 'panel', 'deleted', '%s %s was removed' % (kind, name))
                drop_copy(eid)
            elif c.execute("UPDATE event SET status = 'gone' WHERE id = ? AND status IN ('alert', 'failed')",
                           (eid,)).rowcount:
                add_history(c, eid, 'panel', 'gone', '%s %s was removed' % (kind, name))


# ---------------------------------------------------------------------- lists and status for the panel


def list_events(f):
    where, args = ['1'], []
    client = 'accounts' in f or 'domains' in f
    own_sql, own_args = '', []

    if client:
        parts = []

        for t, names in (('account', f.get('accounts') or []), ('domain', f.get('domains') or [])):
            if names:
                parts.append('(o.type = ? AND o.name IN (%s))' % ', '.join('?' * len(names)))
                own_args += [t] + [str(n) for n in names]

        own_sql = '(%s)' % (' OR '.join(parts) or '0')
        where.append('e.id IN (SELECT o.event_id FROM owner o WHERE %s)' % own_sql)
        args += own_args

    base, base_args = ' AND '.join(where), list(args)

    if f.get('status') == 'open':
        where.append("e.status IN ('alert', 'failed')")
    elif f.get('status'):
        where.append('e.status = ?')
        args.append(str(f['status']))

    if f.get('kind') in ('file', 'mail'):
        where.append('e.kind = ?')
        args.append(f['kind'])

    if f.get('q'):
        q = '%' + re.sub(r'([\\%_])', r'\\\1', str(f['q'])) + '%'
        own = (' AND ' + own_sql) if client else ''
        where.append("(e.path LIKE ? ESCAPE '\\' OR e.signature LIKE ? ESCAPE '\\' OR e.subject LIKE ? ESCAPE '\\'"
                     " OR e.sender LIKE ? ESCAPE '\\' OR e.id IN (SELECT o.event_id FROM owner o WHERE"
                     " (o.name LIKE ? ESCAPE '\\' OR o.addr LIKE ? ESCAPE '\\')%s))" % own)
        args += [q] * 6 + (own_args if client else [])

    c = db()
    w = ' AND '.join(where)
    limit = max(1, min(int(f.get('limit') or 50), 200))
    offset = max(0, int(f.get('offset') or 0))
    rows = []

    for e in c.execute('SELECT * FROM event e WHERE %s ORDER BY e.ts DESC, e.id DESC LIMIT ? OFFSET ?' % w,
                       args + [limit, offset]).fetchall():
        osql = 'SELECT o.type, o.name, o.addr, o.role FROM owner o WHERE o.event_id = ?'
        oargs = [e['id']]

        if client:      # never the other recipients of the message
            osql += ' AND ' + own_sql
            oargs += own_args

        rows.append({
            'id': e['id'], 'ts': e['ts'], 'first_ts': e['first_ts'], 'hits': e['hits'], 'kind': e['kind'],
            'source': e['source'], 'path': e['path'], 'signature': e['signature'], 'size': e['size'],
            'status': e['status'], 'sender': e['sender'], 'subject': e['subject'],
            'note': '' if e['note'] == 'sending' else e['note'],
            'actions': [] if client else list(ACTIONS.get(e['status'], ())),
            'owners': [dict(o) for o in c.execute(osql, oargs)],
            'history': [{'ts': h['ts'], 'action': h['action'], 'who': h['who'], 'note': h['note']}
                        for h in c.execute('SELECT * FROM history WHERE event_id = ? ORDER BY ts, rowid', (e['id'],))],
        })

    counts = {r['status']: r['n'] for r in
              c.execute('SELECT e.status, COUNT(*) n FROM event e WHERE %s GROUP BY e.status' % base, base_args)}
    total = c.execute('SELECT COUNT(*) FROM event e WHERE %s' % w, args).fetchone()[0]

    return {'total': total, 'counts': counts, 'rows': rows}


def signatures():
    """version and date of the signature files, from their headers"""
    out = {}

    for n in ('main', 'daily'):
        for ext in ('cld', 'cvd'):
            try:
                with open('/var/lib/clamav/%s.%s' % (n, ext), 'rb') as f:
                    h = f.read(512).decode('ascii', 'replace').split(':')

                # ClamAV-VDB:<date, without a colon>:<version>:<signatures>:...
                if h[0] == 'ClamAV-VDB' and int(h[2]) > 0:
                    out[n] = {'date': h[1], 'version': h[2], 'signatures': h[3]}

                    break
            except (OSError, IndexError, ValueError):
                continue

    return out


def status():
    d = read_json(DAEMONF)
    alive = bool(d) and time.time() - d.get('ts', 0) < 60

    try:
        version = clamd_command('VERSION')
        running = True
    except ClamdDown:
        version, running = '', False

    size = 0

    try:
        size = sum(e.stat().st_size for e in os.scandir(QDIR))
    except OSError:
        pass

    open_ = 0

    if os.path.exists(DB):
        open_ = db().execute("SELECT COUNT(*) FROM event WHERE status IN ('alert', 'failed')").fetchone()[0]

    return {'clamd': running, 'version': version, 'signatures': signatures(), 'daemon': d if alive else None,
            'scan': scan_state(), 'conf': load_conf(), 'quarantine_bytes': size, 'open': open_}


def main(a):
    cmd = a[1] if len(a) > 1 else ''

    if cmd == 'daemon':
        Daemon().run()
    elif cmd == 'scan':
        Scan(a[2] if len(a) > 2 else HOME, int(a[3]) if len(a) > 3 else 0, a[4] if len(a) > 4 else 'command').run()
    elif cmd == 'scan-bg':
        path = os.path.realpath(a[2] if len(a) > 2 and a[2] else HOME)

        if not below(norm(path), HOME) or not os.path.isdir(path):
            raise ActionError('only folders below %s are scanned' % HOME)

        if not clamd_ready():
            raise ActionError('the antivirus is not running')

        if not start_scan(path):
            raise ActionError('a scan is running already')
    elif cmd == 'scan-stop':
        s = scan_state()

        if s.get('state') == 'running':
            os.kill(int(s['pid']), signal.SIGTERM)
    elif cmd == 'list':
        f = json.loads(a[2]) if len(a) > 2 else {}
        print(json.dumps(list_events(f)))
    elif cmd == 'act':
        errors, done = [], 0

        for i in a[2].split(','):
            try:
                act(int(i), a[3], a[4] if len(a) > 4 else 'root')
                done += 1
            except (ActionError, ClamdDown, OSError, ValueError) as e:
                errors.append('#%s: %s' % (i, e))

        print(json.dumps({'done': done, 'errors': errors}))
    elif cmd == 'forget':
        if a[2] not in ('account', 'domain') or not a[3]:
            raise ActionError('forget account|domain <name>')

        if os.path.exists(DB):
            forget(a[2], a[3])
    elif cmd == 'ping':
        if not clamd_ready():
            raise ClamdDown('the scanner does not answer')
    elif cmd == 'status':
        print(json.dumps(status()))
    else:
        raise ActionError('usage: sh /script/kn-clamav')


if __name__ == '__main__':
    try:
        main(sys.argv)
    except (ActionError, ClamdDown, IndexError, ValueError) as err:
        print('ERROR=%s' % err)
        sys.exit(1)
