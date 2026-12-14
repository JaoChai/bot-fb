// Worker proxy for Laravel Reverb on Cloudflare (ws.botjao.com).
//
// Both protocols share one route into the singleton `ReverbContainer`
// Durable Object ("primary-apac" with an apac-se location hint), which
// forwards everything to the Reverb server inside the container on port 8080:
//   - WebSocket upgrades from `laravel-echo` / `pusher-js`
//   - HTTP REST calls from `RealtimeHealthProbe` (GET /apps/{id}/channels)
//     and the Laravel broadcaster (POST /apps/{id}/events)
//
// Uses the Durable Object Container API (the `@cloudflare/containers`
// Container class is deprecated):
//   https://developers.cloudflare.com/containers/api/durable-object-container/

import { DurableObject } from "cloudflare:workers";

export interface Env extends Record<string, unknown> {
  /** Durable Object namespace bound to ReverbContainer. */
  CONTAINER: DurableObjectNamespace<ReverbContainer>;
}

/** Port Reverb listens on inside the container (cloudflare/reverb/Dockerfile). */
const CONTAINER_PORT = 8080;

/** Methods that may carry a request body (everything else is bodyless). */
const METHODS_WITH_BODY = new Set(["POST", "PUT", "PATCH"]);

/** Keep the container awake for 10 minutes of idleness (matches the design). */
const INACTIVITY_TIMEOUT_MS = 10 * 60 * 1000;

/** How long an incoming request may wait for the container to boot (ms). */
const FORWARD_TIMEOUT_MS = 10_000;
const RETRY_INTERVAL_MS = 250;

interface ContainerHandle {
  running: boolean;
  start(options: { enableInternet: boolean; env?: Record<string, string> }): void;
  monitor(): Promise<void>;
  getTcpPort(port: number): { fetch(input: RequestInfo | URL, init?: RequestInit): Promise<Response> };
  setInactivityTimeout(ms: number): Promise<void>;
}

type ContainerState = DurableObjectState & { container?: ContainerHandle };

export class ReverbContainer extends DurableObject<Env> {
  /** Shared startup promise so concurrent upgrades start the container once. */
  private startup?: Promise<void>;
  private monitorArmed = false;
  /** Whether the container currently has an inactivity timeout armed (QA N4). */
  private timeoutArmed = false;
  /** Shared arming promise so concurrent requests re-arm the timeout once. */
  private timeoutArming?: Promise<void>;

  constructor(ctx: DurableObjectState, env: Env) {
    super(ctx, env);

    // Re-arm the inactivity timeout when the DO restarts while the container
    // is still running (deploy/eviction), so idle WS keep-alive still holds.
    // A failure here must not break the DO — the next request retries (N4).
    const container = (this.ctx as ContainerState).container;
    if (container?.running) {
      void this.ctx.blockConcurrencyWhile(() =>
        this.armInactivityTimeout().catch((error: unknown) =>
          console.error("reverb setInactivityTimeout failed at DO start (will retry on next request)", error),
        ),
      );
    }
  }

  /** HTTP + WebSocket upgrade entry: ensure running, then proxy as-is. */
  async fetch(request: Request): Promise<Response> {
    await this.ensureRunning();
    return this.forwardWithRetry(request);
  }

  async ensureRunning(): Promise<void> {
    const container = this.containerHandle();

    if (container.running) {
      this.armMonitor();
      if (!this.timeoutArmed) {
        // QA N4: a previous setInactivityTimeout failed after start() — retry
        // now so the container never keeps running without a timeout. The
        // container itself is healthy, so a failed re-arm is logged and the
        // request still proceeds; the next request retries again.
        await this.armInactivityTimeout().catch((error: unknown) =>
          console.error("reverb setInactivityTimeout failed (will retry on next request)", error),
        );
      }
      return;
    }

    if (this.startup === undefined) {
      container.start({
        enableInternet: true,
        env: this.containerEnv(),
      });
      this.startup = container
        .monitor()
        .catch((error: unknown) => console.error("reverb container exited with error", error))
        .finally(() => {
          this.startup = undefined;
          this.monitorArmed = false;
          this.timeoutArmed = false;
        });
      // Re-arm the inactivity timeout AFTER every start: without it the
      // container stops "soon after the DO goes idle" (Cloudflare default),
      // cutting idle WebSocket connections far earlier than the 10-minute
      // window promised in the design.
      // QA N6: a failed arming must not fail the request that woke the
      // container — log it like the running branch; timeoutArmed stays false
      // so the next request/cron tick retries.
      await this.armInactivityTimeout().catch((error: unknown) =>
        console.error("reverb setInactivityTimeout failed (will retry on next request)", error),
      );
    }
  }

