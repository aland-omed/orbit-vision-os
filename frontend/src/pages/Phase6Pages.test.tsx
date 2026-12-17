import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import type { Locale } from "../i18n/i18n";
import { installFakeApi, OWNER } from "../test/fakeApi";
import { AdsPage, adStatusKey } from "./AdsPage";
import { AnalyticsPage } from "./AnalyticsPage";
import { PublishingPage, publicationStatusKey } from "./PublishingPage";
import { ReportsPage } from "./ReportsPage";

const C1 = "c0000000-0000-4000-8000-000000000001";
const APPROVAL = "a0000000-0000-4000-8000-000000000001";
const owner = {
    ...OWNER,
    permissions: [
        ...OWNER.permissions,
        "manage-clients",
        "approve-publish-ads",
    ],
};
const limited = { ...OWNER, permissions: ["view-office", "control-ai"] };
const clientRow = {
    id: C1,
    name: "Zagros Coffee",
    slug: null,
    sector: null,
    city: null,
    languages: null,
    status: "active",
    timezone: "Asia/Baghdad",
};

const pub = (id: string, over: Record<string, unknown> = {}) => ({
    id,
    artifact_id: "art",
    platform: "instagram",
    format: "image",
    status: "pending_approval",
    mode: "test",
    reason: "test_account",
    scheduled_for: "2026-11-10T09:00:00+00:00",
    published_at: null,
    external_post_id: null,
    approval_id: APPROVAL,
    policy_id: null,
    would_send: null,
    last_error: null,
    ...over,
});

const base = (me: unknown = owner) => ({
    "GET /auth/me": () => ({ data: me }),
    "GET /clients": () => ({ data: [clientRow] }),
});

function mount(ui: React.ReactElement, locale: Locale = "en") {
    return render(
        <I18nProvider initial={locale}>
            <AuthProvider>
                <MemoryRouter>{ui}</MemoryRouter>
            </AuthProvider>
        </I18nProvider>,
    );
}

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});
afterEach(() => {
    document.documentElement.dir = "ltr";
});

