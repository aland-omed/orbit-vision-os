import { execFile } from "node:child_process";
import { homedir } from "node:os";
import { promisify } from "node:util";

const exec = promisify(execFile);

/** Native clients own their credentials. Never read token files or inherit API fallbacks. */
export function nativeEnvironment(base: NodeJS.ProcessEnv = process.env): Record<string, string> {
  const env: Record<string, string> = { HOME: homedir() };
  for (const key of ["PATH", "TMPDIR", "LANG", "TZ"] as const) {
    if (base[key] !== undefined) env[key] = base[key];
  }
  return env;
}

export async function nativeClaudeAuthenticated(configDir: string, executable: string): Promise<boolean> {
  try {
    const result = await exec(executable, ["auth", "status"], {
      env: { ...nativeEnvironment(), CLAUDE_CONFIG_DIR: configDir },
      encoding: "utf8",
      timeout: 5000,
      maxBuffer: 64 * 1024,
    });
    const data: unknown = JSON.parse(result.stdout);
    return (
      typeof data === "object" &&
      data !== null &&
      "loggedIn" in data &&
      data.loggedIn === true &&
      "authMethod" in data &&
      data.authMethod === "claude.ai"
    );
  } catch {
    return false;
  }
}

export async function nativeCodexAuthenticated(executable: string): Promise<boolean> {
  try {
    const result = await exec(executable, ["login", "status"], {
      env: nativeEnvironment(),
      encoding: "utf8",
      timeout: 5000,
      maxBuffer: 64 * 1024,
    });
    return /logged in using chatgpt/i.test(result.stdout + result.stderr);
  } catch {
    return false;
  }
}
