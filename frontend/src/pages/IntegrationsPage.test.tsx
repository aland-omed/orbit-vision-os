import { render, screen, within } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { I18nProvider } from "../i18n/i18n";
import { IntegrationsPage } from "./IntegrationsPage";

describe("integrations page", () => {
    it("shows every platform in labelled test mode with a reason, and no connected state", () => {
        render(<I18nProvider><IntegrationsPage /></I18nProvider>);
        const cards = screen.getAllByTestId("integration-card");
        expect(cards.map((c) => c.getAttribute("data-platform"))).toEqual(["meta", "tiktok", "youtube", "google_ads", "meta_ad_library", "google_trends", "brave_search"]);
        for (const card of cards) {
            expect(within(card).getByTestId("test-mode-label").textContent).toBe("Test mode");
            expect(within(card).getByText("Not connected")).toBeTruthy();
            const connect = within(card).getByRole<HTMLButtonElement>("button", { name: "Connect" });
            expect(connect.disabled).toBe(true);
            expect(connect.getAttribute("aria-describedby")).toBeTruthy();
        }
        const meta = screen.getAllByTestId("integration-card")[0]!;
        expect(meta.textContent).toContain("developer app has not been created");
        expect(meta.textContent).toContain("not recorded (the app has not been created)");
        expect(screen.queryByText(/^connected$/i)).toBeNull();
    });
});
