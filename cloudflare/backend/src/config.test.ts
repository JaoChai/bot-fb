import type { WorkerConfig } from "cf/config";
import { describe, expect, it } from "vitest";
import configFn from "../cloudflare.config";

const FORBIDDEN_SECRET_KEYS = [
  "APP_KEY",
  "DB_URL",
  "JINA_API_KEY",
  "MHHA_ACC_DATABASE_URL",
  "OPENROUTER_API_KEY",
  "R2_ACCESS_KEY_ID",
  "R2_BUCKET",
  "R2_ENDPOINT",
  "R2_SECRET_ACCESS_KEY",
  "R2_URL",
  "REVERB_APP_ID",
  "REVERB_APP_KEY",
  "REVERB_APP_SECRET",
  "SENTRY_LARAVEL_DSN",
  "FACEBOOK_APP_SECRET",
  "TELEGRAM_ALERT_WEBHOOK_SECRET",
  "ACCOUNT_DELIVERY_ENABLED",
  "ACCOUNT_DELIVERY_MAX_QTY",
  "BOT26_COMMERCE_SAFETY_MODE",
  "CUSTOMER_FOLLOW_UP_AUTOMATIC_BOT_IDS",
  "CUSTOMER_FOLLOW_UP_LINE_RESERVE",
  "ORDER_PAYLOAD_ENABLED",
  "PROCESS_LINE_PIPELINE_BOT_IDS",
  "WEBHOOK_PIPELINE_V2_BOT_IDS",
];

const EXPECTED_PROD_PLAIN_TEXT_KEYS = [
  "APP_DEBUG",
  "APP_ENV",
  "APP_NAME",
  "APP_URL",
  "BCRYPT_ROUNDS",
  "BROADCAST_CONNECTION",
  "CACHE_PREFIX",
  "CACHE_STORE",
  "CLOUDFLARE_CONTAINER",
  "CORS_ALLOWED_ORIGINS",
  "CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL",
  "CUSTOMER_FOLLOW_UP_DECISIONS_MODEL",
  "DB_CONNECTION",
  "DB_EMULATE_PREPARES",
  "DB_PERSISTENT",
  "DB_QUEUE_RETRY_AFTER",
  "DB_SSLMODE",
  "EMBEDDING_DIMENSIONS",
  "EMBEDDING_MODEL",
  "ENABLE_QUEUE_WORKERS",
  "ENABLE_SCHEDULER",
  "FILESYSTEM_DISK",
  "LOG_CHANNEL",
  "LOG_LEVEL",
  "LOG_STACK",
  "OPENROUTER_BASE_URL",
  "OPENROUTER_DEFAULT_MODEL",
  "OPENROUTER_TIMEOUT",
  "PROCESS_LINE_PIPELINE_ENABLED",
  "QUEUE_CONNECTION",
  "QUEUE_LLM_SPLIT_ENABLED",
  "RAG_CRAG_ENABLED",
  "RAG_CRAG_MODE",
  "RAG_MAX_CONTEXT_CHARS",
  "RAG_MAX_RESULTS",
  "RAG_RERANK_CANDIDATES",
  "RAG_RERANKER_PROVIDER",
  "RAG_RERANKING_ENABLED",
  "RAG_RERANK_TOP_N",
  "RAG_THRESHOLD",
  "REGISTRATION_OPEN",
  "REVERB_ALLOWED_ORIGINS",
  "REVERB_HOST",
  "REVERB_PORT",
  "REVERB_SCALING_ENABLED",
  "REVERB_SCHEME",
  "REVERB_WS_HOSTS",
  "RUN_MIGRATIONS_ON_BOOT",
  "SANCTUM_STATEFUL_DOMAINS",
  "SENTRY_TRACES_SAMPLE_RATE",
  "SESSION_DRIVER",
  "SUPPORT_ROUTER_KB_SHADOW",
  "SUPPORT_ROUTER_THRESHOLD",
  "TRUSTED_PROXIES",
  "WEBHOOK_PIPELINE_V2_ENABLED",
];

