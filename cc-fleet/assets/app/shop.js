/* CC workshop: the bike shop's job list. Vanilla JS; talks to cc-fleet/v1/shop/*. */
(function () {
  'use strict';
  var C = window.CCX || {};
  var root = document.getElementById('cx-app');
  var S = null, busy = false, sheetEl = null;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function money(n) { return 'R ' + Number(n || 0).toLocaleString('en-ZA', { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }
  function api(path, form) {
    var opt = { credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce } };
    if (form) { opt.method = 'POST'; opt.body = form; }
    return fetch(C.rest + path, opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (r.status === 401 || r.status === 403) j.msg = j.msg || 'Your login ran out. Reload the page and log in again.';
        if (!r.ok) throw new Error(j.msg || j.message || ('Error ' + r.status));
        return j;
      });
    });
  }
  function load() { return api('state').then(function (j) { S = j; render(); }); }
  function job(id) { for (var i = 0; i < S.jobs.length; i++) if (S.jobs[i].id === id) return S.jobs[i]; return null; }

  var COLS = [
    ['Coming in', ['sent'], 'Bikes the crew is bringing over.'],
    ['At the shop', ['received', 'approved'], 'Received: quote it, or fix it if it’s small.'],
    ['Waiting for the crew', ['quoted'], 'Above ' + money(C.limit) + ': the crew confirms first.'],
    ['Ready to collect', ['fixed'], 'Done. The crew picks it up.']
  ];

  // What the shop has to do for each status. rank 1 = most urgent; mine = it is the shop's move.
  var ACT = {
    approved: { rank: 1, mine: true,  tag: 'Go ahead: fix it',            why: 'The crew approved the quote. Fix the bike, then mark it fixed.' },
    received: { rank: 2, mine: true,  tag: 'Quote it, or fix it if small', why: 'The bike is at the shop. Send a quote, or fix it straight away if it is small.' },
    sent:     { rank: 3, mine: true,  tag: 'Tap when the bike arrives',     why: 'The crew is bringing this bike over. Tap “The bike is here” when it arrives.' },
    quoted:   { rank: 4, mine: false, tag: 'Waiting for the crew',          why: '' },
    fixed:    { rank: 5, mine: false, tag: 'Waiting for pickup',            why: '' }
  };
  function ellip(t, n) { t = String(t || ''); return t.length > n ? t.slice(0, n).replace(/\s+\S*$/, '') + '…' : t; }

  function card(j) {
    var a = ACT[j.status];
    var sub = j.status === 'approved' ? 'Go ahead · ' + money(j.quote) : j.status === 'quoted' ? 'Quote ' + money(j.quote) : j.status === 'fixed' ? 'Invoice ' + money(j.final) : 'Since ' + j.since;
    var cls = 'ln' + (j.status === 'approved' ? ' hot' : '') + (a && !a.mine ? ' wait' : '');
    return '<button type="button" class="' + cls + '" data-job="' + j.id + '">' +
      (a ? '<span class="tag' + (a.mine ? ' mine' : '') + '">' + esc(a.tag) + '</span>' : '') +
      '<b>' + esc(j.cc) + '</b> · ' + esc(j.model) +
      '<span class="sub">' + esc(ellip(j.problem.split('\n')[0], 110)) + '</span><span class="sub m">' + esc(sub) + ' →</span></button>';
  }

  function nextUp(open) {
    var mine = open.filter(function (j) { return ACT[j.status] && ACT[j.status].mine; });
    mine.sort(function (a, b) { return ACT[a.status].rank - ACT[b.status].rank || a.id - b.id; });
    if (!mine.length) {
      var wait = open.length;
      return '<section class="next none"><p class="m" style="margin:0 0 6px">[Do this next]</p><h2>Nothing for you right now.</h2><p>' +
        (wait ? 'Everything open is waiting on the crew or on pickup.' : 'No open jobs.') + '</p></section>';
    }
    var j = mine[0], a = ACT[j.status], more = mine.length - 1;
    return '<section class="next' + (j.status === 'approved' ? ' go' : '') + '"><p class="m" style="margin:0 0 6px">[Do this next' + (more ? ' · ' + more + ' more after' : '') + ']</p>' +
      '<h2>' + esc(a.tag) + '</h2><p><b>' + esc(j.cc) + '</b> · ' + esc(j.model) + '. ' + esc(a.why) + '</p>' +
      '<button type="button" class="b1" data-job="' + j.id + '">Open ' + esc(j.cc) + '</button></section>';
  }

  function render() {
    var open = S.jobs.filter(function (j) { return j.status !== 'collected'; });
    var go = S.jobs.filter(function (j) { return j.status === 'approved'; }).length;
    var h = '<header class="cx-top"><div class="cx-top__row"><span class="cx-brand"><img src="' + esc(C.logo) + '" alt="Community Connect"><small>× ' + esc(C.shop) + '</small></span><span class="m mute">' + esc(C.me) + '</span></div></header><main>';
    h += '<section class="hd"><div><p class="m" style="margin:0 0 8px">[' + open.length + ' open ' + (open.length === 1 ? 'job' : 'jobs') + ']</p><h1>Workshop</h1></div><p>' +
      (go ? go + ' ready to go ahead. ' : '') + 'Quotes up to ' + esc(money(C.limit)) + ' are approved straight away.</p></section>';
    h += nextUp(open);
    h += '<section class="cols">';
    COLS.forEach(function (c) {
      var list = open.filter(function (j) { return c[1].indexOf(j.status) > -1; });
      if (!list.length) { h += '<div class="col none"><p class="m lab" style="margin:0">[' + esc(c[0]) + ' · 0] <span class="mute">Nothing here</span></p></div>'; return; }
      h += '<div class="col' + (c[1].indexOf('approved') > -1 && go ? ' pink' : '') + '"><p class="m lab">[' + esc(c[0]) + ' · ' + list.length + ']</p><p class="mute" style="margin:-4px 0 10px;font-size:13px">' + esc(c[2]) + '</p>' +
        list.map(card).join('') + '</div>';
    });
    h += '</section>';
    var st = S.stock || [];
    if (st.length) {
      h += '<section class="sec"><p class="m lab">[Community Connect spares at your shop · ' + st.length + ']</p><p class="mute" style="margin:-4px 0 10px;font-size:13px">Ours: use them on our bikes and tick them off when you mark a job fixed. Don’t put them on the invoice. Everything else (bearings, cables, your labour) is yours to invoice.</p><div class="tiles">' +
        st.map(function (i) { return '<div class="tile' + (i.level !== 'ok' ? ' workshop' : '') + '" style="cursor:default;min-height:84px"><span class="m">' + esc(i.category || 'Spare') + '</span><b>' + esc(i.name) + '</b><span class="st">' + i.qty + ' left' + (i.level === 'low' ? ' · running low' : i.level === 'out' ? ' · out' : '') + '</span></div>'; }).join('') + '</div></section>';
    }
    var done = S.jobs.filter(function (j) { return j.status === 'collected'; });
    if (done.length) h += '<section class="sec"><p class="m lab">[Collected · last 14 days]</p>' + done.map(card).join('') + '</section>';
    h += '</main><footer class="foot m"><a href="#" data-reload>Refresh</a><a href="' + esc(C.profile) + '">Password &amp; two-step login</a>' + (C.crew ? '<a href="' + esc(C.crewUrl) + '">Crew app</a>' : '') + '<a href="' + esc(C.logout) + '">Log out</a></footer>';
    root.innerHTML = h;
  }

  function sheet(html) {
    close();
    sheetEl = document.createElement('div');
    sheetEl.className = 'veil';
    sheetEl.innerHTML = '<div class="sheet" role="dialog" aria-modal="true"><button type="button" class="x" data-close aria-label="Close">×</button>' + html + '</div>';
    document.body.appendChild(sheetEl);
    document.body.style.overflow = 'hidden';
  }
  function close() { if (sheetEl) { sheetEl.remove(); sheetEl = null; document.body.style.overflow = ''; } }

  function jobSheet(id) {
    var j = job(id); if (!j) return;
    var h = '<p class="m">[Job #' + j.id + ' · ' + esc(j.step) + ']</p><h2>' + esc(j.cc + ' ' + j.model) + '</h2>';
    if (j.img) h += '<img src="' + esc(j.img) + '" alt="" style="display:block;width:100%;max-height:200px;object-fit:cover;margin-top:10px;border:1px solid #141217;border-radius:10px">';
    h += '<dl class="kv"><dt class="m">Problem</dt><dd>' + esc(j.problem).replace(/\n/g, '<br>') + '</dd>' + (j.wheels ? '<dt class="m">Wheels</dt><dd>' + esc(j.wheels) + '</dd>' : '') + (j.tyres ? '<dt class="m">Tyres</dt><dd>' + esc(j.tyres) + '</dd>' : '') +
      (j.quote ? '<dt class="m">Quote</dt><dd>' + money(j.quote) + ' · ' + esc(j.quoteNote).replace(/\n/g, '<br>') + '</dd>' : '') + (j.final ? '<dt class="m">Invoice</dt><dd>' + money(j.final) + (j.invoice ? ' · ' + esc(j.invoice) : '') + '</dd>' : '') + '</dl>';
    if (j.riders && j.riders.length) {
      h += '<p class="m" style="margin:0 0 6px">[Who rode it · ask them what happened]</p>' + j.riders.map(function (r) {
        return '<div class="q" style="padding:8px 0"><span><b>' + esc(r.name) + '</b> <span class="m mute">' + esc(r.role) + ' · ' + esc(r.dates) + '</span><br><span style="font-size:13px">' + esc(r.phone) + (r.email ? ' · ' + esc(r.email) : '') + '</span></span>' +
          (r.wa ? '<a class="b2 small" href="' + esc(r.wa) + '" target="_blank" rel="noopener">WhatsApp</a>' : '') + '</div>';
      }).join('') + '<div style="height:10px"></div>';
    }
    if (j.photos.length) h += '<p class="m" style="margin:0 0 6px">[Photos from the riders]</p><div>' + j.photos.map(function (u) { return '<a href="' + esc(u) + '" target="_blank" rel="noopener"><img src="' + esc(u) + '" alt="" style="width:84px;height:84px;object-fit:cover;border:1px solid #141217;border-radius:8px;margin:0 6px 6px 0"></a>'; }).join('') + '</div>';
    h += '<p class="note wax">All our bikes run waxed chains: please don’t oil the chain. Re-wax or leave it for us.</p>';
    if (j.status === 'sent') h += '<div class="acts"><button class="b1" data-do="received" data-id="' + j.id + '">The bike is here</button></div>';
    if (j.status === 'sent' || j.status === 'received') {
      h += '<form class="acts" data-form="quote" data-id="' + j.id + '"><p class="m" style="margin:12px 0 0">[Quote]</p>' +
        '<input type="text" name="amount" inputmode="decimal" placeholder="Amount in rand, e.g. 650" required>' +
        '<textarea name="note" rows="3" placeholder="What needs doing (parts and labour)" required></textarea>' +
        '<button class="b1" type="submit">Send the quote</button><p class="m mute" style="margin:0">Up to ' + esc(money(C.limit)) + ': approved straight away.</p></form>';
    }
    if (j.status === 'approved' || j.status === 'received') {
      h += '<form class="acts" data-form="fixed" data-id="' + j.id + '"><p class="m" style="margin:12px 0 0">[' + (j.status === 'received' ? 'Small fix? Done straight away (up to ' + esc(money(C.limit)) + ')' : 'Fixed') + ']</p>' +
        stockPicker() +
        '<input type="text" name="amount" inputmode="decimal" placeholder="Your invoice: labour + your own parts (R)"' + (j.quote ? ' value="' + j.quote + '"' : '') + '>' +
        '<input type="text" name="invoice" placeholder="Invoice number">' +
        '<textarea name="note" rows="3" placeholder="What was done" required></textarea>' +
        '<label class="b2" style="cursor:pointer">Add the invoice (PDF or photo)<input type="file" name="file" accept="application/pdf,image/*" hidden></label><p class="m mute" data-file style="margin:0"></p>' +
        '<button class="b1" type="submit">It’s fixed: ready to collect</button></form>';
    }
    if (j.status === 'quoted') h += '<p class="note">Waiting for the crew to approve the quote. You get an email.</p>';
    if (j.status === 'fixed') h += '<p class="note">Ready. The crew collects it.</p>';
    sheet(h);
  }

  function stockPicker() {
    var st = (S.stock || []).filter(function (i) { return i.qty > 0; });
    if (!st.length) return '';
    return '<p class="m" style="margin:12px 0 0">[Used from Community Connect stock · not on your invoice]</p>' + st.map(function (i) {
      return '<label class="q" style="padding:8px 0"><span>' + esc(i.name) + ' <span class="m mute">(' + i.qty + ' left)</span></span><input type="number" name="used[' + i.id + ']" min="0" max="' + i.qty + '" value="0" inputmode="numeric" style="width:72px;margin:0;text-align:center"></label>';
    }).join('');
  }

  function toast(msg, err) {
    var old = document.querySelector('.toast'); if (old) old.remove();
    var t = document.createElement('div'); t.className = 'toast' + (err ? ' err' : ''); t.setAttribute('role', 'status'); t.textContent = msg;
    document.body.appendChild(t); setTimeout(function () { t.remove(); }, 5000);
  }

  function run(form, btn) {
    if (busy) return; busy = true;
    if (btn) { btn.disabled = true; btn.dataset.label = btn.textContent; btn.textContent = 'Saving…'; }
    api('action', form).then(function (j) { close(); toast(j.msg); return load(); })
      .catch(function (e) { toast(e.message, true); if (btn) { btn.disabled = false; btn.textContent = btn.dataset.label; } })
      .then(function () { busy = false; });
  }

  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-job],[data-close],[data-do],[data-reload]');
    if (!t) { if (e.target === sheetEl) close(); return; }
    if (t.dataset.job) return jobSheet(+t.dataset.job);
    if (t.hasAttribute('data-close')) return close();
    if (t.hasAttribute('data-reload')) { e.preventDefault(); return load().then(function () { toast('Up to date.'); }); }
    if (t.dataset.do) { var f = new FormData(); f.append('id', t.dataset.id); f.append('do', t.dataset.do); return run(f, t); }
  });
  document.addEventListener('change', function (e) {
    if (e.target.name === 'file') { var p = e.target.closest('form').querySelector('[data-file]'); if (p) p.textContent = e.target.files[0] ? e.target.files[0].name : ''; }
  });
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-form]'); if (!f) return;
    e.preventDefault();
    var fd = new FormData(f); fd.append('id', f.dataset.id); fd.append('do', f.dataset.form);
    run(fd, f.querySelector('button[type=submit]'));
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  document.addEventListener('visibilitychange', function () { if (!document.hidden && S && !sheetEl && !busy) load(); });

  load().catch(function (e) { root.innerHTML = '<div class="cx-blank"><h1>Workshop</h1><p>' + esc(e.message) + '</p><p><a href="">Try again</a></p></div>'; });
})();
