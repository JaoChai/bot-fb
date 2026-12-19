import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import worker, { BackendContainer, classifyWsRequest, isAllowedWsPath, isWsHost } from "./index";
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

    expect(env.CONTAINER.getByName).toHaveBeenCalledTimes(paths.length);
    for (const call of (env.CONTAINER.getByName as unknown as ReturnType<typeof vi.fn>).mock
      .calls) {
      // APAC placement (Tech Lead 2026-12-09): the old DO "primary" was pinned
      // to US-East at creation and locationHint cannot move an existing DO, so
      // every getByName must use the new name WITH the APAC hint — the cron
      // would otherwise re-create "primary" back in the US.
      expect(call).toEqual(["primary-apac", { locationHint: "apac-se" }]);
    }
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

    // APAC placement (Tech Lead 2026-12-09): the cron must also target the new
    // DO name WITH the APAC hint — a bare "primary" lookup from the cron would
    // keep (or recreate) the singleton pinned in US-East.
    expect(env.CONTAINER.getByName).toHaveBeenCalledTimes(1);
    expect(env.CONTAINER.getByName).toHaveBeenCalledWith("primary-apac", { locationHint: "apac-se" });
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
    // The POST attempt itself transmits the body and THEN dies (connection
    // lost after send): resending could process a webhook twice, and the
    // fetch error cannot tell this case from a pre-send failure — so requests
    // with a body still get exactly one attempt and a 503 goes to the caller.
    // (P1 readiness probes are bodyless GETs, answered separately.)
    portFetch.mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (url.endsWith("/up")) return new Response("OK");
      await (input as Request).arrayBuffer();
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
    const postCalls = portFetch.mock.calls.filter(([input]) => typeof input !== "string").length;
    expect(postCalls).toBe(1);
    expect(errorSpy).toHaveBeenCalled();
  });
});

