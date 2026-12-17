import type { ReactElement } from "react";
import {
    render,
    screen,
    fireEvent,
    within,
    waitFor,
} from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { ClientsProvider } from "../state/clients";
import { CLIENT, installFakeApi, OWNER } from "../test/fakeApi";
import { CostsPage } from "./CostsPage";
import { EvalsPage } from "./EvalsPage";
import { LessonsPage } from "./LessonsPage";
import { OccasionsPage } from "./OccasionsPage";
import { OpportunitiesPage } from "./OpportunitiesPage";

const mount = (ui: ReactElement) =>
    render(
        <I18nProvider>
            <AuthProvider>
                <ClientsProvider>
                    <MemoryRouter>{ui}</MemoryRouter>
                </ClientsProvider>
            </AuthProvider>
        </I18nProvider>,
    );
const owner = {
    ...OWNER,
    permissions: [...OWNER.permissions, "manage-clients"],
};
const base = {
    "GET /auth/me": () => ({ data: owner }),
    "GET /clients": () => ({ data: [CLIENT] }),
};
const C = `/clients/${CLIENT.id}`;

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});

const occasion = (over: Record<string, unknown> = {}) => ({
    id: "o1",
    tier: "krg",
    name: "Newroz",
    client_id: null,
    date_rule: { kind: "fixed", month: 3, day: 21 },
    requires_announcement: false,
    source_url: "https://gov.krd/newroz",
    checked_at: "2026-10-01T00:00:00.000000Z",
    verified_by: "Owner",
    notes: null,
    needs_reverification: false,
    date: {
        status: "confirmed",
        gregorian: "2027-03-21",
        window: null,
        basis: "rule",
        announcement: null,
    },
    ...over,
});

describe("Occasions page", () => {
    it("explains why the registry is empty and how dates are added, and invents nothing", async () => {
        installFakeApi({
            ...base,
            "GET /occasions": () => ({
                data: { year: 2026, registry_empty: true, occasions: [] },
            }),
            "GET /occasions/verification-tasks": () => ({
                data: { tasks: [] },
            }),
        });
        mount(<OccasionsPage />);
        const empty = await screen.findByTestId("registry-empty");
        expect(empty.textContent).toContain("empty on purpose");
        expect(empty.textContent).toContain("never invents dates");
        expect(screen.queryByTestId("occasion-row")).toBeNull();
        expect(screen.getByTestId("occasion-add")).toBeTruthy();
    });

    it("submits a source and verifies, labelling a tentative date", async () => {
        const fake = installFakeApi({
            ...base,
            "GET /occasions": () => ({
                data: {
                    year: 2026,
                    registry_empty: false,
                    occasions: [
                        occasion({
                            id: "o2",
                            name: "Eid",
                            requires_announcement: true,
                            needs_reverification: true,
                            date: {
                                status: "tentative",
                                gregorian: "2027-03-10",
                                window: ["2027-03-09", "2027-03-11"],
                                basis: "hijri_estimate",
                                announcement: null,
                            },
                        }),
                    ],
                },
            }),
            "GET /occasions/verification-tasks": () => ({
                data: {
                    tasks: [
                        {
                            id: "t1",
                            occasion_id: "o2",
                            name: "Eid",
                            due_year: 2026,
                            opened_at: "2026-11-01T00:00:00Z",
                        },
                    ],
                },
            }),
            "POST /occasions/o2/verify": () => ({
                data: { occasion: occasion({ id: "o2", name: "Eid" }) },
            }),
        });
        mount(<OccasionsPage />);
        const row = await screen.findByTestId("occasion-row");
        expect(within(row).getByTestId("occasion-date").textContent).toContain(
            "Tentative, announced the evening before",
        );
        expect(within(row).getByTestId("needs-reverification")).toBeTruthy();
        expect(screen.getByTestId("verification-task").textContent).toContain(
            "Eid",
        );
        fireEvent.click(
            within(row).getByRole("button", { name: "Verify with a source" }),
        );
        fireEvent.change(within(row).getByLabelText(/Source URL/), {
            target: { value: "https://gov.krd/eid" },
        });
        fireEvent.click(
            within(row).getByRole("button", { name: "Verify now" }),
        );
        await screen.findByText(/Verified\. The check date/);
        const post = fake.calls.find((c) => c.method === "POST");
        expect(post?.body).toEqual({ source_url: "https://gov.krd/eid" });
        expect(post?.headers["idempotency-key"]).toBeTruthy();
    });

    it("hides write controls without manage-clients and says why", async () => {
        installFakeApi({
            "GET /auth/me": () => ({ data: OWNER }),
            "GET /clients": () => ({ data: [] }),
            "GET /occasions": () => ({
                data: { year: 2026, registry_empty: true, occasions: [] },
            }),
            "GET /occasions/verification-tasks": () => ({
                data: { tasks: [] },
            }),
        });
        mount(<OccasionsPage />);
        expect(await screen.findByTestId("read-only-note")).toBeTruthy();
        expect(screen.queryByTestId("occasion-add")).toBeNull();
    });

    it("renders Arabic strings with the document in RTL", async () => {
        installFakeApi({
            ...base,
            "GET /auth/me": () => ({ data: { ...owner, locale: "ar" } }),
            "GET /occasions": () => ({
                data: { year: 2026, registry_empty: true, occasions: [] },
            }),
            "GET /occasions/verification-tasks": () => ({
                data: { tasks: [] },
            }),
        });
        localStorage.setItem("orbit.locale", "ar");
        mount(<OccasionsPage />);
        expect(await screen.findByText("سجل المناسبات فارغ عمدا")).toBeTruthy();
        await waitFor(() => expect(document.documentElement.dir).toBe("rtl"));
    });
});