  /**
   * Arm the inactivity timeout once per arming attempt (QA N4): concurrent
   * callers share the promise, a success flips `timeoutArmed`, and any
   * failure leaves it flipped off so a later request retries.
   */
  private armInactivityTimeout(): Promise<void> {
    if (this.timeoutArming === undefined) {
      this.timeoutArming = this.containerHandle()
        .setInactivityTimeout(INACTIVITY_TIMEOUT_MS)
        .then(() => {
          this.timeoutArmed = true;
        })
        .finally(() => {
          this.timeoutArming = undefined;
        });
    }
    return this.timeoutArming;
  }

  private containerHandle(): ContainerHandle {
    const container = (this.ctx as ContainerState).container;
    if (!container) {
      throw new Error("No container is configured for this Durable Object");
    }
    return container;
  }

  private armMonitor(): void {
    if (this.monitorArmed) {
      return;
    }
    const container = this.containerHandle();
    this.monitorArmed = true;
    void container
      .monitor()
      .catch((error: unknown) => console.error("reverb container exited with error", error))
      .finally(() => {
        this.monitorArmed = false;
        this.startup = undefined;
        this.timeoutArmed = false;
      });
  }

  /**
   * Proxy into the container. Bodyless requests retry briefly while the
   * container boots; requests with a body are tried exactly ONCE.
   *
   * B1: the container port speaks plain HTTP, while the Worker receives
   * `https://` requests (wss:// upgrades arrive as https too). Forwarding
   * the original request as-is makes the runtime attempt TLS on port 8080
   * and fail every attempt (503), so the URL is rewritten to `http:` while
   * host/path/query and the upgrade headers stay untouched, and the original
   * scheme is flagged via `X-Forwarded-Proto`.
   *
   * R1 (redirect): the rebuilt Request uses `redirect: "manual"` so 3xx
   * answers are returned to the client as-is instead of being followed
   * inside the Worker.
   *
   * R1 (retry): a fetch error cannot tell a pre-send connection failure from
   * a connection lost AFTER the container received the request, so requests
   * with a body (POST/PUT/PATCH — broadcast events) are never resent: a
   * duplicate could broadcast an event twice. Bodyless requests (GET probes,
   * WebSocket upgrades) keep the boot-time retry loop.
   *
   * P1 (cold start): before that single send, a request with a body first
   * waits in waitForReady() until the container port answers at all, so a
   * broadcast arriving during the boot window is delivered once Reverb is
   * listening instead of failing immediately. If the container never becomes
   * ready within the timeout budget, the 503 goes out WITHOUT the request
   * being sent at all.
   */
  private async forwardWithRetry(request: Request): Promise<Response> {
    const timeoutMs = Math.max(0, Number(this.env.REVERB_FORWARD_TIMEOUT_MS ?? FORWARD_TIMEOUT_MS));
    let lastError: unknown = null;

    const url = new URL(request.url);
    const originalProto = url.protocol.replace(":", "");
    url.protocol = "http:";
    const headers = new Headers(request.headers);
    headers.set("X-Forwarded-Proto", originalProto);
    // QA 2026-12-09 (Important): the client is untrusted. The backend trusts
    // all proxies (TrustProxies.php), so a client-supplied X-Forwarded-For
    // could spoof its IP, and X-Forwarded-Host/Port could poison URL
    // generation. The edge sets CF-Connecting-IP to the real client IP:
    // overwrite XFF with it and drop client-supplied XFH/XFP. No
    // CF-Connecting-IP (non-edge request) fails closed: the client XFF is
    // removed entirely. X-Forwarded-Proto stays worker-set above (the real
    // scheme, B1); Railway is untouched — this code runs only on the
    // Cloudflare Workers.
    const clientIp = request.headers.get("CF-Connecting-IP");
    if (clientIp) {
      headers.set("X-Forwarded-For", clientIp);
    } else {
      headers.delete("X-Forwarded-For");
    }
    headers.delete("X-Forwarded-Host");
    headers.delete("X-Forwarded-Port");
    // Buffer once: ArrayBuffers are not consumed by Request construction,
    // so a retry could rebuild the request without touching a used body.
    const hasBody = METHODS_WITH_BODY.has(request.method);
    const body = hasBody ? await request.arrayBuffer() : undefined;
    // Q1: the retry/probe budget starts only AFTER the body upload finished,
    // so a slow client upload cannot exhaust it before the readiness probe
    // runs. Bodyless requests never await here, so their budget is unchanged.
    const deadline = Date.now() + timeoutMs;
    const makeContainerRequest = () =>
      new Request(url, {
        method: request.method,
        headers,
        body: body !== undefined && body.byteLength > 0 ? body : undefined,
        redirect: "manual",
      });

    if (hasBody) {
      // P1: wait for the port to answer first, then send the body request
      // exactly once. On timeout the request is never sent (503 as before).
      if (!(await this.waitForReady(deadline))) {
        console.error("reverb container not ready in time; request with a body not sent (P1)");
        return Response.json({ error: "reverb container unavailable" }, { status: 503 });
      }
      try {
        return await this.containerHandle().getTcpPort(CONTAINER_PORT).fetch(makeContainerRequest());
      } catch (error) {
        console.error("reverb container request with a body failed (no retry, R1)", error);
        return Response.json({ error: "reverb container unavailable" }, { status: 503 });
      }
    }

    while (Date.now() < deadline) {
      try {
        return await this.containerHandle().getTcpPort(CONTAINER_PORT).fetch(makeContainerRequest());
      } catch (error) {
        lastError = error;
        await new Promise((resolve) => setTimeout(resolve, RETRY_INTERVAL_MS));
      }
    }

    console.error("reverb container unavailable after retries", lastError);
    return Response.json({ error: "reverb container unavailable" }, { status: 503 });
  }

