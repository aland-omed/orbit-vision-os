import { render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router";
import { describe, expect, it } from "vitest";
import { I18nProvider, type Locale } from "../i18n/i18n";
import { type ModulePage as ModulePageType, PAGES } from "../modules";
import { ModulePage } from "./ModulePage";

// Every page in the plan is built now, so the "arrives in" state is checked on a page shaped like one that is not.
const UNBUILT: ModulePageType = { ...(PAGES.find((p) => p.id === "research") as ModulePageType), delivery: { phase: 7, steps: ["p7.radar"] } };

function renderPage(id: string, locale: Locale = "en") {
  const page = id === "unbuilt" ? UNBUILT : PAGES.find((p) => p.id === id);
  if (!page) throw new Error(id);
  return render(
    <I18nProvider initial={locale}>
      <MemoryRouter>
        <ModulePage page={page} />
      </MemoryRouter>
    </I18nProvider>,
  );
}

describe("ModulePage", () => {
  it("names the phase and step that deliver a page that is not built", () => {
    renderPage("unbuilt");
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Research");
    expect(screen.getByTestId("module-delivery").textContent).toBe("Arrives in phase 7, step p7.radar");
    expect(screen.getByText(/Structured research tasks/, { selector: "p" })).toBeTruthy();
    // No charts or tables pretending to hold data.
    expect(document.querySelector("svg[role=img], canvas, table")).toBeNull();
  });

  it("says plainly when no step delivers a page yet", () => {
    renderPage("settings");
    expect(screen.getByTestId("module-delivery").textContent).toBe("Not scheduled in the plan yet");
  });

  it("renders in Sorani with the step key kept in Latin", () => {
    renderPage("unbuilt", "ckb");
    expect(document.documentElement.dir).toBe("rtl");
    const delivery = screen.getByTestId("module-delivery");
    expect(delivery.textContent).toContain("p7.radar");
    expect(delivery.querySelector("code")?.getAttribute("dir")).toBe("ltr");
  });
});
