#!/usr/bin/env node
/**
 * Loadtest voor de huidige chat-API (wpslc/v1), ALLEEN voor een testomgeving.
 *
 * Simuleert N gelijktijdige bezoekers die de chat openen:
 *  - FAQ ophalen (1x per bezoeker, zoals de widget doet bij openen)
 *  - elke ~20 s een bot-gebeurtenis (answered / unmatched)
 *  - een deel (--live, standaard 20%) verbindt door naar een medewerker,
 *    pollt daarna elke 4 s en stuurt elke ~30 s een bericht (zoals chat.js)
 *
 * Gebruik:
 *   node tests/load/loadtest.mjs --base https://staging.example.test --visitors 100 --duration 120
 *
 * Vereist in de testomgeving: tests/load/wpslc-loadtest-mu.php als mu-plugin
 * (zet rate limiting en e-mail uit). Nooit tegen productie draaien.
 * Geen externe afhankelijkheden; Node 18+.
 */

const args = Object.fromEntries(
  process.argv.slice(2).reduce((acc, a, i, all) => {
    if (a.startsWith('--')) acc.push([a.slice(2), all[i + 1] && !all[i + 1].startsWith('--') ? all[i + 1] : 'true']);
    return acc;
  }, [])
);

const BASE = (args.base || '').replace(/\/$/, '');
const VISITORS = parseInt(args.visitors || '10', 10);
const DURATION = parseInt(args.duration || '60', 10) * 1000;
const LIVE_SHARE = parseFloat(args.live || '0.2');
const RAMP = parseInt(args.ramp || '10', 10) * 1000; // bezoekers verspreid starten
const API = `${BASE}/wp-json/wpslc/v1/`;

if (!BASE) {
  console.error('Gebruik: --base <url van de TESTomgeving> [--visitors 10] [--duration 60] [--live 0.2]');
  process.exit(1);
}
// Alleen testadressen: localhost, *.test, *.localhost, privé- of CGNAT/VPN-IP, of een hostnaam met staging/test/dev.
const host = (() => { try { return new URL(BASE).hostname; } catch { return ''; } })();
const isTest = /^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.)/.test(host) || /\.(test|localhost)$/.test(host) || /staging|test|dev/.test(host);
if (!isTest && args.force !== 'true') {
  console.error('Weigering: dit lijkt de productiesite. Draai loadtests alleen tegen een testomgeving.');
  process.exit(1);
}

const QUESTIONS = [
  'wat kost de verzending', 'hoe lang duurt de levering', 'kan ik retourneren',
  'is de verpakking discreet', 'kan ik met paypal betalen', 'hoe maak ik dit product schoon',
  'welke maat moet ik nemen', 'heeft iemand dit product in het roze', // onbekend → unmatched
];

const stats = {};
let bytesIn = 0;
function rec(name, ms, status) {
  const s = (stats[name] ||= { n: 0, lat: [], status: {} });
  s.n++;
  s.lat.push(ms);
  s.status[status] = (s.status[status] || 0) + 1;
}

async function call(name, path, opts = {}) {
  const t = performance.now();
  let status = 'ERR';
  try {
    const r = await fetch(API + path, {
      method: opts.method || 'GET',
      headers: opts.body ? { 'Content-Type': 'application/json' } : undefined,
      body: opts.body ? JSON.stringify(opts.body) : undefined,
      signal: AbortSignal.timeout(15000),
    });
    status = r.status;
    const buf = await r.arrayBuffer();
    bytesIn += buf.byteLength;
    rec(name, performance.now() - t, status);
    try { return JSON.parse(Buffer.from(buf).toString()); } catch { return null; }
  } catch (e) {
    rec(name, performance.now() - t, e.name === 'TimeoutError' ? 'TIMEOUT' : 'ERR');
    return null;
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const jitter = (ms) => ms * (0.7 + Math.random() * 0.6);

async function visitor(i, stopAt) {
  await sleep(Math.random() * RAMP);
  const faq = await call('GET faq', 'faq');
  const ids = (faq && faq.faqs ? faq.faqs.map((f) => f.id) : [1]);
  const live = i < Math.round(VISITORS * LIVE_SHARE);
  let token = null;
  let lastId = 0;
  let nextBot = Date.now() + jitter(5000);
  let nextMsg = Date.now() + jitter(30000);

  if (live) {
    const h = await call('POST handoff', 'handoff', {
      method: 'POST',
      body: {
        name: `Loadtest ${i}`, email: `loadtest+${i}@example.test`,
        question: QUESTIONS[i % QUESTIONS.length], page: `${BASE}/loadtest/`, website: '',
        transcript: [{ from: 'customer', text: QUESTIONS[i % QUESTIONS.length] }],
      },
    });
    token = h && h.token;
  }

  while (Date.now() < stopAt) {
    if (Date.now() >= nextBot) {
      const q = QUESTIONS[Math.floor(Math.random() * QUESTIONS.length)];
      const unknown = q.includes('womanizer');
      await call('POST event', 'event', {
        method: 'POST',
        body: unknown ? { type: 'unmatched', text: q } : { type: 'answered', faq_id: ids[Math.floor(Math.random() * ids.length)] },
      });
      nextBot = Date.now() + jitter(20000);
    }
    if (token) {
      const p = await call('GET conv (poll)', `conv/${token}?after=${lastId}`);
      if (p && p.messages && p.messages.length) lastId = p.messages[p.messages.length - 1].id;
      if (Date.now() >= nextMsg) {
        await call('POST conv (bericht)', `conv/${token}`, { method: 'POST', body: { text: `testbericht ${Date.now()}` } });
        nextMsg = Date.now() + jitter(30000);
      }
      await sleep(4000); // zelfde interval als chat.js bij open paneel
    } else {
      await sleep(1000);
    }
  }
}

function pct(arr, p) {
  if (!arr.length) return 0;
  const s = [...arr].sort((a, b) => a - b);
  return s[Math.min(s.length - 1, Math.floor((p / 100) * s.length))];
}

const started = Date.now();
const stopAt = started + RAMP + DURATION;
await Promise.all(Array.from({ length: VISITORS }, (_, i) => visitor(i, stopAt)));
const secs = (Date.now() - started) / 1000;

const out = {
  base: BASE, visitors: VISITORS, live_share: LIVE_SHARE, seconds: Math.round(secs),
  requests_per_sec: +(Object.values(stats).reduce((a, s) => a + s.n, 0) / secs).toFixed(2),
  kb_received: Math.round(bytesIn / 1024),
  endpoints: Object.fromEntries(Object.entries(stats).map(([k, s]) => [k, {
    n: s.n, status: s.status,
    p50_ms: Math.round(pct(s.lat, 50)), p95_ms: Math.round(pct(s.lat, 95)), p99_ms: Math.round(pct(s.lat, 99)),
  }])),
};
console.log(JSON.stringify(out, null, 2));
