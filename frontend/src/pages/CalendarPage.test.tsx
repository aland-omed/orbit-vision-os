import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { installFakeApi, OWNER } from "../test/fakeApi";
import { CalendarPage } from "./CalendarPage";

const C1 = "c0000000-0000-4000-8000-000000000001";
const item = (id: string, over: Record<string, unknown> = {}) => ({
    id, kind: "reel", stage: "shoot", title: `Item ${id}`, status: "scheduled", scheduled_on: "2026-11-10", deliverable_id: null, period_start: null, depends_on: [], notes: null, ...over,
});
const remaining = { contract_id: "k", deliverable_id: "d", kind: "graphic", period_start: "2026-11-01", period_end: "2026-12-01", owed: 12, carried_out: 0, scheduled: 5, delivered: 0, left_to_schedule: 7 };
const calendar = (items: unknown[], extra: Record<string, unknown> = {}) => ({
    from: "2026-10-26", to: "2026-12-06", items, remaining: [remaining], occasions: [], occasions_undated: [], occasions_note: "The occasions registry has no verified entry for this window.", ...extra,
});
const owner = { ...OWNER, permissions: [...OWNER.permissions, "manage-clients"] };
const base = (items: unknown[], extra: Record<string, unknown> = {}, me: unknown = owner) => ({
    "GET /auth/me": () => ({ data: me }),
    "GET /clients": () => ({ data: [{ id: C1, name: "Zagros Coffee", slug: null, sector: null, city: null, languages: null, status: "active", timezone: "Asia/Baghdad" }] }),
    [`GET /clients/${C1}/calendar`]: () => ({ data: calendar(items, extra) }),
});
const mount = () => render(<I18nProvider><AuthProvider><MemoryRouter><CalendarPage /></MemoryRouter></AuthProvider></I18nProvider>);
const schedulePath = (id: string) => `POST /clients/${C1}/work-items/${id}/schedule`;
const dataTransfer = (store: Record<string, string> = {}) => ({ setData: (k: string, v: string) => { store[k] = v; }, getData: (k: string) => store[k] ?? "", effectAllowed: "" });

beforeEach(() => {
    localStorage.clear(); sessionStorage.clear();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(new Date(2026, 10, 4, 12, 0, 0));
});
afterEach(() => vi.useRealTimers());

describe("Calendar page, month view", () => {
    it("places items on their days and shows the remaining deliverables and the honest empty occasions note", async () => {
        installFakeApi(base([item("a"), item("b", { scheduled_on: "2026-11-12", stage: "edit", depends_on: ["a"] }), item("t", { status: "unscheduled", scheduled_on: null, stage: "publish", title: "Tray item" })]));
        mount();
        const day = await screen.findByTestId("cal-day-2026-11-10");
        expect(within(day).getByText("Item a")).toBeTruthy();
        expect(within(screen.getByTestId("cal-day-2026-11-12")).getByText("Item b")).toBeTruthy();
        expect(within(screen.getByTestId("cal-tray")).getByText("Tray item")).toBeTruthy();
        expect(screen.getByTestId("cal-remaining-row").textContent).toContain("7 left to schedule (5 of 12 scheduled)");
        expect(screen.getByTestId("cal-occasions-empty").textContent).toContain("no verified entry");
        expect(screen.getByTestId("cal-heading").textContent).toBe("November 2026");
        // Week starts on Monday in English: first cell of the grid is 26 October.
        expect(screen.getAllByRole("gridcell")[0]!.getAttribute("data-testid")).toBe("cal-day-2026-10-26");
    });

    it("lists registry occasions on their day and apart when the date is announced", async () => {
        const o = { tier: "krg", requires_announcement: false, source_url: "https://gov.krd/x", checked_at: "2026-10-01T00:00:00Z" };
        installFakeApi(base([], { occasions: [{ ...o, name: "Newroz", date: "2026-11-21" }], occasions_undated: [{ ...o, name: "Moon day", requires_announcement: true }], occasions_note: null }));
        mount();
        const day = await screen.findByTestId("cal-day-2026-11-21");
        expect(within(day).getByTestId("cal-occasion").textContent).toBe("Newroz");
        expect(screen.getByTestId("cal-occasion-undated").textContent).toContain("Moon day");
        expect(screen.queryByTestId("cal-occasions-empty")).toBeNull();
    });

    it("moves an item by drag and drop through the reschedule action, then reloads", async () => {
        let moved = false;
        const { calls } = installFakeApi({
            ...base([]),
            [`GET /clients/${C1}/calendar`]: () => ({ data: calendar([item("a", { scheduled_on: moved ? "2026-11-14" : "2026-11-10" })]) }),
            [schedulePath("a")]: () => { moved = true; return { data: { item: { id: "a", scheduled_on: "2026-11-14", status: "scheduled" } } }; },
        });
        mount();
        const card = await screen.findByTestId("cal-item");
        const dt = dataTransfer();
        fireEvent.dragStart(card, { dataTransfer: dt });
        fireEvent.dragOver(screen.getByTestId("cal-day-2026-11-14"), { dataTransfer: dt });
        fireEvent.drop(screen.getByTestId("cal-day-2026-11-14"), { dataTransfer: dt });
        await waitFor(() => expect(within(screen.getByTestId("cal-day-2026-11-14")).getByText("Item a")).toBeTruthy());
        const post = calls.find((c) => c.method === "POST")!;
        expect(post.body).toEqual({ scheduled_on: "2026-11-14" });
        expect(post.query.get("locale")).toBe("en");
        expect(post.headers["idempotency-key"]).toBeTruthy();
        expect(screen.getByTestId("cal-notice").getAttribute("data-tone")).toBe("ok");
    });

    it("shows a refusal exactly as the server wrote it and leaves the item where it was", async () => {
        const message = "This contract allows 12 graphics in November; 12 are already scheduled.";
        installFakeApi({ ...base([item("a", { kind: "graphic", stage: "publish" })]), [schedulePath("a")]: () => ({ status: 422, error: { code: "scheduling_refused", message } }) });
        mount();
        const card = await screen.findByTestId("cal-item");
        const dt = dataTransfer();
        fireEvent.dragStart(card, { dataTransfer: dt });
        fireEvent.drop(screen.getByTestId("cal-day-2026-11-20"), { dataTransfer: dt });
        const alert = await screen.findByRole("alert");
        expect(alert.textContent).toBe(message);
        expect(within(screen.getByTestId("cal-day-2026-11-10")).getByText("Item a")).toBeTruthy();
        expect(within(screen.getByTestId("cal-day-2026-11-20")).queryByText("Item a")).toBeNull();
    });
});

