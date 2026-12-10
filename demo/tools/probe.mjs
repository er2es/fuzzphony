// Lists the links and forms of pages (to pick selectors for turbo-scroll.mjs). BASE=http://localhost:8005 PW_CHANNEL=msedge node probe.mjs /path ...
import { chromium } from 'playwright';
const B = process.env.BASE ?? 'http://localhost:8005';
const b = await chromium.launch(process.env.PW_CHANNEL ? { channel: process.env.PW_CHANNEL } : {});
const p = await (await b.newContext({ viewport: { width: 1280, height: 700 } })).newPage();
for (const u of process.argv.slice(2)) {
    await p.goto(B + u);
    const lines = await p.evaluate(() =>
        [...document.querySelectorAll('main a[href], main form')].map((a) => (a.tagName === 'FORM' ? 'FORM ' + a.method + ' ' + a.getAttribute('action') : a.className.slice(0, 14) + ' ' + a.getAttribute('href') + ' | ' + a.textContent.trim().slice(0, 25))),
    );
    console.log(u + '\n' + [...new Set(lines)].slice(0, 60).join('\n'));
}
await b.close();
