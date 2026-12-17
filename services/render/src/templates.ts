import { execFile } from "node:child_process";
import { promisify } from "node:util";

const exec = promisify(execFile);

export class TemplateNotFound extends Error {}

export class TemplateInvalid extends Error {}

export type TemplateFiles = { commit: string; html: string; css: string; schema: unknown };

/**
 * Reads a template at a pinned commit straight from the git object store, so the working tree
 * (which Codex edits) is never what gets rendered. Inputs are validated by the request schema
 * (`^[a-z0-9_]+$`, hex commit) before they reach git.
 */
export async function loadTemplate(repo: string, key: string, version: string): Promise<TemplateFiles> {
  let commit: string;
  try {
    const { stdout } = await exec("git", ["-C", repo, "rev-parse", "--verify", "--quiet", "--end-of-options", `${version}^{commit}`]);
    commit = stdout.trim();
  } catch {
    throw new TemplateNotFound(`template_version ${version} is not a commit in the templates repository`);
  }
  // A full id resolves to itself; anything else (for example a ref named like a hash) is refused.
  if (commit !== version) throw new TemplateNotFound(`template_version ${version} is not a commit id`);

  const show = async (file: string): Promise<string> => {
    try {
      const { stdout } = await exec("git", ["-C", repo, "show", `${commit}:templates/${key}/${file}`], {
        maxBuffer: 4 * 1024 * 1024,
      });
      return stdout;
    } catch {
      throw new TemplateNotFound(`templates/${key}/${file} does not exist at ${commit.slice(0, 12)}`);
    }
  };

  const [html, css, schema] = await Promise.all([show("template.html"), show("template.css"), show("params.schema.json")]);
  let parsed: unknown;
  try {
    parsed = JSON.parse(schema) as unknown;
  } catch {
    throw new TemplateInvalid(`templates/${key}/params.schema.json is not valid JSON at ${commit.slice(0, 12)}`);
  }
  return { commit, html, css, schema: parsed };
}

/** Resolves a full commit id (or HEAD) to a full commit id; refs named like hashes are refused. */
export async function resolveCommit(repo: string, version: string): Promise<string> {
  if (version !== "HEAD" && !/^[0-9a-f]{40}$/.test(version)) throw new TemplateNotFound(`template_version ${version} is not a commit id`);
  try {
    const { stdout } = await exec("git", ["-C", repo, "rev-parse", "--verify", "--quiet", "--end-of-options", `${version}^{commit}`]);
    const commit = stdout.trim();
    if (version !== "HEAD" && commit !== version) throw new Error("not a commit id");
    return commit;
  } catch {
    throw new TemplateNotFound(`template_version ${version} is not a commit in the templates repository`);
  }
}

/** A file at a pinned commit, as bytes, or null when the commit has no such file. */
export async function readBlob(repo: string, commit: string, path: string): Promise<Buffer | null> {
  try {
    const { stdout } = await exec("git", ["-C", repo, "show", `${commit}:${path}`], { encoding: "buffer", maxBuffer: 32 * 1024 * 1024 });
    return stdout;
  } catch {
    return null;
  }
}

/** Template keys that exist at a commit (folders under templates/). */
export async function templateKeys(repo: string, commit: string): Promise<string[]> {
  try {
    const { stdout } = await exec("git", ["-C", repo, "ls-tree", "-d", "--name-only", commit, "templates/"]);
    return stdout
      .split("\n")
      .map((l) => l.trim().replace(/^templates\//, ""))
      .filter((k) => /^[a-z0-9_]+$/.test(k));
  } catch {
    return [];
  }
}
