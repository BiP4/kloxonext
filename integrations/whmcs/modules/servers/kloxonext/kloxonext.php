<?php

/**
 * KloxoNext provisioning module for WHMCS 8 (documentation: docs/API.md in the KloxoNext repository).
 *
 * Server in WHMCS: Hostname = name of the panel, Access Hash = API token made in the panel
 * (Security > API Access), port 7777. The user name and password fields stay empty.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/KloxoNextClient.php';

use WHMCS\Database\Capsule;

function kloxonext_MetaData()
{
    return [
        'DisplayName' => 'KloxoNext',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '7777',
        'DefaultSSLPort' => '7777',
        'ServiceSingleSignOnLabel' => 'Log in to the panel',
        'ListAccountsUniqueIdentifierDisplayName' => 'Username',
        'ListAccountsUniqueIdentifierField' => 'username',
        'ListAccountsProductField' => 'configoption1',
    ];
}

function kloxonext_ConfigOptions()
{
    return [
        'Plan' => [
            'Type' => 'text',
            'Size' => '30',
            'Loader' => 'kloxonext_PlanLoader',
            'SimpleMode' => true,
            'Description' => 'Resource plan of the panel',
        ],
        'Account type' => [
            'Type' => 'dropdown',
            'Options' => ['customer' => 'Customer', 'reseller' => 'Reseller'],
            'Default' => 'customer',
            'SimpleMode' => true,
        ],
        'DNS template' => [
            'Type' => 'text',
            'Size' => '30',
            'Description' => 'Empty: the default one',
        ],
        'Welcome message of the panel' => [
            'Type' => 'yesno',
            'Description' => 'WHMCS sends its own',
        ],
    ];
}

function kloxonext_PlanLoader(array $params)
{
    $out = [];

    foreach (kloxonext_api($params)->request('GET', '/plans') as $p) {
        $out[$p['id']] = $p['name'];
    }

    return $out;
}

function kloxonext_api(array $params)
{
    $host = !empty($params['serverhostname']) ? $params['serverhostname'] : $params['serverip'];
    $port = !empty($params['serverport']) ? $params['serverport'] : 7777;

    return new KloxoNextClient($host, html_entity_decode((string) $params['serveraccesshash'], ENT_QUOTES), $port);
}

/** runs $do with the client and answers as WHMCS wants: 'success' or the error */
function kloxonext_run($function, array $params, callable $do)
{
    $secrets = array_values(array_filter([
        isset($params['password']) ? $params['password'] : '',
        isset($params['serveraccesshash']) ? $params['serveraccesshash'] : '',
        isset($params['serverpassword']) ? $params['serverpassword'] : '',
    ]));
    $request = ['username' => isset($params['username']) ? $params['username'] : '', 'domain' => isset($params['domain']) ? $params['domain'] : ''];

    try {
        $result = $do(kloxonext_api($params));
        logModuleCall('kloxonext', $function, $request, 'success', '', $secrets);

        return ($result === null) ? 'success' : $result;
    } catch (Throwable $e) {
        logModuleCall('kloxonext', $function, $request, $e->getMessage(), '', $secrets);

        return $e->getMessage();
    }
}

function kloxonext_path(array $params, $more = '')
{
    if ((string) $params['username'] === '') {
        throw new KloxoNextException('The service has no username');
    }

    return '/accounts/' . rawurlencode($params['username']) . $more;
}

