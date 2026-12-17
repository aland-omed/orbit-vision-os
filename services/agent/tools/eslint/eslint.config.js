// ESLint for services/agent (run from services/agent: `npm run lint`). Mirrors frontend/tools/eslint:
// type-aware rules use TypeScript 6.0.3 installed here, because typescript-eslint needs the
// TypeScript JS API that TypeScript 7 lacks.
import js from "@eslint/js";
import globals from "globals";
import tseslint from "typescript-eslint";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("../..", import.meta.url));

export default tseslint.config(
  { basePath: root, ignores: ["dist/**", "tools/**", "var/**", "node_modules/**"] },
  {
    basePath: root,
    files: ["src/**/*.ts", "scripts/**/*.ts"],
    extends: [js.configs.recommended, ...tseslint.configs.recommendedTypeChecked],
    languageOptions: {
      globals: { ...globals.node },
      parserOptions: { projectService: true, tsconfigRootDir: root },
    },
    rules: {
      "@typescript-eslint/no-explicit-any": "error",
      "@typescript-eslint/no-unused-vars": ["error", { argsIgnorePattern: "^_", varsIgnorePattern: "^_" }],
      "@typescript-eslint/consistent-type-imports": "error",
      "@typescript-eslint/no-floating-promises": "error",
      // SDK hooks, canUseTool, sinks and MCP handlers must return promises whether or not they await.
      "@typescript-eslint/require-await": "off",
    },
  },
  {
    // Vitest asymmetric matchers (expect.objectContaining, expect.stringContaining) are typed any.
    basePath: root,
    files: ["src/**/*.test.ts"],
    rules: { "@typescript-eslint/no-unsafe-assignment": "off" },
  },
);
