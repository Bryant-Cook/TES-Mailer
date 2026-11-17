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
			// Preferences page form: the topic checkboxes, if the form has them.
			var boxes = form.querySelectorAll('input[name="topics[]"]');
			var topics = Array.prototype.filter.call(boxes, function (b) { return b.checked; }).map(function (b) { return b.value; });
			if (boxes.length && !topics.length) {
				show('Check at least one email you want.', false);
				boxes[0].focus();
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
						topics: boxes.length ? topics : null,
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

	/* Recording Queue page: built from the live REST feed, so the cached page is never stale. */
	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text) { n.textContent = text; }
		return n;
	}
	function link(href, cls, text) {
		var a = el('a', cls, text);
		a.href = href;
		if (!/theepicstorm\.com/.test(href)) { a.target = '_blank'; a.rel = 'noopener'; }
		return a;
	}
	function queueItem(r) {
		var li = el('li', 'tes-queue-item border-color-quaternary-2');
		var tags = el('p', 'tes-queue-tags');
		if (r.format) { tags.appendChild(el('span', 'tes-queue-tag', r.format)); }
		if (r.status === 'up_next') { tags.appendChild(el('span', 'tes-queue-tag tes-queue-tag--next', 'Recording next')); }
		if (r.status === 'recorded') { tags.appendChild(el('span', 'tes-queue-tag tes-queue-tag--next', 'Recorded, coming soon')); }
		if (r.donation) { tags.appendChild(el('span', 'tes-queue-tag tes-queue-tag--donation', 'Donation deck')); }
		li.appendChild(tags);
		li.appendChild(el('h3', 'tes-queue-deck font-header-stack', r.deck));
		var meta = [];
		if (r.credit) { meta.push('Deck by ' + r.credit); }
		if (r.donor) { meta.push('Donated by ' + r.donor); }
		if (meta.length) { li.appendChild(el('p', 'tes-queue-meta', meta.join(' · '))); }
		if (r.decklist) { li.appendChild(link(r.decklist, 'btn tes-mailer-btn bg-color-tertiary-1 color-white font-header-stack text-uppercase tes-queue-btn', 'View decklist')); }
		return li;
	}
	function renderQueue(box, data) {
		box.textContent = '';
		box.setAttribute('aria-busy', 'false');
		box.appendChild(el('h2', 'tes-queue-heading font-header-stack color-primary-1', 'Coming Up on the Channel'));
		if (data.slotsLeft !== null && data.slotsLeft !== undefined) {
			box.appendChild(el('p', 'tes-queue-slots', 'Only ' + data.slotsLeft + ' recording ' + (data.slotsLeft === 1 ? 'slot' : 'slots') + ' left this month.'));
		}
		if (data.upcoming.length) {
			var ol = el('ol', 'tes-queue-list');
			data.upcoming.forEach(function (r) { ol.appendChild(queueItem(r)); });
			box.appendChild(ol);
		} else {
			box.appendChild(el('p', 'tes-queue-empty', 'The queue is empty right now. Yours could be next.'));
		}
		if (data.pending) {
			box.appendChild(el('p', 'tes-queue-pending', 'Plus ' + data.pending + ' donation ' + (data.pending === 1 ? 'deck' : 'decks') + ' waiting on details.'));
		}
		var recent = data.recent.filter(function (r) { return r.video && r.thumb; });
		if (recent.length) {
			box.appendChild(el('h2', 'tes-queue-heading font-header-stack color-primary-1', 'Recently Recorded'));
			var ul = el('ul', 'tes-queue-videos');
			recent.forEach(function (r) {
				var li = el('li', 'tes-queue-video');
				var a = link(r.video, 'tes-queue-video-link');
				var img = el('img', 'tes-queue-thumb');
				img.src = r.thumb;
				img.alt = 'Watch ' + [r.format, r.deck].filter(Boolean).join(' ');
				img.loading = 'lazy';
				a.appendChild(img);
				a.appendChild(el('span', 'tes-queue-video-title font-header-stack', [r.format, r.deck].filter(Boolean).join(' ')));
				li.appendChild(a);
				if (r.donor) { li.appendChild(el('p', 'tes-queue-meta', 'Donated by ' + r.donor)); }
				ul.appendChild(li);
			});
			box.appendChild(ul);
		}
		if (data.donateUrl) {
			var cta = el('aside', 'tes-queue-cta');
			cta.appendChild(el('h2', 'tes-queue-heading font-header-stack color-primary-1', 'Want Your Deck on the Channel?'));
			cta.appendChild(el('p', '', 'Donate a deck and Bryant will play it on the channel. It is the best way to see your brew in action, and it supports the channel too.'));
			if (data.tiers.length) {
				var tl = el('ul', 'tes-queue-tiers');
				data.tiers.forEach(function (t) {
					var li = el('li');
					li.appendChild(el('strong', '', t.name));
					li.appendChild(document.createTextNode(t.price > 0 ? ': $' + t.price.toFixed(2) : ': Free!'));
					tl.appendChild(li);
				});
				cta.appendChild(tl);
			}
			cta.appendChild(link(data.donateUrl, 'btn tes-mailer-btn bg-color-tertiary-1 color-white font-header-stack text-uppercase', 'Submit a deck'));
			box.appendChild(cta);
		}
	}
	function setupQueue() {
		document.querySelectorAll('[data-tes-queue]').forEach(function (box) {
			fetch(box.getAttribute('data-tes-queue'), { credentials: 'omit' })
				.then(function (r) { return r.json(); })
				.then(function (data) { renderQueue(box, data); })
				.catch(function () {
					box.setAttribute('aria-busy', 'false');
					box.textContent = 'The recording queue could not load. Please refresh the page.';
				});
		});
	}

	/* Email preferences page: "All emails" checkbox checks or clears every topic.
	   It stays hidden without JS, because the server reads only the topic boxes. */
	function setupPrefs() {
		document.querySelectorAll('form[data-tes-prefs]').forEach(function (form) {
			var all = form.querySelector('[data-tes-prefs-all]');
			var wrap = form.querySelector('[data-tes-prefs-all-wrap]');
			var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="topics[]"]'));
			if (!all || !wrap || !boxes.length) { return; }

			function sync() {
				var on = boxes.filter(function (b) { return b.checked; }).length;
				all.checked = on === boxes.length;
				all.indeterminate = on > 0 && on < boxes.length;
			}
			all.addEventListener('change', function () {
				boxes.forEach(function (b) { b.checked = all.checked; });
				sync();
			});
			boxes.forEach(function (b) { b.addEventListener('change', sync); });
			sync();
			wrap.hidden = false;
		});
	}

	function init() {
		document.querySelectorAll('form[data-tes-mailer]').forEach(setupForm);
		setupPrefs();
		setupPopup();
		setupCapture();
		setupQueue();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
