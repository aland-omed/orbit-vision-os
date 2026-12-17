import { readdirSync, readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { DirectorCardSchema } from "./directorCard.js";
import { DirectorDeltaSchema, encodeDelta, MAX_DELTA_BYTES, splitText, type DirectorDelta } from "./directorDelta.js";
import { DirectorTurnStartSchema, parseDirectorInterruptKey, parseDirectorStartKey } from "./directorTurn.js";

// Shared Director fixtures (contracts/fixtures/director_*.json). Laravel's DirectorDeltaPayload and
// DirectorCardSchema tests can read the same files; everything under invalid/ must be refused by both.

const root = new URL("../../../../contracts/fixtures/", import.meta.url);
const read = (path: string): unknown => JSON.parse(readFileSync(new URL(path, root), "utf8"));
const files = (prefix: string): string[] => readdirSync(root).filter((f) => f.startsWith(prefix) && f.endsWith(".json"));
const invalid = (dir: string): string[] => readdirSync(new URL(`invalid/${dir}/`, root)).filter((f) => f.endsWith(".json"));

describe("director_delta fixtures", () => {
  it("has one valid fixture per delta type, plus an error without spend and a 4,000-character Sorani text", () => {
    const parsed = files("director_delta").map((f) => DirectorDeltaSchema.parse(read(f)));
    expect(new Set(parsed.map((d) => d.type))).toEqual(new Set(["text", "card", "done", "error"]));
    expect(parsed.some((d) => d.type === "error" && d.result === undefined)).toBe(true);
    const sorani = DirectorDeltaSchema.parse(read("director_delta_text_sorani.json"));
    expect(sorani.type === "text" && Array.from(sorani.text).length).toBe(4000);
  });

  it.each(files("director_delta"))("%s encodes within 32 KB", (f) => {
    const json = encodeDelta(read(f) as DirectorDelta);
    expect(Buffer.byteLength(json)).toBeLessThanOrEqual(MAX_DELTA_BYTES);
  });

  it.each(invalid("director_delta"))("invalid/director_delta/%s is refused", (f) => {
    expect(DirectorDeltaSchema.safeParse(read(`invalid/director_delta/${f}`)).success).toBe(false);
  });

  it("has at least 20 invalid delta fixtures", () => {
    expect(invalid("director_delta").length).toBeGreaterThanOrEqual(20);
  });
});

describe("director_card fixtures (mirror of DirectorCardSchema.php)", () => {
  it("has a valid fixture for every card type", () => {
    const types = files("director_card_").map((f) => DirectorCardSchema.parse(read(f)).type);
    expect([...new Set(types)].sort()).toEqual(["alerts", "approval", "run", "sources", "status", "system"]);
  });

  it.each(invalid("director_card"))("invalid/director_card/%s is refused", (f) => {
    expect(DirectorCardSchema.safeParse(read(`invalid/director_card/${f}`)).success).toBe(false);
  });
});

describe("director_turn_start fixture (built by Laravel's DirectorTurnStartPayload)", () => {
  it("is valid", () => {
    const p = DirectorTurnStartSchema.parse(read("director_turn_start.json"));
    expect(p.limits).toEqual({ max_turns: 12, max_budget_usd: 1.5, deadline_s: 600 });
    expect(p.session_id).toBeNull();
  });

  it.each(invalid("director_turn_start"))("invalid/director_turn_start/%s is refused", (f) => {
    expect(DirectorTurnStartSchema.safeParse(read(`invalid/director_turn_start/${f}`)).success).toBe(false);
  });

  it("parses only the documented idempotency keys", () => {
    const id = "0b6f3c1e-8a4d-4f6e-9c2b-5d7e1f3a9b20";
    expect(parseDirectorStartKey(`director:${id}:start`)).toBe(id);
    expect(parseDirectorStartKey(`director:${id.toUpperCase()}:start`)).toBe(id);
    expect(parseDirectorStartKey(`director:${id}:interrupt`)).toBeNull();
    expect(parseDirectorStartKey(`step:${id}:start:1`)).toBeNull();
    expect(parseDirectorInterruptKey(`director:${id}:interrupt`)).toBe(id);
    expect(parseDirectorInterruptKey(`director:${id}:start`)).toBeNull();
  });
});

describe("splitText", () => {
  it("never splits a code point, keeps every chunk within the text limit and the byte limit, and loses nothing", () => {
    const text = "😀ب".repeat(3000) + "\u0000".repeat(5000);
    const chunks = splitText(text, 4000);
    expect(chunks.join("")).toBe(text);
    for (const c of chunks) {
      expect(Array.from(c).length).toBeLessThanOrEqual(4000);
      const json = encodeDelta({
        id: "6a0d6c5e-2f1b-4c3a-8e9d-0a1b2c3d4e51",
        turn_id: "0b6f3c1e-8a4d-4f6e-9c2b-5d7e1f3a9b20",
        seq: 1,
        type: "text",
        text: c,
      });
      expect(Buffer.byteLength(json)).toBeLessThanOrEqual(MAX_DELTA_BYTES);
    }
  });
});
