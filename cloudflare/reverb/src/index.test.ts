import { describe, expect, it, vi } from "vitest";
import worker, { ReverbContainer } from "./index";
import type { Env } from "./index";

const BASE_URL = "https://ws.botjao.com";

type FakeContainer = {
  running: boolean;
  start: ReturnType<typeof vi.fn>;
  monitor: ReturnType<typeof vi.fn>;
  setInactivityTimeout: ReturnType<typeof vi.fn>;
  getTcpPort: ReturnType<typeof vi.fn>;
};

function fakeContainer(): { container: FakeContainer; portFetch: ReturnType<typeof vi.fn> } {
  const portFetch = vi.fn(async () => new Response("OK"));
  const container: FakeContainer = {
    running: true,
    start: vi.fn(),
    monitor: vi.fn(async () => {}),
    setInactivityTimeout: vi.fn(async () => {}),
    getTcpPort: vi.fn(() => ({ fetch: portFetch })),
  };
  return { container, portFetch };
}

function fakeCtx(container: FakeContainer): DurableObjectState {
  return {
    container,
    blockConcurrencyWhile: (fn: () => unknown) => fn(),
  } as unknown as DurableObjectState;
}

describe("reverb worker router", () => {
  it("routes WebSocket upgrades and REST probes to the singleton stub", async () => {
    const stubFetch = vi.fn(async () => new Response("from-reverb"));
    const env = {
      CONTAINER: { getByName: vi.fn(() => ({ fetch: stubFetch })) },
    } as unknown as Env;

    const requests = [
      new Request(`${BASE_URL}/app/fake-key`, {
        headers: { Upgrade: "websocket", Connection: "Upgrade" },
      }),
      new Request(`${BASE_URL}/apps/fake-app-id/channels`),
      new Request(`${BASE_URL}/apps/fake-app-id/events`, { method: "POST", body: "{}" }),
    ];
    for (const request of requests) {
      const res = await worker.fetch(request, env, {} as ExecutionContext);
      expect(await res.text()).toBe("from-reverb");
    }

    expect(env.CONTAINER.getByName).toHaveBeenCalledWith("primary");
    expect(stubFetch).toHaveBeenCalledTimes(3);
  });
});

describe("ReverbContainer", () => {
  it("starts once with internet and forwarded string env (incl. PORT)", async () => {
    const { container } = fakeContainer();
    container.running = false;
    const env = {
      APP_KEY: "secret-value",
      REVERB_APP_ID: "fake-app-id",
      REVERB_APP_KEY: "fake-key",
      REVERB_APP_SECRET: "fake-secret",
      CONTAINER: { getByName: vi.fn() }, // binding: never forwarded
      FLAG: true, // non-string: never forwarded
    } as unknown as Env;
    const instance = new ReverbContainer(fakeCtx(container), env);

    await Promise.all([instance.ensureRunning(), instance.ensureRunning()]);

    expect(container.start).toHaveBeenCalledTimes(1);
    const options = container.start.mock.calls[0][0] as {
      enableInternet: boolean;
      env: Record<string, string>;
    };
    expect(options.enableInternet).toBe(true);
    expect(options.env.PORT).toBe("8080");
    expect(options.env.REVERB_APP_ID).toBe("fake-app-id");
    expect(options.env.APP_KEY).toBe("secret-value");
    expect(options.env.CONTAINER).toBeUndefined();
    expect(options.env.FLAG).toBeUndefined();
  });

  it("re-arms the inactivity timeout right after start() so idle WebSockets survive", async () => {
    const { container } = fakeContainer();
    container.running = false;
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);

    await instance.ensureRunning();

    expect(container.start).toHaveBeenCalledTimes(1);
    // Without this call the container stops "soon after the DO goes idle".
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(1);
    expect(container.setInactivityTimeout).toHaveBeenCalledWith(10 * 60 * 1000);
  });

  it("answers 503 quickly when the reverb container never becomes reachable (REVERB_FORWARD_TIMEOUT_MS)", async () => {
    const { container, portFetch } = fakeContainer();
    container.running = false;
    portFetch.mockRejectedValue(new Error("cold start"));
    const env = { REVERB_FORWARD_TIMEOUT_MS: "0" } as unknown as Env;
    const instance = new ReverbContainer(fakeCtx(container), env);

    const startedAt = Date.now();
    const res = await instance.fetch(new Request(`${BASE_URL}/app/fake-key`));
    const elapsedMs = Date.now() - startedAt;

    expect(res.status).toBe(503);
    expect(container.start).toHaveBeenCalledTimes(1);
    // The reverb-named timeout var must be honored: 0ms deadline -> no retries.
    expect(elapsedMs).toBeLessThan(2_000);
  });
});
