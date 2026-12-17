import { useState, type FormEvent } from "react";
import {
    buildEvalDataset,
    fetchEvalCompare,
    fetchEvalDataset,
    fetchEvalRuns,
    fetchReliability,
    startEvalRun,
    type EvalRun,
} from "../api/intelligence";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { EmptyState } from "../ui/primitives";
import {
    LoadError,
    Loading,
    PageFrame,
    ReadOnlyNote,
    Section,
    buttonClass,
    fieldClass,
    primaryClass,
    useAction,
    useLoad,
} from "../ui/intel";

/** Evals (p7.evals): the dataset, runs labelled with their executor, prompt version comparison and reliability. */
export function EvalsPage() {
    const { t } = useI18n();
    return (
        <PageFrame
            testId="module-evals"
            title={t("page.evals")}
            about={t("page.evals.about")}
            permission="control-ai"
        >
            <EvalsBody />
        </PageFrame>
    );
}

function EvalsBody() {
    const { t, formatUsd, formatNumber } = useI18n();
    const { can } = useAuth();
    const writable = can("manage-clients");
    const dataset = useLoad(fetchEvalDataset, "dataset");
    const runs = useLoad(() => fetchEvalRuns(), "runs");
    const reliability = useLoad(fetchReliability, "reliability");
    const [role, setRole] = useState("");
    const [compareRole, setCompareRole] = useState<string | null>(null);
    const compare = useLoad(
        compareRole ? () => fetchEvalCompare(compareRole) : null,
        `c:${compareRole ?? ""}`,
    );
    const build = useAction();
    const start = useAction();
    const [note, setNote] = useState<string | null>(null);

    const onBuild = async () => {
        if (await build.run((key) => buildEvalDataset(key))) dataset.reload();
    };
    const onStart = async (e: FormEvent) => {
        e.preventDefault();
        const r = await start.run((key) => startEvalRun(role.trim(), key));
        if (r) {
            setNote(
                r.created ? t("evals.runs.created") : t("evals.runs.existing"),
            );
            setCompareRole(role.trim());
            runs.reload();
        }
    };

    return (
        <>
            {!writable && <ReadOnlyNote />}
            <p
                className="max-w-[70ch] rounded-card border border-line bg-surface p-3 text-12 text-ink-2"
                data-testid="executor-note"
            >
                {t("evals.executor.note")}
            </p>

            <Section title={t("evals.dataset.title")} testId="eval-dataset">
                {dataset.error ? (
                    <LoadError message={dataset.error} />
                ) : !dataset.data ? (
                    <Loading />
                ) : dataset.data.counts.length === 0 ? (
                    <div data-testid="dataset-empty">
                        <EmptyState
                            icon="outputs"
                            title={t("evals.dataset.empty.title")}
                        >
                            {t("evals.dataset.empty.body")}
                        </EmptyState>
                    </div>
                ) : (
                    <ul className="flex flex-col gap-1 text-13 text-ink-1">
                        {dataset.data.counts.map((c) => (
                            <li
                                key={`${c.role_key}:${c.label}:${c.held_out}`}
                                data-testid="dataset-row"
                            >
                                {t("evals.dataset.row", {
                                    role: c.role_key,
                                    label: c.label,
                                    kind: c.held_out
                                        ? t("evals.dataset.heldOut")
                                        : t("evals.dataset.training"),
                                })}
                                : {formatNumber(c.cases)}
                            </li>
                        ))}
                    </ul>
                )}
                {writable && (
                    <div>
                        <button
                            type="button"
                            className={buttonClass}
                            disabled={build.busy}
                            onClick={() => void onBuild()}
                        >
                            {build.busy
                                ? t("intel.working")
                                : t("evals.dataset.build")}
                        </button>
                        {build.error && (
                            <p
                                role="alert"
                                className="bidi-plain mt-1 text-12 text-danger"
                            >
                                {t("intel.failed", { message: build.error })}
                            </p>
                        )}
                    </div>
                )}
            </Section>

            <Section title={t("evals.runs.title")} testId="eval-runs">
                {writable && (
                    <form
                        className="flex flex-wrap items-end gap-2"
                        onSubmit={(e) => void onStart(e)}
                    >
                        <label className="flex flex-col gap-1 text-12 text-ink-3">
                            {t("evals.runs.role")}
                            <input
                                required
                                pattern="[a-z][a-z0-9_]{0,63}"
                                className={`${fieldClass} w-56`}
                                value={role}
                                onChange={(e) => setRole(e.target.value)}
                                dir="ltr"
                            />
                        </label>
                        <button
                            type="submit"
                            className={primaryClass}
                            disabled={start.busy}
                        >
                            {start.busy
                                ? t("intel.working")
                                : t("evals.runs.start")}
                        </button>
                    </form>
                )}
                <p
                    className="max-w-[70ch] text-12 text-ink-3"
                    data-testid="agent-unavailable"
                >
                    {t("evals.agentUnavailable")}
                </p>
                {note && (
                    <p role="status" className="text-12 text-ink-1">
                        {note}
                    </p>
                )}
                {start.error && (
                    <p role="alert" className="bidi-plain text-12 text-danger">
                        {t("intel.failed", { message: start.error })}
                    </p>
                )}
                {runs.error ? (
                    <LoadError message={runs.error} />
                ) : !runs.data ? (
                    <Loading />
                ) : runs.data.runs.length === 0 ? (
                    <div data-testid="runs-empty">
                        <EmptyState
                            icon="gauge"
                            title={t("evals.runs.empty.title")}
                        >
                            {t("evals.runs.empty.body")}
                        </EmptyState>
                    </div>
                ) : (
                    <ul className="flex flex-col gap-2">
                        {runs.data.runs.map((r) => (
                            <RunRow
                                key={r.id}
                                run={r}
                                onCompare={() => setCompareRole(r.role_key)}
                                usd={formatUsd(r.cost_usd)}
                            />
                        ))}
                    </ul>
                )}
            </Section>

            {compareRole && (
                <Section
                    title={`${t("evals.compare.title")}: ${compareRole}`}
                    testId="eval-compare"
                >
                    {compare.error ? (
                        <LoadError message={compare.error} />
                    ) : !compare.data ? (
                        <Loading />
                    ) : compare.data.versions.length === 0 ? (
                        <p className="text-13 text-ink-2">
                            {t("evals.compare.empty")}
                        </p>
                    ) : (
                        <ul className="flex flex-col gap-1 text-13 text-ink-1">
                            {compare.data.versions.map((v) => (
                                <li
                                    key={`${v.prompt_version}:${v.executor}`}
                                    data-testid="compare-row"
                                    data-executor={v.executor}
                                >
                                    {t("evals.runs.prompt", {
                                        n: v.prompt_version,
                                    })}{" "}
                                    · {executorLabel(t, v.executor)} ·{" "}
                                    {t("evals.runs.cases", { n: v.cases })}
                                    {v.mean_total !== null &&
                                        ` · ${t("evals.runs.meanTotal", { n: v.mean_total })}`}{" "}
                                    ·{" "}
                                    {t("evals.compare.failureRate", {
                                        n: v.schema_failure_rate,
                                    })}
                                    {!v.comparable && (
                                        <span className="ms-2 text-signal">
                                            {t("evals.compare.notComparable")}
                                        </span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            )}

            <Section
                title={t("evals.reliability.title")}
                testId="eval-reliability"
            >
                {reliability.error ? (
                    <LoadError message={reliability.error} />
                ) : !reliability.data ? (
                    <Loading />
                ) : reliability.data.roles.length === 0 ? (
                    <p className="text-13 text-ink-2">
                        {t("evals.reliability.empty")}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-1 text-13 text-ink-1">
                        {reliability.data.roles.map((r) => (
                            <li key={r.role_key} className="bidi-plain">
                                {t("evals.reliability.row", {
                                    role: r.role_key,
                                    steps: r.steps,
                                    schema: r.schema_failures,
                                    over: r.budget_overruns,
                                    blocks: r.budget_blocks,
                                    denials: r.denials,
                                })}
                            </li>
                        ))}
                    </ul>
                )}
            </Section>
        </>
    );
}

function executorLabel(
    t: ReturnType<typeof useI18n>["t"],
    executor: "fake" | "agent",
) {
    return executor === "fake"
        ? t("evals.executor.fake")
        : t("evals.executor.agent");
}

function RunRow({
    run: r,
    usd,
    onCompare,
}: {
    run: EvalRun;
    usd: string;
    onCompare: () => void;
}) {
    const { t } = useI18n();
    return (
        <li
            className="flex flex-col gap-1 rounded-card border border-line bg-surface p-3"
            data-testid="eval-run"
            data-executor={r.executor}
        >
            <p className="text-14 font-medium text-ink-1">
                <span className="bidi-plain" dir="ltr">
                    {r.role_key}
                </span>{" "}
                · {t("evals.runs.prompt", { n: r.prompt_version })}
            </p>
            <p
                className="text-12 font-medium text-signal"
                data-testid="executor-label"
            >
                {executorLabel(t, r.executor)}
            </p>
            <p className="text-12 text-ink-2">
                {t("evals.runs.cases", { n: r.cases_total })} ·{" "}
                {r.mean_total === null
                    ? ""
                    : `${t("evals.runs.meanTotal", { n: r.mean_total })} · `}
                {t("evals.runs.schemaFailures", { n: r.schema_failures })} ·{" "}
                {t("evals.runs.cost", { usd })} · {r.status}
            </p>
            <div>
                <button
                    type="button"
                    className={buttonClass}
                    onClick={onCompare}
                >
                    {t("evals.compare.title")}
                </button>
            </div>
        </li>
    );
}
