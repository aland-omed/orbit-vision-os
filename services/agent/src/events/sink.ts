import { Redis } from "ioredis";
import type { Log } from "../log.js";
import { STREAM_KEY, type AgentEvent } from "./agentEvent.js";

/** Where normalized events go. Production: Redis Stream `orbit:events`. Tests: memory. */
export interface EventSink {
  emit(event: AgentEvent): Promise<void>;
  ping(): Promise<boolean>;
  close(): Promise<void>;
}

export class MemoryEventSink implements EventSink {
  readonly events: AgentEvent[] = [];
  readonly entries: Array<{ event: string }> = [];
  /** performance.now() of each write (tests compare it with the report's arrival). */
  readonly writeOrder: number[] = [];
  async emit(event: AgentEvent): Promise<void> {
    this.writeOrder.push(performance.now());
    this.events.push(event);
    this.entries.push({ event: JSON.stringify(event) });
  }
  async ping(): Promise<boolean> {
    return true;
  }
  async close(): Promise<void> {}
}

/**
 * XADD one entry per event with the single field `event` (docs/PROTOCOLS.md). The stream has no key
 * prefix: Laravel's `streams` connection reads it as is. A failed write is retried a few times;
 * after that the event is logged as lost (an event is a fact about the office, never a reason to
 * stop paid work; the step's lifecycle is reported to Laravel over HTTP, not through the stream).
 */
export class RedisEventSink implements EventSink {
  private readonly redis: Redis;

  constructor(
    url: string,
    private readonly log: Log,
    private readonly stream: string = STREAM_KEY,
  ) {
    this.redis = new Redis(url, {
      lazyConnect: true,
      maxRetriesPerRequest: 2,
      enableOfflineQueue: true,
    });
    this.redis.on("error", (e: Error) => this.log.warn({ error: e.message }, "redis connection error"));
  }

  async emit(event: AgentEvent): Promise<void> {
    const body = JSON.stringify(event);
    for (let attempt = 1; attempt <= 3; attempt++) {
      try {
        await this.redis.xadd(this.stream, "*", "event", body);
        return;
      } catch (e) {
        if (attempt === 3) {
          this.log.error(
            {
              event_id: event.id,
              type: event.type,
              step_id: event.step_id,
              error: (e as Error).message,
            },
            "event lost: stream write failed",
          );
          return;
        }
        await new Promise((r) => setTimeout(r, 200 * attempt));
      }
    }
  }

  async ping(): Promise<boolean> {
    try {
      return (await this.redis.ping()) === "PONG";
    } catch {
      return false;
    }
  }

  async close(): Promise<void> {
    this.redis.disconnect();
  }
}

/**
 * Producer rule (docs/PROTOCOLS.md): step events are sent only after Laravel has accepted the
 * start and stored the session id. The runner holds a session's events until its start answer
 * has been sent, then releases them in order; the consumer retries any that still arrive early.
 */
export class GatedEmitter {
  private open = false;
  private readonly held: AgentEvent[] = [];
  private chain: Promise<void> = Promise.resolve();

  constructor(private readonly sink: EventSink) {}

  emit(event: AgentEvent): void {
    if (!this.open) {
      this.held.push(event);
      return;
    }
    this.chain = this.chain.then(() => this.sink.emit(event)).catch(() => undefined);
  }

  release(): void {
    if (this.open) return;
    this.open = true;
    for (const e of this.held.splice(0)) this.chain = this.chain.then(() => this.sink.emit(e)).catch(() => undefined);
  }

  /** Resolves when every released event has been written (or given up on). */
  async drain(): Promise<void> {
    await this.chain;
  }
}
