import { appendFileSync, mkdtempSync, readFileSync, statSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { describe, expect, it } from "vitest";
import { FileStartLedger, RETENTION_MS, startKey } from "./startLedger.js";

const dir = () => mkdtempSync(join(tmpdir(), "orbit-ledger-"));
const step = "019a4b2c-7d11-7b4f-8e01-2d3e4f5a6b71";

describe("file start ledger", () => {
  it("keeps tombstones and recorded sessions across a restart and lists the starts that died with the process", () => {
    const path = join(dir(), "var", "starts.jsonl");
    const a = new FileStartLedger(path);
    a.recordTombstone(startKey(step, 1));
    a.recordStarted(startKey(step, 2), "sess-2", "claude-sonnet-5-5");
    a.recordStarted(startKey(step, 3), "sess-3", "claude-sonnet-5-5");
    a.recordFinished(startKey(step, 3));

    const b = new FileStartLedger(path);
    expect(b.get(startKey(step, 1))).toEqual({ state: "tombstone" });
    expect(b.get(startKey(step, 2))).toEqual({ state: "started", session_id: "sess-2", model: "claude-sonnet-5-5", finished: true });
    expect(b.unfinishedAtBoot()).toEqual([startKey(step, 2)]);
    expect(b.get(startKey(step, 4))).toBeUndefined();
    // The state directory is private to the service.
    expect(statSync(join(path, "..")).mode & 0o777).toBe(0o700);
    expect(statSync(path).mode & 0o777).toBe(0o600);
  });

  it("a tombstone is final: a later recordStarted for that start does nothing", () => {
    const path = join(dir(), "starts.jsonl");
    const a = new FileStartLedger(path);
    a.recordTombstone(startKey(step, 1));
    a.recordStarted(startKey(step, 1), "late", "m");
    expect(new FileStartLedger(path).get(startKey(step, 1))).toEqual({ state: "tombstone" });
  });

  it("ignores a torn last line; started records expire, tombstones never do", () => {
    const path = join(dir(), "starts.jsonl");
    const a = new FileStartLedger(path);
    a.recordTombstone(startKey(step, 1));
    a.recordStarted(startKey(step, 2), "sess", "m");
    appendFileSync(path, '{"kind":"tombstone","key":"x');
    expect(new FileStartLedger(path).get(startKey(step, 1))).toEqual({ state: "tombstone" });
    const later = Date.now() + RETENTION_MS + 1000;
    const c = new FileStartLedger(path, later);
    expect(c.get(startKey(step, 1))).toEqual({ state: "tombstone" });
    expect(c.get(startKey(step, 2))).toBeUndefined();
  });

  it("writes the tombstone to disk before returning", () => {
    const path = join(dir(), "starts.jsonl");
    new FileStartLedger(path).recordTombstone(startKey(step, 7));
    expect(readFileSync(path, "utf8")).toContain(`"key":"${step}:7"`);
  });
});
