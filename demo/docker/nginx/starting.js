(function () {
  'use strict';
  var $ = function (i) { return document.getElementById(i); };
  var data = null, got = 0, stale = 0, shown = {}, hover = false, redirecting = false, open = {}, lastLog = '';
  function fmt(s) { s = Math.max(0, Math.round(s)); return s >= 60 ? Math.floor(s / 60) + 'm ' + s % 60 + 's' : s + 's'; }
  function el(t, c, x) { var e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; }
  // status.json is only rewritten on a log line or a step change, so a quiet step is as old as the file: stale = the server's clock at the
  // fetch (Date header) minus the file's own write time, plus the time since this poll; the browser clock is never compared with the server's
  function off() { return data && data.status === 'running' ? stale + (Date.now() - got) / 1000 : 0; }

  function render() {
    if (!data) return;
    var st = data.steps || [], ul = $('steps'), doneN = 0, keep = {};
    st.forEach(function (s) {
      var li = null, k;
      for (k = 0; k < ul.children.length; k++) if (ul.children[k].getAttribute('data-id') === s.id) li = ul.children[k];
      if (!li) {
        li = el('li'); li.tabIndex = 0; li.setAttribute('data-id', s.id);
        li.appendChild(el('span', 'ic')); li.appendChild(el('span', 'nm')); li.appendChild(el('span', 'tm'));
        var t = function () { var id = li.getAttribute('data-id'); open[id] = !open[id]; render(); };
        li.onclick = t; li.onkeydown = function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); t(); } };
      }
      ul.appendChild(li); keep[s.id] = 1; // (re)appending keeps the order of the current file
      var sec = s.seconds + (s.state === 'running' ? off() : 0), dt = li.children[3];
      if (s.state === 'running') { sec = Math.max(sec, shown[s.id] || 0); shown[s.id] = sec; } // never runs backwards
      li.className = s.state; li.children[1].textContent = s.name; li.children[2].textContent = s.state === 'pending' ? '' : fmt(sec);
      if (open[s.id]) {
        if (!dt) { dt = el('span', 'dt'); li.appendChild(dt); }
        dt.textContent = 'id ' + s.id + ', ' + s.state + ', ' + fmt(sec);
      } else if (dt) li.removeChild(dt);
      if (s.state === 'done') doneN++;
    });
    Array.prototype.slice.call(ul.children).forEach(function (li) { if (!keep[li.getAttribute('data-id')]) ul.removeChild(li); });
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
  var timer = null, stopped = false;
  function poll() {
    var srv = 0;
    fetch('/init-status.json', { cache: 'no-store' }).then(function (r) { if (!r.ok) throw 0; srv = Date.parse(r.headers.get('Date') || '') / 1000 || 0; return r.json(); }).then(function (j) {
      var wrote = j.now || j.started_at + j.elapsed, age = (srv || Date.now() / 1000) - wrote, failed = j.status === 'failed';
      data = j; got = Date.now(); stale = Math.max(0, age); $('json').textContent = JSON.stringify(j, null, 2);
      if (j.status !== 'running' && age > 600) { // a file of an earlier start (init rewrites it as its very first action)
        $('head').textContent = 'Waiting for init (the status file is from an earlier start)...';
        $('log').textContent = 'If nothing changes: docker compose logs init'; $('steps').textContent = ''; $('fill').style.width = '0'; return;
      }
      document.body.className = failed ? 'failed' : ''; $('fail').hidden = !failed;
      $('cmd').textContent = j.hint || 'docker compose logs init';
      if (!redirecting) $('head').textContent = failed ? 'Start-up failed: ' + (j.steps.filter(function (s) { return s.state === 'failed'; }).map(function (s) { return s.name; })[0] || '')
        : j.status === 'done' ? 'Almost ready' : j.phase ? 'Step ' + j.phase + ' of ' + j.total + ': ' + j.current : 'The demo is starting';
      render(); renderLog();
      if (failed) { stopped = true; clearInterval(timer); } // terminal: no more polling, nothing overwrites the message
      else if (j.status === 'done') probe();
    }).catch(function () { if (stopped) return; if (data && !redirecting) $('head').textContent = 'Switching over...'; probe(); });
  }
  poll(); timer = setInterval(poll, 2000); setInterval(render, 1000);
}());
