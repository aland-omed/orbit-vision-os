import type { SessionKey, SessionStore, SessionStoreEntry } from "@anthropic-ai/claude-agent-sdk";
import pg from "pg";

// The SDK SessionStore (docs/AGENTS.md, p0.session_store) on `session_transcripts`, through the
// restricted `orbit_sessions` role, which can touch only that table (docs/DECISIONS.md, p0.laravel).
//
// Table (database/migrations/2026_11_02_000400_create_workflow_tables.php):
//   project_key, session_id, subpath ('' for the main transcript), entry_index, entry jsonb,
//   created_at; primary key (project_key, session_id, subpath, entry_index).
//
// Contract (SessionStore in the SDK's sdk.d.ts): entries persist in append-call order; an entry's
// `uuid` is an idempotency key (a retried batch or an import replay adds nothing twice); entries
// without a uuid are appended as they come; `load` returns entries deep-equal to what was appended,
// or null for a key never written. Concurrent appends to one key are serialized with a
// transaction-scoped advisory lock, so `entry_index` has no gaps or collisions.

export type SessionStoreLike = Required<Pick<SessionStore, "append" | "load" | "listSessions" | "delete" | "listSubkeys">>;

const keyOf = (k: SessionKey): [string, string, string] => [k.projectKey, k.sessionId, k.subpath ?? ""];

export class PostgresSessionStore implements SessionStoreLike {
  private readonly pool: pg.Pool;

  constructor(connectionString: string, poolSize = 4) {
    this.pool = new pg.Pool({
      connectionString,
      max: poolSize,
      idleTimeoutMillis: 30_000,
      connectionTimeoutMillis: 5_000,
    });
    // An idle client error must not crash the process; the next query reconnects.
    this.pool.on("error", () => undefined);
  }

  /** Per-key chains: appends to one key persist in call order within this process. */
  private readonly chains = new Map<string, Promise<void>>();

  /** Refuses to run as anything but the restricted role (docs/DECISIONS.md, p0.laravel). */
  async assertRole(expected = "orbit_sessions"): Promise<void> {
    const r = await this.pool.query<{ u: string }>("select current_user as u");
    const actual = r.rows[0]?.u;
    if (actual !== expected) throw new Error(`session store connects as ${actual ?? "nobody"}, not ${expected}; refusing to start`);
  }

  append(key: SessionKey, entries: SessionStoreEntry[]): Promise<void> {
    const k = JSON.stringify(keyOf(key));
    const prev = this.chains.get(k) ?? Promise.resolve();
    const next = prev.catch(() => undefined).then(() => this.appendNow(key, entries));
    this.chains.set(k, next);
    void next
      .finally(() => {
        if (this.chains.get(k) === next) this.chains.delete(k);
      })
      .catch(() => undefined);
    return next;
  }

  private async appendNow(key: SessionKey, entries: SessionStoreEntry[]): Promise<void> {
    if (entries.length === 0) return;
    const [project, session, subpath] = keyOf(key);
    const client = await this.pool.connect();
    try {
      await client.query("begin");
      await client.query("select pg_advisory_xact_lock(hashtextextended($1, 0))", [
        `session_transcripts:${JSON.stringify([project, session, subpath])}`,
      ]);

      const uuids = entries.map((e) => e.uuid).filter((u): u is string => typeof u === "string" && u !== "");
      const seen = new Set<string>();
      if (uuids.length > 0) {
        const existing = await client.query<{ uuid: string }>(
          "select entry->>'uuid' as uuid from session_transcripts where project_key = $1 and session_id = $2 and subpath = $3 and entry->>'uuid' = any($4::text[])",
          [project, session, subpath, uuids],
        );
        for (const r of existing.rows) seen.add(r.uuid);
      }
      const fresh = entries.filter((e) => {
        if (typeof e.uuid !== "string" || e.uuid === "") return true;
        if (seen.has(e.uuid)) return false;
        seen.add(e.uuid);
        return true;
      });
      if (fresh.length > 0) {
        const next = await client.query<{ n: number }>(
          "select coalesce(max(entry_index) + 1, 0)::int as n from session_transcripts where project_key = $1 and session_id = $2 and subpath = $3",
          [project, session, subpath],
        );
        const start = next.rows[0]?.n ?? 0;
        await client.query(
          `insert into session_transcripts (project_key, session_id, subpath, entry_index, entry)
           select $1, $2, $3, $4::int + (t.ord - 1)::int, t.entry
           from unnest($5::jsonb[]) with ordinality as t(entry, ord)`,
          [project, session, subpath, start, fresh.map((e) => JSON.stringify(e))],
        );
      }
      await client.query("commit");
    } catch (e) {
      await client.query("rollback").catch(() => undefined);
      throw e;
    } finally {
      client.release();
    }
  }

  async load(key: SessionKey): Promise<SessionStoreEntry[] | null> {
    const r = await this.pool.query<{ entry: SessionStoreEntry }>(
      "select entry from session_transcripts where project_key = $1 and session_id = $2 and subpath = $3 order by entry_index",
      keyOf(key),
    );
    return r.rows.length === 0 ? null : r.rows.map((row) => row.entry);
  }

  async listSessions(projectKey: string): Promise<Array<{ sessionId: string; mtime: number }>> {
    const r = await this.pool.query<{ session_id: string; mtime: string }>(
      "select session_id, floor(extract(epoch from max(created_at)) * 1000)::bigint as mtime from session_transcripts where project_key = $1 and subpath = '' group by session_id",
      [projectKey],
    );
    return r.rows.map((row) => ({
      sessionId: row.session_id,
      mtime: Number(row.mtime),
    }));
  }

  /** Deleting the main key removes the session with its subagent transcripts; a subpath key only itself. */
  async delete(key: SessionKey): Promise<void> {
    if (key.subpath === undefined) {
      await this.pool.query("delete from session_transcripts where project_key = $1 and session_id = $2", [key.projectKey, key.sessionId]);
    } else {
      await this.pool.query("delete from session_transcripts where project_key = $1 and session_id = $2 and subpath = $3", keyOf(key));
    }
  }

  async listSubkeys(key: { projectKey: string; sessionId: string }): Promise<string[]> {
    const r = await this.pool.query<{ subpath: string }>(
      "select distinct subpath from session_transcripts where project_key = $1 and session_id = $2 and subpath <> '' order by subpath",
      [key.projectKey, key.sessionId],
    );
    return r.rows.map((row) => row.subpath);
  }

  async ping(): Promise<boolean> {
    try {
      await this.pool.query("select 1 from session_transcripts limit 1");
      return true;
    } catch {
      return false;
    }
  }

  async close(): Promise<void> {
    await this.pool.end();
  }
}
