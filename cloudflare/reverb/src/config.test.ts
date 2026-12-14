import type { WorkerConfig } from "cf/config";
import { describe, expect, it } from "vitest";
import configFn from "../cloudflare.config";

const FORBIDDEN_SECRET_KEYS = [
  "APP_KEY",
  "REVERB_APP_ID",
  "REVERB_APP_KEY",
  "REVERB_APP_SECRET",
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

describe("cloudflare/reverb config", () => {
  it.each([undefined, "standby"] as const)(
    "defaults to standby mode with exact 10 prod vars when mode=%s",
    (mode) => {
      const config = configFn({ mode, isPreview: false });
      const worker: WorkerConfig = config.worker;
      const textVars = extractTextVars(worker.env);
      const reverbExport = worker.exports?.ReverbContainer as {
        type: string;
        storage: string;
        container?: Record<string, unknown>;
      };

      expect(worker.name).toBe("bot-fb-reverb");
      expect(worker.compatibilityDate).toBe("2026-12-09");
      expect(worker.entrypoint).toBe("src/index.ts");
      expect(worker.domains).toEqual(["pre-ws.botjao.com"]);
      expect(worker.triggers).toBeUndefined();
      expect(worker.observability).toEqual({ enabled: true });
      expect(worker.workersDev).toBe(true);
      expect(worker.previewUrls).toBe(true);

      expect(reverbExport.type).toBe("durable-object");
      expect(reverbExport.storage).toBe("sqlite");
      expect(config.containers).toEqual([reverbExport.container]);
      expect(reverbExport.container).toEqual({
        name: "bot-fb-reverb-reverbcontainer",
        image: { dockerfile: "./Dockerfile", buildContext: "../.." },
        instanceType: "lite",
        maxInstances: 1,
        schedulingPolicy: "default",
        constraints: { regions: ["APAC"] },
        observability: { logs: { enabled: true } },
      });

      expect(worker.env?.CONTAINER).toEqual({
        type: "durable-object",
        worker: "bot-fb-reverb",
        exportName: "ReverbContainer",
      });

      expect(Object.keys(textVars)).toHaveLength(10);
      expect(textVars).toEqual({
        APP_DEBUG: "false",
        APP_ENV: "production",
        APP_NAME: "BotFacebook",
        CACHE_STORE: "array",
        CLOUDFLARE_CONTAINER: "true",
        REVERB_ALLOWED_ORIGINS: "pre-app.botjao.com",
        REVERB_HOST: "pre-ws.botjao.com",
        REVERB_PORT: "443",
        REVERB_SCALING_ENABLED: "false",
        REVERB_SCHEME: "https",
      });
    },
  );

  it("configures cutover mode (S0-2) with live URLs but keeps pre-ws domain only", () => {
    const config = configFn({ mode: "cutover", isPreview: false });
    const textVars = extractTextVars(config.worker.env);

    expect(config.worker.name).toBe("bot-fb-reverb");
    expect(config.worker.domains).toEqual(["pre-ws.botjao.com"]);
    expect(Object.keys(textVars)).toHaveLength(10);
    expect(textVars.REVERB_HOST).toBe("ws.botjao.com");
    expect(textVars.REVERB_ALLOWED_ORIGINS).toBe("www.botjao.com");
    expect(textVars.CACHE_STORE).toBe("array");
  });

  it("configures live mode (S4) with pre-ws and ws.botjao.com", () => {
    const config = configFn({ mode: "live", isPreview: false });
    const textVars = extractTextVars(config.worker.env);

    expect(config.worker.name).toBe("bot-fb-reverb");
    expect(config.worker.domains).toEqual(["pre-ws.botjao.com", "ws.botjao.com"]);
    expect(Object.keys(textVars)).toHaveLength(10);
    expect(textVars.REVERB_HOST).toBe("ws.botjao.com");
    expect(textVars.REVERB_ALLOWED_ORIGINS).toBe("www.botjao.com");
  });

  it("configures staging mode with exact staging container name and 8 vars", () => {
    const config = configFn({ mode: "staging", isPreview: false });
    const worker: WorkerConfig = config.worker;
    const textVars = extractTextVars(worker.env);
    const reverbExport = worker.exports?.ReverbContainer as {
      type: string;
      storage: string;
      container?: Record<string, unknown>;
    };

    expect(worker.name).toBe("bot-fb-reverb-staging");
    expect(worker.domains).toEqual(["cf-ws.botjao.com"]);
    expect(worker.triggers).toBeUndefined();
    expect(worker.observability).toEqual({ enabled: true });
    expect(worker.workersDev).toBe(true);
    expect(worker.previewUrls).toBe(true);
    expect(config.containers).toEqual([reverbExport.container]);
      expect(reverbExport.container).toEqual({
      name: "bot-fb-reverb-staging-reverbcontainer-staging",
      image: { dockerfile: "./Dockerfile", buildContext: "../.." },
      instanceType: "lite",
      maxInstances: 1,
      schedulingPolicy: "default",
      constraints: { regions: ["APAC"] },
      observability: { logs: { enabled: true } },
    });
    expect(worker.env?.CONTAINER).toEqual({
      type: "durable-object",
      worker: "bot-fb-reverb-staging",
      exportName: "ReverbContainer",
    });

    expect(Object.keys(textVars)).toHaveLength(8);
    expect(textVars).toEqual({
      APP_DEBUG: "true",
      APP_ENV: "staging",
      CACHE_STORE: "array",
      REVERB_ALLOWED_ORIGINS: "cf-app.botjao.com",
      REVERB_HOST: "cf-ws.botjao.com",
      REVERB_PORT: "443",
      REVERB_SCALING_ENABLED: "false",
      REVERB_SCHEME: "https",
    });
  });

  it("configures staging-rehearsal mode (RH-5) matching staging except rehearsal domain", () => {
    const staging = configFn({ mode: "staging", isPreview: false });
    const rehearsal = configFn({ mode: "staging-rehearsal", isPreview: false });

    expect(rehearsal.worker.name).toBe("bot-fb-reverb-staging");
    expect(rehearsal.worker.domains).toEqual([
      "cf-ws.botjao.com",
      "rehearsal-cutover.botjao.com",
    ]);
    expect(extractTextVars(rehearsal.worker.env)).toEqual(extractTextVars(staging.worker.env));
  });

  it.each(["standby", "cutover", "live", "staging", "staging-rehearsal"] as const)(
    "contains zero secrets and scheme-free REVERB_ALLOWED_ORIGINS in mode=%s",
    (mode) => {
      const config = configFn({ mode, isPreview: false });
      const envKeys = Object.keys(config.worker.env ?? {});
      for (const secretKey of FORBIDDEN_SECRET_KEYS) {
        expect(envKeys).not.toContain(secretKey);
      }
      const textVars = extractTextVars(config.worker.env);
      expect(textVars.REVERB_ALLOWED_ORIGINS).not.toMatch(/^https?:\/\//);
    },
  );

  it.each(["production", "invalid"])("throws on unknown mode %s", (mode) => {
    expect(() => configFn({ mode, isPreview: false })).toThrow(/Unknown mode/);
  });
});