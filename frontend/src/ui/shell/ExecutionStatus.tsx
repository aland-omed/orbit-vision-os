import { useEffect, useState } from "react";
import { z } from "zod";
import { api } from "../../api/http";
import { useAuth } from "../../auth/auth";
import { useI18n } from "../../i18n/i18n";

const schema = z.object({ mode: z.enum(["subscription_only", "api", "unavailable"]), ready: z.boolean(), separately_billable: z.boolean(), authentication: z.string(), reason: z.string().nullable(), subscription_limits: z.null(), last_error: z.object({ code: z.string(), message: z.string() }).nullable(), agency_monthly_ceiling_usd: z.string() });
export function ExecutionStatus() {
    const { can } = useAuth();
    const { t, formatUsd } = useI18n();
    const owner = can("control-ai");
    const [state, setState] = useState<z.infer<typeof schema> | null>(null);
    useEffect(() => {
        if (!owner) return;
        let active = true;
        void api("/execution", schema).then((value) => { if (active) setState(value); }).catch(() => { if (active) setState(null); });
        return () => { active = false; };
    }, [owner]);
    if (!owner) return null;
    return <div className="border-b border-line px-4 py-2 text-12 text-ink-2" data-testid="execution-mode" role="status">
        {state ? <>
            <strong>{t(`execution.mode.${state.mode}`)}</strong>{" · "}
            {t(state.ready ? "execution.ready" : "execution.blocked")}{" · "}
            {t(state.separately_billable ? "execution.billed" : "execution.noBilling")}
            {!state.ready && <p>{t("execution.ownerHandoff")}</p>}
            {state.last_error && <p className="text-danger">{state.last_error.message}</p>}
            <p>{t("execution.ceiling")}: {formatUsd(state.agency_monthly_ceiling_usd)} · {t("execution.quotaUnknown")}</p>
        </> : t("execution.unavailable")}
    </div>;
}
