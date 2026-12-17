import { createServer, type Server } from "node:http";
import type { AddressInfo } from "node:net";
import { afterEach, describe, expect, it } from "vitest";
import { isBlockedIp } from "./ip.js";
import { safeFetch } from "./safeFetch.js";
import { canonicalUrl } from "./url.js";

describe("blocked addresses (IPv4 and IPv6)", () => {
  it.each([
    "127.0.0.1",
    "127.8.9.10",
    "10.1.2.3",
    "172.16.0.1",
    "172.31.255.255",
    "192.168.1.1",
    "169.254.169.254",
    "100.64.0.1",
    "100.127.255.255",
    "0.0.0.0",
    "224.0.0.1",
    "255.255.255.255",
    "::1",
    "::",
    "fe80::1",
    "fc00::1",
    "fd00:ec2::254",
    "::ffff:127.0.0.1",
    "::ffff:7f00:1",
    "::ffff:169.254.169.254",
    "64:ff9b::10.0.0.1",
    "ff02::1",
    "not-an-ip",
  ])("refuses %s", (ip) => expect(isBlockedIp(ip)).toBe(true));

  it.each(["93.184.216.34", "1.1.1.1", "172.32.0.1", "100.128.0.1", "2606:4700:4700::1111", "::ffff:93.184.216.34"])("allows %s", (ip) =>
    expect(isBlockedIp(ip)).toBe(false),
  );
});

describe("canonical URLs", () => {
  it("accepts only the canonical form on ports 80 and 443", () => {
    expect(canonicalUrl("https://rudaw.net/a?b=1").ok).toBe(true);
    expect(canonicalUrl("http://rudaw.net/").ok).toBe(true);
    expect(canonicalUrl("https://gov.krd").ok).toBe(true); // bare origin: href only adds the slash
    for (const bad of [
      "https://rudaw.net?x=1",
      "https://rudaw.net#x",
      "https://rudaw.net:443/",
      "https://rudaw.net:8080/",
      "HTTPS://rudaw.net/",
      "https://rudaw.net/\u0000",
      "https://ru\\daw.net/",
      "https://rudaw%2Enet/",
      "https://a%2fb.rudaw.net/",
      "ftp://rudaw.net/",
    ]) {
      expect(canonicalUrl(bad).ok, bad).toBe(false);
    }
  });
});

describe("safeFetch", () => {
  let server: Server | null = null;
  afterEach(async () => {
    await new Promise<void>((r) => (server ? server.close(() => r()) : r()));
    server = null;
  });

  // A local server stands in for the internet. The test resolver maps the allowlisted names to
  // 127.0.0.1 and the test address policy lets only that address through, so every other rule is real.
  async function serve(handler: (path: string, host: string) => { status: number; headers?: Record<string, string>; body?: string }) {
    const seen: Array<{ path: string; host: string }> = [];
    server = createServer((req, res) => {
      const host = req.headers.host ?? "";
      seen.push({ path: req.url ?? "", host });
      const r = handler(req.url ?? "", host);
      res.writeHead(r.status, r.headers ?? {});
      res.end(r.body ?? "");
    });
    await new Promise<void>((r) => server?.listen(0, "127.0.0.1", r));
    const port = (server.address() as AddressInfo).port;
    const opts = {
      allowedDomains: ["rudaw.net", "gov.krd"],
      connectPort: port,
      resolve: async (host: string) =>
        host === "private.rudaw.net" ? ["10.0.0.5"] : host === "mixed.rudaw.net" ? ["127.0.0.1", "192.168.0.9"] : ["127.0.0.1"],
      isBlocked: (ip: string) => ip !== "127.0.0.1" && isBlockedIp(ip),
      now: () => new Date("2026-11-02T10:00:00.000Z"),
    };
    return { seen, opts };
  }

  it("fetches through the pinned, checked address and records the hops", async () => {
    const { seen, opts } = await serve(() => ({ status: 200, headers: { "content-type": "text/html" }, body: "<p>Newroz</p>" }));
    const r = await safeFetch("http://www.rudaw.net/news", opts);
    expect(r).toMatchObject({
      ok: true,
      status: 200,
      body: "<p>Newroz</p>",
      contentType: "text/html",
      fetchedAt: "2026-11-02T10:00:00.000Z",
      hops: ["http://www.rudaw.net/news"],
    });
    // The Host header names the checked host; the socket went to the pinned address.
    expect(seen[0]!.host.startsWith("www.rudaw.net")).toBe(true);
  });

  it("follows redirects by hand, re-checking the domain and the address on every hop", async () => {
    const { opts } = await serve((path) =>
      path === "/a"
        ? { status: 302, headers: { location: "http://gov.krd/b" } }
        : path === "/b"
          ? { status: 301, headers: { location: "/c" } }
          : { status: 200, body: "done" },
    );
    const r = await safeFetch("http://rudaw.net/a", opts);
    expect(r).toMatchObject({ ok: true, body: "done", hops: ["http://rudaw.net/a", "http://gov.krd/b", "http://gov.krd/c"] });
  });

  it("refuses a redirect to a host off the allowlist", async () => {
    const { seen, opts } = await serve(() => ({ status: 302, headers: { location: "http://evil.example/" } }));
    expect(await safeFetch("http://rudaw.net/", opts)).toMatchObject({ ok: false, reason: "domain_policy", url: "http://evil.example/" });
    expect(seen).toHaveLength(1);
  });

  it("refuses a redirect to an IP literal (metadata) and to a non-canonical URL", async () => {
    const { opts } = await serve((path) => ({
      status: 302,
      headers: { location: path === "/1" ? "http://169.254.169.254/latest/meta-data/" : "http://rudaw.net:8080/" },
    }));
    expect(await safeFetch("http://rudaw.net/1", opts)).toMatchObject({ ok: false, reason: "domain_policy" });
    expect(await safeFetch("http://rudaw.net/2", opts)).toMatchObject({ ok: false, reason: "domain_policy" });
  });

  it("stops after 5 redirects", async () => {
    const { seen, opts } = await serve((path) => ({ status: 302, headers: { location: `/r${Number(path.slice(2) || 0) + 1}` } }));
    const r = await safeFetch("http://rudaw.net/r0", opts);
    expect(r).toMatchObject({ ok: false, reason: "too_many_redirects" });
    expect(seen).toHaveLength(6);
  });

  it("refuses a host that resolves to a private address, or to any private address among several", async () => {
    const { seen, opts } = await serve(() => ({ status: 200 }));
    expect(await safeFetch("http://private.rudaw.net/", opts)).toMatchObject({ ok: false, reason: "blocked_address" });
    expect(await safeFetch("http://mixed.rudaw.net/", opts)).toMatchObject({ ok: false, reason: "blocked_address" });
    expect(seen).toHaveLength(0);
  });

  it("with the real address policy, even the allowlisted name is refused when it resolves to loopback", async () => {
    const { opts } = await serve(() => ({ status: 200 }));
    expect(await safeFetch("http://rudaw.net/", { ...opts, isBlocked: isBlockedIp })).toMatchObject({
      ok: false,
      reason: "blocked_address",
    });
  });

  it("bounds the body size", async () => {
    const { opts } = await serve(() => ({ status: 200, body: "x".repeat(5000) }));
    expect(await safeFetch("http://rudaw.net/", { ...opts, maxBytes: 1000 })).toMatchObject({ ok: false, reason: "too_large" });
  });
});
