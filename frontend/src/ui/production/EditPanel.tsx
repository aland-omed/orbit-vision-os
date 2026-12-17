import { useId, useState, type FormEvent } from "react";
import { useAuth } from "../../auth/auth";
import {
    type AssignmentDetail,
    requestRevision,
    saveWorkspace,
    type Workspace,
} from "../../api/production";
import { useI18n } from "../../i18n/i18n";
import type { MessageKey } from "../../i18n/en";
import {
    buttonCls,
    describeValue,
    ErrorLine,
    fieldCls,
    Fact,
    FootageCard,
    primaryCls,
    Section,
    useAction,
} from "./shared";

const EDITABLE = ["accepted", "in_progress", "blocked"];
const LANGS = [
    { code: "en", dir: "ltr" },
    { code: "ckb", dir: "rtl" },
    { code: "ar", dir: "rtl" },
] as const;

type OutlineRow = { note: string; footage_id: string };
type SeqRow = { footage_id: string; in_s: string; out_s: string; note: string };

const toRows = (w: Workspace) => ({
    outline: (w.outline ?? []).map((o): OutlineRow => ({
        note: o.note,
        footage_id: o.footage_id ?? "",
    })),
    sequence: (w.sequence ?? []).map((s): SeqRow => ({
        footage_id: s.footage_id,
        in_s: String(s.in_ms / 1000),
        out_s: String(s.out_ms / 1000),
        note: s.note ?? "",
    })),
    subtitles: {
        en: w.subtitles?.en ?? "",
        ckb: w.subtitles?.ckb ?? "",
        ar: w.subtitles?.ar ?? "",
    },
    music: w.music_direction ?? "",
});

/** The editor's workspace: source footage, outline, sequence, subtitles per language, music direction, specs and revisions. */
export function EditPanel({
    detail,
    mine,
    onChanged,
}: {
    detail: AssignmentDetail;
    mine: boolean;
    onChanged: () => void;
}) {
    const editor = detail.editor;
    if (editor === null) return null;
    // Remounts with the stored workspace after every save or reload from the server.
    return (
        <WorkspaceForm
            key={JSON.stringify(editor.workspace)}
            detail={detail}
            mine={mine}
            onChanged={onChanged}
        />
    );
}

