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

  it("answers the cold-start request even when arming throws, then retries on the next request (QA N6)", async () => {
    const { container } = fakeContainer();
    container.running = false;
    container.setInactivityTimeout.mockRejectedValueOnce(new Error("arm failed"));
    // The real Container API marks the container running as soon as start() is called.
    container.start.mockImplementation(() => {
      container.running = true;
    });
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    // The request that woke the container must not fail because arming failed:
    // the container itself is healthy and must answer (QA N6).
    const res = await instance.fetch(new Request(`${BASE_URL}/api/health`));
    expect(res.status).toBe(200);
    expect(container.start).toHaveBeenCalledTimes(1);
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(1);

    // The next request (or cron keep-warm ping) must still re-arm: the
    // container must never keep running without a timeout (QA N4).
    await instance.ensureRunning();

    expect(container.start).toHaveBeenCalledTimes(1); // still the same container
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(2);
    expect(container.setInactivityTimeout).toHaveBeenLastCalledWith(10 * 60 * 1000);

    errorSpy.mockRestore();
  });

  it("keeps serving traffic while arming keeps failing and arms again when it recovers", async () => {
    const { container, portFetch } = fakeContainer(); // running: true
    // The real monitor() stays pending until the container stops; an
    // instantly-resolving fake would simulate a container exit mid-test.
    container.monitor.mockReturnValue(new Promise<void>(() => {}));
    container.setInactivityTimeout
      .mockRejectedValueOnce(new Error("arm failed")) // constructor attempt
      .mockRejectedValueOnce(new Error("arm failed")); // first request retry
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    const instance = new BackendContainer(fakeCtx(container), {} as Env);
    await new Promise((resolve) => setTimeout(resolve, 0)); // let the constructor arming settle

    const first = await instance.fetch(new Request(`${BASE_URL}/api/health`));
    expect(first.status).toBe(200); // an arming failure must not fail the request itself
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(2);

    await instance.fetch(new Request(`${BASE_URL}/api/health`)); // arming recovers here
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(3);

    await instance.fetch(new Request(`${BASE_URL}/api/health`)); // already armed: no more calls
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(3);
    expect(container.setInactivityTimeout).toHaveBeenLastCalledWith(10 * 60 * 1000);

    errorSpy.mockRestore();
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

describe("container request rewrite (B1)", () => {
  let errorSpy: ReturnType<typeof vi.spyOn>;

  beforeEach(() => {
    errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
  });

  afterEach(() => errorSpy.mockRestore());

  it("rewrites https to plain http for the container port, keeping host/path/query (B1)", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/api/webhook/line?sig=abc`));

    expect(portFetch).toHaveBeenCalledTimes(1);
    const forwarded = portFetch.mock.calls[0][0] as Request;
    const url = new URL(forwarded.url);
    // Port 8080 inside the container speaks plain HTTP: an https:// URL makes
    // the runtime attempt TLS and fail every attempt (503 on every request).
    expect(url.protocol).toBe("http:");
    expect(url.host).toBe("api.botjao.com");
    expect(url.pathname + url.search).toBe("/api/webhook/line?sig=abc");
    // Laravel trusts all proxies (backend/app/Http/Middleware/TrustProxies.php)
    // and rebuilds its URLs from this header.
    expect(forwarded.headers.get("x-forwarded-proto")).toBe("https");
  });

  it("passes WebSocket upgrades through on http with the upgrade headers intact (B1)", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/api/broadcasting/auth`, {
      headers: { Upgrade: "websocket", Connection: "Upgrade" },
    }));

    const forwarded = portFetch.mock.calls[0][0] as Request;
    expect(new URL(forwarded.url).protocol).toBe("http:");
    expect(forwarded.headers.get("upgrade")).toBe("websocket");
    expect(forwarded.headers.get("connection")).toBe("Upgrade");
  });

  it("forwards with redirect manual so Laravel 3xx goes back to the browser (R1)", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/some/redirecting/path`));

    const forwarded = portFetch.mock.calls[0][0] as Request;
    // A freshly built Request defaults to redirect:"follow"; that would make
    // the Worker chase Laravel's 3xx internally instead of returning it to
    // the browser (the pre-Worker proxy behaviour).
    expect(forwarded.redirect).toBe("manual");
  });

  it("never resends a POST after a failed attempt (R1: no webhook double-processing)", async () => {
    const { container, portFetch } = fakeContainer();
    // The first attempt transmits the body and THEN dies (connection lost
    // after send): resending could process a webhook twice, and the fetch
    // error cannot tell this case from a pre-send failure — so requests with
    // a body get exactly one attempt and a 503 goes to the caller.
    portFetch.mockImplementationOnce(async (r: Request) => {
      await r.arrayBuffer();
      throw new Error("connection lost");
    });
    const env = { BACKEND_FORWARD_TIMEOUT_MS: "400" } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const res = await instance.fetch(new Request(`${BASE_URL}/api/webhook/line`, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ event: "delivery" }),
    }));

    expect(res.status).toBe(503);
    expect(portFetch).toHaveBeenCalledTimes(1);
    expect(errorSpy).toHaveBeenCalled();
  });
});
