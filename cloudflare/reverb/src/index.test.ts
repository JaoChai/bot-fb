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

    // APAC placement (Tech Lead 2026-12-09): same contract as the backend
    // worker — new DO name + location hint, so the singleton is created in
    // Southeast Asia near the Neon database instead of US-East.
    expect(env.CONTAINER.getByName).toHaveBeenCalledWith("primary-apac", { locationHint: "apac-se" });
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

  it("answers the cold-start request even when arming throws, then retries on the next request (QA N6)", async () => {
    const { container } = fakeContainer();
    container.running = false;
    container.setInactivityTimeout.mockRejectedValueOnce(new Error("arm failed"));
    // The real Container API marks the container running as soon as start() is called.
    container.start.mockImplementation(() => {
      container.running = true;
    });
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);

    // The request that woke the container must not fail because arming failed:
    // idle WebSocket clients must still get their upgrade (QA N6).
    const res = await instance.fetch(new Request(`${BASE_URL}/app/fake-key`));
    expect(res.status).toBe(200);
    expect(container.start).toHaveBeenCalledTimes(1);
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(1);

    // The next request must still re-arm: the container must never keep
    // running without a timeout (QA N4).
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
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);
    await new Promise((resolve) => setTimeout(resolve, 0)); // let the constructor arming settle

    const first = await instance.fetch(new Request(`${BASE_URL}/app/fake-key`));
    expect(first.status).toBe(200); // an arming failure must not fail the request itself
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(2);

    await instance.fetch(new Request(`${BASE_URL}/app/fake-key`)); // arming recovers here
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(3);

    await instance.fetch(new Request(`${BASE_URL}/app/fake-key`)); // already armed: no more calls
    expect(container.setInactivityTimeout).toHaveBeenCalledTimes(3);
    expect(container.setInactivityTimeout).toHaveBeenLastCalledWith(10 * 60 * 1000);

    errorSpy.mockRestore();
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

describe("container request rewrite (B1)", () => {
  it("rewrites https to plain http for the container port, keeping host/path/query and upgrade headers (B1)", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/app/fake-key?protocol=7&client=js`, {
      headers: { Upgrade: "websocket", Connection: "Upgrade" },
    }));

    expect(portFetch).toHaveBeenCalledTimes(1);
    const forwarded = portFetch.mock.calls[0][0] as Request;
    const url = new URL(forwarded.url);
    // Port 8080 inside the container speaks plain HTTP: an https:// URL makes
    // the runtime attempt TLS and fail every attempt (503 on every request).
    expect(url.protocol).toBe("http:");
    expect(url.host).toBe("ws.botjao.com");
    expect(url.pathname + url.search).toBe("/app/fake-key?protocol=7&client=js");
    expect(forwarded.headers.get("x-forwarded-proto")).toBe("https");
    expect(forwarded.headers.get("upgrade")).toBe("websocket");
    expect(forwarded.headers.get("connection")).toBe("Upgrade");
  });

  it("forwards with redirect manual so Laravel 3xx goes back to the browser (R1)", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/apps/fake-app-id/channels`));

    const forwarded = portFetch.mock.calls[0][0] as Request;
    // A freshly built Request defaults to redirect:"follow"; that would make
    // the Worker chase a 3xx internally instead of returning it to the client.
    expect(forwarded.redirect).toBe("manual");
  });

  it("never resends a POST after a failed attempt (R1: no double broadcast)", async () => {
    const { container, portFetch } = fakeContainer();
    // The POST attempt itself transmits the body and THEN dies (connection
    // lost after send): resending could broadcast an event twice, and the
    // fetch error cannot tell this case from a pre-send failure — so requests
    // with a body still get exactly one attempt and a 503 goes to the caller.
    // (P1 readiness probes are bodyless GETs, answered separately: reverb has
    // no /up route, so the probe's 404 still proves the port is serving.)
    portFetch.mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (url.endsWith("/up")) return new Response("no health route", { status: 404 });
      await (input as Request).arrayBuffer();
      throw new Error("connection lost");
    });
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    const env = { REVERB_FORWARD_TIMEOUT_MS: "400" } as unknown as Env;
    const instance = new ReverbContainer(fakeCtx(container), env);

    const res = await instance.fetch(new Request(`${BASE_URL}/apps/fake-app-id/events`, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ event: "ping" }),
    }));

    expect(res.status).toBe(503);
    const postCalls = portFetch.mock.calls.filter(([input]) => typeof input !== "string").length;
    expect(postCalls).toBe(1);
    expect(errorSpy).toHaveBeenCalled();

    errorSpy.mockRestore();
  });
});