function WorkspaceForm({
    detail,
    mine,
    onChanged,
}: {
    detail: AssignmentDetail;
    mine: boolean;
    onChanged: () => void;
}) {
    const { t, formatNumber } = useI18n();
    const a = detail.assignment;
    const editor = detail.editor!;
    const initial = toRows(editor.workspace);
    const [outline, setOutline] = useState(initial.outline);
    const [sequence, setSequence] = useState(initial.sequence);
    const [subtitles, setSubtitles] = useState(initial.subtitles);
    const [music, setMusic] = useState(initial.music);
    const [problem, setProblem] = useState<MessageKey | null>(null);
    const save = useAction(onChanged);
    const editable = mine && EDITABLE.includes(a.status);
    const footage = editor.source_footage;
    const id = useId();

    const onSave = async (e: FormEvent) => {
        e.preventDefault();
        if (!editable) return;
        for (const s of sequence) {
            const i = Number(s.in_s);
            const o = Number(s.out_s);
            if (
                !s.footage_id ||
                !Number.isFinite(i) ||
                !Number.isFinite(o) ||
                i < 0 ||
                o <= i
            ) {
                setProblem("prod.edit.error.sequence");
                return;
            }
        }
        if (outline.some((o) => o.note.trim() === "")) {
            setProblem("prod.edit.error.outline");
            return;
        }
        setProblem(null);
        await save.run(() =>
            saveWorkspace(a.id, {
                outline: outline.map((o) => ({
                    note: o.note.trim(),
                    footage_id: o.footage_id || null,
                })),
                sequence: sequence.map((s) => ({
                    footage_id: s.footage_id,
                    in_ms: Math.round(Number(s.in_s) * 1000),
                    out_ms: Math.round(Number(s.out_s) * 1000),
                    ...(s.note.trim() ? { note: s.note.trim() } : {}),
                })),
                subtitles,
                music_direction: music,
            }),
        );
    };

    const brand = editor.brand_assets;
    return (
        <>
            <Section id="source-title" title={t("prod.edit.source")}>
                {footage.length === 0 ? (
                    <p
                        className="text-13 text-ink-2"
                        data-testid="source-empty"
                    >
                        {a.source_assignment_id
                            ? t("prod.edit.source.none")
                            : t("prod.edit.source.noShoot")}
                    </p>
                ) : (
                    <ul
                        className="flex flex-col gap-2"
                        data-testid="source-list"
                    >
                        {footage.map((f) => (
                            <FootageCard
                                key={f.id}
                                footage={f}
                                assignmentId={a.id}
                            />
                        ))}
                    </ul>
                )}
            </Section>

            <form
                onSubmit={(e) => void onSave(e)}
                className="flex flex-col gap-5"
                data-testid="workspace-form"
            >
                <Section id="outline-title" title={t("prod.edit.outline")}>
                    {outline.length === 0 && (
                        <p className="text-13 text-ink-2">
                            {t("prod.edit.outline.empty")}
                        </p>
                    )}
                    {outline.map((row, i) => (
                        <div
                            key={i}
                            className="flex flex-wrap items-end gap-2"
                            data-testid="outline-row"
                        >
                            <label className="flex min-w-48 flex-1 flex-col gap-1 text-12 text-ink-3">
                                {t("prod.edit.outline.note")}
                                <input
                                    type="text"
                                    value={row.note}
                                    maxLength={500}
                                    readOnly={!editable}
                                    dir="auto"
                                    onChange={(e) =>
                                        setOutline((r) =>
                                            r.map((x, j) =>
                                                j === i
                                                    ? {
                                                          ...x,
                                                          note: e.target.value,
                                                      }
                                                    : x,
                                            ),
                                        )
                                    }
                                    className={fieldCls}
                                />
                            </label>
                            <FootageSelect
                                id={`${id}-o${i}`}
                                label={t("prod.edit.footage")}
                                value={row.footage_id}
                                footage={footage}
                                editable={editable}
                                optional
                                onChange={(v) =>
                                    setOutline((r) =>
                                        r.map((x, j) =>
                                            j === i
                                                ? { ...x, footage_id: v }
                                                : x,
                                        ),
                                    )
                                }
                            />
                            {editable && (
                                <button
                                    type="button"
                                    className={buttonCls}
                                    onClick={() =>
                                        setOutline((r) =>
                                            r.filter((_, j) => j !== i),
                                        )
                                    }
                                >
                                    {t("prod.edit.remove")}
                                </button>
                            )}
                        </div>
                    ))}
                    {editable && (
                        <button
                            type="button"
                            className={buttonCls}
                            onClick={() =>
                                setOutline((r) => [
                                    ...r,
                                    { note: "", footage_id: "" },
                                ])
                            }
                            data-testid="outline-add"
                        >
                            {t("prod.edit.outline.add")}
                        </button>
                    )}
                </Section>

                <Section id="sequence-title" title={t("prod.edit.sequence")}>
                    {sequence.length === 0 && (
                        <p
                            className="text-13 text-ink-2"
                            data-testid="sequence-empty"
                        >
                            {t("prod.edit.sequence.empty")}
                        </p>
                    )}
                    {sequence.map((row, i) => (
                        <div
                            key={i}
                            className="flex flex-wrap items-end gap-2"
                            data-testid="sequence-row"
                        >
                            <FootageSelect
                                id={`${id}-s${i}`}
                                label={t("prod.edit.footage")}
                                value={row.footage_id}
                                footage={footage}
                                editable={editable}
                                onChange={(v) =>
                                    setSequence((r) =>
                                        r.map((x, j) =>
                                            j === i
                                                ? { ...x, footage_id: v }
                                                : x,
                                        ),
                                    )
                                }
                            />
                            <label className="flex w-24 flex-col gap-1 text-12 text-ink-3">
                                {t("prod.edit.in")}
                                <input
                                    type="number"
                                    min={0}
                                    step={0.1}
                                    value={row.in_s}
                                    readOnly={!editable}
                                    dir="ltr"
                                    onChange={(e) =>
                                        setSequence((r) =>
                                            r.map((x, j) =>
                                                j === i
                                                    ? {
                                                          ...x,
                                                          in_s: e.target.value,
                                                      }
                                                    : x,
                                            ),
                                        )
                                    }
                                    className={fieldCls}
                                    data-testid="seq-in"
                                />
                            </label>
                            <label className="flex w-24 flex-col gap-1 text-12 text-ink-3">
                                {t("prod.edit.out")}
                                <input
                                    type="number"
                                    min={0}
                                    step={0.1}
                                    value={row.out_s}
                                    readOnly={!editable}
                                    dir="ltr"
                                    onChange={(e) =>
                                        setSequence((r) =>
                                            r.map((x, j) =>
                                                j === i
                                                    ? {
                                                          ...x,
                                                          out_s: e.target.value,
                                                      }
                                                    : x,
                                            ),
                                        )
                                    }
                                    className={fieldCls}
                                    data-testid="seq-out"
                                />
                            </label>
                            {editable && (
                                <button
                                    type="button"
                                    className={buttonCls}
                                    onClick={() =>
                                        setSequence((r) =>
                                            r.filter((_, j) => j !== i),
                                        )
                                    }
                                >
                                    {t("prod.edit.remove")}
                                </button>
                            )}
                        </div>
                    ))}
                    {editable &&
                        (footage.length === 0 ? (
                            <p
                                className="text-12 text-ink-2"
                                data-testid="sequence-why"
                            >
                                {t("prod.edit.sequence.why")}
                            </p>
                        ) : (
                            <button
                                type="button"
                                className={buttonCls}
                                onClick={() =>
                                    setSequence((r) => [
                                        ...r,
                                        {
                                            footage_id: footage[0]!.id,
                                            in_s: "0",
                                            out_s: "1",
                                            note: "",
                                        },
                                    ])
                                }
                                data-testid="sequence-add"
                            >
                                {t("prod.edit.sequence.add")}
                            </button>
                        ))}
                </Section>

                <Section id="subs-title" title={t("prod.edit.subtitles")}>
                    <div className="grid gap-3 lg:grid-cols-3">
                        {LANGS.map((l) => (
                            <label
                                key={l.code}
                                className="flex flex-col gap-1 text-12 text-ink-3"
                            >
                                {t(`prod.lang.${l.code}` as MessageKey)}
                                <textarea
                                    rows={6}
                                    lang={l.code}
                                    dir={l.dir}
                                    value={subtitles[l.code]}
                                    readOnly={!editable}
                                    maxLength={20000}
                                    onChange={(e) =>
                                        setSubtitles((s) => ({
                                            ...s,
                                            [l.code]: e.target.value,
                                        }))
                                    }
                                    className={fieldCls}
                                    data-testid={`subs-${l.code}`}
                                />
                            </label>
                        ))}
                    </div>
                </Section>

                <Section id="music-title" title={t("prod.edit.music")}>
                    <textarea
                        rows={3}
                        aria-label={t("prod.edit.music")}
                        value={music}
                        readOnly={!editable}
                        maxLength={2000}
                        dir="auto"
                        onChange={(e) => setMusic(e.target.value)}
                        className={fieldCls}
                        data-testid="music"
                    />
                </Section>

                {editable ? (
                    <div className="flex flex-col gap-2">
                        {problem && (
                            <p
                                role="alert"
                                className="text-13 text-danger"
                                data-testid="workspace-problem"
                            >
                                {t(problem)}
                            </p>
                        )}
                        <button
                            type="submit"
                            className={primaryCls}
                            disabled={save.busy}
                            data-testid="workspace-save"
                        >
                            {t("prod.edit.save")}
                        </button>
                        <ErrorLine error={save.error} />
                    </div>
                ) : (
                    <p
                        className="text-12 text-ink-2"
                        data-testid="workspace-why"
                    >
                        {mine
                            ? t("prod.edit.why.state")
                            : t("prod.edit.why.notYours")}
                    </p>
                )}
            </form>

            <Section id="specs-title" title={t("prod.edit.specs")}>
                {editor.output_specs.length === 0 ? (
                    <p className="text-13 text-ink-2" data-testid="specs-empty">
                        {t("prod.edit.specs.empty")}
                    </p>
                ) : (
                    <ul
                        className="flex flex-col gap-1 text-13 text-ink-1"
                        data-testid="specs"
                    >
                        {editor.output_specs.map((s, i) => (
                            <li key={i}>
                                {[
                                    s.kind,
                                    s.format,
                                    s.duration_s
                                        ? t("prod.shots.seconds", {
                                              count: formatNumber(s.duration_s),
                                          })
                                        : null,
                                ]
                                    .filter(Boolean)
                                    .join(" · ")}
                            </li>
                        ))}
                    </ul>
                )}
            </Section>

            <Section id="brand-title" title={t("prod.edit.brand")}>
                {brand === null ? (
                    <p className="text-13 text-ink-2" data-testid="brand-empty">
                        {t("prod.edit.brand.none")}
                    </p>
                ) : (
                    <dl
                        className="grid gap-3 sm:grid-cols-3"
                        data-testid="brand"
                    >
                        {(
                            [
                                ["colors", brand.colors],
                                ["typography", brand.typography],
                                ["tone", brand.tone],
                            ] as const
                        ).map(([k, v]) => (
                            <Fact
                                key={k}
                                label={t(`prod.brand.${k}` as MessageKey)}
                            >
                                {describeValue(v).join("; ") ||
                                    t("prod.brief.unset")}
                            </Fact>
                        ))}
                    </dl>
                )}
            </Section>

            <Revisions detail={detail} mine={mine} onChanged={onChanged} />
        </>
    );
}

