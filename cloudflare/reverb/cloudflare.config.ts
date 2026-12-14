import { bindings, defineConfig, defineContainer, exports } from "cf/config";

export default defineConfig(({ mode }) => {
  const resolvedMode = mode ?? "standby";

  let workerName: string;
  let containerName: string;
  let domains: string[];
  let envVars: Record<string, ReturnType<typeof bindings.text>>;

  switch (resolvedMode) {
    case "standby":
    case "cutover":
    case "live": {
      const isCutoverUrls = resolvedMode === "cutover" || resolvedMode === "live";
      workerName = "bot-fb-reverb";
      containerName = "bot-fb-reverb-reverbcontainer";
      domains =
        resolvedMode === "live"
          ? ["pre-ws.botjao.com", "ws.botjao.com"]
          : ["pre-ws.botjao.com"];
      envVars = {
        APP_DEBUG: bindings.text("false"),
        APP_ENV: bindings.text("production"),
        APP_NAME: bindings.text("BotFacebook"),
        CACHE_STORE: bindings.text("array"),
        CLOUDFLARE_CONTAINER: bindings.text("true"),
        REVERB_ALLOWED_ORIGINS: bindings.text(
          isCutoverUrls ? "www.botjao.com" : "pre-app.botjao.com",
        ),
        REVERB_HOST: bindings.text(isCutoverUrls ? "ws.botjao.com" : "pre-ws.botjao.com"),
        REVERB_PORT: bindings.text("443"),
        REVERB_SCALING_ENABLED: bindings.text("false"),
        REVERB_SCHEME: bindings.text("https"),
      };
      break;
    }
    case "staging":
    case "staging-rehearsal": {
      workerName = "bot-fb-reverb-staging";
      containerName = "bot-fb-reverb-staging-reverbcontainer-staging";
      domains =
        resolvedMode === "staging-rehearsal"
          ? ["cf-ws.botjao.com", "rehearsal-cutover.botjao.com"]
          : ["cf-ws.botjao.com"];
      envVars = {
        APP_DEBUG: bindings.text("true"),
        APP_ENV: bindings.text("staging"),
        CACHE_STORE: bindings.text("array"),
        REVERB_ALLOWED_ORIGINS: bindings.text("cf-app.botjao.com"),
        REVERB_HOST: bindings.text("cf-ws.botjao.com"),
        REVERB_PORT: bindings.text("443"),
        REVERB_SCALING_ENABLED: bindings.text("false"),
        REVERB_SCHEME: bindings.text("https"),
      };
      break;
    }
    default:
      throw new Error(
        `Unknown mode: ${resolvedMode}. Expected standby, cutover, live, staging, or staging-rehearsal.`,
      );
  }

  const reverbContainer = defineContainer({
    name: containerName,
    image: {
      dockerfile: "./Dockerfile",
      buildContext: "../..",
    },
    instanceType: "lite",
    maxInstances: 1,
    schedulingPolicy: "default",
    constraints: { regions: ["APAC"] },
    observability: { logs: { enabled: true } },
  });

  return {
    containers: [reverbContainer],
    worker: {
      name: workerName,
      compatibilityDate: "2026-12-09",
      entrypoint: "src/index.ts",
      observability: { enabled: true },
      workersDev: true,
      previewUrls: true,
      domains,
      exports: {
        ReverbContainer: exports.durableObject({
          storage: "sqlite",
          container: reverbContainer,
        }),
      },
      env: {
        CONTAINER: bindings.durableObject({
          worker: workerName,
          exportName: "ReverbContainer",
        }),
        ...envVars,
      },
    },
  };
});