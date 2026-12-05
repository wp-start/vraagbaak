#!/usr/bin/env node
// Vat de uitvoer van bench-staging.sh samen als Markdown-tabellen.
// Gebruik: node tests/load/summarize.mjs results/<map>
import fs from 'node:fs';
import path from 'node:path';
const dir = process.argv[2];
const read = (f) => { try { return fs.readFileSync(path.join(dir, f), 'utf8'); } catch { return null; } };
const csv = (f) => { const t = read(f); if (!t) return []; const [h, ...rows] = t.trim().split('\n'); const k = h.split(','); return rows.map((r) => Object.fromEntries(r.split(',').map((v, i) => [k[i], v]))); };
const num = (s) => parseFloat(String(s || '').replace(/[^0-9.]/g, '')) || 0;
const mb = (s) => { const m = String(s || '').match(/([\d.]+)\s*([KMG]i?B)/); if (!m) return 0; const v = +m[1]; return m[2].startsWith('G') ? v * 1024 : m[2].startsWith('K') ? v / 1024 : v; };
const stat = (arr) => arr.length ? { avg: arr.reduce((a, b) => a + b, 0) / arr.length, max: Math.max(...arr) } : { avg: 0, max: 0 };
const levels = fs.readdirSync(dir).map((f) => f.match(/^loadtest-(\d+)\.json$/)).filter(Boolean).map((m) => +m[1]).sort((a, b) => a - b);
const idle = csv('idle.csv');
const idleCpu = stat(idle.map((r) => 100 - num(r.host_cpu_idle))).avg;
console.log(`Host-CPU in rust: ${idleCpu.toFixed(1)}%, beschikbaar geheugen in rust: ${Math.round(stat(idle.map((r) => num(r.host_mem_avail_mb))).avg)} MB\n`);
console.log('| Bezoekers | Verzoeken/s | Fouten | p50 / p95 / p99 (ms, alle endpoints) | Host-CPU gem/max | WordPress-container CPU gem/max | WP RAM max | DB CPU gem/max | DB RAM max | DB-queries/s | Host RAM beschikbaar min | DB-groei | Data naar bezoekers |');
console.log('|---|---|---|---|---|---|---|---|---|---|---|---|---|');
for (const n of levels) {
  const lt = JSON.parse(read(`loadtest-${n}.json`));
  const s = csv(`samples-${n}.csv`);
  const g = JSON.parse(read(`growth-${n}.json`) || '{}');
  const eps = Object.values(lt.endpoints);
  const total = eps.reduce((a, e) => a + e.n, 0);
  const errors = eps.reduce((a, e) => a + Object.entries(e.status).filter(([k]) => !/^2/.test(k)).reduce((x, [, v]) => x + v, 0), 0);
  const p = (k) => Math.max(...eps.map((e) => e[k]));
  const p50w = Math.round(eps.reduce((a, e) => a + e.p50_ms * e.n, 0) / total);
  const qs = []; for (let i = 1; i < s.length; i++) { const d = num(s[i].db_questions) - num(s[i - 1].db_questions); const dt = num(s[i].t) - num(s[i - 1].t); if (dt > 0 && d >= 0) qs.push(d / dt); }
  const hc = stat(s.map((r) => 100 - num(r.host_cpu_idle))), wc = stat(s.map((r) => num(r.shop_a_cpu))), dc = stat(s.map((r) => num(r.db_cpu)));
  console.log(`| ${n} | ${lt.requests_per_sec} | ${errors} van ${total} (${(100 * errors / total).toFixed(1)}%) | ${p50w} / ${p('p95_ms')} / ${p('p99_ms')} | ${hc.avg.toFixed(0)}% / ${hc.max.toFixed(0)}% | ${wc.avg.toFixed(0)}% / ${wc.max.toFixed(0)}% | ${Math.round(Math.max(...s.map((r) => mb(r.shop_a_mem))))} MB | ${dc.avg.toFixed(0)}% / ${dc.max.toFixed(0)}% | ${Math.round(Math.max(...s.map((r) => mb(r.db_mem))))} MB | ${stat(qs).avg.toFixed(0)} | ${Math.min(...s.map((r) => num(r.host_mem_avail_mb)))} MB | ${g.db_dir_growth_kb ?? '?'} KB | ${(lt.kb_received / 1024).toFixed(1)} MB |`);
}
console.log('\nPer endpoint:');
for (const n of levels) {
  const lt = JSON.parse(read(`loadtest-${n}.json`));
  console.log(`\n**${n} bezoekers** (${lt.seconds} s)\n\n| Endpoint | Aantal | Status | p50 | p95 | p99 |\n|---|---|---|---|---|---|`);
  for (const [k, e] of Object.entries(lt.endpoints)) console.log(`| ${k} | ${e.n} | ${Object.entries(e.status).map(([s, c]) => `${s}: ${c}`).join(', ')} | ${e.p50_ms} | ${e.p95_ms} | ${e.p99_ms} |`);
}
const guard = read('guard.txt'); if (guard) console.log(`\n**Bewaking:** ${guard.trim()}`);