function FootageSelect({
    id,
    label,
    value,
    footage,
    editable,
    optional,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    footage: AssignmentDetail["footage"];
    editable: boolean;
    optional?: boolean;
    onChange: (v: string) => void;
}) {
    const { t } = useI18n();
    return (
        <label
            htmlFor={id}
            className="flex min-w-40 flex-col gap-1 text-12 text-ink-3"
        >
            {label}
            <select
                id={id}
                value={value}
                disabled={!editable}
                onChange={(e) => onChange(e.target.value)}
                className={fieldCls}
            >
                {optional && (
                    <option value="">{t("prod.edit.footage.none")}</option>
                )}
                {footage.map((f) => (
                    <option key={f.id} value={f.id}>
                        {f.original_name}
                    </option>
                ))}
            </select>
        </label>
    );
}

function Revisions({
    detail,
    mine,
    onChanged,
}: {
    detail: AssignmentDetail;
    mine: boolean;
    onChanged: () => void;
}) {
    const { t } = useI18n();
    const { can } = useAuth();
    const act = useAction(onChanged);
    const script = detail.brief?.script_artifact_id ?? null;
    const [scene, setScene] = useState("");
    const [message, setMessage] = useState("");
    const send = async (e: FormEvent) => {
        e.preventDefault();
        if (!script || message.trim() === "") return;
        if (
            await act.run(() =>
                requestRevision(
                    detail.assignment.id,
                    script,
                    scene.trim() === "" ? null : scene.trim(),
                    message.trim(),
                ),
            )
        ) {
            setScene("");
            setMessage("");
        }
    };
    return (
        <Section id="rev-title" title={t("prod.rev")}>
            {detail.revision_requests.length === 0 ? (
                <p className="text-13 text-ink-2" data-testid="rev-empty">
                    {t("prod.rev.empty")}
                </p>
            ) : (
                <ul className="flex flex-col gap-2" data-testid="rev-list">
                    {detail.revision_requests.map((r) => (
                        <li
                            key={r.id}
                            className="rounded-control border border-line bg-raised p-3"
                        >
                            <p className="text-12 text-ink-3">
                                {[
                                    r.scene_ref,
                                    t(
                                        `prod.rev.status.${r.status}` as MessageKey,
                                    ),
                                ]
                                    .filter(Boolean)
                                    .join(" · ")}
                            </p>
                            <p
                                className="bidi-plain mt-1 text-13 text-ink-1"
                                dir="auto"
                            >
                                {r.message}
                            </p>
                        </li>
                    ))}
                </ul>
            )}
            {!script ? (
                <p className="text-12 text-ink-2" data-testid="rev-why">
                    {t("prod.rev.why.noScript")}
                </p>
            ) : mine || can("view-office") ? (
                <form
                    onSubmit={(e) => void send(e)}
                    className="flex flex-col gap-2"
                    data-testid="rev-form"
                >
                    <label className="flex flex-col gap-1 text-12 text-ink-3">
                        {t("prod.rev.scene")}
                        <input
                            type="text"
                            value={scene}
                            maxLength={80}
                            onChange={(e) => setScene(e.target.value)}
                            className={fieldCls}
                            dir="auto"
                            data-testid="rev-scene"
                        />
                    </label>
                    <label className="flex flex-col gap-1 text-12 text-ink-3">
                        {t("prod.rev.message")}
                        <textarea
                            rows={3}
                            value={message}
                            maxLength={2000}
                            onChange={(e) => setMessage(e.target.value)}
                            className={fieldCls}
                            dir="auto"
                            data-testid="rev-message"
                        />
                    </label>
                    <button
                        type="submit"
                        className={buttonCls}
                        disabled={act.busy || message.trim() === ""}
                        data-testid="rev-send"
                    >
                        {t("prod.rev.send")}
                    </button>
                    <ErrorLine error={act.error} />
                </form>
            ) : null}
        </Section>
    );
}
