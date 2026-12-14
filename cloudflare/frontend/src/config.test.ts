import { describe, expect, it } from "vitest";
import configFn from "../cloudflare.config";

describe("cloudflare/frontend config", () => {
  it.each([undefined, "standby"] as const)(
    "defaults to fail-closed standby mode when mode=%s",
    (mode) => {
      const config = configFn({ mode, isPreview: false });

      expect(config.worker.name).toBe("bot-fb-frontend");
      expect(config.worker.compatibilityDate).toBe("2026-12-09");
      expect(config.worker.entrypoint).toBe("src/index.ts");
      expect(config.worker.domains).toEqual(["pre-app.botjao.com"]);
      expect(config.worker.workersDev).toBe(true);
      expect(config.worker.previewUrls).toBe(true);
      expect(config.worker.observability).toEqual({ enabled: false });
      expect(config.worker.assets).toEqual({
        notFoundHandling: "single-page-application",
        runWorkerFirst: ["/health"],
      });
      expect(config.worker.env).toEqual({
        ASSETS: { type: "assets" },
      });
    },
  );

  it("configures live mode with pre-app and www.botjao.com", () => {
    const config = configFn({ mode: "live", isPreview: false });

    expect(config.worker.name).toBe("bot-fb-frontend");
    expect(config.worker.compatibilityDate).toBe("2026-12-09");
    expect(config.worker.entrypoint).toBe("src/index.ts");
    expect(config.worker.domains).toEqual(["pre-app.botjao.com", "www.botjao.com"]);
    expect(config.worker.workersDev).toBe(true);
    expect(config.worker.previewUrls).toBe(true);
    expect(config.worker.observability).toEqual({ enabled: false });
    expect(config.worker.assets).toEqual({
      notFoundHandling: "single-page-application",
      runWorkerFirst: ["/health"],
    });
    expect(config.worker.env).toEqual({
      ASSETS: { type: "assets" },
    });
  });

  it("configures staging mode for bot-fb-frontend-staging", () => {
    const config = configFn({ mode: "staging", isPreview: false });

    expect(config.worker.name).toBe("bot-fb-frontend-staging");
    expect(config.worker.compatibilityDate).toBe("2026-12-09");
    expect(config.worker.entrypoint).toBe("src/index.ts");
    expect(config.worker.domains).toEqual(["cf-app.botjao.com"]);
    expect(config.worker.workersDev).toBe(true);
    expect(config.worker.previewUrls).toBe(true);
    expect(config.worker.observability).toEqual({ enabled: false });
    expect(config.worker.assets).toEqual({
      notFoundHandling: "single-page-application",
      runWorkerFirst: ["/health"],
    });
    expect(config.worker.env).toEqual({
      ASSETS: { type: "assets" },
    });
  });

  it.each(["production", "invalid"])("throws on unknown mode %s", (mode) => {
    expect(() => configFn({ mode, isPreview: false })).toThrow(/Unknown mode/);
  });
});