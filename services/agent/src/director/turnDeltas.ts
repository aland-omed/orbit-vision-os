import { randomUUID } from "node:crypto";
import { splitText, type DeltaBody, type DirectorDelta } from "../contracts/directorDelta.js";
import type { Log } from "../log.js";
import type { DeltaOutbox } from "./deltaOutbox.js";

// The deltas of one Director turn, in order (docs/PROTOCOLS.md section 10):
//
// - every delta gets a fresh uuid `id` and `seq` exactly one more than the last, assigned when it is
//   produced, so the order on the stream is the order of the session;
// - nothing is written before the turn's start answer has been sent (Laravel marks the turn
//   `running` only then and drops deltas of a turn that is not running); until release() deltas are
//   held in memory, in order;
// - narration arrives as many small SDK text deltas; they are batched (at most TEXT_FLUSH_MS or
//   TEXT_CHUNK code points) and split so that each delta holds at most 4,000 characters and its
//   field at most 32 KB;
// - after the terminal delta (`done` or `error`) nothing more is written.

/** `durableNow`: on disk already; `durable`: resolves true once on disk or taken by Redis, false if neither happens. */
export type Terminal = { durableNow: boolean; durable: Promise<boolean> };

export const TEXT_FLUSH_MS = 120;
export const TEXT_CHUNK = 1_000;

export class TurnDeltas {
  private seq = 0;
  private open = false;
  private ended = false;
  private readonly held: DirectorDelta[] = [];
  private buffer = "";
  private timer: NodeJS.Timeout | null = null;
  /** The last character of the narration so far (used to separate text blocks). */
  private tail = "";

  constructor(
    private readonly outbox: DeltaOutbox,
    readonly stream: string,
    readonly turnId: string,
    private readonly log: Log,
    private readonly flushMs: number = TEXT_FLUSH_MS,
  ) {}

  get lastSeq(): number {
    return this.seq;
  }

  get isEnded(): boolean {
    return this.ended;
  }

  /** Adds narration. Text is the Director's own reply; thinking never comes here (rule 2). */
  text(chunk: string): void {
    if (this.ended || chunk === "") return;
    this.buffer += chunk;
    this.tail = chunk.slice(-1);
    if (Array.from(this.buffer).length >= TEXT_CHUNK) {
      this.flush();
      return;
    }
    if (!this.timer) {
      this.timer = setTimeout(() => this.flush(), this.flushMs);
      this.timer.unref();
    }
  }

  /** Starts a new text block: separated from earlier narration by a blank line. */
  textBlockStart(): void {
    if (this.tail !== "" && !/\s/.test(this.tail)) this.text("\n\n");
  }

  /** A card a tool result returned this turn; only the tool layer calls this. */
  card(cardId: string): void {
    if (this.ended) return;
    this.flush();
    this.push({ type: "card", card_id: cardId });
  }

  /** The terminal delta; flushes pending narration first. Later calls are ignored. */
  end(body: Extract<DeltaBody, { type: "done" } | { type: "error" }>): Terminal {
    if (this.ended) return { durableNow: false, durable: Promise.resolve(false) };
    this.flush();
    const durable = this.pushTerminal(body);
    this.ended = true;
    return durable;
  }

  /** The start answer has been sent: held deltas go out, in order, and later ones at once. */
  release(): void {
    if (this.open) return;
    this.open = true;
    for (const d of this.held.splice(0)) {
      if (d === this.terminal?.delta) this.terminal.durable(this.sendTerminal(d).durable);
      else this.send(d);
    }
  }

  flush(): void {
    if (this.timer) clearTimeout(this.timer);
    this.timer = null;
    if (this.buffer === "") return;
    const text = this.buffer;
    this.buffer = "";
    for (const part of splitText(text, TEXT_CHUNK)) this.push({ type: "text", text: part });
  }

  /** The terminal delta waiting for release(), and the resolver of its durability. */
  private terminal: { delta: DirectorDelta; durable: (p: Promise<boolean>) => void } | null = null;

  /**
   * The terminal delta is durable once it is on disk (fsynced, also while it is still held for the
   * start answer) or once Redis took it. Resolves false if neither ever happens.
   */
  private pushTerminal(body: DeltaBody): Terminal {
    const delta = { id: randomUUID(), turn_id: this.turnId, seq: ++this.seq, ...body } as DirectorDelta;
    if (this.open) return this.sendTerminal(delta);
    this.held.push(delta);
    let onDisk: boolean;
    try {
      onDisk = this.outbox.persistHeld(this.stream, delta);
    } catch (e) {
      this.log.error({ turn_id: this.turnId, error: (e as Error).message }, "terminal director delta refused by its schema");
      return { durableNow: false, durable: Promise.resolve(false) };
    }
    if (onDisk) {
      this.terminal = { delta, durable: () => undefined };
      return { durableNow: true, durable: Promise.resolve(true) };
    }
    return {
      durableNow: false,
      durable: new Promise<boolean>((resolve) => {
        this.terminal = { delta, durable: (p) => void p.then(resolve) };
      }),
    };
  }

  private sendTerminal(d: DirectorDelta): Terminal {
    try {
      const r = this.outbox.enqueueTerminal(this.stream, d);
      return { durableNow: r.onDisk, durable: r.onDisk ? Promise.resolve(true) : r.delivered };
    } catch (e) {
      this.log.error(
        { turn_id: this.turnId, seq: d.seq, type: d.type, error: (e as Error).message },
        "director delta refused by its schema",
      );
      return { durableNow: false, durable: Promise.resolve(false) };
    }
  }

  private push(body: DeltaBody): void {
    const delta = { id: randomUUID(), turn_id: this.turnId, seq: ++this.seq, ...body } as DirectorDelta;
    if (this.open) this.send(delta);
    else this.held.push(delta);
  }

  private send(d: DirectorDelta): void {
    try {
      this.outbox.enqueue(this.stream, d);
    } catch (e) {
      // Cannot happen for deltas built here; logged so a contract drift is visible.
      this.log.error(
        { turn_id: this.turnId, seq: d.seq, type: d.type, error: (e as Error).message },
        "director delta refused by its schema",
      );
    }
  }
}
