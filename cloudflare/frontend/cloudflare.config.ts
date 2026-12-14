import { bindings, defineConfig } from "cf/config";

export default defineConfig(({ mode }) => {
  const resolvedMode = mode ?? "standby";

  let name: string;
  let domains: string[];

  switch (resolvedMode) {
    case "standby":
      name = "bot-fb-frontend";
      domains = ["pre-app.botjao.com"];
      break;
    case "live":
      name = "bot-fb-frontend";
      domains = ["pre-app.botjao.com", "www.botjao.com"];
      break;
    case "staging":
      name = "bot-fb-frontend-staging";
      domains = ["cf-app.botjao.com"];
      break;
    default:
      throw new Error(`Unknown mode: ${resolvedMode}. Expected standby, live, or staging.`);
  }

  return {
    worker: {
      name,
      compatibilityDate: "2026-12-09",
      entrypoint: "src/index.ts",
      observability: { enabled: false },
      workersDev: true,
      previewUrls: true,
      domains,
      assets: {
        notFoundHandling: "single-page-application",
        runWorkerFirst: ["/health"],
      },
      env: {
        ASSETS: bindings.assets(),
      },
    },
  };
});