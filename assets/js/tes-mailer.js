/**
 * TES Mailer front end: signup forms, the first-visit popup, and
 * abandoned-checkout capture. No dependencies. Styling is done by
 * toggling classes. The theme SCSS owns every visual rule.
 */
(function () {
	'use strict';

	var cfg = window.TESMailer || {};
	var store = {
		get: function (k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } },
		set: function (k, v) { try { window.localStorage.setItem(k, v); } catch (e) { /* private mode */ } }
	};

	/* Turnstile (spam check), loaded only when someone starts using a form. */
	var tsPromise = null;
	function loadTurnstile() {
		if (!cfg.sitekey) { return Promise.resolve(null); }
		if (window.turnstile) { return Promise.resolve(window.turnstile); }
		if (tsPromise) { return tsPromise; }
		tsPromise = new Promise(function (resolve) {
			var s = document.createElement('script');
			s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
			s.async = true;
			s.onload = function () { resolve(window.turnstile || null); };
			s.onerror = function () { resolve(null); };
			document.head.appendChild(s);
		});
		return tsPromise;
	}

	function setupForm(form) {
		var box = form.querySelector('.tes-mailer-turnstile');
		var msg = form.querySelector('.tes-mailer-msg');
		var btn = form.querySelector('button[type="submit"]');
		var widget = null;
		var token = '';
		var waiting = null;

		function prepare() {
			if (widget !== null || !box) { return; }
			widget = 'pending';
			loadTurnstile().then(function (ts) {
				if (!ts) { widget = null; return; }
				widget = ts.render(box, {
					sitekey: cfg.sitekey,
					appearance: 'interaction-only',
					callback: function (t) { token = t; if (waiting) { waiting(); waiting = null; } },
					'expired-callback': function () { token = ''; }
				});
			});
		}

		function getToken() {
			if (!cfg.sitekey || token) { return Promise.resolve(token); }
			prepare();
			return new Promise(function (resolve) {
				var done = false;
				waiting = function () { if (!done) { done = true; resolve(token); } };
				setTimeout(function () { if (!done) { done = true; resolve(token); } }, 8000);
			});
		}

		function show(text, ok) {
			msg.textContent = text;
			msg.classList.toggle('is-success', !!ok);
			msg.classList.toggle('is-error', !ok);
		}

		form.addEventListener('focusin', prepare, { once: true });

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var email = form.querySelector('input[name="email"]');
			if (!email.value || !email.checkValidity()) {
				show('Please enter a valid email address.', false);
				email.focus();
				return;
			}
			btn.disabled = true;
			form.classList.add('is-busy');
			show('Signing you up…', true);

			getToken().then(function (t) {
				var first = form.querySelector('input[name="first_name"]');
				return fetch(cfg.rest, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({
						email: email.value,
						first_name: first ? first.value : '',
						website: form.querySelector('input[name="website"]').value,
						source: form.getAttribute('data-tes-mailer'),
						turnstile: t
					})
				});
			}).then(function (r) {
				return r.json();
			}).then(function (data) {
				show(data.message || 'Something went wrong. Please try again.', !!data.ok);
				if (data.ok) {
					store.set('tes_mailer_subscribed', '1');
					form.classList.add('is-done');
					form.reset();
				}
			}).catch(function () {
				show('Something went wrong. Please try again.', false);
			}).then(function () {
				btn.disabled = false;
				form.classList.remove('is-busy');
				token = '';
				if (window.turnstile && widget && widget !== 'pending') { try { window.turnstile.reset(widget); } catch (err) { /* ignore */ } }
			});
		});
	}

	/* First-visit popup. */
	function setupPopup() {
		// Visitors who arrive from one of our emails are subscribers: never show them the popup.
		if (/[?&]utm_source=tes-mailer\b/.test(window.location.search)) { store.set('tes_mailer_subscribed', '1'); }
		var dlg = document.getElementById('tes-mailer-popup');
		if (!dlg || !cfg.popup || typeof dlg.showModal !== 'function') { return; }
		if (store.get('tes_mailer_subscribed')) { return; }
		var dismissed = parseInt(store.get('tes_mailer_popup_dismissed') || '0', 10);
		if (dismissed && Date.now() - dismissed < cfg.popup.days * 864e5) { return; }

		var shown = false;
		function open() {
			if (shown || document.querySelector('dialog[open]')) { return; }
			shown = true;
			window.removeEventListener('scroll', onScroll);
			dlg.showModal();
			dlg.classList.add('is-open');
		}
		function close() {
			dlg.classList.remove('is-open');
			dlg.close();
			store.set('tes_mailer_popup_dismissed', String(Date.now()));
		}
		function onScroll() {
			var h = document.documentElement.scrollHeight - window.innerHeight;
			if (h > 0 && (window.scrollY / h) * 100 >= cfg.popup.scroll) { open(); }
		}

		setTimeout(open, cfg.popup.delay * 1000);
		window.addEventListener('scroll', onScroll, { passive: true });
		dlg.querySelectorAll('[data-tes-mailer-close]').forEach(function (b) { b.addEventListener('click', close); });
		dlg.addEventListener('cancel', function () { store.set('tes_mailer_popup_dismissed', String(Date.now())); dlg.classList.remove('is-open'); });
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { close(); } });
	}

	/* Abandoned checkout: save the cart once an email is typed. */
	function setupCapture() {
		if (!cfg.capture) { return; }
		var last = '';
		var timer = null;
		function send() {
			var email = document.getElementById('billing_email');
			if (!email || !email.value || !email.checkValidity() || email.value === last) { return; }
			last = email.value;
			var first = document.getElementById('billing_first_name');
			var body = new URLSearchParams({
				action: 'tes_mailer_capture',
				nonce: cfg.capture.nonce,
				email: email.value,
				first_name: first ? first.value : ''
			});
			fetch(cfg.capture.url, { method: 'POST', credentials: 'same-origin', body: body }).catch(function () { /* best effort */ });
		}
		document.addEventListener('change', function (e) {
			if (e.target && (e.target.id === 'billing_email' || e.target.id === 'billing_first_name')) {
				if (e.target.id === 'billing_first_name') { last = ''; }
				clearTimeout(timer);
				timer = setTimeout(send, 600);
			}
		});
		setTimeout(send, 1500); // Logged-in customers arrive with the email filled in.
	}

	function init() {
		document.querySelectorAll('form[data-tes-mailer]').forEach(setupForm);
		setupPopup();
		setupCapture();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
