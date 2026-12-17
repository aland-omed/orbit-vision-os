import { useState } from "react";
import {
    fetchCandidates,
    generateCandidates,
    promoteCandidate,
    rejectCandidate,
    type LessonCandidate,
} from "../api/intelligence";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import {
    LoadError,
    Loading,
    PageFrame,
    PerClient,
    ReadOnlyNote,
    Section,
    buttonClass,
    fieldClass,
    primaryClass,
    useAction,
    useLoad,
} from "../ui/intel";

/** Feedback and lessons (p7.lessons): suspected candidates the owner promotes into approved lessons or rejects, each with a confirmation. */
export function LessonsPage() {
    const { t } = useI18n();
    return (
        <PageFrame
            testId="module-lessons"
            title={t("page.lessons")}
            about={t("les.about")}
            permission="control-ai"
        >
            <PerClient>
                {(clientId) => (
                    <LessonsBody key={clientId} clientId={clientId} />
                )}
            </PerClient>
        </PageFrame>
    );
}

function LessonsBody({ clientId }: { clientId: string }) {
    const { t } = useI18n();
    const { can } = useAuth();
    const writable = can("manage-clients");
    const list = useLoad(() => fetchCandidates(clientId), clientId);
    const gen = useAction();
    const [result, setResult] = useState<string | null>(null);
    const generate = async () => {
        const r = await gen.run((key) => generateCandidates(clientId, key));
        if (r) {
            setResult(
                `${t("les.generated", { created: r.created, refreshed: r.refreshed })} ${r.metrics.reason}`,
            );
            list.reload();
        }
    };
    return (
        <>
            {!writable && <ReadOnlyNote />}
            {writable && (
                <div className="flex flex-col gap-2">
                    <div>
                        <button
                            type="button"
                            className={buttonClass}
                            disabled={gen.busy}
                            onClick={() => void generate()}
                        >
                            {gen.busy ? t("intel.working") : t("les.generate")}
                        </button>
                    </div>
                    <p className="max-w-[70ch] text-12 text-ink-3">
                        {t("les.generate.help")}
                    </p>
                    {result && (
                        <p
                            role="status"
                            className="bidi-plain text-12 text-ink-1"
                            data-testid="generate-result"
                        >
                            {result}
                        </p>
                    )}
                    {gen.error && (
                        <p
                            role="alert"
                            className="bidi-plain text-12 text-danger"
                        >
                            {t("intel.failed", { message: gen.error })}
                        </p>
                    )}
                </div>
            )}
            <Section title={t("page.lessons")} testId="lesson-candidates">
                {list.error ? (
                    <LoadError message={list.error} />
                ) : !list.data ? (
                    <Loading />
                ) : list.data.candidates.length === 0 ? (
                    <div data-testid="lessons-empty">
                        <EmptyState icon="outputs" title={t("les.empty.title")}>
                            {t("les.empty.body")}
                        </EmptyState>
                    </div>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {list.data.candidates.map((c) => (
                            <CandidateCard
                                key={c.id}
                                clientId={clientId}
                                c={c}
                                writable={writable}
                                onDecided={list.reload}
                            />
                        ))}
                    </ul>
                )}
            </Section>
        </>
    );
}

