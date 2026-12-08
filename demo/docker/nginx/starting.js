(function () {
  'use strict';
  var $ = function (i) { return document.getElementById(i); };
  var data = null, got = 0, hover = false, redirecting = false, open = {}, lastLog = '';
  function fmt(s) { s = Math.max(0, Math.round(s)); return s >= 60 ? Math.floor(s / 60) + 'm ' + s % 60 + 's' : s + 's'; }
  function el(t, c, x) { var e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; }
  function off() { return data && data.status === 'running' ? (Date.now() - got) / 1000 : 0; }

  function render() {
    if (!data) return;
    var st = data.steps || [], ul = $('steps'), doneN = 0;
    st.forEach(function (s, i) {
      var li = ul.children[i];
      if (!li) {
        li = el('li'); li.tabIndex = 0;
        li.appendChild(el('span', 'ic')); li.appendChild(el('span', 'nm')); li.appendChild(el('span', 'tm'));
        var t = function () { open[s.id] = !open[s.id]; render(); };
        li.onclick = t; li.onkeydown = function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); t(); } };
        ul.appendChild(li);
      }
      var sec = s.seconds + (s.state === 'running' ? off() : 0), dt = li.children[3];
      li.className = s.state; li.children[1].textContent = s.name; li.children[2].textContent = s.state === 'pending' ? '' : fmt(sec);
      if (open[s.id]) {
        if (!dt) { dt = el('span', 'dt'); li.appendChild(dt); }
        dt.textContent = 'id ' + s.id + ', ' + s.state + ', ' + fmt(sec);
      } else if (dt) li.removeChild(dt);
      if (s.state === 'done') doneN++;
    });
    // finished steps / all steps; no time estimate anywhere (they under-estimate and jump around)
    var p = data.status === 'done' ? 100 : st.length ? Math.round(doneN / st.length * 100) : 0;
    $('fill').style.width = p + '%'; $('bar').setAttribute('aria-valuenow', p);
    $('meta').textContent = doneN + ' of ' + st.length + ' steps done, elapsed ' + fmt(data.elapsed + off());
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