describe("Opportunities page", () => {
    it("shows an honest empty state, the missing digest and which sources could not run", async () => {
        installFakeApi({
            ...base,
            [`GET ${C}/opportunities`]: () => ({
                data: {
                    week: "2026-W45",
                    opportunities: [],
                    coverage: {
                        web_search: {
                            state: "not_available",
                            reason: "No search adapter.",
                        },
                        occasion_registry: { state: "ok", reason: null },
                    },
                },
            }),
            [`GET ${C}/radar/digest`]: () => ({
                status: 404,
                error: { code: "no_digest", message: "No digest." },
            }),
        });
        mount(<OpportunitiesPage />);
        expect(
            (await screen.findByTestId("opportunities-empty")).textContent,
        ).toContain("nothing is invented");
        expect(
            (await screen.findByTestId("radar-digest")).textContent,
        ).toContain("No digest has been stored for 2026-W45");
        const rows = screen.getAllByTestId("coverage-row");
        expect(
            rows.find((r) => r.getAttribute("data-state") === "not_available")
                ?.textContent,
        ).toContain("No search adapter.");
    });

    it("lists an opportunity with its evidence and records a decision", async () => {
        let status = "new";
        const fake = installFakeApi({
            ...base,
            [`GET ${C}/opportunities`]: () => ({
                data: {
                    week: "2026-W45",
                    opportunities: [
                        {
                            id: "p1",
                            kind: "occasion",
                            title: "Newroz picnic",
                            summary: null,
                            evidence: [
                                {
                                    kind: "source",
                                    url: "https://gov.krd/newroz",
                                    title: "KRG",
                                    fetched_at: "2026-11-01T10:00:00Z",
                                    trust_tier: "official",
                                },
                            ],
                            scores: {
                                relevance: 100,
                                evidence: 100,
                                timing: 60,
                                certainty: 100,
                            },
                            total_score: 91,
                            status,
                            lead_time_days: 40,
                            iso_week: "2026-W45",
                            occasion_id: "o1",
                        },
                    ],
                    coverage: {},
                },
            }),
            [`GET ${C}/radar/digest`]: () => ({
                data: {
                    week: "2026-W45",
                    items: [
                        {
                            opportunity_id: "p1",
                            title: "Newroz picnic",
                            kind: "occasion",
                            total_score: 91,
                        },
                    ],
                    generated_at: "2026-11-02T06:00:00Z",
                },
            }),
            [`POST ${C}/opportunities/p1/decision`]: () => {
                status = "accepted";
                return { data: { opportunity: {} } };
            },
        });
        mount(<OpportunitiesPage />);
        const card = await screen.findByTestId("opportunity-card");
        expect(
            within(card).getByTestId("opportunity-evidence").textContent,
        ).toContain("official");
        expect(screen.getAllByTestId("digest-item")).toHaveLength(1);
        fireEvent.click(within(card).getByRole("button", { name: "Accept" }));
        await waitFor(() =>
            expect(
                fake.calls.some(
                    (c) =>
                        c.method === "POST" &&
                        (c.body as { decision: string }).decision === "accept",
                ),
            ).toBe(true),
        );
    });
});

