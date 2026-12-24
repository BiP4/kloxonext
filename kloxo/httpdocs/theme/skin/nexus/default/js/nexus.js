/*
 * KloxoNext 'nexus' skin - shell behaviour (no dependencies)
 */
(function () {
	'use strict';

	var root = document.documentElement;
	var mobile = window.matchMedia('(max-width: 860px)');

	function store(key, value) {
		try {
			if (value === null) { localStorage.removeItem(key); } else { localStorage.setItem(key, value); }
		} catch (e) { /* private mode: keep working without persistence */ }
	}

	/* ---- sidebar: drawer on phones, icon-collapse on desktop ------------ */

	function toggleSidebar() {
		if (mobile.matches) {
			root.classList.toggle('kn-sidebar-open');
		} else {
			var c = root.classList.toggle('kn-collapsed');
			store('kn-sidebar', c ? 'collapsed' : null);
			syncSections();
		}
	}

	function collapsedDesktop() {
		return root.classList.contains('kn-collapsed') && !mobile.matches;
	}

	// collapsed: every flyout closed (they open on hover); expanded: the section
	// holding the current page is open
	function syncSections() {
		document.querySelectorAll('.kn-nav-section').forEach(function (d) {
			d.open = !collapsedDesktop() && !!d.querySelector('[aria-current="page"]');
		});
	}

	document.addEventListener('click', function (e) {
		var t = e.target.closest('[data-kn-toggle-sidebar]');
		if (t) { toggleSidebar(); return; }

		if (e.target.closest('[data-kn-close-sidebar]')) {
			root.classList.remove('kn-sidebar-open');
			return;
		}

		var conf = e.target.closest('[data-kn-confirm]');
		if (conf && !window.confirm(conf.getAttribute('data-kn-confirm'))) {
			e.preventDefault();
			return;
		}

		if (e.target.closest('[data-kn-toast-close]')) {
			var toast = e.target.closest('[data-kn-toast]');
			if (toast) { toast.remove(); }
			return;
		}

		// close the account menu / collapsed flyouts when clicking elsewhere
		document.querySelectorAll('details.kn-user[open]').forEach(function (d) {
			if (!d.contains(e.target)) { d.removeAttribute('open'); }
		});

		if (collapsedDesktop()) {
			document.querySelectorAll('.kn-nav-section[open]').forEach(function (d) {
				if (!d.contains(e.target)) { d.removeAttribute('open'); }
			});
		}
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			root.classList.remove('kn-sidebar-open');
			document.querySelectorAll('details.kn-user[open]').forEach(function (d) { d.removeAttribute('open'); });
		}
	});

	// only one sidebar section open at a time keeps the menu short
	document.querySelectorAll('.kn-nav-section').forEach(function (d) {
		var summary = d.querySelector('summary');
		var timer = null;

		function place() {
			var sub = d.querySelector('.kn-nav-sub');
			if (!sub) { return; }
			var r = summary.getBoundingClientRect();
			sub.style.top = Math.max(8, Math.min(r.top - 8, window.innerHeight - sub.offsetHeight - 8)) + 'px';
		}

		function show() {
			if (!collapsedDesktop()) { return; }
			clearTimeout(timer);
			d.open = true;
			place();
		}

		function hide() {
			if (!collapsedDesktop()) { return; }
			clearTimeout(timer);
			// short delay: lets the pointer travel from the icon into the flyout
			timer = setTimeout(function () { d.open = false; }, 180);
		}

		d.addEventListener('toggle', function () {
			if (!d.open) { return; }
			document.querySelectorAll('.kn-nav-section[open]').forEach(function (o) {
				if (o !== d) { o.removeAttribute('open'); }
			});
			if (collapsedDesktop()) { place(); }
		});

		// collapsed sidebar: flyouts follow the pointer / keyboard focus, clicks do not pin them
		d.addEventListener('mouseenter', show);
		d.addEventListener('mouseleave', hide);
		d.addEventListener('focusin', show);
		d.addEventListener('focusout', function (e) {
			if (!d.contains(e.relatedTarget)) { hide(); }
		});
		summary.addEventListener('click', function (e) {
			if (collapsedDesktop()) { e.preventDefault(); show(); }
		});
	});

	mobile.addEventListener('change', syncSections);
	syncSections();

	/* ---- light / dark theme --------------------------------------------- */

	document.querySelectorAll('[data-kn-theme-toggle]').forEach(function (b) {
		b.addEventListener('click', function () {
			var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
			root.setAttribute('data-theme', next);
			store('kn-theme', next);
		});
	});

	/* ---- page title: last breadcrumb entry -------------------------------- */

	var title = document.getElementById('kn-page-title');
	// first cell of the navigation bar holds the path; the second one "Login as ..."
	var nav = document.querySelector('.kn-main .verb4 .tbl_navigation td') || document.querySelector('.kn-main .verb4');
	if (title && nav) {
		// "admin — {All Clients}" -> "All Clients"
		var parts = nav.textContent.replace(/\s+/g, ' ').split(/[—»›]/);
		// drop braces and icon-font glyphs (private use area)
		var last = parts[parts.length - 1].replace(/[{}-☐]/g, '').trim();
		title.textContent = last;
		if (last) { document.title = last + ' · KloxoNext'; }
	}

	/* ---- wide legacy tables scroll horizontally instead of breaking layout */

	document.querySelectorAll('.kn-main table').forEach(function (t) {
		if (t.closest('.kn-table-wrap')) { return; }
		var isData = t.querySelector(':scope > tbody > tr.tablerow0, :scope > tbody > tr.tablerow1, :scope > tbody > tr > td.tableheader');
		if (!isData) { return; }
		var w = document.createElement('div');
		w.className = 'kn-table-wrap';
		t.parentNode.insertBefore(w, t);
		w.appendChild(t);
	});

	window.requestAnimationFrame(function () {
		window.requestAnimationFrame(function () { root.classList.remove('kn-preload'); });
	});

	/* ---- MySQL / PostgreSQL Databases: add database / Add User / Permissions -- */
	/* the new-user fields only for "Create a new user", the privilege boxes
	   only for "Custom" (in groups), Permissions reloads with the user chosen
	   (its privileges are shown) */

	function knDbForm(cls, pp, groups) {
		var pre = 'frm_' + cls + '_c_';
		var sel = document.querySelector('select[name="' + pre + 'kn_dbuser"]');
		var set = document.querySelector('select[name="' + pre + 'kn_privset"]');
		var puser = document.querySelector('select[name="' + pre + 'kn_puser"]');

		if (!sel && !set) { return; }

		function row(name) {
			var i = document.querySelector('[name="' + pre + name + '"], [name="' + pre + name + '_aaa_checked"]');
			return i ? i.closest('div[align="left"]') : null;
		}

		function show(name, on) {
			var r = row(name);
			if (r) { r.style.display = on ? '' : 'none'; }
		}

		// a heading with a box that checks / clears its whole group
		function group(title, names) {
			var first = row(pp + names[0]);
			if (!first) { return null; }
			var h = document.createElement('div');
			h.className = 'kn-db-privgroup';
			h.innerHTML = '<label><input type="checkbox"> <b></b></label>';
			h.querySelector('b').textContent = title;
			first.parentNode.insertBefore(h, first);
			var all = h.querySelector('input');
			var boxes = names.map(function (n) { return document.querySelector('[name="' + pre + pp + n + '_aaa_checked"]'); }).filter(Boolean);
			function sync() { all.checked = boxes.every(function (b) { return b.checked; }); }
			all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); });
			boxes.forEach(function (b) { b.addEventListener('change', sync); });
			sync();
			return h;
		}

		var heads = [], privs = [];

		groups.forEach(function (g) {
			heads.push(group(g[0], g[1]));
			privs = privs.concat(g[1]);
		});

		var pw = pre + 'dbpassword';
		var need = window.global_need_list ? window.global_need_list[pw] : null;
		var needc = window.global_need_list ? window.global_need_list.frm_confirm_password : null;
		var match = window.global_match_list ? window.global_match_list.frm_confirm_password : null;

		function update() {
			var choice = sel ? sel.value : 'existing';
			var isNew = (choice === '--new--');
			var none = (choice === '--none--');

			['kn_newuser', 'kn_host', 'dbpassword', 'kn_max_queries', 'kn_max_updates', 'kn_max_connections', 'kn_max_user_connections'].forEach(function (n) { show(n, isNew); });

			var conf = document.querySelector('[name="frm_confirm_password"]');
			if (conf) { var cr = conf.closest('div[align="left"]'); if (cr) { cr.style.display = isNew ? '' : 'none'; } }

			// the panel's own check of required fields: the password only for a new user
			if (window.global_need_list && need) {
				if (isNew) { window.global_need_list[pw] = need; } else { delete window.global_need_list[pw]; }
			}
			if (window.global_need_list && needc) {
				if (isNew) { window.global_need_list.frm_confirm_password = needc; } else { delete window.global_need_list.frm_confirm_password; }
			}
			if (window.global_match_list && match) {
				if (isNew) { window.global_match_list.frm_confirm_password = match; } else { delete window.global_match_list.frm_confirm_password; }
			}

			var custom = set && (set.value === 'custom');
			show('kn_privset', !none);
			privs.forEach(function (n) { show(pp + n, !none && custom); });
			heads.forEach(function (g) { if (g) { g.style.display = (!none && custom) ? '' : 'none'; } });
		}

		if (sel) { sel.addEventListener('change', update); }
		if (set) { set.addEventListener('change', update); }
		update();

		if (puser) {
			puser.addEventListener('change', function () {
				var u = new URL(window.location.href);
				u.searchParams.set('kn_user', puser.value);
				window.location.href = u.toString();
			});
		}
	}

	knDbForm('mysqldb', 'priv_', [
		['Data', ['select', 'insert', 'update', 'delete']],
		['Structure', ['create', 'drop', 'alter', 'index', 'references', 'create_temporary_tables', 'lock_tables',
			'execute', 'create_view', 'show_view', 'create_routine', 'alter_routine', 'event', 'trigger']]
	]);

	knDbForm('pgsqldb', 'pgpriv_', [
		['Data', ['select', 'insert', 'update', 'delete', 'truncate']],
		['Other', ['references', 'trigger', 'execute', 'temporary']]
	]);

	/* ---- success toast fades out; errors stay ----------------------------- */

	var ok = document.querySelector('.kn-toast-ok');
	if (ok) {
		setTimeout(function () {
			ok.style.transition = 'opacity .4s ease';
			ok.style.opacity = '0';
			setTimeout(function () { ok.remove(); }, 450);
		}, 6000);
	}
})();
