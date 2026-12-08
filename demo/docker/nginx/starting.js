(function () {
  'use strict';
  var $ = function (i) { return document.getElementById(i); };
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var DEF = { build: 120, start: 20, db: 10, seed: 60, lkgen: 40, schema: 15, index: 90, train: 60, dedupe: 120, grants: 10 };
  var spin = '⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏', tick = 0;
  var data = null, got = 0, misses = 0, hover = false, shown = 0, doneRedirect = false;

  function fmt(s) { s = Math.max(0, Math.round(s)); return s >= 60 ? Math.floor(s / 60) + 'm' + (s % 60 < 10 ? '0' : '') + (s % 60) + 's' : s + 's'; }
  function el(t, c, x) { var e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; }
  var off = function () { return data && data.status === 'running' ? (Date.now() - got) / 1000 : 0; };

  // ---- steps, progress, ETA --------------------------------------------------------------------------------------------------------
  var open = {};
  function exp(s) { return s.expected > 0 ? s.expected : (DEF[s.id] || 30); }
  function render() {
    if (!data) return;
    var st = data.steps || [], total = 0, doneW = 0, left = 0, ul = $('steps');
    st.forEach(function (s, i) {
      var li = ul.children[i];
      if (!li) {
        li = el('li'); li.tabIndex = 0;
        li.appendChild(el('span', 'ic')); li.appendChild(el('span', 'nm')); li.appendChild(el('span', 'tm'));
        var toggle = function () { open[s.id] = !open[s.id]; render(); };
        li.onclick = toggle; li.onkeydown = function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } };
        ul.appendChild(li);
      }
      var sec = s.seconds + (s.state === 'running' ? off() : 0), w = exp(s);
      li.className = s.state;
      li.children[0].textContent = s.state === 'done' ? '✓' : s.state === 'failed' ? '✗' : s.state === 'running' ? spin.charAt(tick % spin.length) : '○';
      li.children[1].textContent = s.name;
      li.children[2].textContent = s.state === 'pending' ? '' : fmt(sec);
      var dt = li.children[3];
      if (open[s.id]) {
        if (!dt) { dt = el('span', 'dt'); li.appendChild(dt); }
        dt.textContent = 'id ' + s.id + ' | ' + s.state + ' | ' + fmt(sec) + ' | expected ' + (s.expected > 0 ? fmt(s.expected) + ' (last run)' : '~' + fmt(w) + ' (estimate)');
      } else if (dt) li.removeChild(dt);
      total += w;
      if (s.state === 'done') doneW += w;
      else if (s.state === 'running') { doneW += Math.min(.95, sec / w) * w; left += Math.max(w - sec, 5); }
      else if (s.state === 'pending') left += w;
    });
    var p = total ? Math.min(100, Math.round(doneW / total * 100)) : 0;
    if (data.status === 'done') p = 100;
    shown = p; $('fill').style.width = p + '%'; $('bar').setAttribute('aria-valuenow', p);
    $('meta').textContent = 'elapsed ' + fmt(data.elapsed + off()) + ' | ' + p + '%' + (data.status === 'running' ? ' | ETA ~' + fmt(left) : '');
  }

  // ---- log tail ---------------------------------------------------------------------------------------------------------------------
  var lastLog = '';
  function renderLog() {
    var lines = data.log || [], key = lines.join('\n');
    if (key === lastLog) return;
    var box = $('log'), old = lastLog.split('\n'), n = 0;
    // new lines = the tail that was not there before (the file keeps the last 15 lines)
    for (var k = Math.min(old.length, lines.length); k > 0 && !n; k--) if (old.slice(-k).join('\n') === lines.slice(0, k).join('\n')) n = k;
    if (!lastLog) n = 0;
    lastLog = key; box.textContent = '';
    lines.forEach(function (l, i) {
      var d = el('div', /fail|error|refus|exception/i.test(l) ? 'err' : /warn|skipped|stale/i.test(l) ? 'warn' : /https?:/.test(l) ? 'url' : '', l);
      if (reduce || i < n) d.style.animation = 'none';
      box.appendChild(d);
    });
    if (!hover) box.scrollTop = box.scrollHeight;
  }
  $('log').onmouseenter = function () { hover = true; };
  $('log').onmouseleave = function () { hover = false; };

  // ---- polling ----------------------------------------------------------------------------------------------------------------------
  function ready() {
    if (doneRedirect) return; doneRedirect = true;
    document.body.className = 'ready'; $('head').textContent = 'READY. Opening the demo...';
    setTimeout(function () { location.replace('/'); }, reduce ? 300 : 1500);
  }
  function probe() { // the real app answers /healthz with "pong" (the stand-in and the 503 page do not)
    fetch('/healthz', { cache: 'no-store' }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (t) { if (t.indexOf('pong') === 0) ready(); }).catch(function () {});
  }
  function poll() {
    fetch('/init-status.json', { cache: 'no-store' }).then(function (r) { if (!r.ok) throw 0; return r.json(); }).then(function (j) {
      data = j; got = Date.now(); misses = 0;
      $('json').textContent = JSON.stringify(j, null, 2);
      var failed = j.status === 'failed';
      if (!doneRedirect) document.body.className = failed ? 'failed' : '';
      $('fail').hidden = !failed;
      if (j.hint) $('cmd').textContent = j.hint;
      if (!doneRedirect) $('head').textContent = failed ? 'FAILED at: ' + (j.steps.filter(function (s) { return s.state === 'failed'; }).map(function (s) { return s.name; })[0] || '?')
        : j.status === 'done' ? 'Almost there, waiting for the web tier...' : (j.phase ? 'Step ' + j.phase + '/' + j.total + ': ' + j.current : 'The demo is starting');
      render(); renderLog();
      if (j.status === 'done') probe();
    }).catch(function () {
      if (++misses > 1 && !doneRedirect && !data) $('head').textContent = 'Waiting for the start-up status...';
      else if (!doneRedirect && data) $('head').textContent = 'Switching over...';
      probe();
    });
  }
  poll(); setInterval(poll, 2000);
  setInterval(function () { tick++; render(); }, 250);

  // ---- keys -------------------------------------------------------------------------------------------------------------------------
  document.onkeydown = function (e) {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    var map = { l: 'logbox', j: 'jsonbox', '?': 'help' };
    if (map[e.key]) $(map[e.key]).hidden = !$(map[e.key]).hidden;
  };

  // ---- a fuzzy match typed while waiting (the similarity is computed here: pg_trgm style, padded trigram sets) ---------------------
  function tri(s) { var t = '  ' + s.toLowerCase() + ' ', o = {}, i; for (i = 0; i < t.length - 2; i++) o[t.substr(i, 3)] = 1; return o; }
  function sim(a, b) { a = tri(a); b = tri(b); var c = 0, n = 0, k; for (k in a) { n++; if (b[k]) c++; } for (k in b) if (!a[k]) n++; return c / n; }
  var pairs = [['zsigmondovics', 'zsigmondovits'], ['fuzzphony', 'fuzzfony'], ['budapest', 'budapset'], ['kovacs bela', 'kovacz bela'], ['elasticsearch', 'elastisearch']];
  var pi = 0, ci = 0;
  (function typeLine() {
    var pr = pairs[pi], txt = '$ match ' + pr[0] + ' ~ ' + pr[1] + '  similarity ' + sim(pr[0], pr[1]).toFixed(2), f = $('fuzzy');
    if (reduce) { f.textContent = txt; pi = (pi + 1) % pairs.length; return setTimeout(typeLine, 5000); }
    if (ci <= txt.length) { f.textContent = txt.slice(0, ci++) + '█'; return setTimeout(typeLine, 45); }
    ci = 0; pi = (pi + 1) % pairs.length; setTimeout(typeLine, 3000);
  })();

  // ---- background: a graph whose nodes light up as the start-up progresses (static when motion is reduced, absent without canvas) --
  var cv = $('bg'), cx = cv.getContext && cv.getContext('2d');
  if (cx) {
    var N = 48, nodes = [], seed = 7, rnd = function () { seed = (seed * 16807) % 2147483647; return seed / 2147483647; }, i, W, H;
    for (i = 0; i < N; i++) nodes.push({ x: rnd(), y: rnd(), v: rnd() * 6 });
    var size = function () { W = cv.width = innerWidth; H = cv.height = innerHeight; };
    size(); addEventListener('resize', size);
    var draw = function (t) {
      cx.clearRect(0, 0, W, H);
      var lit = Math.floor(shown / 100 * N), a, b, j;
      for (a = 0; a < N; a++) for (b = a + 1; b < N; b++) {
        var dx = (nodes[a].x - nodes[b].x) * W, dy = (nodes[a].y - nodes[b].y) * H;
        if (dx * dx + dy * dy < 22000) { cx.strokeStyle = a < lit && b < lit ? 'rgba(56,224,123,.5)' : 'rgba(111,154,125,.15)'; cx.beginPath(); cx.moveTo(nodes[a].x * W, nodes[a].y * H); cx.lineTo(nodes[b].x * W, nodes[b].y * H); cx.stroke(); }
      }
      for (j = 0; j < N; j++) {
        var n = nodes[j], pulse = reduce ? 0 : Math.sin(t / 700 + n.v) * 1.2;
        cx.fillStyle = j < lit ? '#38e07b' : '#2f4a39'; cx.beginPath(); cx.arc(n.x * W, n.y * H, (j < lit ? 3.2 : 2) + pulse, 0, 6.3); cx.fill();
      }
      if (!reduce) setTimeout(function () { requestAnimationFrame(draw); }, 50);
    };
    requestAnimationFrame(draw);
    if (reduce) setInterval(function () { draw(0); }, 2000);
  }
}());
