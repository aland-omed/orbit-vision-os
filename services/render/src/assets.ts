import { createHash } from "node:crypto";
import sharp, { type Metadata } from "sharp";
import { MAX_ASSET_BYTES, type Asset } from "./contracts.js";

/** What the service holds for a bound asset: the verified bytes and the facts it checked. */
export type LoadedAsset = { key: string; sha256: string; mime: Asset["mime"]; width: number; height: number; bytes: Buffer };

export type AssetLoaderOptions = {
  /** https origins asset URLs may point to. */
  allowedOrigins: readonly string[];
  fetchImpl?: typeof fetch;
  timeoutMs?: number;
};

export class AssetRefused extends Error {}

const FORMAT_MIME: Record<string, Asset["mime"]> = { png: "image/png", jpeg: "image/jpeg", webp: "image/webp" };

/**
 * Fetches each asset from its signed https URL and verifies it before it can reach a template. The checks (any failure
 * refuses the whole render, nothing is bound partially): the URL's origin is on the allowlist; redirects are refused; the
 * response is within the declared byte length and the global cap; the SHA-256 equals the declared one; and the decoded
 * image is a single-frame PNG, JPEG or WebP of exactly the declared type and size. The page itself still has no network:
 * bytes reach it only through the service's own route.
 */
export async function loadAssets(refs: readonly Asset[], o: AssetLoaderOptions): Promise<LoadedAsset[]> {
  if (refs.length === 0) return [];
  if (o.allowedOrigins.length === 0) throw new AssetRefused("assets are not available: no asset origin is configured (RENDER_ASSET_ORIGINS)");
  const doFetch = o.fetchImpl ?? fetch;
  const out: LoadedAsset[] = [];
  for (const ref of refs) {
    const url = new URL(ref.signed_url);
    if (url.protocol !== "https:" || !o.allowedOrigins.includes(url.origin)) {
      throw new AssetRefused(`asset ${ref.key}: ${url.origin} is not an allowed asset origin`);
    }
    let res: Response;
    try {
      res = await doFetch(url, { redirect: "error", headers: { accept: ref.mime }, signal: AbortSignal.timeout(o.timeoutMs ?? 15_000) });
    } catch {
      throw new AssetRefused(`asset ${ref.key}: the signed URL could not be fetched`);
    }
    if (!res.ok) throw new AssetRefused(`asset ${ref.key}: the signed URL answered ${res.status}`);
    const cap = Math.min(ref.byte_length, MAX_ASSET_BYTES);
    const declared = Number(res.headers.get("content-length") ?? "");
    if (Number.isFinite(declared) && declared > cap) throw new AssetRefused(`asset ${ref.key}: the response is larger than the declared ${ref.byte_length} bytes`);
    const bytes = await readCapped(res, cap, ref.key);
    if (bytes.length !== ref.byte_length) throw new AssetRefused(`asset ${ref.key}: ${bytes.length} bytes received, ${ref.byte_length} declared`);
    const sha256 = createHash("sha256").update(bytes).digest("hex");
    if (sha256 !== ref.sha256) throw new AssetRefused(`asset ${ref.key}: the bytes do not match the declared sha256`);
    let meta: Metadata;
    try {
      meta = await sharp(bytes, { limitInputPixels: 40_000_000, failOn: "error" }).metadata();
    } catch {
      throw new AssetRefused(`asset ${ref.key}: the bytes are not a readable image`);
    }
    if (FORMAT_MIME[meta.format ?? ""] !== ref.mime) throw new AssetRefused(`asset ${ref.key}: the image is ${meta.format ?? "unknown"}, ${ref.mime} was declared`);
    if ((meta.pages ?? 1) > 1) throw new AssetRefused(`asset ${ref.key}: animated images are not accepted`);
    if (meta.width !== ref.width || meta.height !== ref.height) throw new AssetRefused(`asset ${ref.key}: the image is ${meta.width}x${meta.height}, ${ref.width}x${ref.height} was declared`);
    out.push({ key: ref.key, sha256, mime: ref.mime, width: ref.width, height: ref.height, bytes });
  }
  return out;
}

async function readCapped(res: Response, cap: number, key: string): Promise<Buffer> {
  const reader = res.body?.getReader();
  if (!reader) throw new AssetRefused(`asset ${key}: the response has no body`);
  const chunks: Buffer[] = [];
  let total = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    total += value.length;
    if (total > cap) {
      await reader.cancel().catch(() => undefined);
      throw new AssetRefused(`asset ${key}: the response is larger than the declared size`);
    }
    chunks.push(Buffer.from(value));
  }
  return Buffer.concat(chunks);
}