  /**
   * Poll the container port until it answers HTTP at all (P1). Reverb has no
   * /up health route (see Dockerfile), so ANY response — e.g. the 404 for the
   * probe — proves the server is listening and will accept the request, while
   * a thrown fetch means the boot has not bound port 8080 yet. `deadline` is
   * the same budget the bodyless retry loop uses; on timeout the caller
   * answers 503 without sending the pending request with a body.
   */
  private async waitForReady(deadline: number): Promise<boolean> {
    while (Date.now() < deadline) {
      try {
        const res = await this.containerHandle().getTcpPort(CONTAINER_PORT).fetch("http://container/up");
        // The probe body is never read: cancel it so the runtime does not
        // keep the connection buffered (QA Minor). ANY answer counts as
        // ready — reverb has no /up route.
        void res.body?.cancel().catch(() => {});
        return true;
      } catch {
        // Port 8080 not listening yet (boot in progress) — keep polling.
      }
      await new Promise((resolve) => setTimeout(resolve, RETRY_INTERVAL_MS));
    }
    return false;
  }

  /**
   * Environment for the Reverb process (APP_KEY, REVERB_APP_ID/KEY/SECRET,
   * REVERB_HOST, REVERB_ALLOWED_ORIGINS, ...). Values come from Worker
   * secrets/vars — never stored in code. Non-string entries are excluded.
   */
  private containerEnv(): Record<string, string> {
    const forwarded: Record<string, string> = {
      PORT: String(CONTAINER_PORT),
      CLOUDFLARE_CONTAINER: "true",
    };
    for (const [key, value] of Object.entries(this.env)) {
      if (typeof value === "string") {
        forwarded[key] = value;
      }
    }
    return forwarded;
  }
}

/**
 * Worker entry: route all traffic (WebSocket upgrades and REST) into the
 * singleton Reverb container.
 */
export default {
  async fetch(request: Request, env: Env, _ctx: ExecutionContext): Promise<Response> {
    // APAC placement: new DO name + location hint so the singleton lives near
    // the Neon database (Singapore) instead of US-East (see backend worker).
    return env.CONTAINER.getByName("primary-apac", { locationHint: "apac-se" }).fetch(request);
  },
} satisfies ExportedHandler<Env>;