describe("Publishing queue", () => {
    it("labels test mode plainly and never reads a test-mode post as published", async () => {
        installFakeApi({
            ...base(),
            [`GET /clients/${C1}/publications`]: () => ({
                data: {
                    publications: [
                        pub("p1"),
                        pub("p2", {
                            status: "test_recorded",
                            would_send: [{ step: "publish", method: "POST" }],
                        }),
                        pub("p3", { status: "published", mode: "test" }),
                    ],
                },
            }),
        });
        mount(<PublishingPage />);
        expect(
            (await screen.findByTestId("pub-test-banner")).textContent,
        ).toContain("no post is reported as published");
        const rows = await screen.findAllByTestId("publication");
        expect(rows).toHaveLength(3);
        expect(
            within(rows[0]!).getByTestId("publication-status").textContent,
        ).toBe("Waiting for approval");
        const statuses = rows.map(
            (r) => within(r).getByTestId("publication-status").textContent,
        );
        expect(statuses).toContain("Recorded in test mode, not posted");
        // A "published" row that is not live with a platform post id is never shown as Published.
        expect(statuses).toContain("Not confirmed as published");
        expect(statuses).not.toContain("Published");
        for (const r of rows)
            expect(within(r).getByTestId("mode-test").textContent).toBe(
                "Test mode",
            );
        expect(
            within(rows[1]!).getByText("1 request(s) recorded, none sent"),
        ).toBeTruthy();
        expect(
            publicationStatusKey({
                status: "published",
                mode: "live",
                external_post_id: "x",
            }),
        ).toBe("published");
        expect(
            publicationStatusKey({
                status: "published",
                mode: "live",
                external_post_id: null,
            }),
        ).toBe("unconfirmed");
    });

    it("asks for confirmation before deciding, then sends one keyed decision and reloads", async () => {
        let decided = false;
        const { calls } = installFakeApi({
            ...base(),
            [`GET /clients/${C1}/publications`]: () => ({
                data: {
                    publications: [
                        decided
                            ? pub("p1", { status: "scheduled" })
                            : pub("p1"),
                    ],
                },
            }),
            [`POST /approvals/external/${APPROVAL}`]: () => {
                decided = true;
                return {
                    data: {
                        approval: {
                            id: APPROVAL,
                            kind: "publish",
                            subject_type: "publication",
                            subject_id: "p1",
                            status: "approved",
                            decided_at: "2026-11-03T10:00:00Z",
                        },
                    },
                };
            },
        });
        mount(<PublishingPage />);
        fireEvent.click(await screen.findByTestId(`pub-p1-approve-open`));
        // The confirmation states what approving does in test mode; nothing has been sent yet.
        expect(
            screen.getByTestId("pub-p1-approve-confirm").textContent,
        ).toContain("posts nothing");
        expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
        fireEvent.click(screen.getByTestId("pub-p1-approve-go"));
        await waitFor(() =>
            expect(screen.getByTestId("pub-notice").textContent).toBe(
                "Approval recorded.",
            ),
        );
        const post = calls.filter((c) => c.method === "POST");
        expect(post).toHaveLength(1);
        expect(post[0]!.body).toEqual({ decision: "approve" });
        expect(post[0]!.headers["idempotency-key"]).toMatch(/^[0-9a-f-]{36}$/);
        await waitFor(() =>
            expect(
                screen.getAllByTestId("publication-status")[0]!.textContent,
            ).toBe("Scheduled"),
        );
        expect(
            screen.getByText(
                "Test mode: when due, this is recorded as a test and nothing is posted.",
            ),
        ).toBeTruthy();
    });

    it("reuses the same request key when a failed decision is retried, and a cancel sends nothing", async () => {
        let attempts = 0;
        const { calls } = installFakeApi({
            ...base(),
            [`GET /clients/${C1}/publications`]: () => ({
                data: { publications: [pub("p1")] },
            }),
            [`POST /approvals/external/${APPROVAL}`]: () => {
                attempts += 1;
                return attempts === 1
                    ? {
                          status: 409,
                          error: {
                              code: "already_decided",
                              message: "Already decided the other way.",
                          },
                      }
                    : {
                          data: {
                              approval: {
                                  id: APPROVAL,
                                  kind: "publish",
                                  subject_type: "publication",
                                  subject_id: "p1",
                                  status: "rejected",
                                  decided_at: "2026-11-03T10:00:00Z",
                              },
                          },
                      };
            },
        });
        mount(<PublishingPage />);
        fireEvent.click(await screen.findByTestId("pub-p1-reject-open"));
        fireEvent.click(screen.getByTestId("pub-p1-reject-cancel"));
        expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
        fireEvent.click(screen.getByTestId("pub-p1-reject-open"));
        fireEvent.click(screen.getByTestId("pub-p1-reject-go"));
        expect(
            (await screen.findByTestId("pub-p1-reject-error")).textContent,
        ).toBe("Already decided the other way.");
        fireEvent.click(screen.getByTestId("pub-p1-reject-go"));
        await waitFor(() =>
            expect(screen.getByTestId("pub-notice").textContent).toBe(
                "Rejection recorded.",
            ),
        );
        const keys = calls
            .filter((c) => c.method === "POST")
            .map((c) => c.headers["idempotency-key"]);
        expect(keys).toHaveLength(2);
        expect(keys[0]).toBe(keys[1]);
    });

    it("offers no decision to a user who may not approve publishing, and shows the reason", async () => {
        installFakeApi({
            ...base(limited),
            [`GET /clients/${C1}/publications`]: () => ({
                data: { publications: [pub("p1")] },
            }),
        });
        mount(<PublishingPage />);
        expect(
            (await screen.findByTestId("pub-p1-nopermission")).textContent,
        ).toContain("may approve publishing and ads");
        expect(screen.queryByTestId("pub-p1-approve-open")).toBeNull();
    });

    it("renders in Arabic with a right-to-left document and translated labels", async () => {
        installFakeApi({
            ...base(),
            [`GET /clients/${C1}/publications`]: () => ({
                data: {
                    publications: [pub("p1", { status: "test_recorded" })],
                },
            }),
        });
        mount(<PublishingPage />, "ar");
        expect(
            (await screen.findByTestId("publication-status")).textContent,
        ).toBe("سُجّل في وضع الاختبار، لم يُنشر");
        expect(document.documentElement.dir).toBe("rtl");
        expect(screen.getByTestId("mode-test").textContent).toBe(
            "وضع الاختبار",
        );
    });

    it("tells a user without access that the page is closed", async () => {
        installFakeApi({ ...base({ ...OWNER, permissions: ["view-office"] }) });
        mount(<PublishingPage />);
        expect(
            await screen.findByText("You do not have access to this page."),
        ).toBeTruthy();
    });
});

