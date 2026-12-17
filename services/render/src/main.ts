import { serve } from "@hono/node-server";
import pino from "pino";
import { createApp } from "./app.js";
import { loadEnv } from "./env.js";
import { Renderer } from "./renderer.js";

const log = pino({ base: { service: "render" } });
const env = loadEnv();
const renderer = new Renderer(env.TEMPLATES_REPO_PATH, env.RENDER_POOL_SIZE);

const server = serve({ fetch: createApp(env, renderer).fetch, hostname: "127.0.0.1", port: env.RENDER_PORT }, (info) => {
  log.info({ port: info.port, pool: env.RENDER_POOL_SIZE }, "render service listening");
});

for (const signal of ["SIGINT", "SIGTERM"] as const) {
  process.on(signal, () => {
    server.close();
    void renderer.close().finally(() => process.exit(0));
  });
}
