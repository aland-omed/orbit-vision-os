import { z } from "zod";
import { api } from "./http";

// Videographer and editor dashboards (p4.dashboards, docs/API-CONTRACTS.md "Phase 4 dashboards"). Stored rows only.

export const ASSIGNMENT_STATUSES = [
    "assigned",
    "accepted",
    "date_proposed",
    "blocked",
    "in_progress",
    "submitted",
    "done",
    "cancelled",
] as const;
export type AssignmentStatus = (typeof ASSIGNMENT_STATUSES)[number];

const day = z.string().regex(/^\d{4}-\d{2}-\d{2}$/);

const listRow = z.object({
    id: z.string(),
    client_id: z.string(),
    client_name: z.string().nullable(),
    kind: z.enum(["shoot", "edit"]),
    title: z.string(),
    status: z.enum(ASSIGNMENT_STATUSES),
    scheduled_on: day.nullable(),
    due_on: day.nullable(),
    effort_hours: z.number(),
    has_brief: z.boolean(),
});
export type AssignmentRow = z.infer<typeof listRow>;
const listSchema = z.object({ assignments: z.array(listRow) });

export const assignmentSchema = z.object({
    id: z.string(),
    client_id: z.string(),
    work_item_id: z.string().nullable(),
    kind: z.enum(["shoot", "edit"]),
    title: z.string(),
    assignee_user_id: z.string(),
    source_assignment_id: z.string().nullable(),
    brief_artifact_id: z.string().nullable(),
    effort_hours: z.number(),
    scheduled_on: day.nullable(),
    due_on: day.nullable(),
    status: z.enum(ASSIGNMENT_STATUSES),
    proposed_on: day.nullable(),
    blocker_note: z.string().nullable(),
    shot_progress: z.record(z.string(), z.boolean()),
});
export type Assignment = z.infer<typeof assignmentSchema>;

const briefSchema = z
    .object({
        script_artifact_id: z.string().optional(),
        shot_list: z
            .array(
                z
                    .object({
                        id: z.string(),
                        description: z.string(),
                        shot_type: z.string().nullish(),
                        duration_s: z.number().nullish(),
                    })
                    .passthrough(),
            )
            .default([]),
        storyboard: z
            .array(
                z
                    .object({
                        frame: z.union([z.number(), z.string()]),
                        description: z.string(),
                    })
                    .passthrough(),
            )
            .default([]),
        mood_board: z
            .array(z.object({ note: z.string() }).passthrough())
            .default([]),
        lighting_notes: z.string().default(""),
        camera_notes: z.string().default(""),
        location: z.string().default(""),
        props: z.array(z.string()).default([]),
        schedule: z
            .object({
                date: z.string().optional(),
                call_time: z.string().optional(),
                duration_h: z.number().optional(),
            })
            .passthrough()
            .default({}),
        deliverables: z
            .array(
                z
                    .object({
                        kind: z.string(),
                        format: z.string(),
                        duration_s: z.number().nullish(),
                    })
                    .passthrough(),
            )
            .default([]),
        upload_target: z.string().default(""),
    })
    .passthrough();
export type Brief = z.infer<typeof briefSchema>;

const messageSchema = z.object({
    id: z.string(),
    author_user_id: z.string(),
    author_role: z.string(),
    kind: z.string(),
    body: z.string(),
    grounded_on: z.array(z.string()),
    created_at: z.string().nullable(),
});
export type AssignmentMessage = z.infer<typeof messageSchema>;

const videoMeta = z
    .object({
        width: z.number().optional(),
        height: z.number().optional(),
        codec: z.string().optional(),
        fps: z.number().nullish(),
    })
    .passthrough();
export const footageSchema = z.object({
    id: z.string(),
    assignment_id: z.string(),
    original_name: z.string(),
    mime: z.string().nullable(),
    byte_length: z.number().nullable(),
    sha256: z.string().nullable(),
    status: z.string(),
    duration_ms: z.number().nullable(),
    metadata: z
        .object({ tool: z.string().optional(), video: videoMeta.optional() })
        .passthrough(),
    scene_tags: z.array(
        z
            .object({
                label: z.string(),
                start_ms: z.number().nullish(),
                end_ms: z.number().nullish(),
                source: z.string().optional(),
            })
            .passthrough(),
    ),
    has_thumbnail: z.boolean(),
    ingest_error: z.string().nullable(),
});
export type Footage = z.infer<typeof footageSchema>;

const revisionSchema = z.object({
    id: z.string(),
    scene_ref: z.string().nullable(),
    message: z.string(),
    status: z.string(),
    run_id: z.string().nullable(),
});
export type RevisionRequest = z.infer<typeof revisionSchema>;

const workspaceSchema = z
    .object({
        outline: z
            .array(
                z.object({
                    note: z.string(),
                    footage_id: z.string().nullish(),
                }),
            )
            .optional(),
        sequence: z
            .array(
                z.object({
                    footage_id: z.string(),
                    in_ms: z.number(),
                    out_ms: z.number(),
                    note: z.string().nullish(),
                }),
            )
            .optional(),
        subtitles: z
            .object({
                en: z.string().optional(),
                ckb: z.string().optional(),
                ar: z.string().optional(),
            })
            .optional(),
        music_direction: z.string().optional(),
    })
    .passthrough();