describe("Lessons page", () => {
    const candidate = (over: Record<string, unknown> = {}) => ({
        id: "l1",
        title: "Avoid stock photos",
        body: "Rejected three times.",
        kind: "avoid",
        origin: "rejections",
        evidence: [{ type: "approval", ref: "a1" }],
        confidence: 0.8,
        status: "candidate",
        decided_by: null,
        decided_at: null,
        lesson_id: null,
        ...over,
    });

    it("has an empty state", async () => {
        installFakeApi({
            ...base,
            [`GET ${C}/lesson-candidates`]: () => ({
                data: { candidates: [] },
            }),
        });
        mount(<LessonsPage />);
        expect(
            (await screen.findByTestId("lessons-empty")).textContent,
        ).toContain("No lesson candidates");
    });

    it("promotes only after confirmation", async () => {
        const fake = installFakeApi({
            ...base,
            [`GET ${C}/lesson-candidates`]: () => ({
                data: { candidates: [candidate()] },
            }),
            [`POST ${C}/lesson-candidates/l1/accept`]: () => ({
                data: {
                    candidate: candidate({
                        status: "accepted",
                        lesson_id: "x1",
                    }),
                    lesson_id: "x1",
                },
            }),
        });
        mount(<LessonsPage />);
        const card = await screen.findByTestId("lesson-candidate");
        fireEvent.click(
            within(card).getByRole("button", { name: "Promote to lesson" }),
        );
        expect(fake.calls.some((c) => c.method === "POST")).toBe(false);
        expect(within(card).getByTestId("promote-confirm")).toBeTruthy();
        fireEvent.click(within(card).getByRole("button", { name: "Confirm" }));
        await screen.findByText("Promoted to lesson x1.");
        expect(fake.calls.filter((c) => c.method === "POST")).toHaveLength(1);
    });

    it("rejection needs a reason before it can be confirmed, and cancel sends nothing", async () => {
        const fake = installFakeApi({
            ...base,
            [`GET ${C}/lesson-candidates`]: () => ({
                data: { candidates: [candidate()] },
            }),
            [`POST ${C}/lesson-candidates/l1/reject`]: () => ({
                data: { candidate: candidate({ status: "rejected" }) },
            }),
        });
        mount(<LessonsPage />);
        const card = await screen.findByTestId("lesson-candidate");
        fireEvent.click(within(card).getByRole("button", { name: "Reject" }));
        const confirm = within(card).getByRole<HTMLButtonElement>("button", {
            name: "Confirm",
        });
        expect(confirm.disabled).toBe(true);
        fireEvent.change(within(card).getByLabelText("Reason"), {
            target: { value: "Too generic" },
        });
        expect(confirm.disabled).toBe(false);
        fireEvent.click(within(card).getByRole("button", { name: "Cancel" }));
        expect(fake.calls.some((c) => c.method === "POST")).toBe(false);
        fireEvent.click(within(card).getByRole("button", { name: "Reject" }));
        fireEvent.change(within(card).getByLabelText("Reason"), {
            target: { value: "Too generic" },
        });
        fireEvent.click(within(card).getByRole("button", { name: "Confirm" }));
        await waitFor(() =>
            expect(fake.calls.find((c) => c.method === "POST")?.body).toEqual({
                note: "Too generic",
            }),
        );
    });
});

describe("Evals page", () => {
    it("labels each run with the executor and explains that live runs are not available", async () => {
        installFakeApi({
            ...base,
            "GET /evals/dataset": () => ({
                data: {
                    counts: [
                        {
                            role_key: "writer",
                            label: "approved",
                            held_out: true,
                            cases: 2,
                        },
                    ],
                },
            }),
            "GET /evals/runs": () => ({
                data: {
                    runs: [
                        {
                            id: "r1",
                            role_key: "writer",
                            prompt_version: 3,
                            executor: "fake",
                            judge: "none",
                            status: "completed",
                            cases_total: 2,
                            schema_failures: 0,
                            mean_deterministic: 90,
                            mean_total: 90,
                            cost_usd: "0.000000",
                            started_at: null,
                            completed_at: null,
                        },
                    ],
                },
            }),
            "GET /evals/reliability": () => ({ data: { roles: [] } }),
        });
        mount(<EvalsPage />);
        const run = await screen.findByTestId("eval-run");
        expect(within(run).getByTestId("executor-label").textContent).toBe(
            "fake replay executor",
        );
        expect(screen.getByTestId("agent-unavailable").textContent).toContain(
            "not available",
        );
        expect(screen.getByTestId("dataset-row").textContent).toContain(
            "writer",
        );
    });

    it("has empty states for dataset and runs", async () => {
        installFakeApi({
            ...base,
            "GET /evals/dataset": () => ({ data: { counts: [] } }),
            "GET /evals/runs": () => ({ data: { runs: [] } }),
            "GET /evals/reliability": () => ({ data: { roles: [] } }),
        });
        mount(<EvalsPage />);
        expect(await screen.findByTestId("dataset-empty")).toBeTruthy();
        expect(await screen.findByTestId("runs-empty")).toBeTruthy();
    });
});

describe("Costs reconciliation", () => {
    const costs = {
        total_usd_estimate: "0",
        by_role: [],
        by_client: [],
        entries: [],
        has_more: false,
    };
    it("shows not_configured as such and never as reconciled", async () => {
        installFakeApi({
            ...base,
            "GET /costs": () => ({ data: costs }),
            "GET /costs/reconciliations": () => ({
                data: {
                    reconciliations: [
                        {
                            provider: "anthropic",
                            period_start: "2026-10-26T00:00:00Z",
                            period_end: "2026-11-02T00:00:00Z",
                            usd_estimate: "1.20",
                            usd_reported: null,
                            drift_usd: null,
                            drift_ratio: null,
                            status: "not_configured",
                        },
                    ],
                },
            }),
        });
        mount(<CostsPage />);
        const row = await screen.findByTestId("reconciliation-row");
        expect(row.textContent).toContain("Not configured");
        expect(row.textContent).not.toContain("Reconciled");
    });

    it("has an empty state", async () => {
        installFakeApi({
            ...base,
            "GET /costs": () => ({ data: costs }),
            "GET /costs/reconciliations": () => ({
                data: { reconciliations: [] },
            }),
        });
        mount(<CostsPage />);
        expect(
            (await screen.findByTestId("reconciliation-empty")).textContent,
        ).toContain("No reconciliation has run");
    });
});
