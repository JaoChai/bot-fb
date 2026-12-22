import { bindings, defineConfig } from "cf/config";

export default defineConfig(({ mode }) => {
  if (!mode) {
    throw new Error("Mode is required. Expected live or staging.");
  }

  let name: string;
  let domains: string[];

  switch (mode) {
    case "live":
      name = "bot-fb-frontend";
      domains = ["www.botjao.com"];
      break;
    case "staging":
      name = "bot-fb-frontend-staging";
      domains = ["cf-app.botjao.com"];
      break;
    default:
      throw new Error(`Unknown mode: ${mode}. Expected live or staging.`);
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