/* CC crew app (stage 1). Vanilla JS; talks to cc-fleet/v1/app/*. */
(function () {
  'use strict';
  var C = window.CCX || {};
  var root = document.getElementById('cx-app');
  var S = null;           // state from the server
  var view = (location.hash || '#today').slice(1);
  var calStart = 0;       // calendar offset from today, in days
  var busy = false;

  /* ---------- helpers ---------- */
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function d(s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2], 12); }
  function iso(dt) { return dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0'); }
  function add(s, n) { var x = d(s); x.setDate(x.getDate() + n); return iso(x); }
  function diff(a, b) { return Math.round((d(b) - d(a)) / 864e5); }
  function nice(s) { var x = d(s); return DAYS[x.getDay()] + ' ' + x.getDate() + ' ' + MONTHS[x.getMonth()]; }
  function short(s) { var x = d(s); return x.getDate() + ' ' + MONTHS[x.getMonth()]; }
  function span(l) { return short(l.start) + ' → ' + short(l.end) + ' · ' + (diff(l.start, l.end) + 1) + ' d'; }
  function ago(s) { if (!s) return 'never'; var n = diff(s, S.today); return n <= 0 ? 'today' : n === 1 ? 'yesterday' : n + ' days ago'; }
  function bike(id) { for (var i = 0; i < S.bikes.length; i++) if (S.bikes[i].id === id) return S.bikes[i]; return null; }
  function loan(id) { for (var i = 0; i < S.loans.length; i++) if (S.loans[i].id === id) return S.loans[i]; return null; }
  function bname(id) { var b = bike(id); return b ? (b.cc + ' ' + b.model + ' ' + b.size).trim() : 'Any bike'; }
  function bshort(id) { var b = bike(id); return b ? b.cc : 'Any bike'; }
  var STATE = { available: 'Free', out: 'Out', workshop: 'Workshop', assigned: 'Long-term', soon: 'Coming soon' };

  function api(path, body) {
    var opt = { credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce } };
    if (body) { opt.method = 'POST'; opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    return fetch(/^https?:/.test(path) ? path : C.rest + path, opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (r.status === 401 || r.status === 403) { j.msg = j.msg || 'Your login ran out. Reload the page and log in again.'; }
        if (!r.ok) { var e = new Error(j.msg || j.message || ('Error ' + r.status)); throw e; }
        return j;
      });
    });
  }

  function load(from, to) {
    var q = 'state' + (from ? (C.rest.indexOf('?') > -1 ? '&' : '?') + 'from=' + from + '&to=' + to : '');
    return api(q).then(function (j) { S = j; render(); });
  }

  /* ---------- derived lists ---------- */
  function lists() {
    var t = S.today, L = S.loans;
    var reqs = L.filter(function (l) { return l.status === 'requested' || (l.status === 'offered' && l.swap); });
    var goOut = L.filter(function (l) { return l.status === 'approved' && l.start <= t && !(l.pickup && l.pickup.mode === 'rider' && l.pickup.fromLoan); });
    var hand = L.filter(function (l) { return l.status === 'approved' && l.start <= add(t, 1) && l.pickup && l.pickup.mode === 'rider' && l.pickup.fromLoan; });
    var dueBack = L.filter(function (l) { return l.status === 'out' && l.end <= t && !(l.next && l.next.start <= add(t, 1)); });
    var toCheck = L.filter(function (l) { return l.status === 'returned' && !l.checked && l.end >= add(t, -14); });
    var flagged = L.filter(function (l) { return l.hc.state === 'flagged' && (l.status === 'approved' || l.status === 'out'); });
    var soon = L.filter(function (l) { return l.status === 'approved' && l.start > t && l.start <= add(t, 14); });
    var needs = (S.cases || []).filter(function (c) { return c.needs; });
    var follow = (S.cases || []).filter(function (c) { return !c.needs; });
    var risky = {};
    (S.cases || []).forEach(function (c) { if (c.next && ['requested', 'approved', 'at_shop', 'choose', 'fixing', 'reported', 'open'].indexOf(c.status) > -1 && c.kind !== 'clean') risky[c.next.id] = c; });
    var atRisk = L.filter(function (l) {
      if (l.status !== 'approved' || l.start > add(t, 7)) return false;
      var b = bike(l.bike);
      return risky[l.id] || (b && b.state === 'workshop');
    });
    return { needs: needs, follow: follow, atRisk: atRisk, flagged: flagged, reqs: reqs, goOut: goOut, hand: hand, dueBack: dueBack, toCheck: toCheck, soon: soon };
  }

  /* ---------- shell ---------- */
  function render() {
    var x = lists();
    var tabs = [
      ['today', 'Today', x.needs.length + x.atRisk.length + x.flagged.length + x.goOut.length + x.hand.length + x.dueBack.length + x.toCheck.length],
      ['cal', 'Calendar', 0],
      ['bikes', 'Bikes', 0],
      ['reqs', 'Requests', x.reqs.length],
      ['hand', 'Handoffs', 0],
      ['stock', 'Stock', (S.stock || []).filter(function (i) { return i.level !== 'ok'; }).length]
    ];
    if (!tabs.some(function (t) { return t[0] === view; })) view = 'today';
    var h = '<header class="cx-top"><div class="cx-top__row"><span class="cx-brand"><img src="' + esc(C.logo) + '" alt="Community Connect"><small>× crew</small></span>' +
      '<span class="m mute">' + esc(nice(S.today)) + '</span></div><nav class="cx-tabs" aria-label="Crew app">';
    tabs.forEach(function (t) {
      h += '<button type="button" class="cx-tab" data-go="' + t[0] + '"' + (view === t[0] ? ' aria-current="page"' : '') + '>' + t[1] + (t[2] ? '<span class="n">' + t[2] + '</span>' : '') + '</button>';
    });
    h += '</nav></header><main>' + ({ today: vToday, cal: vCal, bikes: vBikes, reqs: vReqs, hand: vHand, stock: vStock })[view](x) + '</main>';
    h += '<footer class="foot m"><a href="' + esc(C.admin) + 'admin.php?page=cc-fleet">Fleet Manager</a><a href="#" data-reload>Refresh</a><span class="mute">' + esc(C.me) + '</span><a href="' + esc(C.logout) + '">Log out</a></footer>';
    root.innerHTML = h;
  }

  function line(l, label, hot) {
    return '<button type="button" class="ln' + (hot ? ' hot' : '') + '" data-loan="' + l.id + '"><b>' + esc(bname(l.bike)) + '</b> · ' + esc(l.rider) +
      '<span class="sub">' + esc(span(l)) + (l.overdue ? ' · <b>overdue</b>' : '') + ' · ' + esc(label) + ' →</span></button>';
  }
  function block(title, items, empty) {
    return '<p class="m lab">[' + esc(title) + ' · ' + items.length + ']</p>' + (items.length ? items.join('') : '<p class="empty">' + esc(empty) + '</p>');
  }

  /* ---------- Today ---------- */
  function vToday(x) {
    var outN = S.bikes.filter(function (b) { return b.state === 'out' || b.state === 'assigned'; }).length;
    var free = S.bikes.filter(function (b) { return b.state === 'available'; }).length;
    var todo = x.goOut.length + x.hand.length + x.dueBack.length + x.toCheck.length;
    var sum = todo ? todo + (todo === 1 ? ' thing' : ' things') + ' to do with bikes today' : 'Nothing to hand over or check today';
    sum += x.reqs.length ? ', and ' + x.reqs.length + (x.reqs.length === 1 ? ' request needs' : ' requests need') + ' an answer.' : '.';
    var h = '<section class="hd"><div><p class="m" style="margin:0 0 8px">[' + esc(nice(S.today)) + ']</p><h1>Today</h1></div><p>' + esc(sum) + '</p></section>';
    var jobs = S.shopJobs || [];
    var jobHot = function (j) { return j.status === 'quoted' || j.status === 'fixed'; };
    if (jobs.length) {
      h += '<section class="cols"><div class="col' + (jobs.some(jobHot) ? ' pink' : '') + '">' + block('Bike shop · ' + (S.shop || 'workshop'), jobs.filter(function (j) { return j.status !== 'collected' || j.due; }).map(jobLine), 'Nothing at the shop.') +
        '<p class="empty"><a href="' + esc(C.shopUrl) + '">Open the workshop view →</a></p></div></section>';
    }
    if (x.needs.length || x.follow.length || x.atRisk.length) {
      h += '<section class="cols">';
      h += '<div class="col' + (x.needs.length ? ' pink' : '') + '">' + block('Needs you', x.needs.map(caseLine), 'Nothing to decide.') + '</div>';
      h += '<div class="col">' + block('Handovers & repairs', x.follow.map(caseLine), 'Nothing in progress.') + '</div>';
      h += '<div class="col">' + block('Next rider at risk', x.atRisk.map(function (l) {
        return '<button type="button" class="ln hot" data-loan="' + l.id + '"><b>' + esc(l.rider) + '</b> · ' + esc(bshort(l.bike)) + '<span class="sub">From ' + esc(nice(l.start)) + ': bike may not be ready. Offer another bike or dates →</span></button>';
      }), 'All next riders are fine.') + '</div>';
      h += '</section>';
    }
    h += '<section class="cols">';
    h += '<div class="col">' + block('Going out', x.goOut.map(function (l) { return line(l, 'Hand over'); }), 'Nothing to hand over at the base today.') +
      '<div style="height:18px"></div>' + block('Rider to rider', x.hand.map(function (l) {
        return '<button type="button" class="ln" data-loan="' + l.id + '"><b>' + esc(bname(l.bike)) + '</b><span class="sub">' + esc(l.pickup.from) + ' → ' + esc(l.rider) + ' · ' + esc(nice(l.start)) + ' · Mark handed over →</span></button>';
      }), 'No rider-to-rider handoffs today.') + '</div>';
    h += '<div class="col">' + (x.flagged.length ? block('Flagged before a handoff', x.flagged.map(function (l) {
        return '<button type="button" class="ln hot" data-loan="' + l.id + '"><b>' + esc(bname(l.bike)) + '</b> · ' + esc(l.rider) + '<span class="sub">“' + esc(l.hc.note) + '” →</span></button>';
      }), '') + '<div style="height:18px"></div>' : '') + block('Back · check it', x.toCheck.map(function (l) { return line(l, 'Return check', true); }), 'Nothing waiting to be checked.') +
      '<div style="height:18px"></div>' + block('Due back', x.dueBack.map(function (l) { return line(l, 'Return check'); }), 'Nobody else is due back.') + '</div>';
    h += '<div class="col' + (x.reqs.length ? ' pink' : '') + '">' + block('Needs a yes', x.reqs.slice(0, 6).map(function (l) {
      return '<button type="button" class="ln" data-loan="' + l.id + '"><b>' + esc(l.rider) + '</b> · ' + esc(bshort(l.bike)) + '<span class="sub">' + esc(span(l)) + (l.clash.length ? (l.tight && l.tight.length ? ' · back to back' : ' · clash') : '') + (l.swap || (l.ask && l.ask.open) ? ' · waiting for the rider' : l.ask && l.ask.reply ? ' · answered' : '') + ' →</span></button>';
    }), 'No requests waiting.') + (x.reqs.length > 6 ? '<p class="empty"><a href="#reqs" data-go="reqs">All ' + x.reqs.length + ' requests →</a></p>' : '') + '</div>';
    h += '</section>';
    h += '<section class="sec"><p class="m lab">[The fleet · ' + S.bikes.length + ' bikes · ' + free + ' free · ' + outN + ' out]</p>' + tiles() + '</section>';
    h += '<section class="sec" style="padding-top:0">' + workshop() + '</section>';
    return h;
  }

  var KIND = { workshop: 'Workshop', mech: 'Fault', dispute: 'Disagree', clean: 'Not clean' };
  function money(n) { return 'R ' + Number(n || 0).toLocaleString('en-ZA', { maximumFractionDigits: 2 }); }
  function caseLine(c) {
    var pay = c.pay === 'due' ? ' · ' + money(c.amount) + ' due' : c.pay === 'paid' ? ' · paid' : '';
    return '<button type="button" class="ln' + (c.needs ? ' hot' : '') + '" data-case="' + c.id + '"><b>' + esc(bshort(c.bike)) + '</b> · ' + esc(c.rider) + ' · ' + esc(KIND[c.kind] || c.kind) +
      '<span class="sub">' + esc(c.label) + (c.items ? ' · ' + esc(c.items) : '') + pay + ' →</span></button>';
  }
  function cas(id) { for (var i = 0; i < (S.cases || []).length; i++) if (S.cases[i].id === id) return S.cases[i]; return null; }
  function flagsBadge(l) {
    return (l.flags ? ' <span class="m" style="background:#FFB1EC;padding:2px 6px;border-radius:6px">⚑ ' + l.flags + '</span>' : '') + (l.rating ? ' <span class="m mute">★ ' + l.rating + '</span>' : '');
  }
  function checksHtml(list) {
    if (!list.length) return '';
    var ROLE = { give: 'Hand-over check', get: 'Receive check', crew: 'Crew check', issue: 'Reported', fix: 'Own-fix report' };
    return list.map(function (ch) {
      var ans = ch.answers ? Object.keys(ch.answers).map(function (k) { return '<span style="' + (ch.answers[k] === 'no' ? 'background:#FFB1EC;' : '') + 'padding:1px 6px;border:1px solid #141217;border-radius:6px;margin:0 4px 4px 0;display:inline-block">' + esc((C.checks[k] || k).replace('?', '')) + ': ' + ch.answers[k] + '</span>'; }).join('') : '';
      var ph = ch.photos.map(function (u) { return '<a href="' + esc(u) + '" target="_blank" rel="noopener"><img src="' + esc(u) + '" alt="" style="width:72px;height:72px;object-fit:cover;border:1px solid #141217;border-radius:8px;margin:0 6px 6px 0"></a>'; }).join('');
      return '<div class="note"><p class="m" style="margin:0 0 6px">[' + esc(ROLE[ch.role] || ch.role) + ' · ' + esc(ch.rider) + (ch.round > 1 ? ' · round ' + ch.round : '') + ' · ' + esc(ch.at) + ']</p>' + ans + (ch.note ? '<p style="margin:6px 0 0">“' + esc(ch.note) + '”</p>' : '') + (ph ? '<div style="margin-top:8px">' + ph + '</div>' : '') + '</div>';
    }).join('');
  }
  function caseSheet(id) {
    var c = cas(id); if (!c) return;
    var h = '<p class="m">[' + esc(KIND[c.kind] || c.kind) + ' · case #' + c.id + ']</p><h2>' + esc(c.label) + '</h2><p style="margin:0">' + esc(bname(c.bike)) + ' · ' + esc(c.rider) + (c.next ? ' → ' + esc(c.next.rider) + ' from ' + esc(short(c.next.start)) : '') + '</p>';
    h += '<dl class="kv">' + (c.items ? '<dt class="m">What</dt><dd>' + esc(c.items) + '</dd>' : '') + (c.note ? '<dt class="m">Note</dt><dd>' + esc(c.note) + '</dd>' : '') + (c.fix ? '<dt class="m">Fix</dt><dd>' + esc(c.fix) + '</dd>' : '') +
      (c.crew ? '<dt class="m">Crew</dt><dd>' + esc(c.crew) + '</dd>' : '') + '<dt class="m">Who pays</dt><dd>' + (c.liable ? esc(c.rider) + (c.amount ? ' · ' + money(c.amount) : '') + (c.pay ? ' · ' + esc(c.pay) : '') : 'CC') + '</dd></dl>';
    h += checksHtml(c.checks);
    var A = [];
    function act(d, label, cls) { A.push('<button class="' + (cls || 'b2') + '" data-case-do="' + d + '" data-id="' + c.id + '">' + esc(label) + '</button>'); }
    if (c.kind === 'workshop' && c.status === 'requested') { act('approve', 'Approve: drop at ' + S.shop, 'b1'); act('decline', 'Decline (add a note)'); }
    if (c.kind === 'workshop' && c.status === 'approved') act('dropped', 'It’s at the shop (closes the loan)');
    if (c.kind === 'dispute' && c.status === 'open') { act('rider_fault', c.rider + ' is responsible', 'b1'); act('wear', 'Wear: ' + S.shop + ', CC pays'); }
    if (c.kind === 'mech' && c.status === 'reported') { act('accept_fix', 'Accept the fix: both check again', 'b1'); act('shop_rider', S.shop + ': ' + c.rider + ' pays'); act('shop_cc', S.shop + ': CC pays'); }
    var payable = c.liable || c.kind === 'clean';
    var h2 = '<textarea rows="2" data-case-note placeholder="Note to the rider / for the record (optional)"></textarea>';
    if (payable && c.pay !== 'paid' && c.pay !== 'waived' && ['offer', 'choose', 'fixing', 'reported', 'open', 'requested'].indexOf(c.status) < 0) {
      h2 += '<p class="m" style="margin:14px 0 0">[Amount · ' + (S.pay ? 'paid online through Yoco' : 'online payment not set up: EFT') + ']</p><input type="text" inputmode="decimal" data-case-amount placeholder="e.g. 450" value="' + (c.amount || '') + '">';
      act('amount', c.pay === 'due' ? 'Send the payment link again' : 'Send the payment link', 'b3');
      act('paid', 'Mark paid (EFT / cash)');
      act('waive', 'Waive it');
    }
    act('close', 'Close the case');
    h += h2 + '<div class="acts">' + A.join('') + '<button class="b2" data-loan="' + c.loan + '">Open the loan</button></div>';
    sheet(h);
  }

  function jobLine(j) {
    var hot = j.status === 'quoted' || j.status === 'fixed';
    var pk = j.pickup;
    var what = j.status === 'quoted' ? 'Quote ' + money(j.quote) + ': approve?' : j.status === 'fixed' ? (pk ? (pk.handed ? 'Handed over · waiting for ' + pk.first + ' to confirm' : pk.confirmed ? pk.first + ' says they have it · shop to confirm' : 'Ready · ' + pk.first + ' collects at the shop') + (j.due ? ' · invoice follows' : '') : 'Ready to collect · ' + (j.due ? 'invoice follows' : money(j.final))) : j.step + (pk ? ' · ' + pk.first + ' collects at the shop' : '') + (j.due ? ' · invoice still to come' : '');
    return '<button type="button" class="ln' + (hot ? ' hot' : '') + '" data-job="' + j.id + '"><b>' + esc(j.cc) + '</b> · ' + esc(j.model) + '<span class="sub">' + esc(what) + ' · since ' + esc(j.since) + (j.needed && j.needed.date ? ' · needed ' + esc(short(j.needed.date)) : '') + (j.ready ? ' · ' + (j.readyLate ? '<b>ready ' + esc(short(j.ready)) + ', too late</b>' : 'ready ' + esc(short(j.ready))) : '') + ' →</span></button>';
  }
  function job(id) { for (var i = 0; i < (S.shopJobs || []).length; i++) if (S.shopJobs[i].id === id) return S.shopJobs[i]; return null; }
  function jobSheet(id) {
    var j = job(id); if (!j) return;
    var h = '<p class="m">[' + esc(S.shop) + ' · job #' + j.id + ' · ' + esc(j.step) + ']</p><h2>' + esc(j.cc + ' ' + j.model) + '</h2>';
    h += '<dl class="kv"><dt class="m">Problem</dt><dd>' + esc(j.problem) + '</dd><dt class="m">Needed next</dt><dd>' + esc(j.needed.when + (j.needed.note ? ' · ' + j.needed.note : '')) + '</dd>' + (j.ready ? '<dt class="m">Ready by</dt><dd>' + esc(nice(j.ready)) + (j.readyLate ? ' · <b>after it is needed</b>' : '') + '</dd>' : '') + (j.wheels ? '<dt class="m">Wheels</dt><dd>' + esc(j.wheels) + '</dd>' : '') + (j.tyres ? '<dt class="m">Tyres</dt><dd>' + esc(j.tyres) + '</dd>' : '') +
      (j.quote ? '<dt class="m">Quote</dt><dd>' + money(j.quote) + ' · ' + esc(j.quoteNote) + '</dd>' : '') + (j.final ? '<dt class="m">Invoice</dt><dd>' + money(j.final) + (j.invoice ? ' · ' + esc(j.invoice) : '') + (j.file ? ' · <a href="' + esc(j.file) + '" target="_blank" rel="noopener">file</a>' : '') + '</dd>' : '') +
      (j.due ? '<dt class="m">Invoice</dt><dd>Still to come: the shop adds it later. You get an email.</dd>' : '') +
      (j.work ? '<dt class="m">Done</dt><dd>' + esc(j.work).replace(/\n/g, '<br>') + '</dd>' : '') +
      (j.pickup ? '<dt class="m">Collected by</dt><dd><b>' + esc(j.pickup.name) + '</b> at the shop · ride starts ' + esc(nice(j.pickup.start)) + '<br>' + (j.pickup.handed ? 'Shop: handed over ✓' : 'Shop: not yet') + ' · ' + (j.pickup.confirmed ? 'Rider: confirmed ✓' : 'Rider: not yet') + '</dd>' : '') + '</dl>';
    if (j.photos.length) h += '<div>' + j.photos.map(function (u) { return '<a href="' + esc(u) + '" target="_blank" rel="noopener"><img src="' + esc(u) + '" alt="" style="width:72px;height:72px;object-fit:cover;border:1px solid #141217;border-radius:8px;margin:0 6px 6px 0"></a>'; }).join('') + '</div>';
    var A = [];
    if (['collected', 'cancelled'].indexOf(j.status) < 0) A.push('<input type="text" data-job-needed maxlength="190" placeholder="Needed again by? (the shop sees this)" value="' + esc(j.needed.note) + '"><button class="b2" data-job-do="needed" data-id="' + j.id + '">Save the note</button>');
    if (j.status === 'quoted') { A.push('<textarea rows="2" data-job-note placeholder="Note to the shop (optional)"></textarea>'); A.push('<button class="b1" data-job-do="approve" data-id="' + j.id + '">Approve ' + money(j.quote) + '</button>'); A.push('<button class="b2" data-job-do="decline" data-id="' + j.id + '">Decline</button>'); }
    if (j.status === 'fixed' && !j.pickup) A.push('<button class="b1" data-job-do="collected" data-id="' + j.id + '">Collected: back in service</button>');
    if (j.status === 'fixed' && j.pickup) A.push('<button class="b1" data-job-do="pickup_done" data-id="' + j.id + '">' + esc(j.pickup.first) + ' has the bike: close it for both</button>');
    if (j.pickupNext) A.push('<button class="b2" data-job-do="pickup" data-id="' + j.id + '">' + esc(j.pickupNext.first) + ' collects it at the shop (ride from ' + esc(short(j.pickupNext.start)) + ')</button>');
    if (j.pickup && ['collected', 'cancelled'].indexOf(j.status) < 0) A.push('<button class="b2" data-job-do="pickup_off" data-id="' + j.id + '">The crew collects instead</button>');
    if (['collected', 'cancelled', 'fixed'].indexOf(j.status) < 0) A.push('<button class="b2" data-job-do="cancel" data-id="' + j.id + '">Cancel the job</button>');
    A.push('<a class="b2" href="' + esc(C.shopUrl) + '">Open the workshop view</a>');
    sheet(h + '<div class="acts">' + A.join('') + '</div>');
  }

  function tiles() {
    var h = '<div class="tiles">';
    S.bikes.forEach(function (b) {
      var st = STATE[b.state] || b.state;
      if (b.state === 'assigned' && b.assigned) st = 'Long-term · ' + b.assigned;
      if (b.state === 'workshop' && b.back) st = 'Workshop · ' + (b.backLate ? 'was due ' : 'back ') + short(b.back);
      var due = b.due.length ? '<span class="m due">' + esc(b.due.length === 1 ? b.due[0].replace(/ \(.*/, '') : b.due.length + ' to do') + '</span>' : '';
      h += '<button type="button" class="tile ' + esc(b.state) + '" data-bike="' + b.id + '"><span class="m">' + esc(b.cc) + '</span><b>' + esc(b.model) + ' ' + esc(b.size) + '</b>' + due + '<span class="st">' + esc(st) + '</span></button>';
    });
    return h + '</div>';
  }

  function workshop() {
    var items = S.jobs.filter(function (j) { return j.bike; }).map(function (j) {
      return '<button type="button" class="ln" data-bike="' + j.bike + '"><b>' + esc(bshort(j.bike)) + '</b> · ' + esc(j.what.split('\n')[0]) + '<span class="sub m">' + esc(j.type) + ' · since ' + esc(short(j.date)) + '</span></button>';
    });
    S.damaged.forEach(function (p) {
      items.push('<div class="ln" style="cursor:default"><b>' + esc(p.code) + '</b> ' + esc(p.name) + ' · damaged' + (p.bike ? ' · on ' + esc(bshort(p.bike)) : '') + '<span class="sub">' + esc(p.note) + '</span></div>');
    });
    var care = S.bikes.filter(function (b) { return b.due.some(function (x) { return /^Lube|^Check after/.test(x); }); }).map(function (b) {
      return '<button type="button" class="ln" data-bike="' + b.id + '"><b>' + esc(b.cc) + '</b> · ' + esc(b.due.join(' · ').replace(/Lube\/wax/g, 'Re-wax')) + '</button>';
    });
    return '<div class="two"><div>' + block('Workshop', items, 'Nothing in the workshop.') + '</div>' +
      '<div>' + block('Wax & checks due', care, 'All bikes waxed and checked.') + '</div></div>';
  }

  /* ---------- Calendar ---------- */
  function vCal() {
    var N = 28, start = add(S.today, calStart - 3), end = add(start, N - 1);
    var h = '<section class="hd"><div><p class="m" style="margin:0 0 8px">[' + esc(short(start)) + ' → ' + esc(short(end)) + ']</p><h1>Calendar</h1></div>' +
      '<div class="row"><button class="b2 small" data-cal="-14">← 2 weeks</button><button class="b2 small" data-cal="0">Today</button><button class="b2 small" data-cal="14">2 weeks →</button></div></section>';
    h += '<div class="cal"><table><thead><tr><th class="bk m">Bike</th>';
    for (var i = 0; i < N; i++) {
      var day = add(start, i), x = d(day), we = x.getDay() === 0 || x.getDay() === 6;
      h += '<th class="m' + (day === S.today ? ' today' : '') + (we ? ' we' : '') + '">' + DAYS[x.getDay()].charAt(0) + '<br>' + x.getDate() + '</th>';
    }
    h += '</tr></thead><tbody>';
    S.bikes.forEach(function (b) {
      var cells = [];
      for (var i = 0; i < N; i++) cells.push('');
      S.loans.forEach(function (l) {
        if (l.bike !== b.id || l.status === 'requested' || l.end < start || l.start > end) return;
        var a = Math.max(0, diff(start, l.start)), z = Math.min(N - 1, diff(start, l.end));
        var cls = l.overdue ? 'overdue' : l.status;
        cells[a] += '<button type="button" class="bar ' + cls + '" style="width:' + ((z - a + 1) * 38 - 4) + 'px" data-loan="' + l.id + '" title="' + esc(l.rider + ' · ' + span(l)) + '">' + esc(l.rider) + '</button>';
      });
      S.jobs.forEach(function (j) {
        if (j.bike !== b.id) return;
        var day = j.date < S.today ? S.today : j.date, k = diff(start, day);
        if (k >= 0 && k < N && !cells[k]) cells[k] = '<span class="bar job" style="width:34px" title="' + esc(j.what) + '">🔧</span>';
      });
      h += '<tr><th class="bk" data-bike="' + b.id + '" style="cursor:pointer">' + esc(b.cc) + '<span>' + esc(b.model + ' ' + b.size) + '</span></th>';
      for (var k = 0; k < N; k++) h += '<td' + (add(start, k) === S.today ? ' class="today"' : '') + '>' + cells[k] + '</td>';
      h += '</tr>';
    });
    h += '</tbody></table></div><div class="legend m"><span><i style="background:#fff"></i>Booked</span><span><i style="background:#141217"></i>Out</span><span><i style="background:#FFB1EC"></i>Overdue</span><span><i style="background:#D3C8B4;border-color:#D3C8B4"></i>Back</span><span>🔧 Workshop</span></div>';
    return h;
  }

  /* ---------- Bikes ---------- */
  function vBikes() {
    return '<section class="hd"><div><p class="m" style="margin:0 0 8px">[' + S.bikes.length + ' bikes]</p><h1>Bikes</h1></div><p>Tap a bike for its wheels, wax and checks, and what’s booked.</p></section><section class="sec" style="padding-top:0">' + tiles() + '</section>';
  }

  /* ---------- Stock: what we own, at the base and at the bike shop ---------- */
  function stockItem(id) { for (var i = 0; i < (S.stock || []).length; i++) if (S.stock[i].id === id) return S.stock[i]; return null; }
  function vStock() {
    var st = S.stock || [], shop = S.shop || 'the bike shop', sl = S.sales || {};
    var low = st.filter(function (i) { return i.level !== 'ok'; }).length;
    var h = '<section class="hd"><div><p class="m" style="margin:0 0 8px">[' + st.length + (st.length === 1 ? ' item' : ' items') + (low ? ' · ' + low + ' low' : '') + ']</p><h1>Stock</h1></div><p>What we own, at the base and at ' + esc(shop) + '. Tap an item to book it out on a bike, move it or recount it.</p></section>';
    if (!st.length) return h + '<section class="sec" style="padding-top:0"><p class="mute">No stock yet. Add items in the Fleet Manager under Stock.</p></section>';
    if (sl.sold > 0) {
      h += '<section class="sec" style="padding-top:0"><p class="m lab">[Sold by ' + esc(shop) + ']</p><p class="note' + (sl.credit > 0 ? ' wax' : '') + '" style="margin-top:0"><b>' + esc(money(sl.credit)) + '</b> to come off the next repair invoice. Sold so far: ' + esc(money(sl.sold)) + (sl.kept > 0 ? ' · the shop’s share: ' + esc(money(sl.kept)) : '') + ' · already taken off: ' + esc(money(sl.off)) + '.' + (sl.share > 0 ? ' The shop keeps ' + (Math.round(sl.share * 100) / 100) + '% of each sale.' : '') + '</p>' +
        (sl.recent || []).slice(0, 5).map(function (r) { return '<div class="q" style="padding:8px 0"><span>' + r.qty + '× ' + esc(r.name) + (r.note ? ' <span class="m mute">' + esc(r.note) + '</span>' : '') + '</span><span class="m">' + esc(r.when) + ' · ' + esc(money(r.total)) + '</span></div>'; }).join('') + '</section>';
    }
    var cats = [], by = {};
    st.forEach(function (i) { var c = i.cat || 'Other'; if (!by[c]) { by[c] = []; cats.push(c); } by[c].push(i); });
    cats.sort();
    cats.forEach(function (c) {
      h += '<section class="sec" style="padding-top:0"><p class="m lab">[' + esc(c) + ' · ' + by[c].length + ']</p><div class="tiles">' + by[c].map(function (i) {
        var flag = i.level === 'out' ? 'Out' : i.level === 'low' ? 'Running low' : '';
        return '<button type="button" class="tile' + (i.level !== 'ok' ? ' workshop' : '') + '" data-stock="' + i.id + '"><span class="m">' + esc(i.art || c) + '</span><b>' + esc(i.name) + '</b>' +
          (flag ? '<span class="m due">' + flag + '</span>' : '') + (i.sell ? '<span class="m">For sale · ' + esc(money(i.price)) + '</span>' : '') +
          '<span class="st">Base ' + i.base + ' · Shop ' + i.shop + '</span></button>';
      }).join('') + '</div></section>';
    });
    return h;
  }
  function stockSheet(id) {
    var i = stockItem(id); if (!i) return;
    var shop = S.shop || 'the bike shop';
    var h = '<p class="m">[Stock' + (i.art ? ' · art. no. ' + esc(i.art) : '') + ']</p><h2>' + esc(i.name) + '</h2>' +
      '<dl class="kv"><dt class="m">At the base</dt><dd><b>' + i.base + '</b></dd><dt class="m">At ' + esc(shop) + '</dt><dd><b>' + i.shop + '</b></dd><dt class="m">Minimum</dt><dd>' + (i.min || 'none') + (i.level === 'low' ? ' · running low' : i.level === 'out' ? ' · out' : '') + '</dd>' +
      (i.sell ? '<dt class="m">For sale</dt><dd>' + esc(money(i.price)) + ' each · the shop may sell ' + i.can + (i.keep ? ' and keeps ' + i.keep + ' for our bikes' : '') + '</dd>' : '') +
      (i.notes ? '<dt class="m">Notes</dt><dd>' + esc(i.notes) + '</dd>' : '') + '</dl>';
    if (i.base + i.shop > 0) {
      h += '<p class="m" style="margin:0">[Used on a bike]</p>' +
        '<select data-st-bike><option value="0">Which bike?</option>' + S.bikes.map(function (b) { return '<option value="' + b.id + '">' + esc((b.cc + ' ' + b.model + ' ' + b.size).trim()) + '</option>'; }).join('') + '<option value="0">No bike: lost, given away or used elsewhere</option></select>' +
        '<div class="row" style="margin-top:10px"><input type="number" data-st-qty min="1" max="' + Math.max(i.base, i.shop) + '" value="1" inputmode="numeric" aria-label="How many" style="width:84px;margin:0;text-align:center">' +
        '<select data-st-place aria-label="Taken from" style="flex:1;margin:0;min-width:160px">' + (i.base ? '<option value="base">from the base (' + i.base + ')</option>' : '') + (i.shop ? '<option value="shop">from the bike shop (' + i.shop + ')</option>' : '') + '</select></div>' +
        '<input type="text" data-st-note maxlength="120" placeholder="Note (optional), e.g. new chain after 3,000 km">' +
        '<div class="acts"><button class="b1" data-stock-do="use" data-id="' + i.id + '">Book it out</button></div>';
      h += '<p class="m" style="margin:18px 0 0">[Move]</p><div class="row" style="margin-top:10px"><input type="number" data-st-move min="1" value="1" inputmode="numeric" aria-label="How many to move" style="width:84px;margin:0;text-align:center">' +
        '<button class="b2 small" data-stock-do="to_shop" data-id="' + i.id + '"' + (i.base ? '' : ' disabled') + '>To the bike shop</button>' +
        '<button class="b2 small" data-stock-do="to_base" data-id="' + i.id + '"' + (i.shop ? '' : ' disabled') + '>Back to the base</button></div>';
    }
    h += '<p class="m" style="margin:18px 0 0">[Recount · what is really there]</p><div class="row" style="margin-top:10px"><label class="m">Base <input type="number" data-st-cb min="0" value="' + i.base + '" inputmode="numeric" style="width:84px;margin:0 0 0 6px;text-align:center"></label>' +
      '<label class="m">Shop <input type="number" data-st-cs min="0" value="' + i.shop + '" inputmode="numeric" style="width:84px;margin:0 0 0 6px;text-align:center"></label>' +
      '<button class="b2 small" data-stock-do="count" data-id="' + i.id + '">Save the count</button></div>' +
      '<p class="m mute" style="margin:14px 0 0"><a href="' + esc(C.admin) + 'admin.php?page=cc-fleet-record&kind=stock&id=' + i.id + '">Price, minimum and history in the Fleet Manager</a></p>';
    sheet(h);
  }

  /* ---------- Requests ---------- */
  function vReqs(x) {
    var h = '<section class="hd"><div><p class="m" style="margin:0 0 8px">[' + x.reqs.length + ' waiting]</p><h1>Requests</h1></div><p>Oldest first. Tap to approve, decline, or get back to the rider first.</p></section><section class="sec" style="padding-top:0">';
    h += x.reqs.length ? x.reqs.map(function (l) {
      return '<button type="button" class="ln" data-loan="' + l.id + '"><b>' + esc(l.riderFull || l.rider) + '</b>' + flagsBadge(l) + ' · ' + esc(bname(l.bike)) + (l.size && !l.bike ? ' · size ' + esc(l.size) : '') +
        '<span class="sub">' + esc(span(l)) + (l.race ? ' · race' : '') + (l.clash.length ? (l.tight && l.tight.length ? ' · <b>back to back: ' + esc(l.tight.join(', ')) + '</b>' : ' · <b>clashes with ' + esc(l.clash.join(', ')) + '</b>') : ' · free') + '</span>' +
        (l.queue && l.queue.length ? '<span class="qtag">' + esc(qOf(l)) + '</span>' : '') +
        (askTag(l) ? '<span class="qtag">' + esc(askTag(l)) + '</span>' : '') +
        (l.status === 'requested' && l.ask && l.ask.reply ? '<span class="sub">' + esc(l.ask.reply) + '</span>' : '') +
        (l.plan ? '<span class="sub mute">“' + esc(l.plan) + '”</span>' : '') + '</button>';
    }).join('') : '<p class="empty">No requests waiting.</p>';
    return h + '</section>';
  }

  /* Where a request stands after the crew got back to the rider: another bike offered, a question asked, an answer in. */
  function askTag(l) {
    if (l.swap) return 'Offered instead of ' + l.swap.from + ' · waiting for ' + l.rider + (l.swap.until ? ' until ' + l.swap.until : '');
    if (l.ask && l.ask.open) return 'Asked ' + l.ask.at + ' · waiting for ' + l.rider + '’s answer';
    if (l.ask && l.ask.reply) return l.rider + ' answered';
    return '';
  }

  /* Same bike, same dates: who asked when, and who goes first (locals first, then first-time riders, then first come). */
  function nth(n) { var s = ['th', 'st', 'nd', 'rd'], v = n % 100; return n + (s[(v - 20) % 10] || s[v] || s[0]); }
  function qMe(l) { return (l.queue || []).filter(function (q) { return q.id === l.id; })[0]; }
  function qOf(l) { var m = qMe(l); return m ? nth(m.arrived) + ' of ' + l.queue.length + ' for these dates · ' + (m.pos === 1 ? 'goes first' : 'in line ' + nth(m.pos)) + ' · ' + m.from : ''; }
  function qBox(l) {
    if (!l.queue || !l.queue.length) return '';
    var m = qMe(l), first = l.queue[0];
    if (!m) return '';
    var h = '<div class="qbox"><p class="m">[' + esc(nth(m.arrived)) + ' request for these dates]</p><b>' + l.queue.length + ' riders want ' + esc(bname(l.bike)) + '. Locals first, then first-time riders, then first come.</b><ol>';
    l.queue.forEach(function (q) { h += '<li' + (q.id === l.id ? ' class="me"' : '') + '><b>' + esc(q.rider) + '</b> · ' + esc(q.from) + ' · ' + (q.first ? 'first time' : 'borrowed before') + '<span>' + esc(nth(q.arrived)) + ' to ask · ' + esc(q.asked) + (q.id === l.id ? ' · this one' : '') + '</span></li>'; });
    h += '</ol>';
    if (m.pos > 1) h += '<p>' + esc(first.rider) + ' goes first' + (first.arrived > 1 ? ' (' + ((l.queue.filter(function (q) { return q.arrived === 1; })[0] || {}).local === false && first.local ? 'local' : 'first time with us') + ', though they asked later)' : '') + '. Sort that one out before approving this.</p>';
    return h + '</div>';
  }

  /* ---------- Handoffs ---------- */
  function vHand(x) {
    var byDay = {};
    x.goOut.concat(x.hand, x.soon).forEach(function (l) {
      var k = l.start < S.today ? S.today : l.start;
      (byDay[k] = byDay[k] || []).push(l);
    });
    var days = Object.keys(byDay).sort();
    var h = '<section class="hd"><div><p class="m" style="margin:0 0 8px">[Next 14 days]</p><h1>Handoffs</h1></div><p>Every bike that changes hands: at the base or from rider to rider.</p></section><section class="sec" style="padding-top:0">';
    if (!days.length) h += '<p class="empty">No handoffs in the next two weeks.</p>';
    days.forEach(function (k) {
      var seen = {};
      h += '<p class="m lab" style="margin-top:14px">[' + esc(nice(k)) + (k === S.today ? ' · today' : '') + ']</p>';
      byDay[k].forEach(function (l) {
        if (seen[l.id]) return; seen[l.id] = 1;
        var p = l.pickup || {};
        var where = p.mode === 'rider' && p.from ? 'From ' + p.from + ' (rider to rider)' : (p.place || S.base || 'Base');
        h += '<button type="button" class="ln" data-loan="' + l.id + '"><b>' + esc(bname(l.bike)) + '</b> → ' + esc(l.rider) +
          '<span class="sub">' + esc(where) + (p.time ? ' · ' + esc(p.time) : '') + (l.pedals ? ' · ' + esc(l.pedals) : '') + '</span></button>';
      });
    });
    return h + '</section>';
  }

  /* ---------- Sheets ---------- */
  var sheetEl = null;
  function sheet(html) {
    close();
    sheetEl = document.createElement('div');
    sheetEl.className = 'veil';
    sheetEl.innerHTML = '<div class="sheet" role="dialog" aria-modal="true"><button type="button" class="x" data-close aria-label="Close">×</button>' + html + '</div>';
    document.body.appendChild(sheetEl);
    document.body.style.overflow = 'hidden';
  }
  function close() {
    if (sheetEl) { sheetEl.remove(); sheetEl = null; document.body.style.overflow = ''; }
  }

  var WAX = 'All our bikes run waxed chains. While the bike is with you, top up with wax-based lube only.';

  function loanSheet(id) {
    var l = loan(id); if (!l) return;
    var b = bike(l.bike), p = l.pickup || {};
    var label = { requested: 'Request', approved: 'Booked', out: 'Out', returned: 'Back', offered: 'Request · other bike offered' }[l.status] || l.status;
    var h = '<p class="m">[' + esc(label) + (l.overdue ? ' · overdue' : '') + ' · loan #' + l.id + ']</p><h2>' + esc(bname(l.bike)) + '</h2><p style="margin:0">' + esc(l.riderFull || l.rider) + flagsBadge(l) + ' · ' + esc(span(l)) + '</p>';
    (S.cases || []).filter(function (c) { return c.loan === l.id || (c.next && c.next.id === l.id); }).forEach(function (c) { h += caseLine(c); });
    h += qBox(l);
    h += '<dl class="kv">';
    if (l.status === 'requested' && l.from) h += '<dt class="m">From</dt><dd>' + esc(l.from) + '</dd>';
    if (l.status === 'requested' && l.asked) h += '<dt class="m">Asked</dt><dd>' + esc(l.asked) + '</dd>';
    if (l.swap) h += '<dt class="m">Offered</dt><dd><b>' + esc(bname(l.bike)) + '</b> instead of ' + esc(l.swap.from) + (l.swap.until ? '<br>Held until ' + esc(l.swap.until) : '') + '</dd>';
    if (l.ask && l.ask.q) h += '<dt class="m">You asked</dt><dd>' + esc(l.ask.q) + '<br><span class="mute">' + esc(l.ask.at) + '</span></dd>';
    if (l.ask && (l.ask.reply || l.ask.open)) h += '<dt class="m">Answer</dt><dd>' + (l.ask.reply ? '<b>' + esc(l.ask.reply) + '</b><br><span class="mute">' + esc(l.ask.replyAt) + '</span>' : 'Not yet') + '</dd>';
    if (l.status !== 'requested') h += '<dt class="m">Pick-up</dt><dd>' + esc(p.mode === 'rider' && p.from ? 'From ' + p.from + ' (rider to rider)' : (p.place || S.base || '—')) + (p.time ? ' · ' + esc(p.time) : '') + '</dd>';
    if (l.next) h += '<dt class="m">Next</dt><dd>' + esc(l.next.rider) + ' from ' + esc(nice(l.next.start)) + '</dd>';
    if (l.pedals) h += '<dt class="m">Pedals</dt><dd>' + esc(l.pedals) + '</dd>';
    if (l.pressure) h += '<dt class="m">Tyres</dt><dd>' + esc(l.pressure) + '</dd>';
    if (b && b.wheels) h += '<dt class="m">Wheels</dt><dd>' + esc(b.wheels) + (b.tyres ? ' · ' + esc(b.tyres) : '') + '</dd>';
    if (l.size && !l.bike) h += '<dt class="m">Size</dt><dd>' + esc(l.size) + '</dd>';
    if (l.race) h += '<dt class="m">Race</dt><dd>Yes: race terms apply</dd>';
    var tight = l.status === 'requested' && l.tight && l.tight.length > 0; // Only the free day after a loan is in the way.
    if (tight) h += '<dt class="m">Back to back</dt><dd><b>' + esc(l.tight.join(' · ')) + '</b><br>No free day in between.</dd>';
    else if (l.clash.length) h += '<dt class="m">Clash</dt><dd><b>' + esc(l.clash.join(', ')) + '</b></dd>';
    h += '</dl>';
    if (l.plan) h += '<p class="note">“' + esc(l.plan) + '”</p>';
    h += '<div class="acts">';
    if (l.status === 'requested') {
      h += '<button class="b1" data-do="approve" data-id="' + l.id + '"' + (tight ? ' data-tight="1"' : '') + (!l.bike || (l.clash.length && !tight) ? ' disabled' : '') + '>' + (tight ? 'Approve back to back' : 'Approve') + '</button>';
      if (!l.bike) h += '<p class="m mute" style="margin:0">Pick a bike for this request in the Fleet Manager first.</p>';
      else if (tight) h += '<p class="m mute" style="margin:0">' + (l.pickup && l.pickup.mode === 'rider' && l.pickup.from ? 'As it stands, ' + esc(l.pickup.from) + ' hands the bike straight to ' + esc(l.rider) + '. Both are emailed about it.' : 'The bike has to be ready again the day after it comes back.') + '</p>';
      else if (l.clash.length) h += '<p class="m mute" style="margin:0">The bike is taken then. Change the bike or dates in the Fleet Manager, or decline.</p>';
      h += '<button class="b2" data-ask-reach="' + l.id + '">' + (l.ask ? 'Get back to ' + esc(l.rider) + ' again…' : 'Offer another bike or ask first…') + '</button>';
      h += '<button class="b2" data-ask-decline="' + l.id + '">Decline…</button>';
    }
    if (l.status === 'offered' && l.swap) {
      h += '<p class="note">Waiting for ' + esc(l.rider) + ' to say yes or no to ' + esc(bname(l.bike)) + '. No answer by ' + esc(l.swap.until || 'the deadline') + ' puts the request back on ' + esc(l.swap.from) + '.</p>';
      h += '<button class="b2" data-do="unreach" data-id="' + l.id + '">Take the offer back</button>';
    }
    if (l.status === 'approved' && p.mode === 'rider' && p.fromLoan) {
      h += '<button class="b1" data-do="handed" data-id="' + p.fromLoan + '">' + esc(p.from) + ' handed it to ' + esc(l.rider) + '</button>';
    } else if (l.status === 'approved') {
      h += '<button class="b1" data-handover="' + l.id + '">Hand over at the base</button>';
    }
    if (l.status === 'out' && l.next) {
      h += '<button class="b1" data-do="handed" data-id="' + l.id + '">Handed to ' + esc(l.next.rider) + '</button>';
    }
    if (l.hc.state && l.next) {
      var hcText = {
        asked: 'Waiting for ' + l.rider + ' to say the bike is fine and they’re happy to hand it to ' + l.next.rider + '.' + (l.hc.from && l.hc.from !== l.end ? ' Extended from ' + short(l.hc.from) + '.' : ''),
        ok: l.rider + ' said all good' + (l.hc.note ? ': “' + l.hc.note + '”' : '.'),
        flagged: l.rider + ' flagged: “' + l.hc.note + '”'
      }[l.hc.state] || '';
      h += '<p class="note' + (l.hc.state === 'flagged' ? ' wax' : '') + '" style="margin:0">' + esc(hcText) + '</p>';
      if (l.hc.state !== 'ok') h += '<button class="' + (l.hc.state === 'flagged' ? 'b1' : 'b2') + '" data-do="hc_go" data-id="' + l.id + '">Go ahead: introduce them</button>';
      if (l.hc.from) h += '<button class="b2" data-do="hc_undo" data-id="' + l.id + '">Undo: back on ' + esc(short(l.hc.from)) + '</button>';
    }
    if (l.extend) {
      h += '<button class="b3" data-ask-extend="' + l.id + '">' + (l.extend.gap ? 'Extend until ' + esc(short(l.extend.start)) + ' · hand to ' : 'Hand straight to ') + esc(l.extend.rider) + '</button>';
    }
    if (l.status === 'out' || (l.status === 'returned' && !l.checked)) {
      h += '<button class="' + (l.status === 'out' && l.next ? 'b2' : 'b1') + '" data-check="' + l.id + '">Return the bike · checklist</button>';
    }
    if (l.status === 'returned' && l.checked) h += '<p class="note">Checked in.</p>';
    if (l.phone) h += '<a class="b2" href="https://wa.me/' + esc(String(l.phone).replace(/[^0-9]/g, '')) + '">WhatsApp ' + esc(l.rider) + '</a>';
    h += '<a class="b2" href="' + esc(l.admin) + '">Open in Fleet Manager</a></div>';
    sheet(h);
  }

  function declineSheet(id) {
    var l = loan(id);
    sheet('<p class="m">[Decline · loan #' + l.id + ']</p><h2>Decline ' + esc(l.rider) + '?</h2><p>' + esc(bname(l.bike)) + ' · ' + esc(span(l)) + '</p><p class="note">' + (S.review ? 'The email to the rider opens for you to check before it goes out.' : 'The rider gets the decline email straight away.') + '</p>' +
      '<div class="acts"><button class="b1" data-do="decline" data-id="' + l.id + '">Yes, decline</button><button class="b2" data-loan="' + l.id + '">Back</button></div>');
  }

  /* Before the yes: offer the rider a different bike, ask how they plan to ride, or both. */
  function reachSheet(id) {
    var l = loan(id); if (!l) return;
    sheet('<p class="m">[Get back to ' + esc(l.rider) + ' · loan #' + l.id + ']</p><h2>Before you say yes</h2><p class="m mute">Looking up which bikes are free…</p>');
    api('action', { do: 'alts', id: id }).then(function (j) {
      var taken = l.clash.length > 0;
      var h = '<p class="m">[Get back to ' + esc(l.rider) + ' · loan #' + l.id + ']</p><h2>Before you say yes</h2><p style="margin:0">' + esc(l.riderFull || l.rider) + ' · ' + esc(bname(l.bike)) + ' · ' + esc(span(l)) + '</p>';
      if (l.plan) h += '<p class="note">“' + esc(l.plan) + '”</p>';
      h += '<p class="m" style="margin:16px 0 6px">[1 · Offer a different bike]</p>';
      h += '<label class="q"><span><b>Keep ' + esc(l.bike ? bname(l.bike) : 'their request') + '</b>' + (taken ? '<br><span class="mute" style="font-size:13px">Taken for these dates</span>' : '') + '</span><input type="radio" name="reach-bike" value="0" checked style="width:24px;height:24px;accent-color:#141217"></label>';
      var pick = function (b) {
        return '<label class="q"><span><b>' + esc(b.cc + ' · ' + b.name) + '</b>' + (b.tag ? ' <span class="mute">' + esc(b.tag) + '</span>' : '') + '<br><span class="mute" style="font-size:13px">' + esc([b.cat, b.range ? 'riders ' + b.range : '', b.fits ? '' : 'may not fit ' + l.rider].filter(Boolean).join(' · ')) + '</span></span><input type="radio" name="reach-bike" value="' + b.id + '" style="width:24px;height:24px;accent-color:#141217"></label>';
      };
      var fit = j.bikes.filter(function (b) { return b.fits; }), rest = j.bikes.filter(function (b) { return !b.fits; });
      h += fit.map(pick).join('');
      // Bikes outside the rider's height range stay one tap away, so the list is short.
      if (rest.length) h += fit.length ? '<details style="margin-top:10px"><summary class="m" style="cursor:pointer;padding:8px 0">' + rest.length + ' more free, other sizes</summary>' + rest.map(pick).join('') + '</details>' : rest.map(pick).join('');
      if (!j.bikes.length) h += '<p class="m mute">No other bike is free for these dates.</p>';
      else h += '<select data-reach-why aria-label="Why another bike" style="margin-top:10px">' + Object.keys(j.why).map(function (k) { return '<option value="' + k + '"' + ((taken ? 'taken' : 'ride') === k ? ' selected' : '') + '>Why: ' + esc(j.why[k]) + '</option>'; }).join('') + '</select>';
      h += '<p class="m" style="margin:18px 0 6px">[2 · Ask how they’ll ride]</p>';
      h += '<label class="q"><span>Ask ' + esc(l.rider) + ' this question<br><span class="mute" style="font-size:13px">They tick how they’ll take part and can add a line.</span></span><input type="checkbox" data-reach-ask checked style="width:26px;height:26px;accent-color:#141217"></label>';
      h += '<textarea rows="4" data-reach-q aria-label="The question" style="margin-top:10px">' + esc(j.question) + '</textarea>';
      h += '<input type="text" data-reach-note placeholder="A personal line for the email (optional)">';
      h += '<p class="note">' + esc(l.rider) + ' gets the email straight away. Another bike is held for ' + j.hours + ' hours while they decide. With a question, their yes to the bike comes back to you to approve.</p>';
      h += '<div class="acts"><button class="b1" data-reach-go="' + l.id + '">Send to ' + esc(l.rider) + '</button><button class="b2" data-loan="' + l.id + '">Back</button></div>';
      sheet(h);
    }).catch(function (e) { toast(e.message, true); loanSheet(id); });
  }

  function extendSheet(id) {
    var l = loan(id), e = l.extend;
    var h = '<p class="m">[Handoff to the next rider · loan #' + l.id + ']</p><h2>' + (e.gap ? 'Keep it until ' + esc(short(e.start)) + '?' : 'Hand it straight on?') + '</h2>' +
      '<p>' + esc(bname(l.bike)) + ': ' + esc(l.rider) + ' → ' + esc(e.rider) + ' on ' + esc(nice(e.start)) + '.</p>' +
      '<dl class="kv">' + (e.gap ? '<dt class="m">Return</dt><dd>' + esc(nice(l.end)) + ' → ' + esc(nice(e.start)) + ' (+' + e.gap + ' d)</dd>' : '') +
      '<dt class="m">Asks</dt><dd>' + esc(l.rider) + ' gets an email: is everything fine on the bike, and happy to hand it over directly? Anything flagged goes on the bike’s record.</dd>' +
      '<dt class="m">Then</dt><dd>Once ' + esc(l.rider) + ' says all good, both riders get the intro email to agree a time.</dd></dl>' +
      (S.review ? '<p class="note">The email opens for you to check before it goes out.</p>' : '') +
      '<div class="acts"><button class="b1" data-do="extend" data-id="' + l.id + '">' + (e.gap ? 'Extend & ask ' : 'Ask ') + esc(l.rider) + '</button><button class="b2" data-loan="' + l.id + '">Back</button></div>';
    sheet(h);
  }

  function handoverSheet(id) {
    var l = loan(id), b = bike(l.bike);
    var items = ['Saddle height set for ' + l.rider];
    if (l.pressure) items.push('Tyres pumped: ' + l.pressure); else items.push('Tyres pumped');
    items.push(l.pedals || 'Pedals sorted');
    items.push('Told about waxed chains');
    var h = '<p class="m">[Hand over · loan #' + l.id + ']</p><h2>' + esc(bshort(l.bike)) + ' to ' + esc(l.rider) + '</h2><p>' + esc(span(l)) + (b && b.wheels ? ' · ' + esc(b.wheels) : '') + '</p>';
    h += '<p class="note wax">' + esc(WAX) + '</p>';
    items.forEach(function (t, i) {
      h += '<label class="q"><span>' + esc(t) + '</span><input type="checkbox" data-ho="' + i + '" style="width:26px;height:26px;accent-color:#141217"></label>';
    });
    h += '<div class="acts"><button class="b1" data-do="out" data-id="' + l.id + '" data-ho-go>It’s out · ' + esc(l.rider) + ' has the bike</button></div>';
    sheet(h);
  }

  var check = null;
  function checkSheet(id) {
    var l = loan(id);
    check = check && check.id === id ? check : { id: id, a: {}, note: '', needed: '', rating: 0 };
    var bk = bike(l.bike), nx = bk && bk.next;
    var h = '<p class="m">[Return check · loan #' + l.id + ']</p><h2>' + esc(bshort(l.bike)) + ' back from ' + esc(l.rider) + '</h2><p>' + esc(span(l)) + '</p>';
    h += '<p class="note' + (nx && nx.date && nx.days <= 3 ? ' wax' : '') + '"><b>Needed next:</b> ' + esc(nx ? (nx.date ? nx.when : nx.when.toLowerCase()) : 'not booked yet') + '</p>';
    Object.keys(C.checks).forEach(function (k) {
      var v = check.a[k];
      h += '<div class="q"><b>' + esc(C.checks[k]) + '</b><span class="yn"><button type="button" class="y" data-yn="' + k + ':yes" aria-pressed="' + (v === 'yes') + '">Yes</button><button type="button" class="n" data-yn="' + k + ':no" aria-pressed="' + (v === 'no') + '">No</button></span></div>';
    });
    var no = Object.keys(check.a).filter(function (k) { return check.a[k] === 'no'; });
    var mech = no.filter(function (k) { return ['brakes', 'headset', 'bearings'].indexOf(k) > -1; });
    var outcome = Object.keys(check.a).length < 5 ? '' : mech.length ? 'Booked into ' + S.shop + ': the bike comes off the calendar.' + (no.length > mech.length ? ' Not clean/waxed: bad rating + flag for ' + l.rider + '.' : '') : no.length ? 'Wash & re-wax is a crew job. ' + l.rider + ' gets a bad rating + flag.' : 'Good to go for the next rider.';
    if (outcome) h += '<p class="note' + (mech.length ? ' wax' : '') + '">' + esc(outcome) + '</p>';
    if (mech.length) h += '<input type="text" data-needed maxlength="190" placeholder="Needed again by? (e.g. group ride Saturday: the shop sees this)" value="' + esc(check.needed || '') + '">';
    h += '<textarea rows="2" data-note placeholder="Anything to note? (scratches, missing bits…)">' + esc(check.note) + '</textarea>';
    h += '<p class="m" style="margin:14px 0 0">How was ' + esc(l.rider) + '? (optional)</p><div class="stars">';
    for (var i = 1; i <= 5; i++) h += '<button type="button" data-star="' + i + '" aria-pressed="' + (check.rating === i) + '">' + i + '</button>';
    h += '</div><div class="acts"><button class="b1" data-check-go' + (Object.keys(check.a).length < 5 ? ' disabled' : '') + '>Check it in</button></div>';
    sheet(h);
  }

  function bikeSheet(id) {
    var b = bike(id); if (!b) return;
    var h = '<p class="m">[' + esc(b.cc) + ' · ' + esc(STATE[b.state] || b.state) + ']</p><h2>' + esc(b.model + ' ' + b.size) + '</h2>' + (b.name ? '<p style="margin:0">' + esc(b.name) + '</p>' : '');
    if (b.img) h += '<img src="' + esc(b.img) + '" alt="" style="display:block;width:100%;max-height:220px;object-fit:cover;margin-top:12px;border:1px solid #141217;border-radius:10px">';
    h += '<dl class="kv"><dt class="m">Wheels</dt><dd>' + esc(b.wheels || '—') + (b.wheelsDamaged ? ' · <b>damaged</b>' : '') + '</dd><dt class="m">Tyres</dt><dd>' + esc(b.tyres || '—') + '</dd>' +
      '<dt class="m">Waxed</dt><dd>' + esc(ago(b.waxed)) + '</dd><dt class="m">Checked</dt><dd>' + esc(ago(b.checked)) + '</dd><dt class="m">Cleaned</dt><dd>' + esc(ago(b.cleaned)) + '</dd>' +
      '<dt class="m">Needed next</dt><dd>' + esc(b.next ? b.next.when : 'Not booked yet') + '</dd>' +
      (b.state === 'workshop' ? '<dt class="m">Back on</dt><dd>' + (b.back ? (b.backLate ? '<b>Was due ' + esc(nice(b.back)) + '</b>: set a new date' : esc(nice(b.back)) + ' · bookable from then') : 'No date: can’t be booked') + '</dd>' : '') +
      (b.wear ? '<dt class="m">Chain wear</dt><dd>' + esc(b.wear) + ' %</dd>' : '') + (b.assigned ? '<dt class="m">Long-term</dt><dd>' + esc(b.assigned) + '</dd>' : '') + '</dl>';
    if (b.due.length) h += '<p class="note wax">To do: ' + esc(b.due.join(' · ').replace(/Lube\/wax/g, 'Re-wax')) + '</p>';
    h += '<div class="row"><button class="b2 small" data-do="care" data-what="lube" data-id="' + b.id + '">Waxed today</button><button class="b2 small" data-do="care" data-what="check" data-id="' + b.id + '">Checked today</button><button class="b2 small" data-do="care" data-what="clean" data-id="' + b.id + '">Cleaned today</button></div>';
    if (b.state === 'available' || b.state === 'workshop') {
      /* Block the bike until a date; for a bike in the workshop this is the day it is expected back. */
      h += '<p class="m" style="margin:18px 0 6px">[' + (b.state === 'workshop' ? 'Back on · bookable from this day' : 'Block until') + ']</p>' +
        '<div class="row"><input type="date" data-block-date min="' + esc(S.today) + '" value="' + esc(b.back || '') + '" style="flex:1;margin:0">' +
        '<button class="b2 small" data-do="block" data-id="' + b.id + '">' + (b.state === 'workshop' ? 'Save' : 'Block') + '</button>' +
        (b.state === 'workshop' ? '<button class="b2 small" data-do="unblock" data-id="' + b.id + '">' + (b.back ? 'Clear' : 'Back in service') + '</button>' : '') + '</div>';
    }
    var jobs = S.jobs.filter(function (j) { return j.bike === b.id; });
    if (jobs.length) {
      h += '<p class="m" style="margin:18px 0 6px">[Workshop]</p>';
      if (jobs.some(function (j) { return !j.shop; })) h += '<input type="text" data-to-shop-needed maxlength="190" placeholder="Needed again by? (optional: the shop sees this)">';
      jobs.forEach(function (j) {
        var sj = (S.shopJobs || []).filter(function (x) { return x.status !== 'collected' && x.bike === b.id; })[0];
        var btns = j.shop ? '<button class="b2 small" data-job="' + (sj ? sj.id : 0) + '">' + esc(sj ? sj.step : 'At the shop') + ' →</button>'
          : '<span class="row" style="flex:none"><button class="b2 small" data-do="to_shop" data-id="' + j.id + '">To the shop</button><button class="b2 small" data-do="job_done" data-id="' + j.id + '">Done</button></span>';
        h += '<div class="q"><span>' + esc(j.what.split('\n')[0]) + '<br><span class="m mute">' + esc(j.type) + ' · ' + esc(short(j.date)) + '</span></span>' + btns + '</div>';
      });
    }
    var ls = S.loans.filter(function (l) { return l.bike === b.id && l.status !== 'returned' && l.end >= add(S.today, -1); }).sort(function (a, z) { return a.start < z.start ? -1 : 1; });
    h += '<p class="m" style="margin:18px 0 6px">[Booked]</p>';
    h += ls.length ? ls.map(function (l) { return '<button type="button" class="ln" data-loan="' + l.id + '"><b>' + esc(l.rider) + '</b> · ' + esc(span(l)) + '<span class="sub m">' + esc(l.status) + '</span></button>'; }).join('') : '<p class="empty">Nothing booked.</p>';
    if (b.edit) h += '<div class="acts"><a class="b2" href="' + esc(b.edit) + '">Edit in Fleet Manager</a></div>';
    sheet(h);
  }

  /* ---------- actions ---------- */
  var toastT = null;
  function toast(msg, err, link) {
    var old = document.querySelector('.toast'); if (old) old.remove();
    var t = document.createElement('div');
    t.className = 'toast' + (err ? ' err' : '');
    t.setAttribute('role', 'status');
    t.innerHTML = '<span>' + esc(msg) + '</span>' + (link ? '<a href="' + esc(link) + '">Check email →</a>' : '');
    document.body.appendChild(t);
    clearTimeout(toastT);
    toastT = setTimeout(function () { t.remove(); }, link ? 15000 : 4500);
  }

  function run(body, btn, path) {
    if (busy) return;
    busy = true;
    if (btn) { btn.disabled = true; btn.dataset.label = btn.textContent; btn.textContent = 'Saving…'; }
    api(path || 'action', body).then(function (j) {
      close(); check = null;
      toast(j.msg, false, j.compose);
      return load(S.from, S.to);
    }).catch(function (e) {
      toast(e.message, true);
      if (btn) { btn.disabled = false; btn.textContent = btn.dataset.label; }
    }).then(function () { busy = false; });
  }

  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-go],[data-loan],[data-bike],[data-close],[data-do],[data-cal],[data-reload],[data-handover],[data-check],[data-yn],[data-star],[data-check-go],[data-ask-decline],[data-ask-reach],[data-reach-go],[data-ask-extend],[data-case],[data-case-do],[data-job],[data-job-do],[data-stock],[data-stock-do]');
    if (!t) { if (e.target === sheetEl) close(); return; }
    var ds = t.dataset;
    if (ds.go) { e.preventDefault(); view = ds.go; history.replaceState(null, '', '#' + view); render(); window.scrollTo(0, 0); return; }
    if (ds.close !== undefined) return close();
    if (ds.reload !== undefined) { e.preventDefault(); return load(S.from, S.to).then(function () { toast('Up to date.'); }); }
    if (ds.loan) return loanSheet(+ds.loan);
    if (ds.bike) return bikeSheet(+ds.bike);
    if (ds.askDecline) return declineSheet(+ds.askDecline);
    if (ds.askReach) return reachSheet(+ds.askReach);
    if (ds.reachGo) {
      var rb = document.querySelector('input[name="reach-bike"]:checked'), ra = document.querySelector('[data-reach-ask]'), rq = document.querySelector('[data-reach-q]'), rw = document.querySelector('[data-reach-why]'), rn = document.querySelector('[data-reach-note]');
      var reach = { do: 'reach', id: +ds.reachGo, bike: rb ? +rb.value : 0, why: rw ? rw.value : 'ride', question: ra && ra.checked && rq ? rq.value.trim() : '', note: rn ? rn.value.trim() : '' };
      if (!reach.bike && !reach.question) return toast('Pick another bike, ask the question, or both.', true);
      return run(reach, t);
    }
    if (ds.askExtend) return extendSheet(+ds.askExtend);
    if (ds.case) return caseSheet(+ds.case);
    if (ds.job) return jobSheet(+ds.job);
    if (ds.stock) return stockSheet(+ds.stock);
    if (ds.stockDo) {
      var q = function (sel) { var el = document.querySelector(sel); return el ? el.value : ''; };
      if (ds.stockDo === 'use') {
        var sb = document.querySelector('[data-st-bike]');
        if (sb && sb.selectedIndex === 0) { toast('Pick the bike first (or “No bike”).', true); sb.focus(); return; }
        return run({ do: 'stock_use', id: +ds.id, qty: +q('[data-st-qty]'), place: q('[data-st-place]'), bike: +q('[data-st-bike]'), note: q('[data-st-note]') }, t);
      }
      if (ds.stockDo === 'count') return run({ do: 'stock_count', id: +ds.id, base: q('[data-st-cb]'), shop: q('[data-st-cs]') }, t);
      return run({ do: 'stock_move', id: +ds.id, qty: +q('[data-st-move]'), to: ds.stockDo === 'to_shop' ? 'shop' : 'base' }, t);
    }
    if (ds.jobDo) {
      var jn = document.querySelector(ds.jobDo === 'needed' ? '[data-job-needed]' : '[data-job-note]');
      return run({ id: +ds.id, do: ds.jobDo, note: jn ? jn.value : '' }, t, C.shopRest + 'action');
    }
    if (ds.caseDo) {
      var nEl = document.querySelector('[data-case-note]'), aEl = document.querySelector('[data-case-amount]');
      if (ds.caseDo === 'decline' && nEl && !nEl.value.trim()) { toast('Add a note for the rider first (e.g. fine to ride, or bring it back to base).', true); nEl.focus(); return; }
      return run({ id: +ds.id, do: ds.caseDo, note: nEl ? nEl.value : '', amount: aEl ? aEl.value.replace(',', '.') : '' }, t, 'case');
    }
    if (ds.handover) return handoverSheet(+ds.handover);
    if (ds.check) { check = null; return checkSheet(+ds.check); }
    if (ds.yn) { var p = ds.yn.split(':'); check.a[p[0]] = p[1]; return checkSheet(check.id); }
    if (ds.star) { check.rating = check.rating === +ds.star ? 0 : +ds.star; return checkSheet(check.id); }
    if (ds.checkGo !== undefined) return run({ do: 'return', id: check.id, checks: check.a, note: check.note, needed: check.needed, rating: check.rating }, t);
    if (ds.cal !== undefined) {
      calStart = +ds.cal === 0 ? 0 : calStart + +ds.cal;
      var s = add(S.today, calStart - 3), z = add(s, 27);
      if (s < S.from || z > S.to) { load(add(s, -14), add(z, 30)); } else { render(); }
      return;
    }
    if (ds.do) {
      var body = { do: ds.do, id: +ds.id };
      if (ds.what) body.what = ds.what;
      if (ds.tight) body.tight = 1;
      if (ds.do === 'to_shop') { var tn = document.querySelector('[data-to-shop-needed]'); if (tn && tn.value.trim()) body.needed = tn.value.trim(); }
      if (ds.do === 'block') { var bd = document.querySelector('[data-block-date]'); if (!bd || !bd.value) return toast('Pick a date first.', true); body.date = bd.value; }
      if (t.hasAttribute('data-ho-go')) {
        body.notes = [].slice.call(document.querySelectorAll('[data-ho]')).filter(function (c) { return c.checked; }).map(function (c) { return c.parentNode.textContent.trim(); });
      }
      return run(body, t);
    }
  });
  document.addEventListener('input', function (e) {
    if (e.target.matches('[data-note]') && check) check.note = e.target.value;
    if (e.target.matches('[data-needed]') && check) check.needed = e.target.value;
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  window.addEventListener('hashchange', function () { var v = location.hash.slice(1); if (v && v !== view) { view = v; render(); } });
  document.addEventListener('visibilitychange', function () { if (!document.hidden && S && !sheetEl && !busy) load(S.from, S.to); });

  load().catch(function (e) {
    root.innerHTML = '<div class="cx-blank"><h1>Crew app</h1><p>' + esc(e.message) + '</p><p><a href="">Try again</a></p></div>';
  });
})();
