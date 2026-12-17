import tailwindcss from "@tailwindcss/vite";
import react from "@vitejs/plugin-react";
import { defineConfig } from "vitest/config";

// Tests format times in the agency time zone (src/i18n/i18n.tsx, AGENCY_TIME_ZONE); pin the
// test process to it so results do not depend on the machine's own zone.
if (process.env.VITEST) process.env.TZ = "Asia/Baghdad";

// The SPA talks to Laravel through /api/v1 and authorizes Reverb channels through /broadcasting/auth.
// In development Vite proxies both to `php artisan serve`, so the session and XSRF cookies are
// same-origin. Env is read from the repository root; Vite exposes only VITE_-prefixed values
// (the public Reverb key, host, port and scheme), never the server secrets in the same file.
export default defineConfig({
  envDir: "..",
  envPrefix: "VITE_",
  plugins: [react(), tailwindcss()],
  server: {
    proxy: {
      "/api": "http://127.0.0.1:8000",
      "/broadcasting": "http://127.0.0.1:8000",
      "/up": "http://127.0.0.1:8000",
    },
  },
  test: {
    environment: "jsdom",
    include: ["src/**/*.test.{ts,tsx}"],
    setupFiles: ["src/test/setup.ts"],
    restoreMocks: true,
  },
});
