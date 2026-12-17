import { z } from "zod";

// The agency that runs this installation (docs/AGENTS.md, "System prompt structure"). Laravel
// fills the same placeholders in stored role prompts from config('orbit.agency').
const AgencySchema = z.object({
  ORBIT_AGENCY_NAME: z.string().trim().min(1).catch("Orbit Studio").default("Orbit Studio"),
  ORBIT_AGENCY_LOCATION: z.string().trim().min(1).catch("Kurdistan Region of Iraq").default("Kurdistan Region of Iraq"),
});

export interface Agency {
  name: string;
  location: string;
}

export function agencyFromEnv(source: Record<string, string | undefined> = process.env): Agency {
  const parsed = AgencySchema.parse({ ORBIT_AGENCY_NAME: source.ORBIT_AGENCY_NAME, ORBIT_AGENCY_LOCATION: source.ORBIT_AGENCY_LOCATION });
  return { name: parsed.ORBIT_AGENCY_NAME, location: parsed.ORBIT_AGENCY_LOCATION };
}

export function agencyLine(title: string, agency: Agency = agencyFromEnv()): string {
  return `You are the ${title} of ${agency.name}, a digital marketing agency in ${agency.location}.`;
}