describe("Calendar page, keyboard", () => {
    it("picks an item up with Enter, moves the target with arrows and drops it with Enter", async () => {
        const { calls } = installFakeApi({ ...base([item("a")]), [schedulePath("a")]: () => ({ data: { item: { id: "a", scheduled_on: "2026-11-12", status: "scheduled" } } }) });
        mount();
        const card = await screen.findByTestId("cal-item");
        card.focus();
        fireEvent.keyDown(card, { key: "Enter" });
        expect(card.getAttribute("aria-pressed")).toBe("true");
        fireEvent.keyDown(card, { key: "ArrowRight" });
        fireEvent.keyDown(card, { key: "ArrowRight" });
        expect(screen.getByTestId("cal-day-2026-11-12").getAttribute("data-target")).toBe("true");
        expect(screen.getByTestId("cal-announce").textContent).toContain("Moving \"Item a\" to November 12, 2026");
        fireEvent.keyDown(card, { key: "Enter" });
        await waitFor(() => expect(calls.some((c) => c.method === "POST")).toBe(true));
        expect(calls.find((c) => c.method === "POST")!.body).toEqual({ scheduled_on: "2026-11-12" });
    });

    it("cancels a pick-up with Escape without calling the server", async () => {
        const { calls } = installFakeApi(base([item("a")]));
        mount();
        const card = await screen.findByTestId("cal-item");
        fireEvent.keyDown(card, { key: " " });
        fireEvent.keyDown(card, { key: "ArrowDown" });
        fireEvent.keyDown(card, { key: "Escape" });
        expect(card.getAttribute("aria-pressed")).toBe("false");
        expect(calls.some((c) => c.method === "POST")).toBe(false);
    });

    it("schedules a tray item and shows its dependencies through the date field", async () => {
        const { calls } = installFakeApi({
            ...base([item("s", { title: "Shoot" }), item("e", { stage: "edit", title: "Edit", depends_on: ["s"], scheduled_on: null, status: "unscheduled" })]),
            [schedulePath("e")]: () => ({ data: { item: { id: "e", scheduled_on: "2026-11-11", status: "scheduled" } } }),
        });
        mount();
        const tray = await screen.findByTestId("cal-tray");
        fireEvent.click(within(tray).getByText("Edit"));
        expect(screen.getByTestId("cal-needs").textContent).toContain("Shoot (Shoot, November 10, 2026)");
        fireEvent.change(screen.getByTestId("cal-date"), { target: { value: "2026-11-11" } });
        fireEvent.click(screen.getByTestId("cal-save"));
        await waitFor(() => expect(calls.find((c) => c.method === "POST")?.body).toEqual({ scheduled_on: "2026-11-11" }));
    });

    it("does not call the server when the user is not the owner", async () => {
        const { calls } = installFakeApi(base([item("a")], {}, OWNER));
        mount();
        const card = await screen.findByTestId("cal-item");
        expect(card.getAttribute("draggable")).toBe("false");
        fireEvent.drop(screen.getByTestId("cal-day-2026-11-14"), { dataTransfer: dataTransfer({ "text/plain": "a" }) });
        expect((await screen.findByTestId("cal-notice")).textContent).toBe("Only the owner can move items.");
        expect(calls.some((c) => c.method === "POST")).toBe(false);
    });
});

describe("Calendar page, week view and RTL", () => {
    it("shows seven days in the week view", async () => {
        installFakeApi(base([item("a")]));
        mount();
        fireEvent.click(await screen.findByRole("tab", { name: "Week" }));
        await waitFor(() => expect(screen.getAllByRole("gridcell")).toHaveLength(7));
        expect(screen.getAllByRole("gridcell")[0]!.getAttribute("data-testid")).toBe("cal-day-2026-11-02");
    });

    it("starts the week on Saturday and mirrors the arrow keys in Kurdish", async () => {
        localStorage.setItem("orbit.locale", "ckb");
        const { calls } = installFakeApi({ ...base([item("a")]), [schedulePath("a")]: () => ({ data: { item: { id: "a", scheduled_on: "2026-11-09", status: "scheduled" } } }) });
        mount();
        const card = await screen.findByTestId("cal-item");
        expect(document.documentElement.dir).toBe("rtl");
        expect(screen.getAllByRole("gridcell")[0]!.getAttribute("data-testid")).toBe("cal-day-2026-10-31");
        fireEvent.keyDown(card, { key: "Enter" });
        fireEvent.keyDown(card, { key: "ArrowLeft" });
        act(() => { fireEvent.keyDown(card, { key: "Enter" }); });
        await waitFor(() => expect(calls.find((c) => c.method === "POST")?.body).toEqual({ scheduled_on: "2026-11-11" }));
        expect(calls.find((c) => c.method === "POST")!.query.get("locale")).toBe("ckb");
    });
});
