<?php

declare(strict_types=1);

/**
 * KloxoNext server manager for FOSSBilling (documentation: docs/API.md in the KloxoNext repository).
 *
 * Copy this file to library/Server/Manager/. Server in FOSSBilling: Hostname = name of the panel,
 * API token = token made in the panel (Security > API Access), port 7777. The name of the hosting
 * plan in FOSSBilling is the name of the resource plan in the panel.
 */
class Server_Manager_Kloxonext extends Server_Manager
{
    private const DEFAULT_PORT = 7777;

    public static function getForm(): array
    {
        return [
            'label' => 'KloxoNext',
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'accesshash',
                            'type' => 'text',
                            'label' => 'API token',
                            'placeholder' => 'Token made in the panel: Security > API Access',
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return string[] */
    public static function getSecretFields(): array
    {
        return ['accesshash'];
    }

    public function init(): void
    {
        if (trim((string) $this->_config['host']) === '') {
            throw new Server_Exception('The KloxoNext server hostname is missing. Please configure it in the server settings.');
        }

        if (!preg_match('/^kn_[0-9a-f]{12}_[0-9a-f]{48}$/', $this->token())) {
            throw new Server_Exception('The KloxoNext API token is missing or not valid. Make one in the panel: Security > API Access.');
        }
    }

    public function getLoginUrl(?Server_Account $account = null): string
    {
        if ($account === null) {
            return $this->url('/');
        }

        try {
            return $this->api('POST', $this->path($account, '/login'))['url'];
        } catch (Server_Exception $e) {
            // no permission for links, suspended account: the login page
            return $this->url('/');
        }
    }

    public function getResellerLoginUrl(?Server_Account $account = null): string
    {
        return $this->getLoginUrl($account);
    }

    public function generateUsername(string $domain): string
    {
        $name = substr((string) preg_replace('/[^a-z0-9]/', '', strtolower($domain)), 0, 10);

        if (($name === '') || ctype_digit($name[0])) {
            $name = 'u' . $name;
        }

        return $name . random_int(10, 99);
    }

    public function testConnection(): bool
    {
        $this->api('GET', '/ping');

        return true;
    }

    public function synchronizeAccount(Server_Account $account): Server_Account
    {
        $new = clone $account;
        $d = $this->api('GET', $this->path($account));
        $new->setSuspended($d['status'] === 'suspended');

        return $new;
    }

    public function createAccount(Server_Account $account): bool
    {
        $this->api('POST', '/accounts', [
            'username' => (string) $account->getUsername(),
            'password' => (string) $account->getPassword(),
            'plan' => (string) $account->getPackage()->getName(),
            'type' => $account->getReseller() ? 'reseller' : 'customer',
            'email' => (string) $account->getClient()->getEmail(),
            'domain' => strtolower((string) $account->getDomain()),
        ]);

        return true;
    }

    public function suspendAccount(Server_Account $account): bool
    {
        $this->api('POST', $this->path($account, '/suspend'));

        return true;
    }

    public function unsuspendAccount(Server_Account $account): bool
    {
        $this->api('POST', $this->path($account, '/unsuspend'));

        return true;
    }

    public function cancelAccount(Server_Account $account): bool
    {
        $this->api('DELETE', $this->path($account, $account->getReseller() ? '?recursive=1' : ''));

        return true;
    }

    public function changeAccountPassword(Server_Account $account, string $newPassword): bool
    {
        $this->api('PATCH', $this->path($account), ['password' => $newPassword]);

        return true;
    }

    public function changeAccountPackage(Server_Account $account, Server_Package $package): bool
    {
        $this->api('PATCH', $this->path($account), ['plan' => (string) $package->getName()]);

        return true;
    }

    public function changeAccountUsername(Server_Account $account, string $newUsername): bool
    {
        throw new Server_Exception('KloxoNext does not change the username of an account.');
    }

    public function changeAccountDomain(Server_Account $account, string $newDomain): bool
    {
        throw new Server_Exception('Add the new domain in the KloxoNext panel, then remove the old one.');
    }

    public function changeAccountIp(Server_Account $account, string $newIp): bool
    {
        throw new Server_Exception('The IP address of an account is set in the KloxoNext panel.');
    }

    private function token(): string
    {
        return (string) (preg_split('/\s+/', trim((string) $this->_config['accesshash']))[0] ?? '');
    }

    private function url(string $path): string
    {
        $host = (string) $this->_config['host'];

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = "[{$host}]";
        }

        return 'https://' . $host . ':' . ((int) $this->_config['port'] ?: self::DEFAULT_PORT) . $path;
    }

    private function path(Server_Account $account, string $more = ''): string
    {
        return '/accounts/' . rawurlencode((string) $account->getUsername()) . $more;
    }

    private function api(string $method, string $path, array $body = []): array
    {
        $options = ['auth_bearer' => $this->token(), 'timeout' => 180, 'max_redirects' => 0];

        if ($body) {
            $options['json'] = $body;
        }

        // a server without a valid certificate: its key pin after the token (sha256//...)
        if (preg_match('#\ssha256//([A-Za-z0-9+/]{43}=)\s*$#', (string) $this->_config['accesshash'], $m)) {
            $options += ['peer_fingerprint' => ['pin-sha256' => [$m[1]]], 'verify_peer' => false, 'verify_host' => false]; // NOSONAR
        }

        try {
            $response = $this->getHttpClient()->request($method, $this->url('/api/v1' . $path), $options);
            $status = $response->getStatusCode();
            $data = ($status === 204) ? [] : $response->toArray(false);
        } catch (Symfony\Contracts\HttpClient\Exception\ExceptionInterface $e) {
            $this->getLog()?->error('KloxoNext: ' . $e->getMessage());

            throw new Server_Exception('Failed to connect to the :type: server. Please verify your credentials and configuration', [':type:' => 'KloxoNext']);
        }

        if (($status < 200) || ($status >= 300)) {
            throw new Server_Exception('KloxoNext: :error:', [':error:' => $data['error']['message'] ?? "HTTP {$status}"]);
        }

        return $data['data'] ?? [];
    }
}
