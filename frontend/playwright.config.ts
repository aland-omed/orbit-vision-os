import { defineConfig, devices } from "@playwright/test";

// Flows run against the real stack: Vite on 5173 proxying Laravel on 8000 and Reverb on 8080.
// Start them first (see docs/TESTING.md); nothing here is mocked.
export default defineConfig({
  testDir: "e2e",
  timeout: 90_000,
  workers: 1,
  reporter: [["list"]],
  use: {
    baseURL: process.env.BASE_URL ?? "http://127.0.0.1:5173",
    ...devices["Desktop Chrome"],
    colorScheme: "dark",
    trace: "off",
  },
});
