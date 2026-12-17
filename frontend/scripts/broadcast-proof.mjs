// p0.events live proof: log in as the seeded owner, authorize private-office through Laravel's
// /broadcasting/auth, subscribe on Reverb, and print every office.event received.
// Env: BASE (Laravel), REVERB_KEY (public app key), OWNER_PASSWORD_FILE, EXPECT (count), TIMEOUT_MS.
import { readFileSync } from "node:fs";
import Pusher from "pusher-js";

const base = process.env.BASE ?? "http://127.0.0.1:8000";
const expect = Number(process.env.EXPECT ?? 2);
const jar = new Map();

const remember = (res) => {
  for (const c of res.headers.getSetCookie()) {
    const [pair] = c.split(";");
    const i = pair.indexOf("=");
    jar.set(pair.slice(0, i), pair.slice(i + 1));
  }
};
const cookie = () => [...jar].map(([k, v]) => `${k}=${v}`).join("; ");
const xsrf = () => decodeURIComponent(jar.get("XSRF-TOKEN") ?? "");

remember(await fetch(`${base}/api/v1/auth/csrf`));
const password = readFileSync(process.env.OWNER_PASSWORD_FILE, "utf8").trim();
const login = await fetch(`${base}/api/v1/auth/login`, {
  method: "POST",
  headers: { "content-type": "application/json", accept: "application/json", cookie: cookie(), "x-xsrf-token": xsrf() },
  body: JSON.stringify({ email: "owner@orbit.test", password }),
});
remember(login);
console.log(JSON.stringify({ step: "login", status: login.status }));

const pusher = new Pusher(process.env.REVERB_KEY, {
  wsHost: "127.0.0.1",
  wsPort: 8080,
  forceTLS: false,
  enabledTransports: ["ws"],
  cluster: "",
  channelAuthorization: {
    customHandler: async ({ socketId, channelName }, callback) => {
      const res = await fetch(`${base}/broadcasting/auth`, {
        method: "POST",
        headers: { "content-type": "application/json", accept: "application/json", cookie: cookie(), "x-xsrf-token": xsrf() },
        body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
      });
      console.log(JSON.stringify({ step: "channel_auth", channel: channelName, status: res.status }));
      res.ok ? callback(null, await res.json()) : callback(new Error(`auth ${res.status}`), null);
    },
  },
});

// EXPECT counts events across all subscribed channels (office, and run.<RUN_ID> when set).
const channels = ["private-office", ...(process.env.RUN_ID ? [`private-run.${process.env.RUN_ID}`] : [])];
let received = 0;
let subscribed = 0;
for (const name of channels) {
  const channel = pusher.subscribe(name);
  channel.bind("pusher:subscription_succeeded", () => {
    console.log(JSON.stringify({ step: "subscribed", channel: name }));
    if (++subscribed === channels.length) console.log(JSON.stringify({ step: "ready" }));
  });
  channel.bind("office.event", (e) => {
    received++;
    console.log(JSON.stringify({ step: "received", channel: name, seq: e.seq, type: e.type, source: e.source, actor: e.actor, role_key: e.role_key, summary: e.summary, client_id: e.client_id, run_id: e.run_id, payload: e.payload }));
    if (received >= expect) {
      pusher.disconnect();
      process.exit(0);
    }
  });
}
setTimeout(() => {
  console.log(JSON.stringify({ step: "timeout", received }));
  process.exit(1);
}, Number(process.env.TIMEOUT_MS ?? 30000));
