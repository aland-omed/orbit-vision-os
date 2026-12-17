// URL rules for the domain policy (docs/TOOL-PERMISSIONS.md rule 4). A URL is accepted only in
// its canonical form, so what the gate checks is exactly what a fetch would use:
// - the raw string must equal `new URL(raw).href` (no parser normalization hides a host);
// - no backslash, no control or whitespace characters;
// - no percent-encoded `.` or `/` (`%2e`, `%2f`) in the authority;
// - http or https only, ports 80 and 443 only (default ports are elided by `href`), no user info.

export type UrlCheck = { ok: true; url: URL } | { ok: false; why: string };

/** C0 and C1 controls, space, and Unicode spaces and invisible format characters (by code point). */
function hasControlOrSpace(s: string): boolean {
  for (const ch of s) {
    const c = ch.codePointAt(0) ?? 0;
    if (c <= 0x20 || (c >= 0x7f && c <= 0xa0)) return true;
    if (c === 0x1680 || (c >= 0x2000 && c <= 0x200f) || c === 0x2028 || c === 0x2029) return true;
    if (c === 0x202f || c === 0x205f || c === 0x3000 || c === 0xfeff) return true;
  }
  return false;
}

export function canonicalUrl(raw: string): UrlCheck {
  if (raw.includes("\\")) return { ok: false, why: "backslash" };
  if (hasControlOrSpace(raw)) return { ok: false, why: "control or space character" };
  let url: URL;
  try {
    url = new URL(raw);
  } catch {
    return { ok: false, why: "not a URL" };
  }
  // A bare origin (`https://gov.krd`) is canonical apart from the trailing slash the parser adds; accept
  // that one form (the gate rewrites the input to `href`). Any other difference stays refused.
  const bareOrigin = url.pathname === "/" && url.search === "" && url.hash === "" && `${raw}/` === url.href;
  if (url.href !== raw && !bareOrigin) return { ok: false, why: "not in canonical form" };
  if (url.protocol !== "https:" && url.protocol !== "http:") return { ok: false, why: "scheme" };
  if (url.username !== "" || url.password !== "") return { ok: false, why: "user info" };
  if (url.port !== "" && url.port !== "80" && url.port !== "443") return { ok: false, why: "port" };
  // The authority is everything between `//` and the next `/`, `?` or `#`.
  const authority = raw.slice(url.protocol.length + 2).split(/[/?#]/, 1)[0] ?? "";
  if (/%2e|%2f/i.test(authority)) return { ok: false, why: "encoded dot or slash in the authority" };
  return { ok: true, url };
}

/** Host equal to an allowed domain or a subdomain of it at a dot boundary. */
export function hostMatches(url: URL, domains: readonly string[]): boolean {
  const host = url.hostname.toLowerCase();
  if (host.endsWith(".")) return false;
  return domains.some((d) => host === d || host.endsWith(`.${d}`));
}

/** Rule 4 in one call: canonical, http(s) on 80/443, and an allowed host. */
export function hostAllowed(raw: string, domains: readonly string[]): boolean {
  const c = canonicalUrl(raw);
  return c.ok && hostMatches(c.url, domains);
}
