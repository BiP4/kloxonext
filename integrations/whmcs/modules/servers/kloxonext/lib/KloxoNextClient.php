<?php

/**
 * KloxoNext API client (PHP 7.2 or newer, curl). It has no dependencies: copy it into any program.
 *
 *   $api = new KloxoNextClient('panel.example.com', 'kn_...');
 *   $api->request('GET', '/accounts');
 *
 * The access hash is the token, optionally followed by a space and the key pin of a server
 * without a valid certificate (panel: Security > API Access > Connect a platform).
 */
class KloxoNextException extends Exception
{
    /** @var string code of the API, for example username_taken */
    public $slug = '';

    /** @var int HTTP status, 0 when the server did not answer */
    public $status = 0;
}

class KloxoNextClient
{
    private $url;
    private $token;
    private $pin = '';

    public function __construct($host, $accessHash, $port = 7777)
    {
        $parts = preg_split('/\s+/', trim((string) $accessHash), -1, PREG_SPLIT_NO_EMPTY);
        $this->token = isset($parts[0]) ? $parts[0] : '';

        if (!preg_match('/^kn_[0-9a-f]{12}_[0-9a-f]{48}$/', $this->token)) {
            throw new KloxoNextException('The access hash must hold an API token (kn_...) made in the panel: Security > API Access');
        }

        if (isset($parts[1])) {
            if (!preg_match('#^sha256//[A-Za-z0-9+/]{43}=$#', $parts[1])) {
                throw new KloxoNextException('The key pin after the token is not valid (sha256//...)');
            }

            $this->pin = $parts[1];
        }

        $host = trim((string) $host);

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = "[{$host}]";
        } elseif (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
            throw new KloxoNextException('The host name of the server is missing or not valid');
        }

        $this->url = "https://{$host}:" . ((int) $port ?: 7777);
    }

    public function panelUrl()
    {
        return $this->url . '/';
    }

    /**
     * @return array the "data" of the answer; the whole answer with $whole = true
     *
     * @throws KloxoNextException
     */
    public function request($method, $path, array $body = [], $whole = false)
    {
        $ch = curl_init($this->url . '/api/v1' . $path);
        $opt = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if ($body) {
            $opt[CURLOPT_POSTFIELDS] = json_encode($body);
        }

        if ($this->pin !== '') {
            // self-signed certificate: the key itself is checked instead of who signed it
            $opt[CURLOPT_PINNEDPUBLICKEY] = $this->pin;
            $opt[CURLOPT_SSL_VERIFYPEER] = false; // NOSONAR
            $opt[CURLOPT_SSL_VERIFYHOST] = 0; // NOSONAR
        }

        curl_setopt_array($ch, $opt);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        unset($ch);

        if ($raw === false) {
            throw new KloxoNextException("The panel did not answer: {$error}");
        }

        $d = ($status === 204) ? ['data' => []] : json_decode($raw, true);

        if (($status >= 200) && ($status < 300) && isset($d['data'])) {
            return $whole ? $d : $d['data'];
        }

        $e = new KloxoNextException(isset($d['error']['message']) ? $d['error']['message'] : "Unexpected answer from the panel (HTTP {$status})");
        $e->slug = isset($d['error']['code']) ? $d['error']['code'] : '';
        $e->status = $status;

        throw $e;
    }

    /** every account under the account of the token */
    public function allAccounts()
    {
        $out = [];
        $page = 1;

        do {
            $d = $this->request('GET', "/accounts?per_page=500&page={$page}", [], true);
            $out = array_merge($out, $d['data']);
            $page++;
        } while ($d['data'] && (count($out) < $d['meta']['total']));

        return $out;
    }

    public static function validUsername($s)
    {
        return preg_match('/^[a-z][a-z0-9_]{0,29}[a-z0-9]$/D', (string) $s) === 1;
    }

    public static function validPassword($s)
    {
        return preg_match('/^[A-Za-z0-9!@#$%&*?_.()+-]{8,64}$/D', (string) $s) === 1;
    }

    /** a user name the panel takes, close to the wanted one */
    public static function username($wanted)
    {
        $s = substr(preg_replace('/[^a-z0-9]/', '', strtolower((string) $wanted)), 0, 16);

        if (($s === '') || ctype_digit($s[0])) {
            $s = 'u' . $s;
        }

        return (strlen($s) < 2) ? $s . random_int(100, 999) : $s;
    }

    public static function password()
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $s = '';

        for ($i = 0; $i < 16; $i++) {
            $s .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $s;
    }
}
