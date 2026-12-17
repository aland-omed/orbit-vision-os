import { useId, useRef, type ChangeEvent } from "react";
import {
    type AssignmentDetail,
    markShot,
    uploadFootage,
} from "../../api/production";
import { useI18n } from "../../i18n/i18n";
import {
    ErrorLine,
    FootageCard,
    Section,
    buttonCls,
    useAction,
} from "./shared";

const MARKABLE = ["accepted", "in_progress", "blocked"];

/** The videographer's work: the shot list with marks, and footage upload with what ingestion measured. */
export function ShootPanel({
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
    const shots = detail.brief?.shot_list ?? [];
    const marks = useAction(onChanged);
    const upload = useAction(onChanged);
    const fileRef = useRef<HTMLInputElement>(null);
    const hintId = useId();
    const canMark = mine && MARKABLE.includes(a.status);
    const canUpload =
        mine &&
        !["submitted", "done", "cancelled"].includes(a.status);
    const done = shots.filter((s) => a.shot_progress[s.id] === true).length;

    const onFile = async (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = "";
        if (!file) return;
        // The key follows the file, so choosing the same file again returns the stored footage instead of a second copy.
        await upload.run(() =>
            uploadFootage(
                a.id,
                file,
                `footage:${a.id}:${file.name}:${file.size}:${file.lastModified}`.slice(
                    0,
                    250,
                ),
            ),
        );
    };

    return (
        <>
            <Section id="shots-title" title={t("prod.shots")}>
                {shots.length === 0 ? (
                    <p className="text-13 text-ink-2" data-testid="shots-empty">
                        {detail.brief === null
                            ? t("prod.shots.noBrief")
                            : t("prod.shots.empty")}
                    </p>
                ) : (
                    <>
                        <p
                            className="text-12 text-ink-2"
                            data-testid="shots-progress"
                        >
                            {t("prod.shots.progress", {
                                done: formatNumber(done),
                                total: formatNumber(shots.length),
                            })}
                        </p>
                        <ul className="flex flex-col gap-2">
                            {shots.map((s) => (
                                <li
                                    key={s.id}
                                    className="flex items-start gap-3 rounded-control border border-line bg-raised p-3"
                                >
                                    <input
                                        type="checkbox"
                                        id={`shot-${s.id}`}
                                        checked={a.shot_progress[s.id] === true}
                                        aria-disabled={!canMark || marks.busy}
                                        aria-describedby={
                                            canMark ? undefined : hintId
                                        }
                                        onChange={(e) => {
                                            if (canMark && !marks.busy)
                                                void marks.run(() =>
                                                    markShot(
                                                        a.id,
                                                        s.id,
                                                        e.target.checked,
                                                    ),
                                                );
                                        }}
                                        className="mt-1"
                                        data-testid="shot-check"
                                    />
                                    <label
                                        htmlFor={`shot-${s.id}`}
                                        className="bidi-plain flex-1 text-13 text-ink-1"
                                        dir="auto"
                                    >
                                        {s.description}
                                        {(s.shot_type || s.duration_s) && (
                                            <span className="ms-2 text-12 text-ink-3">
                                                {[
                                                    s.shot_type,
                                                    s.duration_s
                                                        ? t(
                                                              "prod.shots.seconds",
                                                              {
                                                                  count: formatNumber(
                                                                      s.duration_s,
                                                                  ),
                                                              },
                                                          )
                                                        : null,
                                                ]
                                                    .filter(Boolean)
                                                    .join(" · ")}
                                            </span>
                                        )}
                                    </label>
                                </li>
                            ))}
                        </ul>
                        {!canMark && (
                            <p
                                id={hintId}
                                className="text-12 text-ink-2"
                                data-testid="shots-why"
                            >
                                {mine
                                    ? t("prod.shots.why.state")
                                    : t("prod.shots.why.notYours")}
                            </p>
                        )}
                        <ErrorLine error={marks.error} />
                    </>
                )}
            </Section>

            <Section id="footage-title" title={t("prod.footage")}>
                {detail.footage.length === 0 ? (
                    <p
                        className="text-13 text-ink-2"
                        data-testid="footage-empty"
                    >
                        {t("prod.footage.empty")}
                    </p>
                ) : (
                    <ul
                        className="flex flex-col gap-2"
                        data-testid="footage-list"
                    >
                        {detail.footage.map((f) => (
                            <FootageCard
                                key={f.id}
                                footage={f}
                                assignmentId={a.id}
                            />
                        ))}
                    </ul>
                )}
                {canUpload ? (
                    <div className="flex flex-col gap-2">
                        <input
                            ref={fileRef}
                            type="file"
                            accept="video/*,.mkv"
                            onChange={(e) => void onFile(e)}
                            className="sr-only"
                            id="footage-file"
                            data-testid="footage-input"
                        />
                        <button
                            type="button"
                            className={buttonCls}
                            disabled={upload.busy}
                            onClick={() => fileRef.current?.click()}
                            data-testid="footage-upload"
                        >
                            {upload.busy
                                ? t("prod.footage.uploading")
                                : t("prod.footage.upload")}
                        </button>
                        <p className="text-12 text-ink-3">
                            {t("prod.footage.formats")}
                        </p>
                        <ErrorLine error={upload.error} />
                    </div>
                ) : (
                    <p className="text-12 text-ink-2" data-testid="footage-why">
                        {mine
                            ? t("prod.footage.why.closed")
                            : t("prod.footage.why.notYours")}
                    </p>
                )}
            </Section>
        </>
    );
}
