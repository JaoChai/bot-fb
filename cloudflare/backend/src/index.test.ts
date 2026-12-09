import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import worker, { BackendContainer } from "./index";
import type { Env } from "./index";

const BASE_URL = "https://api.botjao.com";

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

describe("worker router", () => {
  it("routes every path to the singleton container stub", async () => {
    const stubFetch = vi.fn(async (_request: Request) => new Response("from-container"));
    const env = {
      CONTAINER: { getByName: vi.fn(() => ({ fetch: stubFetch })) },
    } as unknown as Env;

    const paths = ["/up", "/api/health", "/api/webhook/line", "/api/broadcasting/auth"];
    for (const path of paths) {
      const res = await worker.fetch(new Request(`${BASE_URL}${path}`), env, {} as ExecutionContext);
      expect(await res.text()).toBe("from-container");
    }

    expect(env.CONTAINER.getByName).toHaveBeenCalledWith("primary");
    const forwardedPaths = stubFetch.mock.calls.map((c) => new URL(c[0].url).pathname);
    expect(forwardedPaths).toEqual(paths);
  });
});

describe("keep-warm cron", () => {
  it("pings /up through the container stub and stays quiet when ok", async () => {
    const ping = vi.fn(async () => ({ ok: true, status: 200 }));
    const env = {
      CONTAINER: { getByName: vi.fn(() => ({ ping })) },
    } as unknown as Env;
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});

    await worker.scheduled({ cron: "* * * * *" } as ScheduledController, env, {} as ExecutionContext);

    expect(env.CONTAINER.getByName).toHaveBeenCalledWith("primary");
    expect(ping).toHaveBeenCalledTimes(1);
    expect(errorSpy).not.toHaveBeenCalled();

    errorSpy.mockRestore();
  });

  it("logs an error when /up does not answer 2xx", async () => {
    const ping = vi.fn(async () => ({ ok: false, status: 503 }));
    const env = {
      CONTAINER: { getByName: vi.fn(() => ({ ping })) },
    } as unknown as Env;
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});

    await worker.scheduled({ cron: "* * * * *" } as ScheduledController, env, {} as ExecutionContext);

    expect(errorSpy).toHaveBeenCalledWith(expect.stringContaining("503"));

    errorSpy.mockRestore();
  });
});

describe("BackendContainer", () => {
  let errorSpy: ReturnType<typeof vi.spyOn>;

  beforeEach(() => {
    errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
  });

  afterEach(() => errorSpy.mockRestore());

  it("starts the container once (shared startup), with internet and forwarded env", async () => {
    const { container } = fakeContainer();
    container.running = false;
    const env = {
      APP_KEY: "secret-value",
      DB_URL: "postgres://example/db",
      CONTAINER: { getByName: vi.fn() }, // DO binding: must not reach the container
      SOME_COUNT: 42, // non-string: must not reach the container
    } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    await Promise.all([instance.ensureRunning(), instance.ensureRunning(), instance.ensureRunning()]);

    expect(container.start).toHaveBeenCalledTimes(1);
    const options = container.start.mock.calls[0][0] as {
      enableInternet: boolean;
      env: Record<string, string>;
    };
    expect(options.enableInternet).toBe(true);
    expect(options.env.PORT).toBe("8080");
    expect(options.env.CLOUDFLARE_CONTAINER).toBe("true");
    expect(options.env.APP_KEY).toBe("secret-value");
    expect(options.env.DB_URL).toBe("postgres://example/db");
    expect(options.env.SOME_COUNT).toBeUndefined();
    expect(options.env.CONTAINER).toBeUndefined();
  });

  it("re-arms the inactivity timeout right after start() so the container stays warm", async () => {
    const { container } = fakeContainer();
    container.running = false;
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.ensureRunning();

    expect(container.start).toHaveBeenCalledTimes(1);
    // Without this call the container stops "soon after the DO goes idle",
    // which breaks the keep-warm contract between cron ticks.
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(1);
    expect(container.setInactivityTimeout).toHaveBeenCalledWith(10 * 60 * 1000);
  });

  it("does not start again while the container is running", async () => {
    const { container } = fakeContainer(); // running: true
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.ensureRunning();

    expect(container.start).not.toHaveBeenCalled();
    expect(container.monitor).toHaveBeenCalledTimes(1);
  });

  it("re-arms the inactivity timeout on DO restart with a live container", () => {
    const { container } = fakeContainer(); // running: true
    new BackendContainer(fakeCtx(container), {} as Env);
    expect(container.setInactivityTimeout).toHaveBeenCalledWith(10 * 60 * 1000);
  });

  it("ping reports the /up status and never throws", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    const ok = await instance.ping();
    expect(portFetch).toHaveBeenCalledWith("http://container/up");
    expect(ok).toEqual({ ok: true, status: 200 });

    portFetch.mockRejectedValueOnce(new Error("port not ready"));
    const failed = await instance.ping();
    expect(failed).toEqual({ ok: false, status: null });
  });

  it("answers 503 when the container never becomes reachable", async () => {
    const { container, portFetch } = fakeContainer();
    container.running = false;
    portFetch.mockRejectedValue(new Error("cold start"));
    const env = { BACKEND_FORWARD_TIMEOUT_MS: "0" } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const res = await instance.fetch(new Request(`${BASE_URL}/api/health`));

    expect(res.status).toBe(503);
    expect(container.start).toHaveBeenCalledTimes(1);
    expect(errorSpy).toHaveBeenCalled();
    expect(String(errorSpy.mock.calls[0]?.[0])).toContain("unavailable");
  });
});
