import { useState } from "react";
import type { EventRow, SnapshotRole } from "../../api/schemas";
import { useAuth } from "../../auth/auth";
import { useI18n } from "../../i18n/i18n";
import { useClients } from "../../state/clients";
import { useEvents } from "../../state/EventsProvider";
import { Icon } from "../Icon";
import { EmptyState, RoleChip } from "../primitives";
import { type LedgerNames, ledgerLine } from "./ledgerText";
import { SyncIndicator } from "./SyncIndicator";

const STORAGE_KEY = "orbit.ledgerCollapsed";

function useActorName(): (row: EventRow) => string {
    const { t } = useI18n();
    const { user } = useAuth();
    return (row) => {
        if (row.actor.startsWith("user:")) {
            const id = row.actor.slice(5);
            return user && String(user.id) === id
                ? user.name
                : t("ledger.actor.user", { id: id.slice(0, 8) });
        }
        if (row.actor === "codex") return t("ledger.actor.codex");
        if (row.actor === "system") return t("ledger.actor.system");
        return t("event.someone");
    };
}

function ActorChip({
    row,
    roles,
    actorName,
}: {
    row: EventRow;
    roles: SnapshotRole[];
    actorName: string;
}) {
    const roleKey =
        row.role_key ??
        (row.actor.startsWith("role:") ? row.actor.slice(5) : null);
    if (roleKey) {
        const role = roles.find((r) => r.key === roleKey);
        return (
            <RoleChip
                roleKey={roleKey}
                name={role?.name ?? roleKey}
                department={role?.department ?? null}
            />
        );
    }
    return (
        <span className="inline-flex max-w-full items-center gap-1.5 rounded-chip border border-line bg-raised px-1.5 py-px text-12 text-ink-2">
            <span
                className="size-1.5 shrink-0 rounded-full border border-ink-3"
                aria-hidden="true"
            />
            <bdi className="truncate">{actorName}</bdi>
        </span>
    );
}

