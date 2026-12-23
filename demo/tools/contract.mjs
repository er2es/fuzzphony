// Contract test of the demo's machine-facing endpoints against a RUNNING stack: status, content type and shape of /healthz, /readyz, /metrics (Prometheus text
// format), /suggest, the JSON answers of the Places and Synonyms editors, the 429 answers, and the security headers of a page (CSP without unsafe-inline,
// X-Request-Id, Server-Timing). Plain Node 20+ (global fetch), no dependencies:
//
//   BASE=http://localhost:8015 node demo/tools/contract.mjs           (the stack needs DEMO_METRICS=1 for /metrics; without it /metrics is a 404 and that is checked)
//
// Exits 1 on a failure. The 429 checks send a burst of requests: run it against a throwaway stack.
const BASE = process.env.BASE ?? 'http://localhost:8000';
const results = [];
const check = (name, ok, detail = '') => {
    results.push(ok);
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${ok ? '' : ': ' + detail}`);
};
const get = (path, init = {}) => fetch(BASE + path, { redirect: 'manual', ...init });
const type = (r) => (r.headers.get('content-type') ?? '').split(';')[0].trim();

// --- operations
{
    // behind the demo's nginx /healthz is a liveness answer of the web container ("pong", text/plain); the app's own JSON {status} is the fallback of a bare php -S
    const r = await get('/healthz');
    const body = await r.text();
    check('/healthz 200, non-empty, never cached', r.status === 200 && body.trim() !== '' && /no-store|no-cache/.test(r.headers.get('cache-control') ?? ''), `${r.status} ${type(r)} ${body.slice(0, 40)}`);
    check('/healthz is pong (text/plain) or JSON with a status', (type(r) === 'text/plain' && body.trim() === 'pong') || (type(r) === 'application/json' && JSON.parse(body).status !== undefined), `${type(r)} ${body.slice(0, 40)}`);
}
{
    const r = await get('/readyz');
    const j = await r.json().catch(() => null);
    check('/readyz 200 application/json with checks', r.status === 200 && type(r) === 'application/json' && typeof j === 'object' && j !== null, `${r.status} ${JSON.stringify(j)}`);
}
{
    const r = await get('/metrics');
    const text = await r.text();
    if (r.status === 404) {
        check('/metrics off: 404 text/plain', type(r) === 'text/plain', type(r));
    } else {
        check('/metrics 200 text/plain 0.0.4', r.status === 200 && type(r) === 'text/plain' && /version=0\.0\.4/.test(r.headers.get('content-type') ?? ''), `${r.status} ${r.headers.get('content-type')}`);
        const lines = text.split('\n').filter((l) => l !== '');
        const sample = /^[a-zA-Z_:][a-zA-Z0-9_:]*(\{([a-zA-Z_][a-zA-Z0-9_]*="([^"\\]|\\.)*"(,|(?=\})))*\})? [-+0-9.eE]+(NaN|Inf)?( [0-9]+)?$/;
        const bad = lines.filter((l) => !l.startsWith('#') && !sample.test(l));
        check('/metrics parses as Prometheus text', lines.length > 0 && bad.length === 0, bad.slice(0, 2).join(' | '));
        check('/metrics has TYPE lines and an up gauge', /^# TYPE /m.test(text) && /^\w*up\w* [01]$/m.test(text), text.slice(0, 120));
    }
}

// --- the page: security headers
{
    const r = await get('/');
    const csp = r.headers.get('content-security-policy') ?? '';
    const scriptSrc = (csp.match(/script-src[^;]*/) ?? [''])[0];
    const styleSrc = (csp.match(/style-src[^;]*/) ?? [''])[0];
    check('/ 200 text/html', r.status === 200 && type(r) === 'text/html', `${r.status} ${type(r)}`);
    check('CSP present, script-src with a nonce, no unsafe-inline', csp !== '' && /'nonce-[A-Za-z0-9+/=_-]+'/.test(scriptSrc) && !/unsafe-inline/.test(csp), csp);
    check('CSP style-src without unsafe-inline', styleSrc !== '' && !/unsafe-inline/.test(styleSrc), styleSrc);
    check('CSP default-src/frame-ancestors restrict', /default-src[^;]*'self'/.test(csp) && /frame-ancestors[^;]*('none'|'self')/.test(csp), csp);
    check('X-Request-Id is a token', /^[A-Za-z0-9._-]{8,64}$/.test(r.headers.get('x-request-id') ?? ''), String(r.headers.get('x-request-id')));
    check('Server-Timing present', /\w+;dur=[0-9.]+/.test(r.headers.get('server-timing') ?? ''), String(r.headers.get('server-timing')));
    check('X-Content-Type-Options nosniff', r.headers.get('x-content-type-options') === 'nosniff');
    check('Vary mentions X-Fuzzphony-Lang', /x-fuzzphony-lang/i.test(r.headers.get('vary') ?? ''), String(r.headers.get('vary')));
    const kept = await get('/', { headers: { 'X-Request-Id': 'contract-test-1234' } });
    check('a safe incoming X-Request-Id is echoed', kept.headers.get('x-request-id') === 'contract-test-1234', String(kept.headers.get('x-request-id')));
    const evil = await get('/', { headers: { 'X-Request-Id': 'a b<script>' } });
    check('an unsafe incoming X-Request-Id is replaced', evil.headers.get('x-request-id') !== 'a b<script>' && evil.headers.get('x-request-id') !== null);
}

// --- /suggest
{
    const r = await get('/suggest?index=catalog&q=wireless%20mou');
    const j = await r.json().catch(() => null);
    check('/suggest 200 JSON with completions, categories, products', r.status === 200 && type(r) === 'application/json' && Array.isArray(j?.completions) && Array.isArray(j?.categories) && Array.isArray(j?.products), `${r.status} ${JSON.stringify(j)?.slice(0, 120)}`);
    check('/suggest products carry name, note, icon, hue', (j?.products ?? []).length > 0 && j.products.every((x) => ['name', 'note', 'icon', 'hue'].every((k) => k in x)), JSON.stringify(j?.products?.[0]));
    check('/suggest unknown index is 404', (await get('/suggest?index=nope&q=x')).status === 404);
}

// --- the JSON answers of the editors (a POST without a valid CSRF token: the refusal has a shape too)
for (const [path, body] of [['/linkage/places/edit', 'locale=hu&action=reset&_token=bad'], ['/under-the-hood/synonyms', 'body=a%2Cb&_token=bad']]) {
    const r = await get(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body });
    const j = await r.json().catch(() => null);
    check(`POST ${path} (Accept: json) 403 {ok:false,error}`, r.status === 403 && type(r) === 'application/json' && j?.ok === false && typeof j?.error === 'string', `${r.status} ${type(r)} ${JSON.stringify(j)}`);
}
{
    const r = await get('/magic?q=kovacs', { headers: { Accept: 'application/json' } });
    check('/magic answers 200 or 429, never a 5xx', r.status === 200 || r.status === 429, String(r.status));
}

// --- the 429 answers: a burst of /speed/ilike measurements (a few a minute per address) and of /magic searches
{
    let limited = null;
    for (let i = 0; i < 40 && limited === null; i++) {
        const r = await get(`/speed/ilike?q=contract${i}`);
        if (r.status === 429) limited = { r, text: await r.text() };
    }
    check('/speed/ilike burst ends in a 429 fragment', limited !== null, 'no 429 within 40 requests');
    if (limited) {
        check('429 fragment is HTML with Retry-After', type(limited.r) === 'text/html' && /^[0-9]+$/.test(limited.r.headers.get('retry-after') ?? ''), `${type(limited.r)} ${limited.r.headers.get('retry-after')}`);
        check('429 fragment names the wait and is not a full page', /Try again in \d+ s/.test(limited.text) && !/<html/i.test(limited.text), limited.text.slice(0, 120));
    }
    // the rows of the Benchmark page are measurements too and share that limit
    const row = await get('/under-the-hood/benchmark/row/0');
    check('/under-the-hood/benchmark/row shares the limit: 429 with Retry-After', row.status === 429 && /^[0-9]+$/.test(row.headers.get('retry-after') ?? ''), `${row.status} ${row.headers.get('retry-after')}`);
}
{
    let limited = null;
    for (let i = 0; i < 60 && limited === null; i++) {
        const r = await get(`/magic?q=contract${i}`, { headers: { Accept: 'application/json' } });
        if (r.status === 429) limited = { r, j: await r.json().catch(() => null) };
    }
    if (limited) {
        check('/magic 429 JSON {error} with Retry-After', type(limited.r) === 'application/json' && typeof limited.j?.error === 'string' && /^[0-9]+$/.test(limited.r.headers.get('retry-after') ?? ''), JSON.stringify(limited.j));
    } else {
        console.log('skip /magic 429: the limit was not reached in 60 requests');
    }
}

const failed = results.filter((x) => !x).length;
console.log(`${results.length - failed}/${results.length} checks passed`);
process.exit(failed === 0 && results.length > 0 ? 0 : 1);
