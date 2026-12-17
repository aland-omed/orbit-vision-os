// ESLint for frontend/ (run from frontend/: `npm run lint`). Type-aware rules use TypeScript 6.0.3
// installed here, because typescript-eslint needs the TypeScript JS API that TypeScript 7 lacks.
import js from "@eslint/js";
import reactHooks from "eslint-plugin-react-hooks";
import globals from "globals";
import tseslint from "typescript-eslint";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("../..", import.meta.url));

export default tseslint.config(
  { basePath: root, ignores: ["dist/**", "tools/**", "test-results/**", "node_modules/**"] },
  {
    basePath: root,
    files: ["src/**/*.{ts,tsx}", "e2e/**/*.ts", "vite.config.ts", "playwright.config.ts"],
    extends: [js.configs.recommended, ...tseslint.configs.recommendedTypeChecked],
    plugins: { "react-hooks": reactHooks },
    languageOptions: {
      globals: { ...globals.browser },
      parserOptions: { projectService: true, tsconfigRootDir: root },
    },
    rules: {
      ...reactHooks.configs.recommended.rules,
      "@typescript-eslint/no-explicit-any": "error",
      "@typescript-eslint/no-unused-vars": ["error", { argsIgnorePattern: "^_", varsIgnorePattern: "^_" }],
      "@typescript-eslint/consistent-type-imports": "error",
    },
  },
  {
    // Node-side files: Playwright specs and config use e2e/tsconfig.json (Node types).
    basePath: root,
    files: ["e2e/**/*.ts", "playwright.config.ts"],
    languageOptions: { globals: { ...globals.node }, parserOptions: { projectService: false, project: ["./e2e/tsconfig.json"], tsconfigRootDir: root } },
  },
);
