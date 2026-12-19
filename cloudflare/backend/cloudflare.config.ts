import { bindings, defineConfig, defineContainer, exports, triggers } from "cf/config";

export default defineConfig(({ mode }) => {
  const resolvedMode = mode ?? "standby";

  let workerName: string;
  let containerName: string;
  let domains: string[];
  let envVars: Record<string, ReturnType<typeof bindings.text>>;

  switch (resolvedMode) {
    case "standby":
    case "cutover-app":
    case "cutover-active":
    case "live": {
      const useLiveUrls = resolvedMode !== "standby";
      const workerEnabled = resolvedMode === "cutover-active" || resolvedMode === "live";
      workerName = "bot-fb-backend";
      containerName = "bot-fb-backend-backendcontainer";
      domains =
        resolvedMode === "live"
          ? ["pre-api.botjao.com", "api.botjao.com", "ws.botjao.com"]
          : ["pre-api.botjao.com"];
      envVars = {
        APP_DEBUG: bindings.text("false"),
        APP_ENV: bindings.text("production"),
        APP_NAME: bindings.text("BotFacebook"),
        APP_URL: bindings.text(
          useLiveUrls ? "https://api.botjao.com" : "https://pre-api.botjao.com",
        ),
        BCRYPT_ROUNDS: bindings.text("12"),
        BROADCAST_CONNECTION: bindings.text("reverb"),
        CACHE_PREFIX: bindings.text("botfb_cf_"),
        CACHE_STORE: bindings.text("file"),
        CLOUDFLARE_CONTAINER: bindings.text("true"),
        CORS_ALLOWED_ORIGINS: bindings.text(
          useLiveUrls ? "https://www.botjao.com" : "https://pre-app.botjao.com",
        ),
        CUSTOMER_FOLLOW_UP_ADMIN_WEB_URL: bindings.text(
          useLiveUrls ? "https://www.botjao.com" : "https://pre-app.botjao.com",
        ),
        CUSTOMER_FOLLOW_UP_DECISIONS_MODEL: bindings.text("google/gemini-decision-2"),
        DB_CONNECTION: bindings.text("pgsql"),
        DB_EMULATE_PREPARES: bindings.text("true"),
        DB_PERSISTENT: bindings.text("false"),
        DB_QUEUE_RETRY_AFTER: bindings.text("360"),
        DB_SSLMODE: bindings.text("require"),
        EMBEDDING_DIMENSIONS: bindings.text("1536"),
        EMBEDDING_MODEL: bindings.text("openai/text-embedding-3-small"),
        ENABLE_QUEUE_WORKERS: bindings.text(workerEnabled ? "true" : "false"),
        ENABLE_SCHEDULER: bindings.text(workerEnabled ? "true" : "false"),
        FILESYSTEM_DISK: bindings.text("r2"),
        LOG_CHANNEL: bindings.text("stack"),
        LOG_LEVEL: bindings.text("warning"),
        LOG_STACK: bindings.text("stderr"),
        OPENROUTER_BASE_URL: bindings.text("https://openrouter.ai/api/v1"),
        OPENROUTER_DEFAULT_MODEL: bindings.text("anthropic/claude-3.5-sonnet"),
        OPENROUTER_TIMEOUT: bindings.text("45"),
        PROCESS_LINE_PIPELINE_ENABLED: bindings.text("true"),
        QUEUE_CONNECTION: bindings.text("database"),
        QUEUE_LLM_SPLIT_ENABLED: bindings.text("true"),
        RAG_CRAG_ENABLED: bindings.text("true"),
        RAG_CRAG_MODE: bindings.text("heuristics"),
        RAG_MAX_CONTEXT_CHARS: bindings.text("6000"),
        RAG_MAX_RESULTS: bindings.text("5"),
        RAG_RERANK_CANDIDATES: bindings.text("20"),
        RAG_RERANKER_PROVIDER: bindings.text("jina"),
        RAG_RERANKING_ENABLED: bindings.text("false"),
        RAG_RERANK_TOP_N: bindings.text("5"),
        RAG_THRESHOLD: bindings.text("0.70"),
        REGISTRATION_OPEN: bindings.text("false"),
        REVERB_ALLOWED_ORIGINS: bindings.text(
          useLiveUrls ? "www.botjao.com" : "pre-app.botjao.com",
        ),
        REVERB_HOST: bindings.text("127.0.0.1"),
        REVERB_PORT: bindings.text("8081"),
        REVERB_SCALING_ENABLED: bindings.text("false"),
        REVERB_SCHEME: bindings.text("http"),
        REVERB_WS_HOSTS: bindings.text(useLiveUrls ? "ws.botjao.com" : "pre-ws.botjao.com"),
        RUN_MIGRATIONS_ON_BOOT: bindings.text("false"),
        SANCTUM_STATEFUL_DOMAINS: bindings.text(
          useLiveUrls ? "www.botjao.com" : "pre-app.botjao.com",
        ),
        SENTRY_TRACES_SAMPLE_RATE: bindings.text("0.1"),
        SESSION_DRIVER: bindings.text("cookie"),
        SUPPORT_ROUTER_KB_SHADOW: bindings.text("true"),
        SUPPORT_ROUTER_THRESHOLD: bindings.text("0.9"),
        TRUSTED_PROXIES: bindings.text("*"),
        WEBHOOK_PIPELINE_V2_ENABLED: bindings.text("true"),
      };
      break;
    }
    case "staging":
    case "staging-rehearsal": {
      workerName = "bot-fb-backend-staging";
      containerName = "bot-fb-backend-staging-backendcontainer-staging";
      domains =
        resolvedMode === "staging-rehearsal"
          ? ["cf-api.botjao.com", "cf-ws.botjao.com", "rehearsal-cutover.botjao.com"]
          : ["cf-api.botjao.com", "cf-ws.botjao.com"];
      envVars = {
        APP_DEBUG: bindings.text("true"),
        APP_ENV: bindings.text("staging"),
        BROADCAST_CONNECTION: bindings.text("reverb"),
        CACHE_PREFIX: bindings.text("botfb_cf_staging_"),
        CACHE_STORE: bindings.text("file"),
        CLOUDFLARE_CONTAINER: bindings.text("true"),
        CORS_ALLOWED_ORIGINS: bindings.text("https://cf-app.botjao.com"),
        DB_CONNECTION: bindings.text("pgsql"),
        DB_PERSISTENT: bindings.text("false"),
        ENABLE_QUEUE_WORKERS: bindings.text("true"),
        ENABLE_SCHEDULER: bindings.text("true"),
        FILESYSTEM_DISK: bindings.text("r2"),
        QUEUE_CONNECTION: bindings.text("database"),
        REGISTRATION_OPEN: bindings.text("false"),
        REVERB_ALLOWED_ORIGINS: bindings.text("cf-app.botjao.com"),
        REVERB_HOST: bindings.text("127.0.0.1"),
        REVERB_PORT: bindings.text("8081"),
        REVERB_SCALING_ENABLED: bindings.text("false"),
        REVERB_SCHEME: bindings.text("http"),
        REVERB_WS_HOSTS: bindings.text("cf-ws.botjao.com"),
        RUN_MIGRATIONS_ON_BOOT: bindings.text("false"),
        SANCTUM_STATEFUL_DOMAINS: bindings.text("cf-app.botjao.com"),
        SESSION_DRIVER: bindings.text("cookie"),
        TRUSTED_PROXIES: bindings.text("*"),
      };
      break;
    }
    default:
      throw new Error(
        `Unknown mode: ${resolvedMode}. Expected standby, cutover-app, cutover-active, live, staging, or staging-rehearsal.`,
      );
  }

  const backendContainer = defineContainer({
    name: containerName,
    image: {
      dockerfile: "./Dockerfile",
      buildContext: "../..",
    },
    instanceType: "basic",
    maxInstances: 1,
    schedulingPolicy: "default",
    constraints: { regions: ["OC", "WNAM"] },
    observability: { logs: { enabled: true } },
  });

  return {
    containers: [backendContainer],
    worker: {
      name: workerName,
      compatibilityDate: "2026-12-09",
      entrypoint: "src/index.ts",
      observability: { enabled: true },
      workersDev: true,
      previewUrls: true,
      domains,
      ...(resolvedMode === "staging"
        ? {}
        : { triggers: [triggers.scheduled({ schedule: "* * * * *" })] }),
      exports: {
        BackendContainer: exports.durableObject({
          storage: "sqlite",
          container: backendContainer,
        }),
      },
      env: {
        CONTAINER: bindings.durableObject({
          worker: workerName,
          exportName: "BackendContainer",
        }),
        ...envVars,
      },
    },
  };
});