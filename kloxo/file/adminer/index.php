<?php
/**
 * KloxoNext - Adminer for the PostgreSQL databases of the panel.
 *
 * Installed by 'sh /script/thirdparty-update' (adminer.php is the upstream release,
 * kn-config.php the per-server secret) when PostgreSQL was installed from the panel.
 *
 *   ?kn=<token>   login link from the panel (see lib/html/pmassolib.php): the database
 *                 user and password travel encrypted, never in the URL in clear
 *   otherwise     the Adminer login form
 *
 * Only PostgreSQL on this server: other drivers and other hosts are refused.
 */

declare(strict_types=1);

const KN_ADMINER_HOSTS = ['', 'localhost', '127.0.0.1', '::1'];

function kn_adminer_refuse(string $why): void
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Adminer (KloxoNext): {$why}\n";
    exit;
}

// no other driver (sqlite reads files, the others reach other hosts)
foreach (['server', 'sqlite', 'sqlite2', 'oracle', 'mssql', 'mongo', 'elastic', 'elastic5', 'clickhouse', 'firebird', 'simpledb'] as $k) {
    if (isset($_GET[$k])) {
        kn_adminer_refuse('only the PostgreSQL databases of this server');
    }
}

if (isset($_GET['pgsql']) && !in_array((string)$_GET['pgsql'], KN_ADMINER_HOSTS, true)) {
    kn_adminer_refuse('only the PostgreSQL server of this machine');
}

/** credentials of a panel link, or null (expired / not valid) */
function kn_adminer_token(string $token): ?array
{
    $secret = @include __DIR__ . '/kn-config.php';

    if (!is_string($secret) || !preg_match('/^[0-9a-f]{64}$/', $secret) || !function_exists('sodium_crypto_secretbox_open')) {
        return null;
    }

    $key = hash_hmac('sha256', 'kloxonext-adminer-signon', hex2bin($secret), true);
    $raw = base64_decode(strtr($token, '-_', '+/'), true);

    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return null;
    }

    $data = sodium_crypto_secretbox_open(
        substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);

    $d = ($data === false) ? null : json_decode($data, true);

    if (!is_array($d) || !isset($d['u'], $d['p'], $d['e']) || ((int)$d['e'] < time())) {
        return null;
    }

    return ['u' => (string)$d['u'], 'p' => (string)$d['p'], 'd' => (string)($d['d'] ?? '')];
}

$kn = $_POST['kn'] ?? $_GET['kn'] ?? null;

if ($kn !== null) {
    $c = kn_adminer_token((string)$kn);

    if ($c === null) {
        header('Location: ./?pgsql=localhost');
        exit;
    }

    // Adminer's own login (auth[...]), as if its form was sent. Adminer 5+ wants the
    // CSRF token of its session with the login too: the encrypted, short-lived link
    // is the proof here, so the token is made in Adminer's session for this request.
    $https = (!empty($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] !== 'off'));

    session_cache_limiter('');
    session_name('adminer_sid');
    session_set_cookie_params(['lifetime' => 0, 'path' => preg_replace('~\?.*~', '', (string)$_SERVER['REQUEST_URI']),
        'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']); // NOSONAR - secure whenever the page is https
    session_start();

    if (!isset($_SESSION['token']) || !is_string($_SESSION['token']) || ($_SESSION['token'] === '')) {
        $_SESSION['token'] = bin2hex(random_bytes(16));
    }

    $r = substr(bin2hex(random_bytes(strlen($_SESSION['token']))), 0, strlen($_SESSION['token']));
    $token = bin2hex($r ^ $_SESSION['token']) . ':' . $r;
    $_COOKIE['adminer_sid'] = session_id();
    session_write_close();

    $_POST = ['auth' => ['driver' => 'pgsql', 'server' => 'localhost', 'username' => $c['u'],
        'password' => $c['p'], 'db' => $c['d'], 'permanent' => ''], 'token' => $token];
    $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';

    // Adminer redirects to its own URL after the login: without the token (no loop)
    unset($_GET['kn']);
    $_SERVER['QUERY_STRING'] = http_build_query($_GET);
    $_SERVER['REQUEST_URI'] = preg_replace('~\?.*~', '', (string)$_SERVER['REQUEST_URI'])
        . (($_SERVER['QUERY_STRING'] !== '') ? '?' . $_SERVER['QUERY_STRING'] : '');
} elseif (isset($_POST['auth']) && is_array($_POST['auth'])) {
    // the login form: PostgreSQL of this server only
    if (!in_array((string)($_POST['auth']['server'] ?? ''), KN_ADMINER_HOSTS, true)) {
        kn_adminer_refuse('only the PostgreSQL server of this machine');
    }

    $_POST['auth']['driver'] = 'pgsql';
    $_POST['auth']['server'] = 'localhost';
}

require __DIR__ . '/adminer.php';
