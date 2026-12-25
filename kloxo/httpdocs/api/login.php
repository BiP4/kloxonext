<?php
// KloxoNext - one-time login link made by the API (POST /api/v1/accounts/{username}/login)
chdir("../");
include_once "lib/html/displayinclude.php";

kn_api_link_login();

function kn_api_link_login()
{
	global $login, $ghtml;

	header('Referrer-Policy: no-referrer');
	header('Cache-Control: no-store');

	$d = KnApi::locked() ? null : KnApi::useLink(isset($_GET['code']) ? $_GET['code'] : '');

	if (!$d) {
		KnApi::fail();
		$ghtml->print_redirect("/login/?frm_emessage=login_error");
		exit;
	}

	// the account as it is now: it may have been suspended since the link was made
	$ok = get_login('client', $d['client']) && ($login->dbaction !== 'add') && !$login->isAdmin()
		&& $login->isOn('status') && $login->isOn('cpstatus') && $login->isAllowed() && !$login->isBlocked();

	KnApi::log(array('token' => $d['by'], 'owner' => '', 'do' => "login link used for {$d['client']}", 'status' => $ok ? 'ok' : 'refused', 'error' => ''));

	if (!$ok) {
		$ghtml->print_redirect("/login/?frm_emessage=login_error");
		exit;
	}

	log_log("login_success", "Successful Login to {$d['client']} from " . KnApi::ip() . " (link of the API)");
	do_login('client', $d['client']);
	$login->was();
	$ghtml->print_redirect("/");
}