const campaign = (over: Record<string, unknown> = {}) => ({
    id: "k1",
    ad_account_id: "ac1",
    name: "Ramadan search",
    status: "active",
    daily_budget: "20.00",
    metrics: {},
    source: "recorded_fixture",
    snapshot_at: "2026-11-03T10:00:00Z",
    ...over,
});
const change = (over: Record<string, unknown> = {}) => ({
    id: "ch1",
    campaign_id: "k1",
    kind: "budget_change",
    proposed: { from_daily_budget: "20.00", to_daily_budget: "25.00" },
    reason: "Conversions doubled",
    status: "proposed",
    approval_id: APPROVAL,
    rolls_back_id: null,
    applied_at: null,
    rollback: null,
    apply_plan: null,
    last_error: null,
    mode: null,
    ...over,
});
const ads = (changes: unknown[]) => ({
    accounts: [
        {
            id: "ac1",
            platform: "google_ads",
            name: "Main",
            currency: "USD",
            access_tier: "read_only",
            writes_enabled: false,
        },
    ],
    campaigns: [campaign()],
    budgets: [
        {
            ad_account_id: "ac1",
            campaign_id: null,
            ceiling_amount: "30.00",
            currency: "USD",
        },
    ],
    anomalies: [],
    changes,
    notice: "Some campaigns are recorded sample data, not a live read.",
});

describe("Ads page", () => {
    it("labels sample campaigns and the writes-off state, and shows the ceiling", async () => {
        installFakeApi({
            ...base(),
            [`GET /clients/${C1}/ads`]: () => ({ data: ads([]) }),
        });
        mount(<AdsPage />);
        expect(
            (await screen.findByTestId("ads-test-banner")).textContent,
        ).toContain("records the plan and changes nothing");
        expect(
            screen.getByTestId("source-recorded_fixture").textContent,
        ).toContain("not real performance");
        expect(screen.getByTestId("ads-campaign").textContent).toContain(
            "Authorized ceiling 30.00 USD",
        );
        expect(screen.getByTestId("ads-notice").textContent).toContain(
            "recorded sample data",
        );
        expect(screen.getByTestId("ads-account").textContent).toContain(
            "Writes off",
        );
    });

    it("keeps approve and apply apart, and reports a test-mode apply as recorded, not applied", async () => {
        let status = "proposed";
        const { calls } = installFakeApi({
            ...base(),
            [`GET /clients/${C1}/ads`]: () => ({
                data: ads([change({ status })]),
            }),
            [`POST /approvals/external/${APPROVAL}`]: () => {
                status = "approved";
                return {
                    data: {
                        approval: {
                            id: APPROVAL,
                            kind: "ad_change",
                            subject_type: "ad_change",
                            subject_id: "ch1",
                            status: "approved",
                            decided_at: "2026-11-03T10:00:00Z",
                        },
                    },
                };
            },
            [`POST /clients/${C1}/ads/changes/ch1/apply`]: () => {
                status = "test_recorded";
                return {
                    data: { change: { id: "ch1", status: "test_recorded" } },
                };
            },
        });
        mount(<AdsPage />);
        fireEvent.click(await screen.findByTestId("ad-ch1-approve-open"));
        expect(
            screen.getByTestId("ad-ch1-approve-confirm").textContent,
        ).toContain("Approving does not apply it");
        fireEvent.click(screen.getByTestId("ad-ch1-approve-go"));
        await waitFor(() =>
            expect(screen.getByTestId("ad-change-status").textContent).toBe(
                "Approved, not applied",
            ),
        );
        expect(calls.some((c) => c.path.endsWith("/apply"))).toBe(false);
        fireEvent.click(await screen.findByTestId("ad-ch1-apply-open"));
        expect(
            screen.getByTestId("ad-ch1-apply-confirm").textContent,
        ).toContain("nothing changes on the platform");
        fireEvent.click(screen.getByTestId("ad-ch1-apply-go"));
        await waitFor(() =>
            expect(screen.getByTestId("ads-result").textContent).toBe(
                "Recorded in test mode. Nothing was changed on the platform.",
            ),
        );
        await waitFor(() =>
            expect(screen.getByTestId("ad-change-status").textContent).toBe(
                "Recorded in test mode, not applied",
            ),
        );
        const apply = calls.find((c) => c.path.endsWith("/apply"))!;
        expect(apply.headers["idempotency-key"]).toMatch(/^[0-9a-f-]{36}$/);
        expect(adStatusKey({ status: "applied", mode: "test" })).toBe(
            "unconfirmed",
        );
        expect(adStatusKey({ status: "applied", mode: "live" })).toBe(
            "applied",
        );
    });

    it("shows a refusal from the server inside the confirmation and keeps the change unapplied", async () => {
        installFakeApi({
            ...base(),
            [`GET /clients/${C1}/ads`]: () => ({
                data: ads([change({ status: "approved" })]),
            }),
            [`POST /clients/${C1}/ads/changes/ch1/apply`]: () => ({
                status: 422,
                error: {
                    code: "ceiling_exceeded",
                    message: "That is above the authorized ceiling.",
                },
            }),
        });
        mount(<AdsPage />);
        fireEvent.click(await screen.findByTestId("ad-ch1-apply-open"));
        fireEvent.click(screen.getByTestId("ad-ch1-apply-go"));
        expect(
            (await screen.findByTestId("ad-ch1-apply-error")).textContent,
        ).toBe("That is above the authorized ceiling.");
        expect(screen.getByTestId("ad-change-status").textContent).toBe(
            "Approved, not applied",
        );
    });
});

