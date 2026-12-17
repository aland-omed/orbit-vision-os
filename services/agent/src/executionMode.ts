import type { Env } from "./env.js";

/** Explicit policy; never inspect native credential files or inherit a paid fallback. */
export function executionMode(env: Env, nativeAuthenticated = false) {
  const billingEnabled = env.ORBIT_EXECUTION_MODE === "api" && env.ORBIT_BILLABLE_ANTHROPIC_ENABLED;
  const native = env.ORBIT_EXECUTION_MODE === "subscription_only" && env.ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED;
  const ready = native ? nativeAuthenticated : billingEnabled && Boolean(env.ANTHROPIC_API_KEY);
  return {
    mode: env.ORBIT_EXECUTION_MODE,
    ready,
    authentication: ready ? (native ? "native_subscription" : "api_key_configured") : "unverified",
    separately_billable: billingEnabled,
    reason: ready
      ? null
      : env.ORBIT_EXECUTION_MODE === "subscription_only"
        ? native
          ? "subscription_login_required"
          : "subscription_not_verified"
        : env.ORBIT_EXECUTION_MODE === "api" && env.ORBIT_BILLABLE_ANTHROPIC_ENABLED && !env.ANTHROPIC_API_KEY
          ? "no_anthropic_key"
          : "execution_disabled_or_unauthenticated",
    subscription_limits: null,
    last_error: null,
  };
}