const EXPECTED_STAGING_PLAIN_TEXT_KEYS = [
  "APP_DEBUG",
  "APP_ENV",
  "BROADCAST_CONNECTION",
  "CACHE_PREFIX",
  "CACHE_STORE",
  "CLOUDFLARE_CONTAINER",
  "CORS_ALLOWED_ORIGINS",
  "DB_CONNECTION",
  "DB_PERSISTENT",
  "ENABLE_QUEUE_WORKERS",
  "ENABLE_SCHEDULER",
  "FILESYSTEM_DISK",
  "QUEUE_CONNECTION",
  "REGISTRATION_OPEN",
  "REVERB_ALLOWED_ORIGINS",
  "REVERB_HOST",
  "REVERB_PORT",
  "REVERB_SCALING_ENABLED",
  "REVERB_SCHEME",
  "REVERB_WS_HOSTS",
  "RUN_MIGRATIONS_ON_BOOT",
  "SANCTUM_STATEFUL_DOMAINS",
  "SESSION_DRIVER",
  "TRUSTED_PROXIES",
];

function extractTextVars(env: Record<string, unknown> | undefined): Record<string, string> {
  const result: Record<string, string> = {};
  for (const [key, value] of Object.entries(env ?? {})) {
    if (value && typeof value === "object" && (value as { type?: string }).type === "text") {
      result[key] = (value as { value: string }).value;
    }
  }
  return result;
}

