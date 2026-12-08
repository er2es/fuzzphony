(function () {
  'use strict';
  var $ = function (i) { return document.getElementById(i); };
  var DEF = { build: 120, start: 20, db: 10, seed: 60, lkgen: 40, schema: 15, index: 90, train: 60, dedupe: 120, grants: 10 };
  var data = null, got = 0, hover = false, redirecting = false, open = {}, lastLog = '';
  function fmt(s) { s = Math.max(0, Math.round(s)); return s >= 60 ? Math.floor(s / 60) + 'm ' + s % 60 + 's' : s + 's'; }
  function el(t, c, x) { var e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; }
  function off() { return data && data.status === 'running' ? (Date.now() - got) / 1000 : 0; }
  function exp(s) { return s.expected > 0 ? s.expected : (DEF[s.id] || 30); }

  function render() {
    if (!data) return;
    var st = data.steps || [], total = 0, done = 0, left = 0, ul = $('steps');
    st.forEach(function (s, i) {
      var li = ul.children[i];
      if (!li) {
        li = el('li'); li.tabIndex = 0;
        li.appendChild(el('span', 'ic')); li.appendChild(el('span', 'nm')); li.appendChild(el('span', 'tm'));
        var t = function () { open[s.id] = !open[s.id]; render(); };
        li.onclick = t; li.onkeydown = function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); t(); } };
        ul.appendChild(li);
      }
      var sec = s.seconds + (s.state === 'running' ? off() : 0), w = exp(s), dt = li.children[3];
      li.className = s.state; li.children[1].textContent = s.name; li.children[2].textContent = s.state === 'pending' ? '' : fmt(sec);
      if (open[s.id]) {
        if (!dt) { dt = el('span', 'dt'); li.appendChild(dt); }
        dt.textContent = s.state + ', ' + fmt(sec) + ', expected ' + (s.expected > 0 ? fmt(s.expected) + ' (last start)' : '~' + fmt(w) + ' (estimate)');
      } else if (dt) li.removeChild(dt);
      total += w;
      if (s.state === 'done') done += w;
      else if (s.state === 'running') { done += Math.min(.95, sec / w) * w; left += Math.max(w - sec, 5); }
      else if (s.state === 'pending') left += w;
    });
    var p = data.status === 'done' ? 100 : total ? Math.min(100, Math.round(done / total * 100)) : 0;
    $('fill').style.width = p + '%'; $('bar').setAttribute('aria-valuenow', p);
    $('meta').textContent = 'elapsed ' + fmt(data.elapsed + off()) + (data.status === 'running' ? ', about ' + fmt(left) + ' left' : '');
  }

  function renderLog() {
    var l = data.log || [], key = l.join('\n');
    if (key === lastLog) return;
    lastLog = key; var box = $('log'); box.textContent = '';
    l.forEach(function (x) { box.appendChild(el('div', /fail|error|refus|exception/i.test(x) ? 'err' : '', x)); });
    if (!hover) box.scrollTop = box.scrollHeight;
  }
  $('log').onmouseenter = function () { hover = true; };
  $('log').onmouseleave = function () { hover = false; };
  $('tj').onclick = function (e) { e.preventDefault(); var j = $('json'); j.hidden = !j.hidden; this.textContent = j.hidden ? 'Show raw status JSON' : 'Hide raw status JSON'; };

  function probe() { // only the real app answers /healthz with "pong" (the stand-in and the 503 page do not)
    fetch('/healthz', { cache: 'no-store' }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (t) {
      if (t.indexOf('pong') === 0 && !redirecting) { redirecting = true; $('head').textContent = 'Ready, opening the demo...'; setTimeout(function () { location.replace('/'); }, 600); }
    }).catch(function () {});
  }
  function poll() {
    fetch('/init-status.json', { cache: 'no-store' }).then(function (r) { if (!r.ok) throw 0; return r.json(); }).then(function (j) {
      data = j; got = Date.now(); $('json').textContent = JSON.stringify(j, null, 2);
      var failed = j.status === 'failed';
      document.body.className = failed ? 'failed' : ''; $('fail').hidden = !failed;
      if (j.hint) $('cmd').textContent = j.hint;
      if (!redirecting) $('head').textContent = failed ? 'Start-up failed: ' + (j.steps.filter(function (s) { return s.state === 'failed'; }).map(function (s) { return s.name; })[0] || '')
        : j.status === 'done' ? 'Almost ready' : j.phase ? 'Step ' + j.phase + ' of ' + j.total + ': ' + j.current : 'The demo is starting';
      render(); renderLog();
      if (j.status === 'done') probe();
    }).catch(function () { if (data && !redirecting) $('head').textContent = 'Switching over...'; probe(); });
  }
  poll(); setInterval(poll, 2000); setInterval(render, 1000);
}());