describe("client header sanitization (QA 2026-12-09: spoofed IP/host)", () => {
  let errorSpy: ReturnType<typeof vi.spyOn>;

  beforeEach(() => {
    errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
  });

  afterEach(() => errorSpy.mockRestore());

  it("overwrites client X-Forwarded-For with the real CF-Connecting-IP", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/api/auth/login`, {
      method: "POST",
      headers: {
        "content-type": "application/json",
        // Spoofed: an outsider tries to dodge the login rate limiter
        // (TrustProxies.php trusts all proxies, so Laravel reads XFF).
        "x-forwarded-for": "10.0.0.1, 10.0.0.2",
        // What the Cloudflare edge sets: the real client IP.
        "cf-connecting-ip": "203.0.113.9",
      },
      body: JSON.stringify({ email: "user@example.com" }),
    }));

    // Calls include the string /up readiness probes; pick the forwarded Request.
    const forwarded = portFetch.mock.calls.map((c) => c[0]).find((input) => typeof input !== "string") as Request;
    expect(forwarded.headers.get("x-forwarded-for")).toBe("203.0.113.9");
    expect(forwarded.headers.get("x-forwarded-for")).not.toContain("10.0.0.1");
  });

  it("drops client-supplied X-Forwarded-Host and X-Forwarded-Port", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/password/reset`, {
      headers: {
        "x-forwarded-host": "evil.example",
        "x-forwarded-port": "1337",
        "cf-connecting-ip": "203.0.113.9",
      },
    }));

    const forwarded = portFetch.mock.calls[0][0] as Request;
    expect(forwarded.headers.get("x-forwarded-host")).toBeNull();
    expect(forwarded.headers.get("x-forwarded-port")).toBeNull();
  });

  it("fails closed: client X-Forwarded-For without CF-Connecting-IP is removed", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new BackendContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/api/auth/login`, {
      method: "POST",
      headers: { "content-type": "application/json", "x-forwarded-for": "10.0.0.1" },
      body: JSON.stringify({ email: "user@example.com" }),
    }));

    // Calls include the string /up readiness probes; pick the forwarded Request.
    const forwarded = portFetch.mock.calls.map((c) => c[0]).find((input) => typeof input !== "string") as Request;
    expect(forwarded.headers.get("x-forwarded-for")).toBeNull();
  });
});

describe("cold-start readiness before body requests (P1)", () => {
  let errorSpy: ReturnType<typeof vi.spyOn>;

  beforeEach(() => {
    errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
  });

  afterEach(() => errorSpy.mockRestore());

  /** Probes go out as plain strings; the real request goes out as a Request. */
  function countPostCalls(portFetch: ReturnType<typeof vi.fn>): number {
    return portFetch.mock.calls.filter(([input]) => typeof input !== "string").length;
  }

  /** A stream that delivers `chunks` pieces over roughly `totalMs` ms. */
  function slowBody(totalMs: number, chunks: number): ReadableStream<Uint8Array> {
    const encoder = new TextEncoder();
    let sent = 0;
    return new ReadableStream<Uint8Array>({
      async pull(controller) {
        if (sent >= chunks) {
          controller.close();
          return;
        }
        await new Promise((resolve) => setTimeout(resolve, totalMs / chunks));
        controller.enqueue(encoder.encode("chunk"));
        sent += 1;
      },
    });
  }

  it("waits for /up to answer 200 before the one POST, which is still sent exactly once (P1)", async () => {
    const { container, portFetch } = fakeContainer();
    container.running = false;
    // The real Container API flips `running` as soon as start() is called,
    // but port 8080 only listens after the ~6-7s boot: the first /up probes
    // fail while the app comes up, then /up answers 200.
    container.start.mockImplementation(() => {
      container.running = true;
    });
    let probes = 0;
    portFetch.mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (url.endsWith("/up")) {
        probes += 1;
        if (probes <= 2) throw new Error("port 8080 not listening yet");
        return new Response("OK");
      }
      // The app must not receive the webhook before /up said the app is up.
      if (probes < 3) throw new Error("container not ready");
      return new Response("accepted");
    });
    const env = { BACKEND_FORWARD_TIMEOUT_MS: "3000" } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const res = await instance.fetch(new Request(`${BASE_URL}/api/webhook/line`, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ event: "delivery" }),
    }));

    expect(res.status).toBe(200);
    expect(await res.text()).toBe("accepted");
    expect(probes).toBe(3); // really waited: two failed probes, then /up = 200
    expect(countPostCalls(portFetch)).toBe(1); // exactly one POST into the container (R1)
    expect(container.start).toHaveBeenCalledTimes(1);
  });

  it("answers 503 without sending the POST when the container never becomes ready (P1)", async () => {
    const { container, portFetch } = fakeContainer();
    container.running = false;
    container.start.mockImplementation(() => {
      container.running = true;
    });
    let probes = 0;
    portFetch.mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (url.endsWith("/up")) {
        probes += 1;
      }
      throw new Error("port 8080 not listening");
    });
    const env = { BACKEND_FORWARD_TIMEOUT_MS: "400" } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const res = await instance.fetch(new Request(`${BASE_URL}/api/webhook/line`, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ event: "delivery" }),
    }));

    expect(res.status).toBe(503);
    expect(probes).toBeGreaterThan(0); // probed until the deadline, not a blind 503
    expect(countPostCalls(portFetch)).toBe(0); // the webhook never reached the container
  });

  it("starts the probe budget only after a slow client upload finishes (Q1)", async () => {
    const { container, portFetch } = fakeContainer(); // running: true — the container is awake
    portFetch.mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (url.endsWith("/up")) return new Response("OK");
      return new Response("accepted");
    });
    // The upload itself takes ~400ms — longer than the 300ms budget. The
    // buggy code set the budget BEFORE reading the body, so it was already
    // exhausted when the probe would run: 503 even though the container is
    // awake (e.g. a slow KB document upload).
    const env = { BACKEND_FORWARD_TIMEOUT_MS: "300" } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const init = {
      method: "POST",
      headers: { "content-type": "application/octet-stream" },
      body: slowBody(400, 5),
      // Node/undici requires this when the body is a stream.
      duplex: "half",
    } as unknown as RequestInit;
    const res = await instance.fetch(new Request(`${BASE_URL}/api/kb/documents`, init));

    expect(res.status).toBe(200);
    expect(await res.text()).toBe("accepted");
    expect(countPostCalls(portFetch)).toBe(1); // exactly one POST into the container (R1)
    expect(container.start).not.toHaveBeenCalled(); // it never slept
  });
});

describe("merged Reverb WebSocket routing (Task 2)", () => {
  const WS_HOSTS = "ws.botjao.com, pre-ws.botjao.com";
  const WS_URL = "https://ws.botjao.com";

  let errorSpy: ReturnType<typeof vi.spyOn>;

  beforeEach(() => {
    errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
  });

  afterEach(() => errorSpy.mockRestore());

  it("matches WS hostnames case-insensitively and handles comma-separated lists", () => {
    expect(isWsHost("ws.botjao.com", WS_HOSTS)).toBe(true);
    expect(isWsHost("PRE-WS.BOTJAO.COM", " ws.botjao.com , pre-ws.botjao.com ")).toBe(true);
    expect(isWsHost("api.botjao.com", WS_HOSTS)).toBe(false);
    expect(isWsHost("ws.botjao.com", undefined)).toBe(false);
    expect(isWsHost("ws.botjao.com", "")).toBe(false);
  });

  it("allows only /app/<key> with safe characters and rejects traversal/encoding", () => {
    expect(isAllowedWsPath("/app/abc123._-Z")).toBe(true);
    expect(isAllowedWsPath("/app/")).toBe(false);
    expect(isAllowedWsPath("/app/a/b")).toBe(false);
    expect(isAllowedWsPath("/app/.")).toBe(false);
    expect(isAllowedWsPath("/app/..")).toBe(false);
    expect(isAllowedWsPath("/app/..%2fapps%2f1%2fevents")).toBe(false);
    expect(isAllowedWsPath("/app/key%20space")).toBe(false);
    expect(isAllowedWsPath("/apps/1/channels")).toBe(false);
    expect(isAllowedWsPath("/api/health")).toBe(false);
    expect(isAllowedWsPath("/up")).toBe(false);
  });

  it("classifies WS, API, reject-404, and reject-426 accurately", () => {
    expect(
      classifyWsRequest(
        new Request(`${WS_URL}/app/myKey_1?protocol=7`, { headers: { Upgrade: "websocket" } }),
        WS_HOSTS,
      ),
    ).toBe("ws");
    expect(
      classifyWsRequest(
        new Request(`${WS_URL}/app/myKey_1`),
        WS_HOSTS,
      ),
    ).toBe("reject-426");
    expect(
      classifyWsRequest(
        new Request(`${WS_URL}/apps/1/events`, { method: "POST" }),
        WS_HOSTS,
      ),
    ).toBe("reject-404");
    expect(
      classifyWsRequest(
        new Request(`${BASE_URL}/app/myKey_1`, { headers: { Upgrade: "websocket" } }),
        WS_HOSTS,
      ),
    ).toBe("api");
  });

  it("forwards valid WS upgrade on WS host to the singleton DO", async () => {
    const stubFetch = vi.fn(async (_request: Request) => new Response(null, { status: 200 }));
    const env = {
      REVERB_WS_HOSTS: WS_HOSTS,
      CONTAINER: { getByName: vi.fn(() => ({ fetch: stubFetch })) },
    } as unknown as Env;

    const req = new Request(`${WS_URL}/app/test-key?protocol=7`, {
      method: "GET",
      headers: { Upgrade: "websocket" },
    });
    const res = await worker.fetch(req, env, {} as ExecutionContext);

    expect(res.status).toBe(200);
    expect(env.CONTAINER.getByName).toHaveBeenCalledTimes(1);
    expect(env.CONTAINER.getByName).toHaveBeenCalledWith("primary-apac", { locationHint: "apac-se" });
    expect(stubFetch).toHaveBeenCalledTimes(1);
  });

  it.each([
    ["GET", "/apps/1/channels", undefined],
    ["POST", "/apps/1/events", undefined],
    ["GET", "/api/health", undefined],
    ["GET", "/up", undefined],
    ["GET", "/app/", undefined],
    ["GET", "/app/a/b", undefined],
    ["GET", "/app/..%2fapps%2f1%2fevents", undefined],
    ["GET", "/app/.", undefined],
    ["GET", "/app/..", undefined],
    ["POST", "/app/key", { Upgrade: "websocket" }],
  ])("rejects %s %s on WS host with 404 before waking DO", async (method, path, headers) => {
    const stubFetch = vi.fn(async () => new Response("should-not-hit"));
    const env = {
      REVERB_WS_HOSTS: WS_HOSTS,
      CONTAINER: { getByName: vi.fn(() => ({ fetch: stubFetch })) },
    } as unknown as Env;

    const res = await worker.fetch(
      new Request(`${WS_URL}${path}`, { method, headers }),
      env,
      {} as ExecutionContext,
    );

    expect(res.status).toBe(404);
    expect(env.CONTAINER.getByName).not.toHaveBeenCalled();
    expect(stubFetch).not.toHaveBeenCalled();
  });

  it("rejects GET /app/{key} on WS host without Upgrade: websocket with 426 before waking DO", async () => {
    const stubFetch = vi.fn(async () => new Response("should-not-hit"));
    const env = {
      REVERB_WS_HOSTS: WS_HOSTS,
      CONTAINER: { getByName: vi.fn(() => ({ fetch: stubFetch })) },
    } as unknown as Env;

    for (const headers of [undefined, { Upgrade: "h2c" }]) {
      const res = await worker.fetch(
        new Request(`${WS_URL}/app/my-key`, { headers }),
        env,
        {} as ExecutionContext,
      );
      expect(res.status).toBe(426);
    }
    expect(env.CONTAINER.getByName).not.toHaveBeenCalled();
    expect(stubFetch).not.toHaveBeenCalled();
  });

  it("forwards WS request in DO to port 8081 preserving Origin/Upgrade/Sec-WebSocket-*/query and sanitizing X-Forwarded-*", async () => {
    const { container, portFetch } = fakeContainer();
    const env = { REVERB_WS_HOSTS: WS_HOSTS } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const req = new Request(`${WS_URL}/app/key_123?protocol=7&client=js`, {
      method: "GET",
      headers: {
        Origin: "https://www.botjao.com",
        Upgrade: "websocket",
        Connection: "Upgrade",
        "Sec-WebSocket-Key": "dGhlIHNhbXBsZSBub25jZQ==",
        "Sec-WebSocket-Version": "13",
        "CF-Connecting-IP": "203.0.113.10",
        "X-Forwarded-For": "1.2.3.4",
        "X-Forwarded-Host": "evil.example",
        "X-Forwarded-Port": "9999",
      },
    });
    const res = await instance.fetch(req);

    expect(res.status).toBe(200);
    expect(container.getTcpPort).toHaveBeenCalledWith(8081);
    expect(container.getTcpPort).not.toHaveBeenCalledWith(8080);

    const forwarded = portFetch.mock.calls[0]?.[0] as Request;
    const forwardedUrl = new URL(forwarded.url);
    expect(forwardedUrl.protocol).toBe("http:");
    expect(forwardedUrl.pathname).toBe("/app/key_123");
    expect(forwardedUrl.search).toBe("?protocol=7&client=js");
    expect(forwarded.headers.get("Origin")).toBe("https://www.botjao.com");
    expect(forwarded.headers.get("Upgrade")).toBe("websocket");
    expect(forwarded.headers.get("Sec-WebSocket-Key")).toBe("dGhlIHNhbXBsZSBub25jZQ==");
    expect(forwarded.headers.get("Sec-WebSocket-Version")).toBe("13");
    expect(forwarded.headers.get("X-Forwarded-Proto")).toBe("https");
    expect(forwarded.headers.get("X-Forwarded-For")).toBe("203.0.113.10");
    expect(forwarded.headers.get("X-Forwarded-Host")).toBeNull();
    expect(forwarded.headers.get("X-Forwarded-Port")).toBeNull();
  });

  it("keeps API host /api/health and /app/key on port 8080 only", async () => {
    const { container } = fakeContainer();
    const env = { REVERB_WS_HOSTS: WS_HOSTS } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    await instance.fetch(new Request(`${BASE_URL}/api/health`));
    await instance.fetch(
      new Request(`${BASE_URL}/app/key_123`, { headers: { Upgrade: "websocket" } }),
    );

    expect(container.getTcpPort).toHaveBeenCalledTimes(2);
    expect(container.getTcpPort).toHaveBeenNthCalledWith(1, 8080);
    expect(container.getTcpPort).toHaveBeenNthCalledWith(2, 8080);
    expect(container.getTcpPort).not.toHaveBeenCalledWith(8081);
  });

  it("retries cold-start on port 8081 and succeeds after 2 failures", async () => {
    const { container, portFetch } = fakeContainer();
    container.running = false;
    container.start.mockImplementation(() => {
      container.running = true;
    });
    portFetch
      .mockRejectedValueOnce(new Error("port 8081 not listening"))
      .mockRejectedValueOnce(new Error("port 8081 still booting"))
      .mockResolvedValueOnce(new Response("upgraded", { status: 200 }));
    const env = { REVERB_WS_HOSTS: WS_HOSTS, BACKEND_FORWARD_TIMEOUT_MS: "3000" } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const res = await instance.fetch(
      new Request(`${WS_URL}/app/key_123`, { headers: { Upgrade: "websocket" } }),
    );

    expect(res.status).toBe(200);
    expect(container.getTcpPort).toHaveBeenCalledWith(8081);
    expect(portFetch).toHaveBeenCalledTimes(3);
  });

  it("returns 503 when port 8081 stays unavailable past BACKEND_FORWARD_TIMEOUT_MS", async () => {
    const { container, portFetch } = fakeContainer();
    container.running = false;
    portFetch.mockRejectedValue(new Error("port 8081 unreachable"));
    const env = { REVERB_WS_HOSTS: WS_HOSTS, BACKEND_FORWARD_TIMEOUT_MS: "100" } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const res = await instance.fetch(
      new Request(`${WS_URL}/app/key_123`, { headers: { Upgrade: "websocket" } }),
    );

    expect(res.status).toBe(503);
    expect(container.getTcpPort).toHaveBeenCalledWith(8081);
    expect(container.getTcpPort).not.toHaveBeenCalledWith(8080);
  });

  it("defense in depth: direct DO call rejects /apps/1/events (404) and missing Upgrade (426) without waking container", async () => {
    const { container } = fakeContainer();
    container.running = false;
    const env = { REVERB_WS_HOSTS: WS_HOSTS } as unknown as Env;
    const instance = new BackendContainer(fakeCtx(container), env);

    const res404 = await instance.fetch(new Request(`${WS_URL}/apps/1/events`, { method: "POST" }));
    expect(res404.status).toBe(404);

    const res426 = await instance.fetch(new Request(`${WS_URL}/app/key_123`));
    expect(res426.status).toBe(426);

    expect(container.start).not.toHaveBeenCalled();
    expect(container.getTcpPort).not.toHaveBeenCalled();
  });
});
