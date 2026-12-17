import { execFileSync } from "node:child_process";
import { cpSync, mkdtempSync, mkdirSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const SEED = fileURLToPath(new URL("../../../templates-seed", import.meta.url));

export type TempRepo = { path: string; head: string; commit: (files: Record<string, string>) => string; remove: () => void };

/** A throwaway templates repository seeded like `make templates-repo`, for hermetic tests. */
export function tempTemplatesRepo(): TempRepo {
  const path = mkdtempSync(join(tmpdir(), "orbit-templates-"));
  mkdirSync(join(path, "templates"));
  cpSync(SEED, join(path, "templates"), { recursive: true });
  const git = (...args: string[]) => execFileSync("git", ["-C", path, ...args]).toString().trim();
  const commit = (files: Record<string, string>): string => {
    for (const [file, body] of Object.entries(files)) {
      mkdirSync(dirname(join(path, file)), { recursive: true });
      writeFileSync(join(path, file), body);
    }
    git("add", "-A");
    git("-c", "user.name=test", "-c", "user.email=test@orbit.test", "commit", "-q", "--allow-empty", "-m", "test");
    return git("rev-parse", "HEAD");
  };
  git("init", "-q", "-b", "main");
  const head = commit({});
  return { path, head, commit, remove: () => rmSync(path, { recursive: true, force: true }) };
}
