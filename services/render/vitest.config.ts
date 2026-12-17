import { defineConfig } from "vitest/config";

export default defineConfig({
  test: {
    // Render tests drive a real Chromium; give them room.
    testTimeout: 60_000,
    hookTimeout: 60_000,
  },
});