describe("client header sanitization (QA 2026-12-09: spoofed IP/host)", () => {
  it("overwrites client X-Forwarded-For with the real CF-Connecting-IP", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/apps/fake-app-id/channels`, {
      headers: {
        // Spoofed: an outsider tries to make the backend log a different IP
        // than the real client (TrustProxies.php trusts all proxies).
        "x-forwarded-for": "10.0.0.1, 10.0.0.2",
        // What the Cloudflare edge sets: the real client IP.
        "cf-connecting-ip": "203.0.113.9",
      },
    }));

    const forwarded = portFetch.mock.calls[0][0] as Request;
    expect(forwarded.headers.get("x-forwarded-for")).toBe("203.0.113.9");
    expect(forwarded.headers.get("x-forwarded-for")).not.toContain("10.0.0.1");
  });

  it("drops client-supplied X-Forwarded-Host and X-Forwarded-Port", async () => {
    const { container, portFetch } = fakeContainer();
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/app/fake-key`, {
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
    const instance = new ReverbContainer(fakeCtx(container), {} as Env);

    await instance.fetch(new Request(`${BASE_URL}/apps/fake-app-id/channels`, {
      headers: { "x-forwarded-for": "10.0.0.1" },
    }));

    const forwarded = portFetch.mock.calls[0][0] as Request;
    expect(forwarded.headers.get("x-forwarded-for")).toBeNull();
  });
});

describe("cold-start readiness before body requests (P1)", () => {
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

  it("waits for the reverb port to listen before the one POST, which is still sent exactly once (P1)", async () => {
    const { container, portFetch } = fakeContainer();
    container.running = false;
    // The real Container API flips `running` as soon as start() is called,
    // but port 8080 only listens once reverb:start finishes booting.
    container.start.mockImplementation(() => {
      container.running = true;
    });
    let probes = 0;
    portFetch.mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (url.endsWith("/up")) {
        probes += 1;
        if (probes <= 2) throw new Error("port 8080 not listening yet");
        // Reverb has no /up route (Dockerfile): once listening it answers
        // 404 — enough to prove the server accepts requests.
        return new Response("no health route", { status: 404 });
      }
      // The broadcaster's event must not reach reverb before it listens.
      if (probes < 3) throw new Error("container not ready");
      return new Response("ok");
    });
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    const env = { REVERB_FORWARD_TIMEOUT_MS: "3000" } as unknown as Env;
    const instance = new ReverbContainer(fakeCtx(container), env);

    const res = await instance.fetch(new Request(`${BASE_URL}/apps/fake-app-id/events`, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ event: "ping" }),
    }));

    expect(res.status).toBe(200);
    expect(await res.text()).toBe("ok");
    expect(probes).toBe(3); // really waited: two failed probes, then any answer
    expect(countPostCalls(portFetch)).toBe(1); // exactly one POST into the container (R1)
    expect(container.start).toHaveBeenCalledTimes(1);

    errorSpy.mockRestore();
  });

  it("answers 503 without sending the POST when reverb never starts listening (P1)", async () => {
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
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    const env = { REVERB_FORWARD_TIMEOUT_MS: "400" } as unknown as Env;
    const instance = new ReverbContainer(fakeCtx(container), env);

    const res = await instance.fetch(new Request(`${BASE_URL}/apps/fake-app-id/events`, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ event: "ping" }),
    }));

    expect(res.status).toBe(503);
    expect(probes).toBeGreaterThan(0); // probed until the deadline, not a blind 503
    expect(countPostCalls(portFetch)).toBe(0); // the broadcast never reached reverb

    errorSpy.mockRestore();
  });

  it("starts the probe budget only after a slow client upload finishes (Q1)", async () => {
    const { container, portFetch } = fakeContainer(); // running: true — reverb is listening
    portFetch.mockImplementation(async (input: RequestInfo | URL) => {
      const url = typeof input === "string" ? input : input instanceof URL ? input.href : input.url;
      if (url.endsWith("/up")) return new Response("no health route", { status: 404 });
      return new Response("ok");
    });
    // The upload itself takes ~400ms — longer than the 300ms budget. The
    // buggy pre-read deadline was already exhausted when the probe would
    // run, so the broadcast died with 503 even though reverb is listening.
    const errorSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    const env = { REVERB_FORWARD_TIMEOUT_MS: "300" } as unknown as Env;
    const instance = new ReverbContainer(fakeCtx(container), env);

    const init = {
      method: "POST",
      headers: { "content-type": "application/octet-stream" },
      body: slowBody(400, 5),
      // Node/undici requires this when the body is a stream.
      duplex: "half",
    } as unknown as RequestInit;
    const res = await instance.fetch(new Request(`${BASE_URL}/apps/fake-app-id/events`, init));

    expect(res.status).toBe(200);
    expect(await res.text()).toBe("ok");
    expect(countPostCalls(portFetch)).toBe(1); // exactly one POST into the container (R1)
    expect(container.start).not.toHaveBeenCalled(); // it never slept

    errorSpy.mockRestore();
  });
});