/** Bottom ledger: the last 50 applied events as readable lines, newest first. */
export function Ledger() {
    const { t, tMaybe, locale, formatTime, formatDateTime } = useI18n();
    const { state, historyError } = useEvents();
    const { focusId, focus, nameOf } = useClients();
    const actorName = useActorName();
    const [collapsed, setCollapsedState] = useState(() => {
        try {
            return window.localStorage.getItem(STORAGE_KEY) === "1";
        } catch {
            return false;
        }
    });
    const setCollapsed = (next: boolean) => {
        setCollapsedState(next);
        try {
            window.localStorage.setItem(STORAGE_KEY, next ? "1" : "0");
        } catch {
            // Storage unavailable: the choice lasts for this tab only.
        }
    };

    const names: LedgerNames = {
        role: (key) =>
            tMaybe(
                `role.${key}`,
                state.roles.find((r) => r.key === key)?.name ?? key,
            ),
        actor: actorName,
    };
    const rows = state.recent.filter(
        (e) => focusId === null || e.client_id === focusId,
    );

    return (
        <section
            aria-labelledby="ledger-title"
            className={`flex shrink-0 flex-col border-t border-line bg-surface ${collapsed ? "h-9" : "h-40"} transition-[height] duration-(--dur-standard) ease-orbit`}
            data-testid="ledger"
        >
            <div className="flex h-9 shrink-0 items-center gap-3 px-4">
                <button
                    type="button"
                    onClick={() => setCollapsed(!collapsed)}
                    aria-expanded={!collapsed}
                    aria-controls="ledger-body"
                    className="-ms-1.5 flex items-center gap-2 rounded-chip px-1.5 py-1 text-13 font-semibold text-ink-1 hover:bg-raised"
                    data-testid="ledger-toggle"
                >
                    <Icon
                        name={collapsed ? "chevronUp" : "chevronDown"}
                        size={14}
                        className="text-ink-3"
                    />
                    <span id="ledger-title">{t("ledger.title")}</span>
                    <span className="sr-only">
                        {collapsed ? t("ledger.expand") : t("ledger.collapse")}
                    </span>
                </button>
                <span className="text-12 text-ink-3 tabular-nums">
                    {t("ledger.count", { count: rows.length })}
                </span>
                {focus && (
                    <span className="truncate text-12 text-ink-3">
                        · <bdi>{focus.name}</bdi>
                    </span>
                )}
                <span className="ms-auto">
                    <SyncIndicator />
                </span>
            </div>
            <div
                id="ledger-body"
                hidden={collapsed}
                className="min-h-0 flex-1 overflow-y-auto pb-1"
            >
                {historyError && (
                    <p className="px-4 pb-1 text-12 text-signal">
                        {t("ledger.historyFailed")}
                    </p>
                )}
                {rows.length === 0 ? (
                    <div className="px-4 py-2">
                        {state.recent.length === 0 ? (
                            <EmptyState
                                icon="dot"
                                title={
                                    state.initialized
                                        ? t("ledger.empty")
                                        : t("common.loading")
                                }
                                compact
                            >
                                {state.initialized && t("ledger.emptyBody")}
                            </EmptyState>
                        ) : (
                            <p className="text-13 text-ink-3">
                                {t("ledger.filteredEmpty")}
                            </p>
                        )}
                    </div>
                ) : (
                    <ol
                        className="flex flex-col"
                        aria-label={t("ledger.title")}
                        data-testid="ledger-lines"
                    >
                        {rows.map((row) => {
                            const live =
                                state.cursorAtLoad !== null &&
                                row.seq > state.cursorAtLoad;
                            const unresolved = state.unresolvedStubs.find(
                                (u) => u.seq === row.seq,
                            );
                            const line = ledgerLine(row, locale, names);
                            const actor = actorName(row);
                            return (
                                <li
                                    key={row.seq}
                                    data-seq={row.seq}
                                    data-type={row.type}
                                    data-localized={line.localized || undefined}
                                    className={`grid grid-cols-[64px_minmax(0,152px)_minmax(0,1fr)_auto_auto] items-center gap-3 px-4 py-1 text-13 hover:bg-raised ${live ? "ledger-arrive" : ""}`}
                                >
                                    <time
                                        dateTime={row.occurred_at}
                                        title={formatDateTime(row.occurred_at)}
                                        className="text-12 text-ink-3 tabular-nums"
                                    >
                                        <bdi>{formatTime(row.occurred_at)}</bdi>
                                    </time>
                                    <span className="min-w-0">
                                        <ActorChip
                                            row={row}
                                            roles={state.roles}
                                            actorName={actor}
                                        />
                                    </span>
                                    {/* The server summary stays available on hover; the line itself is in the reader's language. */}
                                    <span
                                        className="min-w-0 truncate text-ink-1"
                                        title={row.summary}
                                    >
                                        {/* Localized lines follow the page direction; a server summary keeps its own. */}
                                        {line.localized ? line.text : <bdi>{line.text}</bdi>}
                                        {row.payload_omitted && (
                                            <span
                                                className="ms-2 text-12 text-ink-3"
                                                title={unresolved?.reason}
                                            >
                                                (
                                                {unresolved
                                                    ? t(
                                                          "ledger.payloadUnresolved",
                                                      )
                                                    : t(
                                                          "ledger.payloadPending",
                                                      )}
                                                )
                                            </span>
                                        )}
                                    </span>
                                    <span className="max-w-40 truncate text-12 text-ink-3">
                                        {row.client_id ? (
                                            <bdi>
                                                {nameOf(row.client_id) ?? ""}
                                            </bdi>
                                        ) : null}
                                    </span>
                                    <code
                                        dir="ltr"
                                        className="truncate text-12 text-ink-3 max-[1279px]:hidden"
                                    >
                                        {row.type}
                                    </code>
                                </li>
                            );
                        })}
                    </ol>
                )}
            </div>
        </section>
    );
}
