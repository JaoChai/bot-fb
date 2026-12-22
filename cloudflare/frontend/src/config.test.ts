import { describe, expect, it } from "vitest";
import configFn from "../cloudflare.config";

describe("cloudflare/frontend config", () => {
  it.each([undefined, ""] as const)(
    "throws when mode is omitted or empty (mode=%s)",
    (mode) => {
      expect(() => configFn({ mode, isPreview: false })).toThrow(/Mode is required/);
    },
  );

  it("configures live mode with www.botjao.com only", () => {
    const config = configFn({ mode: "live", isPreview: false });

    expect(config.worker.name).toBe("bot-fb-frontend");
    expect(config.worker.compatibilityDate).toBe("2026-12-09");
    expect(config.worker.entrypoint).toBe("src/index.ts");
    expect(config.worker.domains).toEqual(["www.botjao.com"]);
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

  it.each(["standby", "production", "invalid"])("throws on unknown mode %s", (mode) => {
    expect(() => configFn({ mode, isPreview: false })).toThrow(/Unknown mode/);
  });
});