const series = (over: Record<string, unknown> = {}) => ({
    publication_id: "p1",
    platform: "instagram",
    format: "image",
    published_at: null,
    window: "d1",
    metric: "reach",
    value: 120,
    source: "recorded_fixture",
    captured_at: "2026-11-02T10:00:00Z",
    ...over,
});

describe("Analytics page", () => {
    it("marks recorded sample rows and announces them in a banner", async () => {
        installFakeApi({
            ...base(),
            [`GET /clients/${C1}/analytics`]: () => ({
                data: {
                    series: [
                        series(),
                        series({ source: "live", metric: "likes", value: 9 }),
                    ],
                    baselines: [
                        {
                            platform: "instagram",
                            format: "image",
                            metric: "reach",
                            window: "d1",
                            source: "recorded_fixture",
                            sample_size: 2,
                            mean: 110,
                            stddev: 5,
                            reliable: false,
                        },
                    ],
                    anomalies: [
                        {
                            publication_id: "p1",
                            metric: "reach",
                            window: "d1",
                            value: 120,
                            z_score: 2.5,
                            direction: "up",
                            sample_size: 2,
                            source: "recorded_fixture",
                        },
                    ],
                    sources: { live: 1, recorded_fixture: 1 },
                    notice: "Some rows are recorded sample responses, not real performance.",
                },
            }),
        });
        mount(<AnalyticsPage />);
        expect(
            (await screen.findByTestId("an-fixture-banner")).textContent,
        ).toContain("not real performance");
        const rows = await screen.findAllByTestId("an-row");
        expect(rows.map((r) => r.getAttribute("data-source"))).toEqual([
            "recorded_fixture",
            "live",
        ]);
        expect(
            within(rows[0]!).getByTestId("source-recorded_fixture"),
        ).toBeTruthy();
        expect(screen.getByTestId("an-sources").textContent).toBe(
            "Rows by source: 1 live, 1 sample",
        );
        expect(screen.getByTestId("an-baseline").textContent).toContain(
            "Too few posts to rely on",
        );
        expect(screen.getByTestId("an-anomalies").textContent).toContain(
            "above baseline",
        );
    });

    it("says there are no insights instead of drawing an empty chart, and filters through the API", async () => {
        const { calls } = installFakeApi({
            ...base(),
            [`GET /clients/${C1}/analytics`]: () => ({
                data: {
                    series: [],
                    baselines: [],
                    anomalies: [],
                    sources: { live: 0, recorded_fixture: 0 },
                    notice: null,
                },
            }),
        });
        mount(<AnalyticsPage />);
        expect((await screen.findByTestId("an-empty")).textContent).toContain(
            "recorded in test mode have none",
        );
        expect(screen.queryByTestId("an-fixture-banner")).toBeNull();
        fireEvent.change(screen.getByTestId("an-platform"), {
            target: { value: "facebook_page" },
        });
        await waitFor(() =>
            expect(
                calls.some(
                    (c) =>
                        c.path.endsWith("/analytics") &&
                        c.query.get("platform") === "facebook_page",
                ),
            ).toBe(true),
        );
    });
});

const report = (over: Record<string, unknown> = {}) => ({
    id: "r1",
    month: "2026-10",
    status: "draft",
    approval_id: null,
    pack_path: null,
    pack_hash: null,
    generated_at: "2026-11-03T10:00:00Z",
    snapshot: {},
    narrative: {
        source: "deterministic",
        sections: [
            {
                key: "publications",
                text: "2 publications were scheduled; 1 recorded in test mode.",
                confidence: "low",
            },
        ],
    },
    confidence_notes: ["1 publication ran in test mode: nothing was posted."],
    data_sources: {
        publications: 2,
        test_mode_publications: 1,
        metric_rows_fixture: 3,
    },
    ...over,
});