describe("cloudflare/backend config", () => {
  it.each([
    undefined,
    "standby",
    "cutover-app",
    "cutover-active",
    "live",
    "staging",
    "staging-rehearsal",
  ] as const)("preserves shared invariants, cron, OC/WNAM regions, and zero secrets in mode=%s", (mode) => {
    const config = configFn({ mode, isPreview: false });
    const worker: WorkerConfig = config.worker;
    const textVars = extractTextVars(worker.env);
    const backendExport = worker.exports?.BackendContainer as {
      type: string;
      storage: string;
      container?: {
        name: string;
        image: { dockerfile: string; buildContext: string };
        instanceType: string;
        maxInstances: number;
        schedulingPolicy: string;
        constraints: { regions: string[] };
        observability?: { logs?: { enabled?: boolean } };
      };
    };

    expect(worker.compatibilityDate).toBe("2026-12-09");
    expect(worker.entrypoint).toBe("src/index.ts");
    expect(worker.observability).toEqual({ enabled: true });
    expect(worker.workersDev).toBe(true);
    expect(worker.previewUrls).toBe(true);
    if (mode === "staging") {
      expect(worker.triggers).toBeUndefined();
    } else {
      expect(worker.triggers).toEqual([{ type: "scheduled", schedule: "* * * * *" }]);
    }
    expect(textVars.REVERB_HOST).toBe("127.0.0.1");
    expect(textVars.REVERB_PORT).toBe("8081");
    expect(textVars.REVERB_SCHEME).toBe("http");
    expect(textVars.REVERB_SCALING_ENABLED).toBe("false");

    expect(config.containers).toEqual([backendExport.container]);
    expect(backendExport.type).toBe("durable-object");
    expect(backendExport.storage).toBe("sqlite");
    expect(backendExport.container?.image).toEqual({
      dockerfile: "./Dockerfile",
      buildContext: "../..",
    });
    expect(backendExport.container?.instanceType).toBe("basic");
    expect(backendExport.container?.maxInstances).toBe(1);
    expect(backendExport.container?.schedulingPolicy).toBe("default");
    expect(backendExport.container?.constraints.regions).toEqual(["OC", "WNAM"]);
    expect(backendExport.container?.constraints.regions).not.toContain("APAC");
    expect(backendExport.container?.observability).toEqual({ logs: { enabled: true } });

    expect(worker.env?.CONTAINER).toEqual({
      type: "durable-object",
      worker: worker.name,
      exportName: "BackendContainer",
    });

    expect(textVars.RUN_MIGRATIONS_ON_BOOT).toBe("false");
    expect(textVars.REGISTRATION_OPEN).toBe("false");
    expect(textVars.DB_PERSISTENT).toBe("false");
    expect(textVars.FILESYSTEM_DISK).toBe("r2");
    expect(textVars.CACHE_STORE).toBe("file");
    expect(textVars.SESSION_DRIVER).toBe("cookie");
    expect(textVars.QUEUE_CONNECTION).toBe("database");
    expect(textVars.TRUSTED_PROXIES).toBe("*");

    const envKeys = Object.keys(worker.env ?? {});
    for (const secretKey of FORBIDDEN_SECRET_KEYS) {
      expect(envKeys).not.toContain(secretKey);
    }
  });

  it.each([undefined, "standby"] as const)(
    "defaults to fail-closed standby mode with 55 exact prod vars when mode=%s",
    (mode) => {
      const config = configFn({ mode, isPreview: false });
      const worker: WorkerConfig = config.worker;
      const textVars = extractTextVars(worker.env);
      const backendExport = worker.exports?.BackendContainer as {
        container?: { name: string };
      };

      expect(worker.name).toBe("bot-fb-backend");
      expect(backendExport.container?.name).toBe("bot-fb-backend-backendcontainer");
      expect(worker.domains).toEqual(["pre-api.botjao.com"]);

      expect(textVars.ENABLE_SCHEDULER).toBe("false");
      expect(textVars.ENABLE_QUEUE_WORKERS).toBe("false");
      expect(textVars.APP_ENV).toBe("production");
      expect(textVars.APP_DEBUG).toBe("false");
      expect(textVars.APP_URL).toBe("https://pre-api.botjao.com");
      expect(textVars.CORS_ALLOWED_ORIGINS).toBe("https://pre-app.botjao.com");
      expect(textVars.CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL).toBe("https://pre-app.botjao.com");
      expect(textVars.SANCTUM_STATEFUL_DOMAINS).toBe("pre-app.botjao.com");
      expect(textVars.REVERB_HOST).toBe("127.0.0.1");
      expect(textVars.REVERB_PORT).toBe("8081");
      expect(textVars.REVERB_SCHEME).toBe("http");
      expect(textVars.REVERB_WS_HOSTS).toBe("pre-ws.botjao.com");
      expect(textVars.REVERB_ALLOWED_ORIGINS).toBe("pre-app.botjao.com");
      expect(textVars.CUSTOMER_FOLLOW_UP_DECISIONS_MODEL).toBe("google/gemini-decision-2");

      expect(Object.keys(textVars).sort()).toEqual([...EXPECTED_PROD_PLAIN_TEXT_KEYS].sort());
      expect(Object.keys(textVars)).toHaveLength(55);
    },
  );

  it("configures cutover-app mode (S3a / R2-1) with live URLs, worker OFF, and pre-api domain only", () => {
    const config = configFn({ mode: "cutover-app", isPreview: false });
    const textVars = extractTextVars(config.worker.env);

    expect(config.worker.name).toBe("bot-fb-backend");
    expect(config.worker.domains).toEqual(["pre-api.botjao.com"]);
    expect(textVars.ENABLE_SCHEDULER).toBe("false");
    expect(textVars.ENABLE_QUEUE_WORKERS).toBe("false");
    expect(textVars.APP_URL).toBe("https://api.botjao.com");
    expect(textVars.CORS_ALLOWED_ORIGINS).toBe("https://www.botjao.com");
    expect(textVars.CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL).toBe("https://www.botjao.com");
    expect(textVars.SANCTUM_STATEFUL_DOMAINS).toBe("www.botjao.com");
    expect(textVars.REVERB_HOST).toBe("127.0.0.1");
    expect(textVars.REVERB_PORT).toBe("8081");
    expect(textVars.REVERB_SCHEME).toBe("http");
    expect(textVars.REVERB_WS_HOSTS).toBe("ws.botjao.com");
    expect(textVars.REVERB_ALLOWED_ORIGINS).toBe("www.botjao.com");
    expect(textVars.CUSTOMER_FOLLOW_UP_DECISIONS_MODEL).toBe("google/gemini-decision-2");
    expect(Object.keys(textVars)).toHaveLength(55);
  });

  it("configures cutover-active mode (S3b) with worker ON and pre-api domain only", () => {
    const config = configFn({ mode: "cutover-active", isPreview: false });
    const textVars = extractTextVars(config.worker.env);

    expect(config.worker.name).toBe("bot-fb-backend");
    expect(config.worker.domains).toEqual(["pre-api.botjao.com"]);
    expect(textVars.ENABLE_SCHEDULER).toBe("true");
    expect(textVars.ENABLE_QUEUE_WORKERS).toBe("true");
    expect(textVars.APP_URL).toBe("https://api.botjao.com");
    expect(textVars.CORS_ALLOWED_ORIGINS).toBe("https://www.botjao.com");
    expect(textVars.CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL).toBe("https://www.botjao.com");
    expect(textVars.SANCTUM_STATEFUL_DOMAINS).toBe("www.botjao.com");
    expect(textVars.REVERB_HOST).toBe("127.0.0.1");
    expect(textVars.REVERB_PORT).toBe("8081");
    expect(textVars.REVERB_SCHEME).toBe("http");
    expect(textVars.REVERB_WS_HOSTS).toBe("ws.botjao.com");
    expect(textVars.REVERB_ALLOWED_ORIGINS).toBe("www.botjao.com");
    expect(textVars.CUSTOMER_FOLLOW_UP_DECISIONS_MODEL).toBe("google/gemini-decision-2");
    expect(Object.keys(textVars)).toHaveLength(55);
  });

  it("configures live mode (S4) with pre-api + api + ws.botjao.com and worker ON", () => {
    const config = configFn({ mode: "live", isPreview: false });
    const textVars = extractTextVars(config.worker.env);

    expect(config.worker.name).toBe("bot-fb-backend");
    expect(config.worker.domains).toEqual(["pre-api.botjao.com", "api.botjao.com", "ws.botjao.com"]);
    expect(textVars.ENABLE_SCHEDULER).toBe("true");
    expect(textVars.ENABLE_QUEUE_WORKERS).toBe("true");
    expect(textVars.APP_URL).toBe("https://api.botjao.com");
    expect(textVars.CORS_ALLOWED_ORIGINS).toBe("https://www.botjao.com");
    expect(textVars.CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL).toBe("https://www.botjao.com");
    expect(textVars.SANCTUM_STATEFUL_DOMAINS).toBe("www.botjao.com");
    expect(textVars.REVERB_HOST).toBe("127.0.0.1");
    expect(textVars.REVERB_PORT).toBe("8081");
    expect(textVars.REVERB_SCHEME).toBe("http");
    expect(textVars.REVERB_WS_HOSTS).toBe("ws.botjao.com");
    expect(textVars.REVERB_ALLOWED_ORIGINS).toBe("www.botjao.com");
    expect(textVars.CUSTOMER_FOLLOW_UP_DECISIONS_MODEL).toBe("google/gemini-decision-2");
    expect(Object.keys(textVars)).toHaveLength(55);
  });

  it("configures staging mode with exact staging container name, no cron, and 24 vars (no APP_URL)", () => {
    const config = configFn({ mode: "staging", isPreview: false });
    const worker: WorkerConfig = config.worker;
    const textVars = extractTextVars(worker.env);
    const backendExport = worker.exports?.BackendContainer as {
      container?: { name: string };
    };

    expect(worker.name).toBe("bot-fb-backend-staging");
    expect(backendExport.container?.name).toBe("bot-fb-backend-staging-backendcontainer-staging");
    expect(worker.domains).toEqual(["cf-api.botjao.com", "cf-ws.botjao.com"]);
    expect(worker.triggers).toBeUndefined();
    expect(worker.env).not.toHaveProperty("APP_URL");

    expect(textVars.APP_ENV).toBe("staging");
    expect(textVars.APP_DEBUG).toBe("true");
    expect(textVars.CACHE_PREFIX).toBe("botfb_cf_staging_");
    expect(textVars.ENABLE_SCHEDULER).toBe("true");
    expect(textVars.ENABLE_QUEUE_WORKERS).toBe("true");
    expect(textVars.REVERB_ALLOWED_ORIGINS).toBe("cf-app.botjao.com");
    expect(textVars.REVERB_WS_HOSTS).toBe("cf-ws.botjao.com");
    expect(Object.keys(textVars).sort()).toEqual([...EXPECTED_STAGING_PLAIN_TEXT_KEYS].sort());
    expect(Object.keys(textVars)).toHaveLength(24);
  });

  it("configures staging-rehearsal mode (RH-5) matching staging except rehearsal domain", () => {
    const staging = configFn({ mode: "staging", isPreview: false });
    const rehearsal = configFn({ mode: "staging-rehearsal", isPreview: false });

    expect(rehearsal.worker.name).toBe("bot-fb-backend-staging");
    expect(rehearsal.worker.domains).toEqual([
      "cf-api.botjao.com",
      "cf-ws.botjao.com",
      "rehearsal-cutover.botjao.com",
    ]);
    expect(rehearsal.worker.triggers).toEqual([{ type: "scheduled", schedule: "* * * * *" }]);
    expect(rehearsal.worker.env).not.toHaveProperty("APP_URL");
    expect(extractTextVars(rehearsal.worker.env)).toEqual(extractTextVars(staging.worker.env));
  });

  it.each(["production", "invalid"])("throws on unknown mode %s", (mode) => {
    expect(() => configFn({ mode, isPreview: false })).toThrow(/Unknown mode/);
  });
});