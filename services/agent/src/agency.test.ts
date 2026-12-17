import { describe, expect, it } from "vitest";
import { agencyFromEnv, agencyLine } from "./agency.js";

describe("agency identity", () => {
  it("uses the configured agency name and location", () => {
    const agency = agencyFromEnv({ ORBIT_AGENCY_NAME: "Zagros Creative", ORBIT_AGENCY_LOCATION: "Erbil" });
    expect(agencyLine("Writer", agency)).toBe("You are the Writer of Zagros Creative, a digital marketing agency in Erbil.");
  });

  it("falls back to defaults when unset or blank", () => {
    expect(agencyFromEnv({ ORBIT_AGENCY_NAME: "  " })).toEqual({ name: "Orbit Studio", location: "Kurdistan Region of Iraq" });
  });
});
