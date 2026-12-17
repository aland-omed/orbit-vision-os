import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider, type Locale } from "../i18n/i18n";
import { installFakeApi, OWNER } from "../test/fakeApi";
import { ClientReview } from "./ClientReview";

const VIEWER = {
    id: "u-client",
    name: "Zagros",
    email: "owner@zagros.test",
    locale: "en",
    role: "client_viewer",
    permissions: ["approve-creative"],
};
const PACK = "p0000000-0000-4000-8000-000000000001";
const I1 = "i0000000-0000-4000-8000-000000000001";
const I2 = "i0000000-0000-4000-8000-000000000002";
const item = (id: string, over: Record<string, unknown> = {}) => ({
    id,
    pack_id: PACK,
    artifact_id: `a-${id}`,
    kind: "concept",
    title: "Ramadan evening offer",
    version: 2,
    status: "pending",
    reason_code: null,
    note: null,
    preview: { headline: "Iftar for two", caption: "Book your table" },
    ...over,
});
const pack = (status: string, items: unknown[]) => ({
    id: PACK,
    client_id: "c1",
    title: "November concepts",
    status,
    items,
});
const mount = (locale: Locale = "en") =>
    render(
        <I18nProvider initial={locale}>
            <AuthProvider>
                <MemoryRouter>
                    <ClientReview />
                </MemoryRouter>
            </AuthProvider>
        </I18nProvider>,
    );
beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});
const base = (packs: unknown[]) => ({
    "GET /auth/me": () => ({ data: VIEWER }),
    "GET /portal/review-packs": () => ({ data: { packs } }),
});
const DECIDE = (id: string) => `POST /portal/review-pack-items/${id}/decision`;

