import { useI18n } from "../../i18n/i18n";
import { humanize } from "./format";

/** Nested levels drawn as fields; anything deeper is left to the raw JSON. */
const MAX_DEPTH = 4;

/** `summary_for_next_role` → "Summary for next role". */
export const humanizeKey = humanize;

export function isRecord(v: unknown): v is Record<string, unknown> {
    return typeof v === "object" && v !== null && !Array.isArray(v);
}

function isEmpty(value: unknown): boolean {
    return (
        value === null ||
        value === undefined ||
        (typeof value === "string" && value.trim() === "") ||
        (Array.isArray(value) && value.length === 0) ||
        (isRecord(value) && Object.keys(value).length === 0)
    );
}

function Value({ value, depth }: { value: unknown; depth: number }) {
    const { t, formatNumber } = useI18n();
    if (isEmpty(value))
        return <span className="text-ink-3">{t("output.none")}</span>;
    if (typeof value === "string")
        return (
            <span className="bidi-plain break-words whitespace-pre-wrap text-ink-1">
                {value}
            </span>
        );
    if (typeof value === "number")
        return (
            <bdi className="text-ink-1 tabular-nums">{formatNumber(value)}</bdi>
        );
    if (typeof value === "boolean")
        return (
            <span className="text-ink-1">
                {t(value ? "output.yes" : "output.no")}
            </span>
        );
    if (depth >= MAX_DEPTH)
        return (
            <code className="text-12 break-all text-ink-2" dir="ltr">
                {JSON.stringify(value)}
            </code>
        );
    if (Array.isArray(value)) {
        const items: unknown[] = value;
        return (
            <ol className="flex list-decimal flex-col gap-1 ps-5 marker:text-ink-3">
                {items.map((item, i) => (
                    <li key={i}>
                        <Value value={item} depth={depth + 1} />
                    </li>
                ))}
            </ol>
        );
    }
    if (isRecord(value)) return <Fields value={value} depth={depth + 1} />;
    // JSON has no other value types; anything else is not drawn.
    return null;
}

function Fields({
    value,
    depth,
}: {
    value: Record<string, unknown>;
    depth: number;
}) {
    const { tMaybe } = useI18n();
    return (
        <dl
            className={`m-0 flex flex-col gap-2.5 ${depth > 1 ? "border-s border-line ps-3" : ""}`}
        >
            {Object.entries(value).map(([k, v]) => (
                <div key={k} className="flex min-w-0 flex-col gap-0.5">
                    <dt className="text-12 font-medium text-ink-3">
                        <bdi dir="auto">
                            {tMaybe(`output.field.${k}`, humanizeKey(k))}
                        </bdi>
                    </dt>
                    <dd className="m-0 min-w-0 text-13">
                        <Value value={v} depth={depth} />
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/**
 * A structured output as readable fields, with the raw JSON one click away. A cut output
 * (`truncated: true`) is the server's JSON text cut at 20,480 bytes: shown as that text.
 */
export function OutputView({
    output,
    truncated,
}: {
    output: unknown;
    truncated: boolean;
}) {
    const { t } = useI18n();
    const cut = truncated && typeof output === "string";
    return (
        <div className="flex flex-col gap-3">
            {truncated && (
                <p
                    className="w-fit rounded-chip border border-dashed border-line-strong px-2 py-0.5 text-12 text-ink-2"
                    data-testid="output-truncated"
                >
                    {t("panel.outputs.truncated")}
                </p>
            )}
            {cut ? (
                <pre
                    className="max-h-80 overflow-auto rounded-chip border border-line bg-canvas/60 px-2 py-1.5 text-12 break-all whitespace-pre-wrap text-ink-2"
                    dir="ltr"
                    data-testid="output-cut-text"
                >
                    {output}
                    <span className="text-ink-3">{" …"}</span>
                </pre>
            ) : isRecord(output) ? (
                <Fields value={output} depth={1} />
            ) : (
                <Value value={output} depth={1} />
            )}
            {!cut && (
                <details className="rounded-chip border border-line bg-canvas/60">
                    <summary className="cursor-pointer px-2 py-1 text-12 text-ink-2 hover:text-ink-1">
                        {t("panel.outputs.raw")}
                    </summary>
                    <pre
                        className="max-h-80 overflow-auto border-t border-line px-2 py-1.5 text-12 text-ink-2"
                        dir="ltr"
                        data-testid="output-raw"
                    >
                        {JSON.stringify(output, null, 2)}
                    </pre>
                </details>
            )}
        </div>
    );
}