describe("Reports page", () => {
    it("shows the narrative as written by code, with confidence notes and a data banner", async () => {
        installFakeApi({
            ...base(),
            [`GET /clients/${C1}/reports`]: () => ({
                data: { reports: [report()] },
            }),
            [`GET /clients/${C1}/reports/r1`]: () => ({
                data: { report: report() },
            }),
        });
        mount(<ReportsPage />);
        fireEvent.click(await screen.findByText("Open"));
        expect(
            (await screen.findByTestId("rep-data-banner")).textContent,
        ).toContain("not real performance");
        expect(screen.getByTestId("rep-detail").textContent).toContain(
            "Written by code from stored numbers, not by an AI agent.",
        );
        expect(screen.getByTestId("rep-notes").textContent).toContain(
            "nothing was posted",
        );
        expect(screen.getByTestId("rep-section").textContent).toContain(
            "Confidence: low",
        );
        expect(screen.queryByTestId("rep-pack-open")).toBeNull();
    });

    it("builds a report, submits it behind a confirmation with one key, and offers the pack only once approved", async () => {
        let status = "draft";
        const { calls } = installFakeApi({
            ...base(),
            [`GET /clients/${C1}/reports`]: () => ({
                data: { reports: [report({ status })] },
            }),
            [`GET /clients/${C1}/reports/r1`]: () => ({
                data: {
                    report: report({
                        status,
                        approval_id: status === "draft" ? null : APPROVAL,
                        pack_path:
                            status === "packed"
                                ? "orbit/reports/c/2026-10"
                                : null,
                    }),
                },
            }),
            [`POST /clients/${C1}/reports`]: () => ({
                status: 201,
                data: { report: report() },
            }),
            [`POST /clients/${C1}/reports/r1/submit`]: () => {
                status = "pending_approval";
                return {
                    data: { report: report({ status, approval_id: APPROVAL }) },
                };
            },
            [`POST /approvals/external/${APPROVAL}`]: () => {
                status = "approved";
                return {
                    data: {
                        approval: {
                            id: APPROVAL,
                            kind: "report",
                            subject_type: "report",
                            subject_id: "r1",
                            status: "approved",
                            decided_at: "2026-11-03T10:00:00Z",
                        },
                    },
                };
            },
            [`POST /clients/${C1}/reports/r1/pack`]: () => {
                status = "packed";
                return {
                    data: {
                        report: report({
                            status: "approved",
                            pack_path: "orbit/reports/c/2026-10",
                        }),
                    },
                };
            },
        });
        mount(<ReportsPage />);
        fireEvent.change(await screen.findByTestId("rep-month"), {
            target: { value: "2026-10" },
        });
        fireEvent.click(screen.getByTestId("rep-build"));
        await waitFor(() =>
            expect(screen.getByTestId("rep-notice").textContent).toBe(
                "Report 2026-10 built from stored data.",
            ),
        );
        expect(
            calls.find(
                (c) =>
                    c.method === "POST" && c.path === `/clients/${C1}/reports`,
            )!.body,
        ).toEqual({ month: "2026-10" });

        fireEvent.click(await screen.findByTestId("rep-submit-open"));
        expect(screen.getByTestId("rep-submit-confirm").textContent).toContain(
            "Nothing is sent to the client",
        );
        fireEvent.click(screen.getByTestId("rep-submit-go"));
        await waitFor(() =>
            expect(screen.getByTestId("rep-notice").textContent).toBe(
                "Submitted. It now waits for approval.",
            ),
        );
        expect(calls.filter((c) => c.path.endsWith("/submit"))).toHaveLength(1);
        expect(
            calls.find((c) => c.path.endsWith("/submit"))!.headers[
                "idempotency-key"
            ],
        ).toMatch(/^[0-9a-f-]{36}$/);

        fireEvent.click(await screen.findByTestId("rep-decide-approve-open"));
        fireEvent.click(screen.getByTestId("rep-decide-approve-go"));
        fireEvent.click(await screen.findByTestId("rep-pack-open"));
        expect(screen.getByTestId("rep-pack-confirm").textContent).toContain(
            "Nothing is sent to the client",
        );
        fireEvent.click(screen.getByTestId("rep-pack-go"));
        await waitFor(() =>
            expect(screen.getByTestId("rep-notice").textContent).toBe(
                "Pack written to orbit/reports/c/2026-10",
            ),
        );
    });

    it("renders in Sorani with a right-to-left document", async () => {
        installFakeApi({
            ...base(),
            [`GET /clients/${C1}/reports`]: () => ({ data: { reports: [] } }),
        });
        mount(<ReportsPage />, "ckb");
        expect(
            await screen.findByText(
                "هیچ ڕاپۆرتێک بۆ ئەم کڕیارە دروست نەکراوە.",
            ),
        ).toBeTruthy();
        expect(document.documentElement.dir).toBe("rtl");
    });
});