describe("client review", () => {
    it("shows the pack with the readable preview of each item", async () => {
        installFakeApi(
            base([
                pack("sent", [
                    item(I1),
                    item(I2, { title: "Eid post", preview: undefined }),
                ]),
            ]),
        );
        mount();
        expect(await screen.findByText("November concepts")).toBeTruthy();
        const items = screen.getAllByTestId("review-item");
        expect(items).toHaveLength(2);
        expect(items[0]!.textContent).toContain("Iftar for two");
        expect(items[0]!.textContent).toContain("Concept, version 2");
        // An item with no text preview says so instead of showing an empty box.
        expect(within(items[1]!).getByTestId("review-no-preview")).toBeTruthy();
    });

    it("approves only after a confirmation, and sends one idempotency key for the decision", async () => {
        const api = installFakeApi({
            ...base([pack("sent", [item(I1)])]),
            [DECIDE(I1)]: () => ({
                data: { item: item(I1, { status: "approved" }) },
            }),
        });
        mount();
        fireEvent.click(await screen.findByTestId("decide-approve"));
        // Nothing is sent by choosing; the confirmation is what records it.
        expect(api.calls.some((c) => c.method === "POST")).toBe(false);
        expect(screen.getByTestId("review-confirm").textContent).toContain(
            "final",
        );
        fireEvent.click(screen.getByTestId("review-confirm-yes"));
        await waitFor(() =>
            expect(screen.getByTestId("review-status").textContent).toBe(
                "Approved",
            ),
        );
        const post = api.calls.find((c) => c.method === "POST")!;
        expect(post.body).toEqual({
            decision: "approve",
            reason_code: null,
            note: null,
        });
        expect(post.headers["idempotency-key"]).toBeTruthy();
        expect(screen.queryByTestId("decide-approve")).toBeNull();
    });

    it("needs a reason and a note to reject, then sends them structured", async () => {
        const api = installFakeApi({
            ...base([pack("sent", [item(I1)])]),
            [DECIDE(I1)]: () => ({
                data: {
                    item: item(I1, {
                        status: "rejected",
                        reason_code: "off_brand",
                        note: "Wrong colours",
                    }),
                },
            }),
        });
        mount();
        fireEvent.click(await screen.findByTestId("decide-reject"));
        fireEvent.click(screen.getByTestId("review-continue"));
        expect(screen.getByTestId("review-error").textContent).toBe(
            "Choose a reason.",
        );
        fireEvent.change(screen.getByTestId("review-reason"), {
            target: { value: "off_brand" },
        });
        fireEvent.click(screen.getByTestId("review-continue"));
        expect(screen.getByTestId("review-error").textContent).toContain(
            "Write a note",
        );
        fireEvent.change(screen.getByTestId("review-note"), {
            target: { value: "Wrong colours" },
        });
        fireEvent.click(screen.getByTestId("review-continue"));
        fireEvent.click(await screen.findByTestId("review-confirm-yes"));
        await waitFor(() =>
            expect(screen.getByTestId("review-status").textContent).toBe(
                "Rejected",
            ),
        );
        expect(api.calls.find((c) => c.method === "POST")!.body).toEqual({
            decision: "reject",
            reason_code: "off_brand",
            note: "Wrong colours",
        });
        expect(screen.getByTestId("review-decided").textContent).toContain(
            "Off brand",
        );
    });

    it("asks for changes the same way, and reuses the key when the answer was lost", async () => {
        let attempt = 0;
        const api = installFakeApi({
            ...base([pack("sent", [item(I1)])]),
            [DECIDE(I1)]: () => {
                attempt += 1;
                return attempt === 1
                    ? {
                          status: 500,
                          error: { code: "server", message: "Try later" },
                      }
                    : {
                          data: {
                              item: item(I1, {
                                  status: "revise_requested",
                                  reason_code: "wrong_angle",
                                  note: "More family",
                              }),
                          },
                      };
            },
        });
        mount();
        fireEvent.click(await screen.findByTestId("decide-revise"));
        fireEvent.change(screen.getByTestId("review-reason"), {
            target: { value: "wrong_angle" },
        });
        fireEvent.change(screen.getByTestId("review-note"), {
            target: { value: "More family" },
        });
        fireEvent.click(screen.getByTestId("review-continue"));
        fireEvent.click(await screen.findByTestId("review-confirm-yes"));
        expect((await screen.findByTestId("review-error")).textContent).toBe(
            "Try later",
        );
        // The form comes back with its content; confirming again repeats the same write with the same key.
        fireEvent.click(screen.getByTestId("review-continue"));
        fireEvent.click(await screen.findByTestId("review-confirm-yes"));
        await waitFor(() =>
            expect(screen.getByTestId("review-status").textContent).toBe(
                "Changes requested",
            ),
        );
        const keys = api.calls
            .filter((c) => c.method === "POST")
            .map((c) => c.headers["idempotency-key"]);
        expect(keys).toHaveLength(2);
        expect(keys[0]).toBe(keys[1]);
    });

    it("shows a server refusal in the person's words, for a viewer who may only read", async () => {
        installFakeApi({
            ...base([pack("sent", [item(I1)])]),
            [DECIDE(I1)]: () => ({
                status: 403,
                error: {
                    code: "forbidden",
                    message:
                        "Your account may read this pack but not decide on it.",
                },
            }),
        });
        mount();
        fireEvent.click(await screen.findByTestId("decide-approve"));
        fireEvent.click(screen.getByTestId("review-confirm-yes"));
        expect((await screen.findByTestId("review-error")).textContent).toBe(
            "Your account may read this pack but not decide on it.",
        );
        expect(screen.getByTestId("review-status").textContent).toBe("Waiting");
    });

    it("shows a decided pack read-only and explains a pack that is not open", async () => {
        installFakeApi(
            base([
                pack("decided", [item(I1, { status: "approved" })]),
                pack("draft", [item(I2)]),
            ]),
        );
        mount();
        await screen.findAllByTestId("review-pack");
        expect(screen.getAllByTestId("review-item")).toHaveLength(2);
        expect(screen.queryByTestId("decide-approve")).toBeNull();
        expect(
            screen.getByText("This pack is not open for decisions."),
        ).toBeTruthy();
    });

    it("has an honest empty state, a staff explanation and a load failure", async () => {
        installFakeApi(base([]));
        const a = mount();
        expect(await screen.findByText("Nothing to review yet")).toBeTruthy();
        a.unmount();
        const calls = installFakeApi({
            "GET /auth/me": () => ({ data: OWNER }),
        });
        const b = mount();
        expect(
            await screen.findByText("Only the client reviews and decides"),
        ).toBeTruthy();
        expect(calls.calls.some((c) => c.path.startsWith("/portal"))).toBe(
            false,
        );
        b.unmount();
        installFakeApi({
            "GET /auth/me": () => ({ data: VIEWER }),
            "GET /portal/review-packs": () => ({
                status: 500,
                error: { code: "boom", message: "Down" },
            }),
        });
        mount();
        expect(
            await screen.findByText("The review packs could not be loaded."),
        ).toBeTruthy();
    });

    it("reads right to left in Sorani", async () => {
        installFakeApi(base([pack("sent", [item(I1)])]));
        mount("ckb");
        expect((await screen.findByTestId("decide-approve")).textContent).toBe(
            "پەسەندکردن",
        );
        expect(document.documentElement.dir).toBe("rtl");
        expect(document.documentElement.lang).toBe("ckb");
    });
});
