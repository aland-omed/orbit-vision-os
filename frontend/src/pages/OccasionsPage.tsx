import { useState, type FormEvent } from "react";
import {
    TIERS,
    announceOccasion,
    createOccasion,
    fetchOccasions,
    fetchVerificationTasks,
    verifyOccasion,
    type Occasion,
    type Tier,
} from "../api/intelligence";
import { useAuth } from "../auth/auth";
import { useI18n } from "../i18n/i18n";
import { useClients } from "../state/clients";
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

const MONTHS = Array.from({ length: 12 }, (_, i) => i + 1);

/** Occasions (p7.occasions): the registry with resolved dates, human verification, announcements and the open tasks. */
export function OccasionsPage() {
    const { t } = useI18n();
    return (
        <PageFrame
            testId="module-occasions"
            title={t("page.occasions")}
            about={t("page.occasions.about")}
            permission="control-ai"
        >
            <OccasionsBody />
        </PageFrame>
    );
}

function OccasionsBody() {
    const { t } = useI18n();
    const { can } = useAuth();
    const writable = can("manage-clients");
    const [year, setYear] = useState(new Date().getFullYear());
    const [tier, setTier] = useState<Tier | "">("");
    const list = useLoad(
        () => fetchOccasions(year, tier || undefined),
        `${year}:${tier}`,
    );
    const tasks = useLoad(fetchVerificationTasks, "tasks");
    const refresh = () => {
        list.reload();
        tasks.reload();
    };

    return (
        <>
            {!writable && <ReadOnlyNote />}
            <div className="flex flex-wrap items-end gap-4">
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("intel.year")}
                    <input
                        type="number"
                        min={2020}
                        max={2100}
                        className={`${fieldClass} w-28`}
                        value={year}
                        onChange={(e) =>
                            setYear(Number(e.target.value) || year)
                        }
                    />
                </label>
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("occ.tier")}
                    <select
                        className={`${fieldClass} w-auto`}
                        value={tier}
                        onChange={(e) => setTier(e.target.value as Tier | "")}
                    >
                        <option value="">{t("occ.tier.all")}</option>
                        {TIERS.map((x) => (
                            <option key={x} value={x}>
                                {t(`occ.tier.${x}`)}
                            </option>
                        ))}
                    </select>
                </label>
            </div>

            <Section title={t("page.occasions")} testId="occasion-registry">
                {list.error ? (
                    <LoadError message={list.error} />
                ) : !list.data ? (
                    <Loading />
                ) : list.data.registry_empty ? (
                    <div data-testid="registry-empty">
                        <EmptyState
                            icon="history"
                            title={t("occ.empty.title")}
                        >
                            {t("occ.empty.body")}
                        </EmptyState>
                    </div>
                ) : list.data.occasions.length === 0 ? (
                    <EmptyState icon="history" title={t("occ.filtered.title")}>
                        {t("occ.filtered.body")}
                    </EmptyState>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {list.data.occasions.map((o) => (
                            <OccasionRow
                                key={o.id}
                                occasion={o}
                                year={year}
                                writable={writable}
                                onChanged={refresh}
                            />
                        ))}
                    </ul>
                )}
            </Section>

            <Section title={t("occ.tasks.title")} testId="occasion-tasks">
                {tasks.error ? (
                    <LoadError message={tasks.error} />
                ) : !tasks.data ? (
                    <Loading />
                ) : tasks.data.tasks.length === 0 ? (
                    <p className="text-13 text-ink-2">{t("occ.tasks.empty")}</p>
                ) : (
                    <ul className="flex flex-col gap-1 text-13 text-ink-1">
                        {tasks.data.tasks.map((task) => (
                            <li key={task.id} data-testid="verification-task">
                                <span className="bidi-plain font-medium">
                                    {task.name}
                                </span>{" "}
                                <span className="text-ink-3">
                                    {t("occ.tasks.due", {
                                        year: task.due_year,
                                        opened: task.opened_at.slice(0, 10),
                                    })}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </Section>

            {writable && <AddOccasion year={year} onAdded={refresh} />}
        </>
    );
}

function OccasionRow({
    occasion: o,
    year,
    writable,
    onChanged,
}: {
    occasion: Occasion;
    year: number;
    writable: boolean;
    onChanged: () => void;
}) {
    const { t, formatDateTime } = useI18n();
    const [open, setOpen] = useState<null | "verify" | "announce">(null);
    const [done, setDone] = useState<string | null>(null);
    const d = o.date;
    return (
        <li
            className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4"
            data-testid="occasion-row"
            data-occasion-id={o.id}
        >
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <p className="bidi-plain text-14 font-medium text-ink-1">
                    {o.name}
                </p>
                <span className="text-12 text-ink-3">
                    {t(`occ.tier.${o.tier}`)}
                </span>
            </div>
            <p
                className="text-13 text-ink-1"
                data-testid="occasion-date"
                data-status={d.status}
            >
                <span className="font-medium">{t(`occ.date.${d.status}`)}</span>
                {d.gregorian && <span className="ms-2">{d.gregorian}</span>}
                {d.window && (
                    <span className="ms-2 text-ink-3">
                        {t("occ.window", {
                            from: d.window[0] ?? "",
                            to: d.window[1] ?? "",
                        })}
                    </span>
                )}
            </p>
            {d.announcement && (
                <p className="text-12 text-ink-2">
                    {t("occ.announced", {
                        date: d.announcement.date,
                        source: d.announcement.source_url,
                        by: d.announcement.recorded_by,
                    })}
                </p>
            )}
            <p className="text-12 text-ink-2">
                {t("occ.checked", {
                    date: formatDateTime(o.checked_at),
                    by: o.verified_by,
                })}{" "}
                <a
                    className="text-accent underline"
                    href={o.source_url}
                    target="_blank"
                    rel="noreferrer noopener"
                >
                    {t("intel.source")}
                </a>
            </p>
            {o.needs_reverification && (
                <p
                    className="text-12 font-medium text-signal"
                    data-testid="needs-reverification"
                >
                    {t("occ.needsReverify")}
                </p>
            )}
            {done && (
                <p className="text-12 text-ok" role="status">
                    {done}
                </p>
            )}
            {writable && (
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        className={buttonClass}
                        aria-expanded={open === "verify"}
                        onClick={() =>
                            setOpen(open === "verify" ? null : "verify")
                        }
                    >
                        {t("occ.verify")}
                    </button>
                    {(o.requires_announcement || d.status === "tentative") &&
                        !d.announcement && (
                            <button
                                type="button"
                                className={buttonClass}
                                aria-expanded={open === "announce"}
                                onClick={() =>
                                    setOpen(
                                        open === "announce" ? null : "announce",
                                    )
                                }
                            >
                                {t("occ.announce")}
                            </button>
                        )}
                </div>
            )}
            {open === "verify" && (
                <VerifyForm
                    occasion={o}
                    onDone={() => {
                        setOpen(null);
                        setDone(t("occ.verify.done"));
                        onChanged();
                    }}
                />
            )}
            {open === "announce" && (
                <AnnounceForm
                    occasion={o}
                    year={year}
                    onDone={() => {
                        setOpen(null);
                        setDone(t("occ.announce.done"));
                        onChanged();
                    }}
                />
            )}
        </li>
    );
}

function VerifyForm({
    occasion,
    onDone,
}: {
    occasion: Occasion;
    onDone: () => void;
}) {
    const { t } = useI18n();
    const [source, setSource] = useState(occasion.source_url);
    const [notes, setNotes] = useState("");
    const act = useAction();
    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const r = await act.run((key) =>
            verifyOccasion(
                occasion.id,
                {
                    source_url: source,
                    ...(notes.trim() ? { notes: notes.trim() } : {}),
                },
                key,
            ),
        );
        if (r) onDone();
    };
    return (
        <form
            className="flex flex-col gap-2"
            onSubmit={(e) => void submit(e)}
            data-testid="verify-form"
        >
            <p className="text-12 text-ink-2">{t("occ.verify.help")}</p>
            <label className="flex flex-col gap-1 text-12 text-ink-3">
                {t("occ.verify.source")}
                <input
                    required
                    type="url"
                    className={fieldClass}
                    value={source}
                    onChange={(e) => setSource(e.target.value)}
                    dir="ltr"
                />
            </label>
            <label className="flex flex-col gap-1 text-12 text-ink-3">
                {t("intel.notes")}
                <input
                    className={fieldClass}
                    value={notes}
                    onChange={(e) => setNotes(e.target.value)}
                />
            </label>
            {act.error && (
                <p role="alert" className="bidi-plain text-12 text-danger">
                    {t("intel.failed", { message: act.error })}
                </p>
            )}
            <div>
                <button
                    type="submit"
                    className={primaryClass}
                    disabled={act.busy}
                >
                    {act.busy ? t("intel.working") : t("occ.verify.submit")}
                </button>
            </div>
        </form>
    );
}

function AnnounceForm({
    occasion,
    year,
    onDone,
}: {
    occasion: Occasion;
    year: number;
    onDone: () => void;
}) {
    const { t } = useI18n();
    const [date, setDate] = useState("");
    const [announcedOn, setAnnouncedOn] = useState("");
    const [source, setSource] = useState("");
    const act = useAction();
    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const r = await act.run((key) =>
            announceOccasion(
                occasion.id,
                { year, date, source_url: source, announced_on: announcedOn },
                key,
            ),
        );
        if (r) onDone();
    };
    return (
        <form
            className="flex flex-col gap-2"
            onSubmit={(e) => void submit(e)}
            data-testid="announce-form"
        >
            <label className="flex flex-col gap-1 text-12 text-ink-3">
                {t("occ.announce.date")}
                <input
                    required
                    type="date"
                    className={fieldClass}
                    value={date}
                    onChange={(e) => setDate(e.target.value)}
                />
            </label>
            <label className="flex flex-col gap-1 text-12 text-ink-3">
                {t("occ.announce.on")}
                <input
                    required
                    type="date"
                    className={fieldClass}
                    value={announcedOn}
                    onChange={(e) => setAnnouncedOn(e.target.value)}
                />
            </label>
            <label className="flex flex-col gap-1 text-12 text-ink-3">
                {t("occ.verify.source")}
                <input
                    required
                    type="url"
                    className={fieldClass}
                    value={source}
                    onChange={(e) => setSource(e.target.value)}
                    dir="ltr"
                />
            </label>
            {act.error && (
                <p role="alert" className="bidi-plain text-12 text-danger">
                    {t("intel.failed", { message: act.error })}
                </p>
            )}
            <div>
                <button
                    type="submit"
                    className={primaryClass}
                    disabled={act.busy}
                >
                    {act.busy ? t("intel.working") : t("occ.announce")}
                </button>
            </div>
        </form>
    );
}

function AddOccasion({ year, onAdded }: { year: number; onAdded: () => void }) {
    const { t } = useI18n();
    const { clients } = useClients();
    const [name, setName] = useState("");
    const [tier, setTier] = useState<Tier>("international");
    const [kind, setKind] = useState<"fixed" | "dated" | "hijri">("fixed");
    const [month, setMonth] = useState(1);
    const [day, setDay] = useState(1);
    const [dates, setDates] = useState("");
    const [needsAnnouncement, setNeedsAnnouncement] = useState(false);
    const [source, setSource] = useState("");
    const [clientId, setClientId] = useState("");
    const [added, setAdded] = useState(false);
    const act = useAction();

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const rule =
            kind === "dated"
                ? {
                      kind,
                      dates: dates
                          .split(",")
                          .map((s) => s.trim())
                          .filter(Boolean),
                  }
                : { kind, month, day };
        const r = await act.run((key) =>
            createOccasion(
                {
                    tier,
                    name: name.trim(),
                    date_rule: rule,
                    requires_announcement:
                        kind === "hijri" ? true : needsAnnouncement,
                    source_url: source,
                    ...(tier === "client" ? { client_id: clientId } : {}),
                },
                key,
            ),
        );
        if (r) {
            setAdded(true);
            setName("");
            setSource("");
            onAdded();
        }
    };

    return (
        <Section title={t("occ.add.title")} testId="occasion-add">
            <form className="grid max-w-2xl gap-3" onSubmit={(e) => void submit(e)}>
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("occ.add.name")}
                    <input
                        required
                        maxLength={200}
                        className={fieldClass}
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                    />
                </label>
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("occ.tier")}
                    <select
                        className={fieldClass}
                        value={tier}
                        onChange={(e) => setTier(e.target.value as Tier)}
                    >
                        {TIERS.map((x) => (
                            <option key={x} value={x}>
                                {t(`occ.tier.${x}`)}
                            </option>
                        ))}
                    </select>
                </label>
                {tier === "client" && (
                    <label className="flex flex-col gap-1 text-12 text-ink-3">
                        {t("intel.client")}
                        <select
                            required
                            className={fieldClass}
                            value={clientId}
                            onChange={(e) => setClientId(e.target.value)}
                        >
                            <option value="" />
                            {(clients ?? []).map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("occ.add.rule")}
                    <select
                        className={fieldClass}
                        value={kind}
                        onChange={(e) => setKind(e.target.value as typeof kind)}
                    >
                        <option value="fixed">{t("occ.add.rule.fixed")}</option>
                        <option value="dated">{t("occ.add.rule.dated")}</option>
                        <option value="hijri">{t("occ.add.rule.hijri")}</option>
                    </select>
                </label>
                {kind === "dated" ? (
                    <label className="flex flex-col gap-1 text-12 text-ink-3">
                        {t("occ.add.dates")}
                        <input
                            required
                            className={fieldClass}
                            value={dates}
                            placeholder={`${year}-03-21`}
                            onChange={(e) => setDates(e.target.value)}
                            dir="ltr"
                        />
                    </label>
                ) : (
                    <div className="flex gap-3">
                        <label className="flex flex-col gap-1 text-12 text-ink-3">
                            {t("occ.add.month")}
                            <select
                                className={fieldClass}
                                value={month}
                                onChange={(e) =>
                                    setMonth(Number(e.target.value))
                                }
                            >
                                {MONTHS.map((m) => (
                                    <option key={m} value={m}>
                                        {m}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1 text-12 text-ink-3">
                            {t("occ.add.day")}
                            <input
                                type="number"
                                min={1}
                                max={31}
                                className={`${fieldClass} w-24`}
                                value={day}
                                onChange={(e) =>
                                    setDay(Number(e.target.value) || 1)
                                }
                            />
                        </label>
                    </div>
                )}
                {kind !== "hijri" && (
                    <label className="flex items-center gap-2 text-13 text-ink-1">
                        <input
                            type="checkbox"
                            checked={needsAnnouncement}
                            onChange={(e) =>
                                setNeedsAnnouncement(e.target.checked)
                            }
                        />
                        {t("occ.add.requiresAnnouncement")}
                    </label>
                )}
                <label className="flex flex-col gap-1 text-12 text-ink-3">
                    {t("occ.verify.source")}
                    <input
                        required
                        type="url"
                        className={fieldClass}
                        value={source}
                        onChange={(e) => setSource(e.target.value)}
                        dir="ltr"
                    />
                </label>
                <p className="text-12 text-ink-2">{t("occ.verify.help")}</p>
                {act.error && (
                    <p role="alert" className="bidi-plain text-12 text-danger">
                        {t("intel.failed", { message: act.error })}
                    </p>
                )}
                {added && (
                    <p role="status" className="text-12 text-ok">
                        {t("occ.add.done")}
                    </p>
                )}
                <div>
                    <button
                        type="submit"
                        className={primaryClass}
                        disabled={act.busy}
                    >
                        {act.busy ? t("intel.working") : t("occ.add.submit")}
                    </button>
                </div>
            </form>
        </Section>
    );
}
