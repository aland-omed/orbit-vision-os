import type { ReactElement } from "react";
import { render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { MemoryRouter } from "react-router";
import { AuthProvider } from "../auth/auth";
import { I18nProvider } from "../i18n/i18n";
import { ClientsProvider } from "../state/clients";
import { CLIENT, installFakeApi, OWNER } from "../test/fakeApi";
import { ApprovalsPage } from "./ApprovalsPage";
import { ProducerPage } from "./ProducerPage";
import { ResearchPage } from "./ResearchPage";
import { SecurityPage } from "./SecurityPage";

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
    permissions: [...OWNER.permissions, "view-office", "control-ai"],
};
const base = {
    "GET /auth/me": () => ({ data: owner }),
    "GET /clients": () => ({ data: [CLIENT] }),
};

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});

describe("pages that used to say Not built yet", () => {
    it("Approvals says none are waiting instead of a placeholder", async () => {
        installFakeApi(base);
        mount(<ApprovalsPage />);
        expect(
            await screen.findByText("No approvals are waiting."),
        ).toBeTruthy();
        expect(screen.queryByText("Not built yet")).toBeNull();
    });

    it("Research lists the stored research tasks", async () => {
        installFakeApi({
            ...base,
            "GET /research-tasks": () => ({
                data: {
                    tasks: [
                        {
                            id: "t1",
                            sector: "food",
                            title: "Ramadan menus",
                            instructions: "Collect three menus.",
                            assignee_user_id: null,
                            due_at: "2026-11-10T09:00:00Z",
                            status: "open",
                            capture: null,
                            iso_week: "2026-W46",
                        },
                    ],
                },
            }),
        });
        mount(<ResearchPage />);
        expect(await screen.findByText("Ramadan menus")).toBeTruthy();
        expect(screen.getByText("Open")).toBeTruthy();
    });

    it("Production shows this week's capacity per person", async () => {
        installFakeApi({
            ...base,
            "GET /production/capacity": () => ({
                data: {
                    week_start: "2026-11-02",
                    people: [
                        {
                            user_id: "u1",
                            name: "Sara",
                            role: "videographer",
                            available_hours: 32,
                            booked_hours: 8,
                            free_hours: 24,
                            shoot_days_available: 4,
                            shoot_days_booked: 1,
                            days: [],
                        },
                    ],
                },
            }),
        });
        mount(<ProducerPage />);
        expect(
            await screen.findByText("Capacity for the week of 2026-11-02"),
        ).toBeTruthy();
        expect(screen.getByText("24 h")).toBeTruthy();
    });

    it("Security names the emergency stop and says the audits are files, not app data", async () => {
        installFakeApi(base);
        mount(<SecurityPage />);
        expect(await screen.findByText("Emergency stop")).toBeTruthy();
        expect(
            screen.getByText("The AI work state could not be read."),
        ).toBeTruthy();
        expect(
            screen.getByText(/docs\/evidence\/phase-8\/security/),
        ).toBeTruthy();
    });
});
