/* My rides: change dates, cancel, email-me-my-link. */
(function () {
	'use strict';
	var C = window.CCMe || {};
	if (!C.api) return;
	function post(path, body) {
		return fetch(C.api.replace(/\/$/, '') + path, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
			body: JSON.stringify(body || {})
		}).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); });
	}
	function say(el, text, bad) { el.textContent = text; el.hidden = false; el.classList.toggle('is-bad', !!bad); }

	// Booking cards: open a form, send it.
	document.querySelectorAll('.cc-me__card').forEach(function (card) {
		var id = card.getAttribute('data-loan'), msg = card.querySelector('.cc-me__msg');
		card.querySelectorAll('[data-act]').forEach(function (b) {
			b.addEventListener('click', function () {
				var f = card.querySelector('[data-form="' + b.getAttribute('data-act') + '"]');
				card.querySelectorAll('.cc-me__form').forEach(function (x) { if (x !== f) x.hidden = true; });
				f.hidden = !f.hidden;
				if (!f.hidden) { var first = f.querySelector('input,textarea'); if (first) first.focus(); }
			});
		});
		card.querySelectorAll('.cc-me__form').forEach(function (f) {
			var dates = f.querySelectorAll('input[type=date]');
			dates.forEach(function (i) { i.min = C.today; if (C.horizon) i.max = C.horizon; });
			f.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var kind = f.getAttribute('data-form'), data = {};
				var fd; try { fd = new FormData(f, ev.submitter); } catch (e) { fd = new FormData(f); if (ev.submitter && ev.submitter.name) fd.append(ev.submitter.name, ev.submitter.value); }
				fd.forEach(function (v, k) {
					if (v instanceof File) return;
					var m = k.match(/^(\w+)\[(\w*)\]$/);
					if (m && m[2]) { (data[m[1]] = data[m[1]] || {})[m[2]] = v; }
					else if (m) { (data[m[1]] = data[m[1]] || []).push(v); }
					else data[k] = v;
				});
				if (f.querySelector('[data-photos]') && f.querySelector('[data-photos]').getAttribute('data-busy')) { say(msg, 'Wait a moment: photos are still uploading.', true); return; }
				if (kind === 'case' && data.do === 'own' && !data.ack) { say(msg, 'Tick the box to accept the terms of fixing it yourself.', true); return; }
				if (kind === 'issue' && !(data.note || '').trim()) { say(msg, 'Tell us what’s wrong.', true); return; }
				if (kind === 'change' && data.end < data.start) { say(msg, 'The end date is before the start.', true); return; }
				if (kind === 'handoff' && data.answer === 'flag' && !(data.note || '').trim()) { say(msg, 'Tell us what needs attention, so we can sort it.', true); f.querySelector('textarea').focus(); return; }
				var btn = f.querySelector('button[type=submit]'); btn.disabled = true;
				post('/me/loans/' + id + '/' + kind, data).then(function (res) {
					btn.disabled = false;
					say(msg, (res.body && res.body.message) || 'Something went wrong. Please WhatsApp the crew.', !res.ok);
					if (res.ok && res.body.reload) { f.hidden = true; msg.scrollIntoView({ block: 'center' }); setTimeout(function () { location.reload(); }, 2600); return; }
					if (res.ok) {
						f.hidden = true;
						if (res.body.status === 'cancelled') { card.classList.add('is-cancelled'); card.querySelectorAll('.cc-me__acts').forEach(function (a) { a.hidden = true; }); }
					}
				}).catch(function () { btn.disabled = false; say(msg, 'No connection. Try again in a moment.', true); });
			});
		});
	});

	// Photos: shrunk in the browser (longest side 1600 px), uploaded one by one, kept private for the crew.
	function shrink(file) {
		return new Promise(function (ok, bad) {
			var img = new Image(), url = URL.createObjectURL(file);
			img.onload = function () {
				var s = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
				c.width = Math.round(img.width * s); c.height = Math.round(img.height * s);
				c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
				URL.revokeObjectURL(url);
				c.toBlob(function (b) { b ? ok(b) : bad(); }, 'image/jpeg', 0.82);
			};
			img.onerror = function () { URL.revokeObjectURL(url); bad(); };
			img.src = url;
		});
	}
	document.querySelectorAll('[data-photos]').forEach(function (box) {
		var input = box.querySelector('input[type=file]'), thumbs = box.querySelector('.cc-me__thumbs');
		var form = box.closest('form'), msg = box.closest('.cc-me__card') && box.closest('.cc-me__card').querySelector('.cc-me__msg');
		input.addEventListener('change', function () {
			var files = [].slice.call(input.files || []), room = 5 - thumbs.children.length;
			if (files.length > room) { if (msg) say(msg, 'Up to 5 photos.', true); files = files.slice(0, Math.max(0, room)); }
			var left = files.length; if (!left) return;
			box.setAttribute('data-busy', '1');
			files.forEach(function (file) {
				var t = document.createElement('span'); t.className = 'cc-me__thumb is-busy'; thumbs.appendChild(t);
				shrink(file).then(function (blob) {
					var body = new FormData(); body.append('photo', blob, 'photo.jpg');
					return fetch(C.api.replace(/\/$/, '') + '/me/photo', { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
				}).then(function (j) {
					if (!j || !j.ok) throw new Error(j && j.message);
					t.classList.remove('is-busy'); t.style.backgroundImage = 'url(' + URL.createObjectURL(file) + ')';
					var h = document.createElement('input'); h.type = 'hidden'; h.name = 'photos[]'; h.value = j.id; form.appendChild(h);
					var x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.setAttribute('aria-label', 'Remove photo');
					x.addEventListener('click', function () { t.remove(); h.remove(); }); t.appendChild(x);
				}).catch(function (e) { t.remove(); if (msg) say(msg, (e && e.message) || 'That photo didn’t upload. Try again.', true); })
				.then(function () { if (--left === 0) box.removeAttribute('data-busy'); });
			});
			input.value = '';
		});
	});

	// Signed out: email me my link.
	var link = document.querySelector('[data-cc-link]');
	if (link) {
		var m = link.querySelector('.cc-me__msg');
		link.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var btn = link.querySelector('button'); btn.disabled = true;
			post('/me/link', { email: link.querySelector('input[name=email]').value }).then(function (res) {
				btn.disabled = false; say(m, res.body && res.body.message || 'Please try again.', !res.ok);
			}).catch(function () { btn.disabled = false; say(m, 'No connection. Try again in a moment.', true); });
		});
	}

	// Signing out also forgets the details remembered for the request form.
	var out = document.querySelector('[data-cc-forget]');
	if (out) out.addEventListener('click', function () { try { localStorage.removeItem('cc_rider'); } catch (e) {} });
})();