function kloxonext_TestConnection(array $params)
{
    try {
        $d = kloxonext_api($params)->request('GET', '/ping');
        $need = ['accounts:read', 'accounts:write', 'accounts:delete', 'accounts:login', 'plans:read'];
        $miss = array_diff($need, $d['permissions']);

        return [
            'success' => !$miss,
            'error' => $miss ? 'The token does not have these permissions: ' . implode(', ', $miss) : '',
        ];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

function kloxonext_CreateAccount(array $params)
{
    return kloxonext_run(__FUNCTION__, $params, function ($api) use ($params) {
        $user = $params['username'];
        $pass = html_entity_decode((string) $params['password'], ENT_QUOTES);
        $save = [];

        // WHMCS makes them from the domain and with its own rules: some are not valid in the panel
        if (!KloxoNextClient::validUsername($user)) {
            $user = $save['Username'] = KloxoNextClient::username(($user !== '') ? $user : $params['domain']);
        }

        if (!KloxoNextClient::validPassword($pass)) {
            $pass = $save['Password'] = KloxoNextClient::password();
        }

        $body = [
            'username' => $user,
            'password' => $pass,
            'plan' => (string) $params['configoption1'],
            'type' => ($params['configoption2'] === 'reseller') ? 'reseller' : 'customer',
            'email' => $params['clientsdetails']['email'],
            'send_welcome' => ($params['configoption4'] === 'on'),
        ];

        if ((string) $params['domain'] !== '') {
            $body['domain'] = preg_replace('/^www\./', '', strtolower($params['domain']));
        }

        if ((string) $params['configoption3'] !== '') {
            $body['dns_template'] = $params['configoption3'];
        }

        try {
            $api->request('POST', '/accounts', $body);
        } catch (KloxoNextException $e) {
            // only a name made here gets a number: for the one in WHMCS, "taken" may be this very
            // service, created before
            if (($e->slug !== 'username_taken') || !isset($save['Username'])) {
                throw $e;
            }

            $body['username'] = $save['Username'] = substr($user, 0, 16) . random_int(100, 999);
            $api->request('POST', '/accounts', $body);
        }

        if ($save) {
            $params['model']->serviceProperties->save($save);
        }
    });
}

function kloxonext_SuspendAccount(array $params)
{
    return kloxonext_run(__FUNCTION__, $params, function ($api) use ($params) {
        $api->request('POST', kloxonext_path($params, '/suspend'));
    });
}

function kloxonext_UnsuspendAccount(array $params)
{
    return kloxonext_run(__FUNCTION__, $params, function ($api) use ($params) {
        $api->request('POST', kloxonext_path($params, '/unsuspend'));
    });
}

function kloxonext_TerminateAccount(array $params)
{
    return kloxonext_run(__FUNCTION__, $params, function ($api) use ($params) {
        // a reseller goes with the accounts under it
        $api->request('DELETE', kloxonext_path($params, ($params['configoption2'] === 'reseller') ? '?recursive=1' : ''));
    });
}

function kloxonext_ChangePassword(array $params)
{
    return kloxonext_run(__FUNCTION__, $params, function ($api) use ($params) {
        $api->request('PATCH', kloxonext_path($params), ['password' => html_entity_decode((string) $params['password'], ENT_QUOTES)]);
    });
}

function kloxonext_ChangePackage(array $params)
{
    return kloxonext_run(__FUNCTION__, $params, function ($api) use ($params) {
        $api->request('PATCH', kloxonext_path($params), ['plan' => (string) $params['configoption1']]);
    });
}

function kloxonext_ServiceSingleSignOn(array $params)
{
    $url = '';
    $r = kloxonext_run(__FUNCTION__, $params, function ($api) use ($params, &$url) {
        $url = $api->request('POST', kloxonext_path($params, '/login'))['url'];
    });

    return ($r === 'success') ? ['success' => true, 'redirectTo' => $url] : ['success' => false, 'errorMsg' => $r];
}

function kloxonext_AdminLink(array $params)
{
    try {
        $url = htmlspecialchars(kloxonext_api($params)->panelUrl(), ENT_QUOTES);
    } catch (Throwable $e) {
        return '';
    }

    return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-sm">Open the panel</a>';
}

/** daily: disk and traffic of every service on this server */
function kloxonext_UsageUpdate(array $params)
{
    return kloxonext_run(__FUNCTION__, $params, function ($api) use ($params) {
        foreach ($api->allAccounts() as $a) {
            // WHMCS: 0 = unlimited
            Capsule::table('tblhosting')->where('server', $params['serverid'])->where('username', $a['username'])->update([
                'diskusage' => $a['usage']['disk_mb'],
                'disklimit' => (float) $a['usage']['disk_limit_mb'],
                'bwusage' => $a['usage']['traffic_mb'],
                'bwlimit' => (float) $a['usage']['traffic_limit_mb'],
                'lastupdate' => Capsule::raw('now()'),
            ]);
        }
    });
}

/** Server Sync tool */
function kloxonext_ListAccounts(array $params)
{
    try {
        $out = [];

        foreach (kloxonext_api($params)->allAccounts() as $a) {
            $out[] = [
                'email' => $a['email'],
                'username' => $a['username'],
                'domain' => (string) $a['domain'],
                'uniqueIdentifier' => $a['username'],
                'product' => $a['plan'] ? $a['plan']['id'] : '',
                'primaryip' => isset($params['serverip']) ? $params['serverip'] : '',
                'created' => $a['created'] ? gmdate('Y-m-d H:i:s', strtotime($a['created'])) : '',
                'status' => ($a['status'] === 'suspended') ? \WHMCS\Service\Status::SUSPENDED : \WHMCS\Service\Status::ACTIVE,
            ];
        }

        return ['success' => true, 'accounts' => $out];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}
