import { z } from "zod";

// Director cards (docs/PROTOCOLS.md section 10). Zod twin of
// app/Modules/Director/Domain/DirectorCardSchema.php (JSON Schema 2020-12): no extra keys anywhere,
// bounded strings and lists. Cards are built by Laravel only; the agent service reads them from
// tool results to learn the `card_id` it may name in a `card` delta, and never invents one.
// Fixtures: contracts/fixtures/director_card_*.json, refused ones under invalid/director_card/.

const Uuid = z.string().regex(/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/);
const Key = z.string().regex(/^[a-z][a-z0-9_]{0,63}$/);
const Text = (max: number) => z.string().min(1).max(max);
const Count = z.number().int().nonnegative();
const Timestamp = z
  .string()
  .min(20)
  .max(40)
  .regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/);

export const CARD_TYPES = ["status", "run", "approval", "sources", "alerts", "system"] as const;
export const SYSTEM_CODES = [
  "director_not_connected",
  "agent_unreachable",
  "agent_busy",
  "turn_failed",
  "interrupted",
  "deadline_passed",
  "ai_paused",
  "agency_budget",
  "billing_disabled",
] as const;
/** App\Modules\Approvals\Domain\ApprovalDecision::REASON_CODES */
export const APPROVAL_REASON_CODES = [
  "off_brief",
  "wrong_angle",
  "factually_wrong",
  "weak_evidence",
  "off_brand",
  "wrong_timing",
  "cultural_fit",
  "not_needed",
  "other",
] as const;

const base = <T extends string>(type: T) => ({
  card_id: Uuid,
  type: z.literal(type),
  turn_id: Uuid,
  created_at: Timestamp,
  source: z.strictObject({ tool: Text(64) }),
});

export const StatusCardSchema = z.strictObject({
  ...base("status"),
  roles: z
    .array(
      z.strictObject({
        key: Key,
        name: Text(200),
        department: Text(200),
        state: z.enum(["idle", "queued", "working", "blocked", "failed"]),
        active_steps: Count,
      }),
    )
    .max(20),
  runs_active: Count,
  approvals_waiting: Count,
  ai_paused: z.boolean(),
  last_seq: Count,
});

export const RunCardSchema = z.strictObject({
  ...base("run"),
  action: z.enum(["read", "created", "stopped"]),
  run: z.strictObject({
    id: Uuid,
    client_id: Uuid.nullable(),
    client_name: Text(200).nullable(),
    definition_key: Key,
    status: z.enum(["queued", "running", "blocked", "awaiting_approval", "completed", "cancelled"]),
    outcome: z.enum(["approved", "rejected"]).nullable(),
    created_at: Timestamp.nullable(),
    steps: z
      .array(
        z.strictObject({
          id: Uuid,
          key: Key,
          role_key: Key,
          status: z.enum(["pending", "queued", "running", "blocked", "completed", "failed", "interrupted", "cancelled"]),
          attempt: z.number().int().min(1),
          awaiting_approval_kind: Key.nullable(),
        }),
      )
      .max(50),
  }),
});

export const ApprovalCardSchema = z.strictObject({
  ...base("approval"),
  approval: z.strictObject({
    id: Uuid,
    kind: Key,
    status: z.enum(["pending", "approved", "rejected", "revise_requested", "cancelled"]),
    run_id: Uuid,
    step_id: Uuid,
    step_key: Key,
    role_key: Key,
    client_id: Uuid.nullable(),
    client_name: Text(200).nullable(),
    round: Count,
    summary: Text(500).nullable(),
    created_at: Timestamp.nullable(),
  }),
  actions: z
    .array(z.enum(["approve", "reject", "revise"]))
    .max(3)
    .refine((a) => new Set(a).size === a.length, "actions must be unique"),
  reason_codes: z.array(z.enum(APPROVAL_REASON_CODES)).max(20),
  // Concept approvals only (p2.creative_roles): the concepts and the originality the platform measured; null for other kinds.
  concepts: z
    .strictObject({
      artifact_id: Uuid,
      version: z.number().int().min(1),
      items: z
        .array(
          z.strictObject({
            id: Text(40),
            title: Text(200),
            hook: Text(300).nullable(),
            similarity: z.number().min(-1).max(1).nullable(),
            flagged: z.boolean(),
          }),
        )
        .max(5),
      originality: z.strictObject({
        status: z.enum(["scored", "not_available"]),
        reason: Text(300).nullable(),
        window_days: Count,
        compared_against: Count,
      }),
    })
    .nullable(),
  // Graphic approvals only (p3.studio_ui): the design preview; null for other kinds.
  design: z
    .strictObject({
      artifact_id: Uuid,
      kind: z.enum(["graphic", "carousel"]),
      version: z.number().int().min(1),
      title: Text(200),
      caption: Text(500).nullable(),
      slides: z
        .array(
          z.strictObject({
            artifact_id: Uuid,
            title: Text(200),
            version: z.number().int().min(1),
            template_key: Text(100),
            locales: z.array(z.enum(["ckb", "ar", "en"])).max(3),
            qa: z.strictObject({
              status: z.enum(["pass", "fail", "not_run"]),
              failed: z.array(Key).max(7),
            }),
            sizes: z
              .array(
                z.strictObject({
                  locale: z.enum(["ckb", "ar", "en"]),
                  size: Text(20),
                  asset_id: Uuid,
                  width_px: z.number().int().min(1),
                  height_px: z.number().int().min(1),
                }),
              )
              .max(24),
          }),
        )
        .max(12),
    })
    .nullable(),
});

export const SourcesCardSchema = z.strictObject({
  ...base("sources"),
  refs: z
    .array(
      z.strictObject({
        kind: z.enum(["client_profile", "fact", "source", "run", "step", "approval", "event", "url"]),
        ref: Text(500),
        label: Text(200),
        fetched_at: Timestamp.nullable(),
      }),
    )
    .max(20),
  stub: z.boolean(),
  note: Text(500).nullable(),
});

export const AlertsCardSchema = z.strictObject({
  ...base("alerts"),
  alerts: z
    .array(
      z.strictObject({
        kind: z.literal("blocker"),
        id: Uuid,
        reason_code: Key,
        run_id: Uuid,
        step_id: Uuid,
        role_key: Key,
        client_id: Uuid.nullable(),
        summary: Text(500),
        created_at: Timestamp.nullable(),
      }),
    )
    .max(50),
  note: Text(500).nullable(),
});

export const SystemCardSchema = z.strictObject({
  ...base("system"),
  code: z.enum(SYSTEM_CODES),
  message: Text(500),
  test_mode: z.boolean(),
});

export const DirectorCardSchema = z.discriminatedUnion("type", [
  StatusCardSchema,
  RunCardSchema,
  ApprovalCardSchema,
  SourcesCardSchema,
  AlertsCardSchema,
  SystemCardSchema,
]);

export type DirectorCard = z.infer<typeof DirectorCardSchema>;

/** The card types a Director tool result may carry (`system` cards are Laravel's own). */
export const TOOL_CARD_TYPES: readonly DirectorCard["type"][] = ["status", "run", "approval", "sources", "alerts"];
