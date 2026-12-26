<?php

// KloxoNext - Security > API Access: the API tokens of the administrator or of a reseller
// (lib/html/apitokenlib.php), what they did, and the settings of the old API

class apiaccess extends lxclass
{
	static $__desc = array("", "", "apiaccess");
	static $__desc_nname = array("", "", "apiaccess");
	static $__acdesc_show = array("", "", "apiaccess");

	const DOCS = 'https://github.com/BiP4/kloxonext/blob/main/docs/API.md';

	function get() {}
	function write() {}

	static function initThisObjectRule($parent, $class, $name = null)
	{
		return 'apiaccess';
	}

	/** checks what a form or the command line asked for and makes the token: [token, error] */
	static function make($owner, $name, $scopes, $ips, $days, $by)
	{
		$name = trim((string)$name);
		$scopes = array_values(array_intersect(array_keys(KnApi::$scopes), array_filter((array)$scopes, 'is_string')));
		$nets = preg_split('/[\s,]+/', (string)$ips, -1, PREG_SPLIT_NO_EMPTY);

		if (!preg_match('/^[\p{L}\p{N} ._()-]{1,60}$/u', $name)) {
			return array(null, 'Give the token a name: up to 60 letters, digits, spaces or . _ - ( )');
		}

		if (!$scopes) {
			return array(null, 'Select at least one permission.');
		}

		foreach ($nets as $n) {
			if (!KnApi::validNet($n)) {
				return array(null, "'{$n}' is not an IP address or a network (203.0.113.5, 203.0.113.0/24, 2001:db8::/64).");
			}
		}

		if (!ctype_digit((string)$days) || ((int)$days > 3650)) {
			return array(null, 'The number of days is 0 (never expires) to 3650.');
		}

		$o = new Client(null, 'localhost', (string)$owner);
		$o->get();

		if (($o->dbaction === 'add') || !$o->isNotCustomer()) {
			return array(null, 'Tokens belong to the administrator or to a reseller.');
		}

		if (count(KnApi::tokens($owner)) >= 50) {
			return array(null, 'This account already has 50 tokens: revoke the ones no longer used.');
		}

		list($token) = KnApi::create($owner, $name, $scopes, $nets, (int)$days, $by);

		return array($token, null);
	}

