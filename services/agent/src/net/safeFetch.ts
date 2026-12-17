import { lookup as dnsLookup } from "node:dns/promises";
import http from "node:http";
import https from "node:https";
import { isIP, type LookupFunction } from "node:net";
import { isBlockedIp } from "./ip.js";
import { canonicalUrl, hostMatches } from "./url.js";

// The fetch the future `web_fetch` tool must use (docs/TOOL-PERMISSIONS.md rule 4; Laravel's
// `/research/fetch` applies its own policy as well). Every hop:
// 1. the URL is canonical, http(s) on port 80 or 443, and its host is on the allowlist;
// 2. the host is resolved once; if any address is loopback, private, link-local, CGNAT, metadata
//    or otherwise reserved, the fetch is refused;
// 3. the connection is pinned to the checked address (no second DNS lookup can swap it), while TLS
//    still verifies the certificate against the host name;
// 4. redirects are followed by hand, at most 5, each one going through 1 to 3 again.

export type SafeFetchFailure =
  "domain_policy" | "blocked_address" | "dns" | "too_many_redirects" | "bad_redirect" | "network" | "timeout" | "too_large";

export type SafeFetchResult =
  | { ok: true; url: string; status: number; contentType: string | null; body: string; fetchedAt: string; hops: string[] }
  | { ok: false; reason: SafeFetchFailure; url: string; hops: string[] };

export type SafeFetchOptions = {
  allowedDomains: readonly string[];
  maxRedirects?: number;
  timeoutMs?: number;
  maxBytes?: number;
  /** Resolves a host name to all its addresses (default: the system resolver). */
  resolve?: (host: string) => Promise<string[]>;
  /** Address policy (default: isBlockedIp). Tests widen it to reach a local server. */
  isBlocked?: (ip: string) => boolean;
  /** Test only: connect to this port instead of the URL's 80/443. */
  connectPort?: number;
  now?: () => Date;
};

const REDIRECTS = new Set([301, 302, 303, 307, 308]);

const systemResolve = async (host: string): Promise<string[]> =>
  (await dnsLookup(host, { all: true, verbatim: true })).map((a) => a.address);

export async function safeFetch(raw: string, o: SafeFetchOptions): Promise<SafeFetchResult> {
  const hops: string[] = [];
  const maxRedirects = o.maxRedirects ?? 5;
  const blockedIp = o.isBlocked ?? isBlockedIp;
  const resolve = o.resolve ?? systemResolve;
  let current = raw;

  for (let hop = 0; ; hop++) {
    hops.push(current);
    const c = canonicalUrl(current);
    if (!c.ok || !hostMatches(c.url, o.allowedDomains)) return { ok: false, reason: "domain_policy", url: current, hops };
    const host = c.url.hostname.replace(/^\[|\]$/g, "");

    let addresses: string[];
    try {
      addresses = isIP(host) ? [host] : await resolve(host);
    } catch {
      return { ok: false, reason: "dns", url: current, hops };
    }
    if (addresses.length === 0) return { ok: false, reason: "dns", url: current, hops };
    if (addresses.some((a) => blockedIp(a))) return { ok: false, reason: "blocked_address", url: current, hops };
    const pinned = addresses[0] as string;

    const res = await request(c.url, pinned, o);
    if (!res.ok) return { ok: false, reason: res.reason, url: current, hops };

    if (REDIRECTS.has(res.status)) {
      if (hop >= maxRedirects) return { ok: false, reason: "too_many_redirects", url: current, hops };
      if (!res.location) return { ok: false, reason: "bad_redirect", url: current, hops };
      try {
        current = new URL(res.location, c.url).href;
      } catch {
        return { ok: false, reason: "bad_redirect", url: current, hops };
      }
      continue;
    }
    return {
      ok: true,
      url: current,
      status: res.status,
      contentType: res.contentType,
      body: res.body,
      fetchedAt: (o.now ?? (() => new Date()))().toISOString(),
      hops,
    };
  }
}

type RawResponse =
  | { ok: true; status: number; location: string | null; contentType: string | null; body: string }
  | { ok: false; reason: "network" | "timeout" | "too_large" };

function request(url: URL, ip: string, o: SafeFetchOptions): Promise<RawResponse> {
  const family = isIP(ip);
  // Every lookup the socket makes answers with the address that was checked.
  const pinnedLookup: LookupFunction = (_host, options, cb) => {
    if (typeof options === "object" && options.all)
      (cb as (e: null, a: Array<{ address: string; family: number }>) => void)(null, [{ address: ip, family }]);
    else cb(null, ip, family);
  };
  const mod = url.protocol === "https:" ? https : http;
  const maxBytes = o.maxBytes ?? 2 * 1024 * 1024;
  return new Promise((resolve) => {
    const req = mod.request(
      {
        protocol: url.protocol,
        hostname: url.hostname.replace(/^\[|\]$/g, ""),
        port: o.connectPort ?? (url.port || (url.protocol === "https:" ? 443 : 80)),
        path: `${url.pathname}${url.search}`,
        method: "GET",
        headers: { "user-agent": "OrbitVisionResearch/0.1", accept: "text/html,text/plain,application/json;q=0.9,*/*;q=0.1" },
        lookup: pinnedLookup,
        timeout: o.timeoutMs ?? 15_000,
        agent: false,
      },
      (res) => {
        const status = res.statusCode ?? 0;
        if (REDIRECTS.has(status)) {
          res.resume();
          resolve({ ok: true, status, location: res.headers.location ?? null, contentType: null, body: "" });
          return;
        }
        const chunks: Buffer[] = [];
        let size = 0;
        res.on("data", (c: Buffer) => {
          size += c.length;
          if (size > maxBytes) {
            req.destroy();
            resolve({ ok: false, reason: "too_large" });
            return;
          }
          chunks.push(c);
        });
        res.on("end", () =>
          resolve({
            ok: true,
            status,
            location: null,
            contentType: res.headers["content-type"] ?? null,
            body: Buffer.concat(chunks).toString("utf8"),
          }),
        );
        res.on("error", () => resolve({ ok: false, reason: "network" }));
      },
    );
    req.on("timeout", () => {
      req.destroy();
      resolve({ ok: false, reason: "timeout" });
    });
    req.on("error", () => resolve({ ok: false, reason: "network" }));
    req.end();
  });
}