export type Workspace = z.infer<typeof workspaceSchema>;

const detailSchema = z.object({
    assignment: assignmentSchema,
    client_name: z.string().nullable(),
    brief: briefSchema.nullable(),
    messages: z.array(messageSchema),
    footage: z.array(footageSchema),
    revision_requests: z.array(revisionSchema),
    editor: z
        .object({
            source_footage: z.array(footageSchema),
            workspace: workspaceSchema,
            brand_assets: z
                .object({
                    brand_kit_id: z.string(),
                    colors: z.unknown(),
                    typography: z.unknown(),
                    logo_asset_ids: z.unknown(),
                    tone: z.unknown(),
                })
                .nullable(),
            output_specs: z.array(
                z
                    .object({
                        kind: z.string(),
                        format: z.string(),
                        duration_s: z.number().nullish(),
                    })
                    .passthrough(),
            ),
        })
        .nullable(),
});
export type AssignmentDetail = z.infer<typeof detailSchema>;

const oneSchema = z.object({ assignment: assignmentSchema });

export const fetchAssignments = () =>
    api("/production/assignments", listSchema).then((r) => r.assignments);
export const fetchAssignment = (id: string) =>
    api(`/production/assignments/${id}`, detailSchema);

const base = (id: string) => `/production/assignments/${id}`;
export const acceptAssignment = (id: string, key?: string) =>
    api(`${base(id)}/accept`, oneSchema, {
        method: "POST",
        body: {},
        ...(key ? { idempotencyKey: key } : {}),
    });
export const proposeDate = (
    id: string,
    proposedOn: string,
    note: string | null,
    key?: string,
) =>
    api(`${base(id)}/propose-date`, oneSchema, {
        method: "POST",
        body: { proposed_on: proposedOn, ...(note ? { note } : {}) },
        ...(key ? { idempotencyKey: key } : {}),
    });
export type MessageKind = "ask" | "blocker" | "note" | "answer";
export const sendMessage = (
    id: string,
    kind: MessageKind,
    body: string,
    groundedOn: string[] = [],
    key?: string,
) =>
    api(`${base(id)}/messages`, oneSchema, {
        method: "POST",
        body: {
            kind,
            body,
            ...(groundedOn.length > 0 ? { grounded_on: groundedOn } : {}),
        },
        ...(key ? { idempotencyKey: key } : {}),
    });
export const confirmDate = (id: string, scheduledOn: string) =>
    api(`${base(id)}/confirm-date`, oneSchema, {
        method: "POST",
        body: { scheduled_on: scheduledOn },
    });
export const markShot = (id: string, shot: string, done: boolean) =>
    api(`${base(id)}/shots/${encodeURIComponent(shot)}`, oneSchema, {
        method: "PUT",
        body: { done },
    });
export const saveWorkspace = (id: string, workspace: Workspace) =>
    api(`${base(id)}/workspace`, oneSchema, { method: "PUT", body: workspace });
export const submitAssignment = (id: string, key?: string) =>
    api(`${base(id)}/submit`, oneSchema, {
        method: "POST",
        body: {},
        ...(key ? { idempotencyKey: key } : {}),
    });

const footageOne = z.object({ footage: footageSchema });
/** Multipart upload; the key makes a repeated upload of the same file return the stored footage. */
export const uploadFootage = (id: string, file: File, key: string) => {
    const form = new FormData();
    form.append("file", file);
    return api(`${base(id)}/footage`, footageOne, {
        method: "POST",
        body: form,
        idempotencyKey: key,
    });
};

export const requestRevision = (
    id: string,
    subjectArtifactId: string,
    sceneRef: string | null,
    message: string,
    key?: string,
) =>
    api(
        `${base(id)}/revision-requests`,
        z.object({ revision_request: revisionSchema }),
        {
            method: "POST",
            body: {
                subject_artifact_id: subjectArtifactId,
                ...(sceneRef ? { scene_ref: sceneRef } : {}),
                message,
            },
            ...(key ? { idempotencyKey: key } : {}),
        },
    );

export const thumbnailUrl = (assignmentId: string, footageId: string) =>
    `/api/v1/production/assignments/${assignmentId}/footage/${footageId}/thumbnail`;

// Producer view (p4.producer, docs/API-CONTRACTS.md "Phase 4 production"): capacity per person for one week.
const capacitySchema = z.object({
    week_start: z.string(),
    people: z.array(
        z.object({
            user_id: z.string(),
            name: z.string(),
            role: z.string(),
            available_hours: z.number(),
            booked_hours: z.number(),
            free_hours: z.number(),
            shoot_days_available: z.number(),
            shoot_days_booked: z.number(),
        }),
    ),
});
export type Capacity = z.infer<typeof capacitySchema>;
export const fetchCapacity = (weekOf: string) =>
    api("/production/capacity", capacitySchema, { query: { week_of: weekOf } });
