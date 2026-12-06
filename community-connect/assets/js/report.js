/*
 * Report 2026 (inc/report/report.php): the moving parts of the private report page.
 * Counters count up, the letter opens, a month or a seat can be picked, the map switches years.
 * Everything reads data-* attributes from the page, so the page works (static) without this file.
 */
(function () {
	'use strict';

	var ACCENT = '#FFB1EC', INK = '#141217', PAPER = '#F4EEE4', OCHRE = '#A56C12';
	var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	function all(sel, root) {
		return Array.prototype.slice.call((root || document).querySelectorAll(sel));
	}
	function one(sel) {
		return document.querySelector(sel);
	}
	function onPick(el, fn) {
		el.addEventListener('click', fn);
		el.addEventListener('mouseenter', fn);
		el.addEventListener('focus', fn);
	}

	/* Counters: from 0 to the number in data-count, in 1.8 s. */
	var counters = all('[data-count]');
	if (counters.length && !reduce && window.requestAnimationFrame) {
		var t0 = null;
		var draw = function (e) {
			counters.forEach(function (el) {
				el.textContent = Math.round(Number(el.getAttribute('data-count')) * e).toLocaleString('en-US');
			});
		};
		draw(0);
		window.requestAnimationFrame(function step(now) {
			if (t0 === null) { t0 = now; }
			var t = Math.min(1, (now - t0) / 1800);
			draw(1 - Math.pow(1 - t, 3));
			if (t < 1) { window.requestAnimationFrame(step); }
		});
	}

	/* The letter: opens on a click, and reads in German or English (data-lang on each text, data-set-lang on the two buttons). */
	var more = one('[data-letter]'), letterBtn = one('[data-letter-btn]');
	var lang = (more && more.getAttribute('data-lang-default')) || 'en';
	function label(kind) {
		return (letterBtn && (letterBtn.getAttribute('data-' + kind + '-' + lang) || letterBtn.getAttribute('data-' + kind + '-en')))
			|| (kind === 'close' ? 'Close the letter' : 'Read the whole letter');
	}
	function setLang(l) {
		lang = l;
		all('[data-lang]').forEach(function (el) {
			if (el.getAttribute('data-lang') === l) { el.removeAttribute('hidden'); } else { el.setAttribute('hidden', ''); }
		});
		all('[data-set-lang]').forEach(function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-set-lang') === l ? 'true' : 'false');
		});
		if (letterBtn) { letterBtn.textContent = label(more && more.hasAttribute('hidden') ? 'open' : 'close'); }
	}
	all('[data-set-lang]').forEach(function (b) {
		b.addEventListener('click', function () { setLang(b.getAttribute('data-set-lang')); });
	});
	if (more && letterBtn) {
		letterBtn.addEventListener('click', function () {
			var open = more.hasAttribute('hidden');
			if (open) { more.removeAttribute('hidden'); } else { more.setAttribute('hidden', ''); }
			letterBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
			letterBtn.textContent = label(open ? 'close' : 'open');
		});
	}
	if (all('[data-set-lang]').length) { setLang(lang); }

	/* Months. */
	var months = all('button[data-m]');
	var pickMonth = function (btn) {
		months.forEach(function (b) {
			var on = b === btn, bar = b.querySelector('.gy');
			if (bar) { bar.style.background = on ? ACCENT : INK; }
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
		[['full', 'data-full'], ['d', 'data-d'], ['ev', 'data-ev']].forEach(function (p) {
			var el = one('[data-sel="' + p[0] + '"]');
			if (el) { el.textContent = btn.getAttribute(p[1]); }
		});
	};
	months.forEach(function (b) { onPick(b, function () { pickMonth(b); }); });

	/* Map: 2026 ridden, 2027 planned. */
	var yearBtns = all('[data-year-btn]');
	var pickYear = function (year) {
		yearBtns.forEach(function (b) {
			var on = b.getAttribute('data-year-btn') === year;
			b.style.background = on ? ACCENT : PAPER;
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
		all('[data-year]').forEach(function (el) {
			var on = el.getAttribute('data-year') === year;
			if (el instanceof SVGElement) { el.style.display = on ? '' : 'none'; } else { el.hidden = !on; }
		});
	};
	yearBtns.forEach(function (b) {
		b.addEventListener('click', function () { pickYear(b.getAttribute('data-year-btn')); });
	});

	/* Seats on a 2027 getaway. */
	var seats = all('button[data-sk]'), seatK = one('[data-seat="k"]'), seatT = one('[data-seat="t"]');
	var pickSeat = function (btn) {
		seats.forEach(function (b) {
			var on = b === btn;
			b.style.outline = on ? '2px solid ' + OCHRE : '0 solid transparent';
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
		if (seatK) { seatK.textContent = btn.getAttribute('data-sk'); }
		if (seatT) { seatT.textContent = btn.getAttribute('data-st'); }
	};
	seats.forEach(function (b) { onPick(b, function () { pickSeat(b); }); });
})();
