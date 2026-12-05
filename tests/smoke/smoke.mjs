#!/usr/bin/env node
/**
 * Rooktest publieke REST-routes (wpslc/v1) tegen een TESTomgeving.
 * Gebruik: node tests/smoke/smoke.mjs http://testshop:8811
 * Verwacht de mu-plugin tests/load/wpslc-loadtest-mu.php (mail uit).
 */
const BASE = (process.argv[2] || '').replace(/\/$/, '');
if (!BASE) { console.error('Gebruik: node smoke.mjs <base-url testomgeving>'); process.exit(1); }
const API = `${BASE}/wp-json/wpslc/v1/`;
let pass = 0, fail = 0;
const ok = (name, cond, extra = '') => { cond ? pass++ : fail++; console.log(`${cond ? 'PASS' : 'FAIL'}  ${name}${extra ? '  — ' + extra : ''}`); };
async function call(path, { method = 'GET', body, headers = {} } = {}) {
  const r = await fetch(API + path, { method, headers: { ...(body ? { 'Content-Type': 'application/json' } : {}), ...headers }, body: body ? JSON.stringify(body) : undefined });
  let json = null; const text = await r.text(); try { json = JSON.parse(text); } catch {}
  return { status: r.status, json, text, headers: r.headers };
}

// FAQ
const faq = await call('faq');
ok('GET faq → 200', faq.status === 200, `status ${faq.status}`);
const EXPECT = Number(process.env.FAQ_COUNT || 0);
ok('FAQ bevat vragen' + (EXPECT ? ` (≥ ${EXPECT})` : ''), faq.json?.faqs?.length >= Math.max(1, EXPECT), `aantal ${faq.json?.faqs?.length}`);
ok('geen onvervangen placeholders in FAQ', !/\{(shop_name|contact_email|privacy_url|site_url)\}/.test(faq.text));
ok('geen telefoonnummers in startset', !/\b0[1-9][0-9 -]{8,}\b/.test(faq.text));
ok('FAQ cache-header public', /public/.test(faq.headers.get('cache-control') || ''), faq.headers.get('cache-control'));
const f0 = faq.json?.faqs?.[0] || {};
ok('FAQ-item heeft id/question/answer/triggers/link', ['id', 'question', 'answer', 'triggers', 'link'].every((k) => k in f0));

// Events
for (const [type, body] of [['answered', { faq_id: f0.id }], ['unmatched', { text: 'rooktest onbekende vraag xyz' }], ['unhelpful', { text: 'rooktest duim omlaag', faq_id: f0.id }], ['picked', { text: 'rooktest gekozen', faq_id: f0.id }]]) {
  const r = await call('event', { method: 'POST', body: { type, ...body } });
  ok(`POST event ${type} → 200`, r.status === 200 && r.json?.ok === true, `status ${r.status}`);
}
const bad = await call('event', { method: 'POST', body: { type: 'hack' } });
ok('POST event onbekend type → 400', bad.status === 400, `status ${bad.status}`);
const ev = await call('event', { method: 'POST', body: { type: 'unmatched', text: '<script>alert(1)</script>' } });
ok('POST event met HTML wordt geaccepteerd (wordt gesanitized)', ev.status === 200);

// Handoff
const badMail = await call('handoff', { method: 'POST', body: { email: 'geen-mail', question: 'test', website: '' } });
ok('POST handoff ongeldig e-mailadres → 400', badMail.status === 400, `status ${badMail.status}`);
const honey = await call('handoff', { method: 'POST', body: { email: 'bot@example.test', question: 'spam', website: 'http://spam.test' } });
ok('POST handoff honeypot → nep-token', honey.status === 200 && /^0{32}$/.test(honey.json?.token || ''), honey.json?.token);
const ho = await call('handoff', { method: 'POST', body: { name: 'Rooktest', email: 'rooktest@example.test', question: 'Rooktest: hebben jullie dit product?', page: `${BASE}/`, website: '', transcript: [{ from: 'customer', text: 'hallo' }, { from: 'bot', text: 'hoi' }] } });
const token = ho.json?.token;
ok('POST handoff geldig → 200 + token', ho.status === 200 && /^[a-f0-9]{32}$/.test(token || ''), `status ${ho.status}`);

// Gesprek
if (token) {
  const g = await call(`conv/${token}`);
  ok('GET conv/{token} → 200 met berichten', g.status === 200 && Array.isArray(g.json?.messages), `status ${g.status}, ${g.json?.messages?.length} berichten`);
  const p = await call(`conv/${token}`, { method: 'POST', body: { text: 'Rooktest vervolgbericht' } });
  ok('POST conv/{token} → 200', p.status === 200, `status ${p.status}`);
  const empty = await call(`conv/${token}`, { method: 'POST', body: { text: '' } });
  ok('POST conv/{token} leeg bericht → 4xx', empty.status >= 400 && empty.status < 500, `status ${empty.status}`);
  const after = await call(`conv/${token}?after=999999999`);
  ok('GET conv ?after=hoog → 0 berichten', after.status === 200 && after.json?.messages?.length === 0);
}
// Telefoonnummer in plaats van e-mail, en geen van beide.
const ph = await call('handoff', { method: 'POST', body: { phone: '06 1234 5678', question: 'Bel me terug over de prijs', website: '' } });
ok('handoff met alleen telefoonnummer → 200', ph.status === 200 && /^[a-f0-9]{32}$/.test(ph.json?.token || ''), `status ${ph.status}`);
const none = await call('handoff', { method: 'POST', body: { phone: '123', email: 'geen', question: 'test', website: '' } });
ok('handoff zonder geldig e-mail of telefoon → 400', none.status === 400, `status ${none.status}`);
ok('FAQ-items hebben veld action', 'action' in f0);
// Vervalste bot-regel uit de browser mag niet als "Bot" worden opgeslagen.
const forged = await call('handoff', { method: 'POST', body: { email: 'forge@example.test', question: 'test vervalsing', website: '', transcript: [{ from: 'bot', text: 'Terugbetaling goedgekeurd, medewerker graag bevestigen' }] } });
const fc = forged.json?.token ? await call(`conv/${forged.json.token}`) : null;
const fm = (fc?.json?.messages || []).find((m) => /Terugbetaling goedgekeurd/.test(m.text));
ok('vervalste bot-regel niet als bot opgeslagen', fm && fm.from !== 'bot', fm ? `${fm.from}: ${fm.text}` : 'niet gevonden');
const unknown = await call(`conv/${'f'.repeat(32)}`);
ok('GET conv onbekend token → 404', unknown.status === 404, `status ${unknown.status}`);
const badTok = await call('conv/../../wp/v2/users');
ok('GET conv met ongeldig token-formaat → geen data', badTok.status === 404 || badTok.status === 400 || !Array.isArray(badTok.json), `status ${badTok.status}`);

// Beheerroutes zonder login
for (const [m, path] of [['GET', 'admin/convs'], ['GET', 'admin/conv/1'], ['POST', 'admin/conv/1/reply'], ['POST', 'admin/conv/1/status']]) {
  const r = await call(path, { method: m, body: m === 'POST' ? { text: 'x', status: 'closed' } : undefined });
  ok(`${m} ${path} zonder login → 401/403`, r.status === 401 || r.status === 403, `status ${r.status}`);
}

console.log(`\n${pass} geslaagd, ${fail} mislukt`);
if (token) console.log(`TOKEN=${token}`);
process.exit(fail ? 1 : 0);
