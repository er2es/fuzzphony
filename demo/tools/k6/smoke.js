// k6 smoke profile of the demo: a small constant arrival rate over search, suggest, a facet and the relevance page.
//
//   docker run --rm -i -v "$PWD/demo/tools/k6:/k6" -e BASE=http://host.docker.internal:8015 grafana/k6:1.4.2 run --summary-export=/k6/summary.json /k6/smoke.js
//
// The demo limits searches per address (DEMO_RATE_SEARCH_LIMIT, 8 per 10 s): the profile spreads its calls over many requests but a 429 is expected under load. 429s are
// counted separately (rate_limited) and are NOT errors; 5xx and anything else unexpected are. Thresholds: p95 < 500 ms (the 20 000-row stack), errors < 1 %.
import http from 'k6/http';
import { check } from 'k6';
import { Rate } from 'k6/metrics';

http.setResponseCallback(http.expectedStatuses(200, 429)); // a refused request is expected under load
const BASE = __ENV.BASE || 'http://localhost:8000';
const rateLimited = new Rate('rate_limited');
const errors = new Rate('errors');
const words = ['mouse', 'keyboard', 'wireless', 'laptop', 'monitor', 'cable', 'tv', 'phone', 'headset', 'usb'];

export const options = {
    scenarios: {
        steady: { executor: 'constant-arrival-rate', rate: 5, timeUnit: '1s', duration: __ENV.DURATION || '30s', preAllocatedVUs: 5, maxVUs: 20 },
    },
    thresholds: {
        http_req_duration: ['p(95)<500'],
        errors: ['rate<0.01'],
        // the 429 share is reported, not failed: it only guards against the demo refusing nearly everything
        rate_limited: ['rate<0.9'],
    },
};

const urls = (w) => [
    `/?q=${w}`, // search
    `/suggest?index=catalog&q=${w.slice(0, 4)}`, // suggest
    `/?q=${w}&category=Computers`, // a facet
    `/relevance?q=${w}`, // relevance
];

export default function () {
    const w = words[Math.floor(Math.random() * words.length)];
    const list = urls(w);
    const res = http.get(BASE + list[__ITER % list.length], { redirects: 0, tags: { page: list[__ITER % list.length].split('?')[0] } });
    const limited = res.status === 429;
    rateLimited.add(limited);
    const ok = limited || res.status === 200;
    errors.add(!ok);
    check(res, { 'status 200 or 429': () => ok });
}