	/** public key of the certificate of the panel, as CURLOPT_PINNEDPUBLICKEY takes it */
	static function pin()
	{
		$key = openssl_pkey_get_public((string)@file_get_contents('/usr/local/lxlabs/kloxo/etc/program.pem'));
		$d = $key ? openssl_pkey_get_details($key) : null;

		if (!$d) {
			return '';
		}

		$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $d['key']));

		return 'sha256//' . base64_encode(hash('sha256', $der, true));
	}

	/** what a form asked for: [ok, message, new token] */
	function handlePost($owner)
	{
		global $login;

		$post = array('clamav', 'post');
		$do = $post('kn_av_do');

		if ($do === 'create') {
			$by = $login->isAuxiliary() ? $login->getAuxiliaryId() : $login->nname;
			list($token, $err) = self::make($owner, $post('kn_av_name'), isset($_POST['kn_av_scope']) ? $_POST['kn_av_scope'] : array(),
				$post('kn_av_ips'), $post('kn_av_days'), $by);

			return $err ? array(false, $err, null) : array(true, 'The token was made. Copy it now: it is not shown again.', $token);
		}

		if ($do === 'revoke') {
			$ok = KnApi::revoke($post('kn_av_id'), $owner);

			return array($ok, $ok ? 'The token was revoked; it no longer works.' : 'There is no such token.', null);
		}

		if (($do === 'legacy') && $login->isAdmin()) {
			$ok = KnApi::setLegacyMode($post('kn_av_legacy'));

			return array($ok, $ok ? 'The setting was saved.' : 'Unknown setting.', null);
		}

		return array(false, 'Unknown action.', null);
	}

	function showRawPrint($subaction = null)
	{
		global $login;

		$account = $this->getParentO();

		if (!is_object($account) || ($account->getClass() !== 'client') || !$account->isNotCustomer()) {
			print("<p>API tokens are available to the administrator and to resellers.</p>");

			return;
		}

		// a token acts as the account: only who is logged in to it makes one
		if ($account->nname !== $login->nname) {
			print("<p>Log in as this account to manage its API tokens.</p>");

			return;
		}

		$h = array('KnClam', 'h');
		$msg = null;

		if (($_SERVER['REQUEST_METHOD'] === 'POST') && isset($_POST['kn_av_do'])) {
			$msg = $this->handlePost($account->nname);
		}

		$tab = KnClam::get('kn_av_tab', array('log', 'connect', 'settings'));
		$tabs = array('' => 'Tokens', 'log' => 'Activity', 'connect' => 'Connect a platform');

		if ($login->isAdmin()) {
			$tabs['settings'] = 'Settings';
		} elseif ($tab === 'settings') {
			$tab = '';
		}

		KnClam::printStyle();
		echo '<div class="kn-av">';

		if ($msg) {
			echo '<div class="kn-av-msg', $msg[0] ? '' : ' err', '" role="status">', $h($msg[1]), '</div>';

			if ($msg[2]) {
				echo '<div class="kn-av-card"><h3>New token</h3><p><code id="kn-api-new" style="user-select:all;word-break:break-all">', $h($msg[2]),
					'</code></p><p>Whoever has it can do what its permissions allow: keep it like a password.</p></div>';
			}
		}

		echo '<nav class="kn-av-tabs">';

		foreach ($tabs as $k => $t) {
			echo '<a href="', $h(KnClam::url(array('tab' => $k))), '" class="', ($tab === $k) ? 'on' : '', '">', $h($t), '</a>';
		}

		echo '</nav>';

		if ($tab === 'log') {
			$this->printLog($account);
		} elseif ($tab === 'connect') {
			$this->printConnect($account);
		} elseif ($tab === 'settings') {
			$this->printSettings();
		} else {
			$this->printTokens($account, $msg && !$msg[0]);
		}

		echo '</div>';
	}

	function printTokens($account, $again)
	{
		$h = array('KnClam', 'h');
		$old = function ($k, $d = '') use ($again) { return $again ? clamav::post($k) : $d; };
		$checked = ($again && isset($_POST['kn_av_scope'])) ? (array)$_POST['kn_av_scope'] : array_keys(KnApi::$scopes);
		$rows = KnApi::tokens($account->nname);
?>
	<p>A token lets a billing platform or another program work with the accounts under yours, without your password. It can never change your own account.</p>
	<div class="kn-av-tablebox"><table>
		<thead><tr><th scope="col">Name</th><th scope="col">Permissions</th><th scope="col">Addresses</th><th scope="col">Last used</th><th scope="col">Expires</th><th scope="col">Action</th></tr></thead>
		<tbody>
		<?php foreach ($rows as $t) { $over = $t['expires'] && ($t['expires'] < time()); ?>
		<tr>
			<td><?= $h($t['name']) ?><small><code>kn_<?= $h($t['id']) ?>_…</code></small><small>made <?= KnClam::date($t['created']) ?> by <?= $h($t['by']) ?></small></td>
			<td><?= (count($t['scopes']) === count(KnApi::$scopes)) ? 'All' : $h(implode(', ', $t['scopes'])) ?></td>
			<td><?= $t['ips'] ? $h(implode(', ', $t['ips'])) : '<span class="kn-av-badge warn">any</span>' ?></td>
			<td><?= KnClam::date($t['last'][0]) ?><small><?= $h($t['last'][1]) ?></small></td>
			<td><?= !$t['expires'] ? 'never' : ($over ? '<span class="kn-av-badge bad">expired</span>' : date('Y-m-d', $t['expires'])) ?></td>
			<td><?= clamav::form('revoke') ?><input type="hidden" name="kn_av_id" value="<?= $h($t['id']) ?>"><button type="submit" class="kn-av-btn danger" onclick="return confirm('Revoke this token? The program that uses it stops working at once.')">Revoke</button></form></td>
		</tr>
		<?php } ?>
		<?php if (!$rows) { ?><tr><td colspan="6"><div class="kn-av-empty">No token yet.</div></td></tr><?php } ?>
		</tbody>
	</table></div>
	<?= clamav::form('create', 'kn-av-card kn-av-form') ?>
		<h3>New token</h3>
		<label for="kn_av_name">Name<input type="text" id="kn_av_name" name="kn_av_name" maxlength="60" required placeholder="WHMCS" value="<?= $h($old('kn_av_name')) ?>"></label>
		<label for="kn_av_ips">Allowed addresses<input type="text" id="kn_av_ips" name="kn_av_ips" placeholder="203.0.113.5, 2001:db8::/64" value="<?= $h($old('kn_av_ips')) ?>">
			<span>The address of the server where the platform runs. Empty: any address (less secure).</span></label>
		<label for="kn_av_days">Expires after (days)<input type="number" id="kn_av_days" name="kn_av_days" min="0" max="3650" required value="<?= $h($old('kn_av_days', '0')) ?>">
			<span>0: never.</span></label>
		<fieldset style="border:0;padding:0;margin:0;display:grid;gap:6px"><legend style="padding:0;margin-bottom:6px">Permissions</legend>
		<?php foreach (KnApi::$scopes as $s => $text) { $id = 'kn_av_s_' . str_replace(':', '_', $s); ?>
			<div><input type="checkbox" id="<?= $id ?>" name="kn_av_scope[]" value="<?= $s ?>"<?= in_array($s, $checked, true) ? ' checked' : '' ?>>
				<label for="<?= $id ?>" style="display:inline"><code><?= $s ?></code> – <?= $h($text) ?></label></div>
		<?php } ?>
		</fieldset>
		<div><button type="submit" class="kn-av-btn primary">Make the token</button></div>
	</form>
<?php
	}

	function printLog($account)
	{
		$h = array('KnClam', 'h');
		// refused requests have no account: they are for the administrator
		$rows = KnApi::lastLog($account->isAdmin() ? null : $account->nname);
		$names = array_column(KnApi::tokens($account->isAdmin() ? null : $account->nname), 'name', 'id');
?>
	<p>The last <?= count($rows) ?> requests to the API, the newest first. Passwords and tokens are never written here. The panel itself does not use the API: every line comes from a program or a browser that opened its address.</p>
	<div class="kn-av-tablebox"><table>
		<thead><tr><th scope="col">Date</th><th scope="col">Address</th><th scope="col">Token</th><th scope="col">Request</th><th scope="col">Answer</th></tr></thead>
		<tbody>
		<?php foreach ($rows as $r) { $ok = ($r['status'] === 'ok') || (is_int($r['status']) && ($r['status'] < 400)); ?>
		<tr>
			<td><?= KnClam::date($r['ts']) ?></td>
			<td><?= $h($r['ip']) ?></td>
			<td><?= ($r['token'] === '') ? '-' : $h(isset($names[$r['token']]) ? $names[$r['token']] : $r['token']) ?><small><?= $h($r['owner']) ?></small></td>
			<td><code><?= $h($r['do']) ?></code><small><?= $h(isset($r['agent']) ? $r['agent'] : '') ?></small></td>
			<td><span class="kn-av-badge <?= $ok ? 'good' : 'bad' ?>"><?= $h($r['status']) ?></span><small><?= $h($r['error']) ?></small></td>
		</tr>
		<?php } ?>
		<?php if (!$rows) { ?><tr><td colspan="5"><div class="kn-av-empty">No request yet.</div></td></tr><?php } ?>
		</tbody>
	</table></div>
<?php
	}

	function printConnect($account)
	{
		$h = array('KnClam', 'h');
		$host = preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST']);
		$port = KnApi::isHttps() ? (int)$_SERVER['SERVER_PORT'] : 7777;
?>
	<div class="kn-av-card"><h3>Address of the API</h3>
		<dl><dt>Host</dt><dd><code><?= $h($host) ?></code></dd><dt>Port</dt><dd><code><?= $port ?></code> (HTTPS)</dd>
			<dt>New API</dt><dd><code>https://<?= $h($host) ?>:<?= $port ?>/api/v1/</code></dd>
			<dt>Old API</dt><dd><code>https://<?= $h($host) ?>:<?= $port ?>/webcommand.php</code></dd>
			<dt>Key pin</dt><dd><code><?= $h(self::pin()) ?></code></dd></dl>
		<p style="margin-top:10px">Use a host name with a valid certificate. The key pin is only for a self-signed one: write it after the token, separated by a space, in the access hash field of the module.</p></div>
	<div class="kn-av-card"><h3>WHMCS, FOSSBilling</h3>
		<p>Copy the module from the folder <code>integrations</code> of the KloxoNext repository, add a server with the host and port above and put a token in the access hash field.</p></div>
	<div class="kn-av-card"><h3>Older Kloxo / LxAdmin modules</h3>
		<p>Nothing to install: user name <code><?= $h($account->nname) ?></code>, and a token in the <b>password</b> field instead of your password.</p></div>
	<div class="kn-av-card"><h3>Any other program</h3>
		<pre>curl -H "Authorization: Bearer kn_..." https://<?= $h($host) ?>:<?= $port ?>/api/v1/accounts</pre>
		<p>All the requests are described in the <a href="<?= self::DOCS ?>" target="_blank" rel="noopener noreferrer">documentation</a>, also as an OpenAPI file.</p></div>
<?php
	}

	function printSettings()
	{
		$mode = KnApi::legacyMode();
?>
	<?= clamav::form('legacy', 'kn-av-card kn-av-form') ?>
		<h3>Old API (webcommand.php)</h3>
		<label for="kn_av_legacy">State<?= clamav::select('legacy', $mode, KnApi::$legacyModes) ?>
			<span>The older modules work with a token in their password field; the password of an account is never accepted. Turn it off when no program uses it.</span></label>
		<div><button type="submit" class="kn-av-btn primary">Save</button></div>
	</form>
<?php
	}
}
