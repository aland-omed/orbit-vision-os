#!/usr/bin/env node
// p8.perf: sequential latency measurement of the snapshot, events backfill and knowledge search endpoints
// against a local `php artisan serve` pointed at the orbit_perf database.
//
//   PERF_BASE=http://127.0.0.1:8765 PERF_EMAIL=... PERF_PASSWORD=... PERF_CAPABILITY_TOKEN=... \
//     node scripts/perf/measure.mjs <out.json> [samples=300] [warmup=30]
//
// The login user is the seeded perf producer, never the owner. Percentiles use the nearest-rank method.
import { writeFileSync } from 'node:fs';

const [out, samplesArg, warmupArg] = process.argv.slice(2);
const SAMPLES = Number(samplesArg ?? 300);
const WARMUP = Number(warmupArg ?? 30);
const BASE = process.env.PERF_BASE ?? 'http://127.0.0.1:8765';
const { PERF_EMAIL, PERF_PASSWORD, PERF_CAPABILITY_TOKEN } = process.env;
if (!out || !PERF_EMAIL || !PERF_PASSWORD || !PERF_CAPABILITY_TOKEN) {
  console.error('usage: PERF_EMAIL, PERF_PASSWORD, PERF_CAPABILITY_TOKEN env and an output path are required');
  process.exit(2);
}

const jar = new Map();
const remember = (res) => {
  for (const line of res.headers.getSetCookie()) {
    const [pair] = line.split(';');
    const i = pair.indexOf('=');
    jar.set(pair.slice(0, i), pair.slice(i + 1));
  }
};
const cookies = () => [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
const xsrf = () => decodeURIComponent(jar.get('XSRF-TOKEN') ?? '');

async function login() {
  remember(await fetch(`${BASE}/api/v1/auth/csrf`, { headers: { Accept: 'application/json' } }));
  const res = await fetch(`${BASE}/api/v1/auth/login`, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Cookie: cookies(), 'X-XSRF-TOKEN': xsrf(), Origin: BASE, Referer: `${BASE}/` },
    body: JSON.stringify({ email: PERF_EMAIL, password: PERF_PASSWORD }),
  });
  remember(res);
  const body = await res.json();
  if (res.status !== 200 || body?.data?.role !== 'producer') throw new Error(`login failed: ${res.status}`);
}

const pct = (sorted, q) => sorted[Math.min(sorted.length - 1, Math.max(0, Math.ceil(q * sorted.length) - 1))];
const summarize = (ms) => {
  const s = [...ms].sort((a, b) => a - b);
  const r = (x) => Math.round(x * 100) / 100;
  return { n: s.length, p50_ms: r(pct(s, 0.5)), p95_ms: r(pct(s, 0.95)), p99_ms: r(pct(s, 0.99)), max_ms: r(s.at(-1)), mean_ms: r(s.reduce((a, b) => a + b, 0) / s.length) };
};

const sessionHeaders = () => ({ Accept: 'application/json', Cookie: cookies(), 'X-XSRF-TOKEN': xsrf() });
const QUERIES = ['kebab shawarma', 'opening hours', 'menu delivery', 'brand voice erbil', '*', 'ramadan campaign'];

const endpoints = {
  snapshot: () => fetch(`${BASE}/api/v1/office/snapshot`, { headers: sessionHeaders() }),
  events_backfill: (i) => {
    // Cursor sweeps the whole 50,000-event range, 200 rows per page, as a reconnecting client would.
    const after = (i * 997) % 49800;
    return fetch(`${BASE}/api/v1/office/events?after=${after}&limit=200`, { headers: sessionHeaders() });
  },
  knowledge_search: (i) =>
    fetch(`${BASE}/internal/v1/knowledge/search`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${PERF_CAPABILITY_TOKEN}` },
      body: JSON.stringify({ query: QUERIES[i % QUERIES.length], k: 5 }),
    }),
};

await login();
const result = { measured_at: new Date().toISOString(), base: BASE, samples: SAMPLES, warmup: WARMUP, endpoints: {} };
for (const [name, call] of Object.entries(endpoints)) {
  const times = [];
  let bad = 0;
  for (let i = 0; i < WARMUP + SAMPLES; i++) {
    const t0 = performance.now();
    const res = await call(i);
    const text = await res.text();
    const dt = performance.now() - t0;
    if (res.status !== 200) {
      bad++;
      if (bad === 1) console.error(`${name}: HTTP ${res.status} ${text.slice(0, 200)}`);
    }
    if (i >= WARMUP) times.push(dt);
  }
  result.endpoints[name] = { ...summarize(times), non_200: bad };
  console.log(name, JSON.stringify(result.endpoints[name]));
}
writeFileSync(out, JSON.stringify(result, null, 2) + '\n');