function CandidateCard({
    clientId,
    c,
    writable,
    onDecided,
}: {
    clientId: string;
    c: LessonCandidate;
    writable: boolean;
    onDecided: () => void;
}) {
    const { t, formatDateTime, formatNumber } = useI18n();
    const [mode, setMode] = useState<null | "promote" | "reject">(null);
    const [note, setNote] = useState("");
    const [promoted, setPromoted] = useState<string | null>(null);
    const act = useAction();

    const promote = async () => {
        const r = await act.run((key) => promoteCandidate(clientId, c.id, key));
        if (r) {
            setPromoted(r.lesson_id);
            setMode(null);
            onDecided();
        }
    };
    const reject = async () => {
        const r = await act.run((key) =>
            rejectCandidate(clientId, c.id, note.trim(), key),
        );
        if (r) {
            setMode(null);
            onDecided();
        }
    };

    return (
        <li
            className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4"
            data-testid="lesson-candidate"
            data-status={c.status}
        >
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <p className="bidi-plain text-14 font-medium text-ink-1">
                    {c.title}
                </p>
                <span className="text-12 text-ink-3">
                    {t(`les.kind.${c.kind}`)} · {t(`les.origin.${c.origin}`)} ·{" "}
                    {t(`les.status.${c.status}`)} ·{" "}
                    {t("les.confidence", { n: formatNumber(c.confidence, 2) })}
                </span>
            </div>
            <p className="bidi-plain whitespace-pre-wrap text-13 text-ink-2">
                {c.body}
            </p>
            <details>
                <summary className="cursor-pointer text-12 text-ink-2">
                    {t("les.evidence", { n: c.evidence.length })}
                </summary>
                <ul className="mt-1 text-12 text-ink-2">
                    {c.evidence.map((e, i) => (
                        <li key={i} className="bidi-plain" dir="ltr">
                            {e.type}:{e.ref}
                            {e.note ? ` (${e.note})` : ""}
                        </li>
                    ))}
                </ul>
            </details>
            {c.decided_at && (
                <p className="text-12 text-ink-3">
                    {t("les.decidedBy", { at: formatDateTime(c.decided_at) })}
                </p>
            )}
            {(promoted ?? c.lesson_id) && (
                <p role="status" className="text-12 text-ok">
                    {t("les.promoted", {
                        id: (promoted ?? c.lesson_id) as string,
                    })}
                </p>
            )}
            {writable && c.status === "candidate" && mode === null && (
                <div className="flex gap-2">
                    <button
                        type="button"
                        className={primaryClass}
                        onClick={() => setMode("promote")}
                    >
                        {t("les.promote")}
                    </button>
                    <button
                        type="button"
                        className={buttonClass}
                        onClick={() => setMode("reject")}
                    >
                        {t("les.reject")}
                    </button>
                </div>
            )}
            {mode === "promote" && (
                <div
                    role="group"
                    aria-label={t("les.promote")}
                    className="flex flex-col gap-2 rounded-card border border-line-strong bg-raised p-3"
                    data-testid="promote-confirm"
                >
                    <p className="text-13 text-ink-1">
                        {t("les.promote.confirm")}
                    </p>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            className={primaryClass}
                            disabled={act.busy}
                            onClick={() => void promote()}
                        >
                            {act.busy ? t("intel.working") : t("intel.confirm")}
                        </button>
                        <button
                            type="button"
                            className={buttonClass}
                            onClick={() => setMode(null)}
                        >
                            {t("intel.cancel")}
                        </button>
                    </div>
                </div>
            )}
            {mode === "reject" && (
                <div
                    role="group"
                    aria-label={t("les.reject")}
                    className="flex flex-col gap-2 rounded-card border border-line-strong bg-raised p-3"
                    data-testid="reject-confirm"
                >
                    <p className="text-13 text-ink-1">
                        {t("les.reject.confirm")}
                    </p>
                    <label className="flex flex-col gap-1 text-12 text-ink-3">
                        {t("les.reject.note")}
                        <input
                            className={fieldClass}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                        />
                    </label>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            className={primaryClass}
                            disabled={act.busy || note.trim() === ""}
                            onClick={() => void reject()}
                            aria-describedby="reject-hint"
                        >
                            {act.busy ? t("intel.working") : t("intel.confirm")}
                        </button>
                        <button
                            type="button"
                            className={buttonClass}
                            onClick={() => setMode(null)}
                        >
                            {t("intel.cancel")}
                        </button>
                    </div>
                    {note.trim() === "" && (
                        <p id="reject-hint" className="text-12 text-ink-3">
                            {t("les.reject.confirm")}
                        </p>
                    )}
                </div>
            )}
            {act.error && (
                <p role="alert" className="bidi-plain text-12 text-danger">
                    {t("intel.failed", { message: act.error })}
                </p>
            )}
        </li>
    );
}
