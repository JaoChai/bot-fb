// Worker router for the bot-fb backend on Cloudflare (api.botjao.com).
//
// Every HTTP request is forwarded to a singleton `BackendContainer` Durable
// Object ("primary-apac", looked up with an apac-se location hint so the
// singleton is created near the Singapore Neon database, not US-East), which
// proxies it into the PHP container on port 8080.
// A Cron Trigger (`* * * * *`) calls `scheduled()` below, which pings
// `GET /up` inside the container to keep it warm (LINE webhook cold-start
// cut-off is ~1.8s — a cold container would eat that budget).
//
// Uses the Durable Object Container API (the `@cloudflare/containers`
// Container class is deprecated):
//   - start(): https://developers.cloudflare.com/containers/api/durable-object-container/#start
//   - getTcpPort(): .../#gettcpport
//   - setInactivityTimeout(): .../#setinactivitytimeout

import { DurableObject } from "cloudflare:workers";

export interface Env extends Record<string, unknown> {
  /** Durable Object namespace bound to BackendContainer. */
  CONTAINER: DurableObjectNamespace<BackendContainer>;
  /** Comma-separated WebSocket hostnames routed to Reverb on port 8081. */
  REVERB_WS_HOSTS?: string;
}

/** Port nginx listens on inside the container (cloudflare/backend/Dockerfile). */
const CONTAINER_PORT = 8080;

/** Port Laravel Reverb listens on inside the container (supervisord.conf.tpl). */
const REVERB_PORT = 8081;

export type RequestRoute = "api" | "ws" | "reject-404" | "reject-426";

/** Strictly allow /app/<key> with safe characters (no %, no ., no .., no nested slashes). */
const ALLOWED_WS_PATH_RE = /^\/app\/[A-Za-z0-9._-]+$/;

/** Match a hostname against the comma-separated REVERB_WS_HOSTS env value. */
export function isWsHost(hostname: string, wsHostsEnv: string | undefined): boolean {
  if (!wsHostsEnv) {
    return false;
  }
  const normalized = hostname.trim().toLowerCase();
  if (!normalized) {
    return false;
  }
  return wsHostsEnv
    .split(",")
    .map((entry) => entry.trim().toLowerCase())
    .filter(Boolean)
    .includes(normalized);
}

/** Return true only for canonical /app/<appKey> paths without encoding or dot segments. */
export function isAllowedWsPath(pathname: string): boolean {
  if (pathname.includes("%") || !ALLOWED_WS_PATH_RE.test(pathname)) {
    return false;
  }
  const key = pathname.slice("/app/".length);
  return key !== "." && key !== "..";
}

/** Extract the raw request path before query/fragment without percent-decoding or dot collapse. */
function rawPathOf(urlString: string): string {
  const afterScheme = urlString.indexOf("://");
  const pathStart = afterScheme >= 0 ? urlString.indexOf("/", afterScheme + 3) : urlString.indexOf("/");
  if (pathStart < 0) {
    return "/";
  }
  const queryStart = urlString.indexOf("?", pathStart);
  const hashStart = urlString.indexOf("#", pathStart);
  const endCandidates = [queryStart, hashStart].filter((idx) => idx >= 0);
  const pathEnd = endCandidates.length > 0 ? Math.min(...endCandidates) : urlString.length;
  return urlString.slice(pathStart, pathEnd);
}

/** Classify incoming Worker/DO requests before waking the container. */
export function classifyWsRequest(request: Request, wsHostsEnv: string | undefined): RequestRoute {
  const url = new URL(request.url);
  if (!isWsHost(url.hostname, wsHostsEnv)) {
    return "api";
  }
  if (request.method !== "GET") {
    return "reject-404";
  }
  const rawPath = rawPathOf(request.url);
  if (!isAllowedWsPath(rawPath) || !isAllowedWsPath(url.pathname)) {
    return "reject-404";
  }
  if (request.headers.get("Upgrade")?.toLowerCase() !== "websocket") {
    return "reject-426";
  }
  return "ws";
}

function rejectWsResponse(route: "reject-404" | "reject-426"): Response {
  if (route === "reject-426") {
    return new Response("Upgrade Required", { status: 426, headers: { Upgrade: "websocket" } });
  }
  return new Response("Not Found", { status: 404 });
}

/** Methods that may carry a request body (everything else is bodyless). */
const METHODS_WITH_BODY = new Set(["POST", "PUT", "PATCH"]);

/** Keep the container awake for 10 minutes of idleness; the cron re-arms it. */
const INACTIVITY_TIMEOUT_MS = 10 * 60 * 1000;

/** How long an incoming request may wait for the container to boot (ms). */
const FORWARD_TIMEOUT_MS = 10_000;
const RETRY_INTERVAL_MS = 250;

/**
 * Minimal shape of the container handle from the Durable Object Container API.
 * Kept local so the code is not coupled to a specific @cloudflare/workers-types
 * version for the `DurableObjectState.container` property.
 */
interface ContainerHandle {
  running: boolean;
  start(options: { enableInternet: boolean; env?: Record<string, string> }): void;
  monitor(): Promise<void>;
  getTcpPort(port: number): { fetch(input: RequestInfo | URL, init?: RequestInit): Promise<Response> };
  setInactivityTimeout(ms: number): Promise<void>;
}

type ContainerState = DurableObjectState & { container?: ContainerHandle };

export class BackendContainer extends DurableObject<Env> {
  /** Shared startup promise so concurrent requests start the container once. */
  private startup?: Promise<void>;
  private monitorArmed = false;
  /** Whether the container currently has an inactivity timeout armed (QA N4). */
  private timeoutArmed = false;
  /** Shared arming promise so concurrent requests re-arm the timeout once. */
  private timeoutArming?: Promise<void>;

  constructor(ctx: DurableObjectState, env: Env) {
    super(ctx, env);

    // The DO may restart (deploy/eviction) while its container keeps running:
    // re-arm the inactivity timeout so the cron's keep-warm contract holds.
    // A failure here must not break the DO — the next request retries (N4).
    const container = (this.ctx as ContainerState).container;
    if (container?.running) {
      void this.ctx.blockConcurrencyWhile(() =>
        this.armInactivityTimeout().catch((error: unknown) =>
          console.error("backend setInactivityTimeout failed at DO start (will retry on next request)", error),
        ),
      );
    }
  }

  /** HTTP/WS entry: defense-in-depth classification before waking the container. */
  async fetch(request: Request): Promise<Response> {
    const route = classifyWsRequest(request, this.env.REVERB_WS_HOSTS as string | undefined);
    if (route === "reject-404" || route === "reject-426") {
      return rejectWsResponse(route);
    }
    await this.ensureRunning();
    return this.forwardWithRetry(request, route === "ws" ? REVERB_PORT : CONTAINER_PORT);
  }

  /**
   * Keep-warm probe called by the cron trigger: boots the container if needed
   * and fetches GET /up (Laravel's built-in health route). Never throws — the
   * cron must not fail the worker on a slow boot.
   */
  async ping(): Promise<{ ok: boolean; status: number | null }> {
    await this.ensureRunning();

    try {
      const res = await this.containerPort().fetch("http://container/up");
      return { ok: res.ok, status: res.status };
    } catch {
      return { ok: false, status: null };
    }
  }

  /** Start the container if it is not running (single shared startup). */
  async ensureRunning(): Promise<void> {
    const container = this.containerHandle();

    if (container.running) {
      this.armMonitor();
      if (!this.timeoutArmed) {
        // QA N4: a previous setInactivityTimeout failed after start() — retry
        // now so the container never keeps running without a timeout. The
        // container itself is healthy, so a failed re-arm is logged and the
        // request still proceeds; the next request/cron tick retries again.
        await this.armInactivityTimeout().catch((error: unknown) =>
          console.error("backend setInactivityTimeout failed (will retry on next request)", error),
        );
      }
      return;
    }

    if (this.startup === undefined) {
      container.start({
        enableInternet: true, // outbound TCP to Neon, OpenRouter, LINE/Meta/Telegram, R2
        env: this.containerEnv(),
      });
      this.startup = container
        .monitor()
        .catch((error: unknown) => console.error("backend container exited with error", error))
        .finally(() => {
          // Container stopped: the next request/cron tick restarts it.
          this.startup = undefined;
          this.monitorArmed = false;
          this.timeoutArmed = false;
        });
      // Re-arm the inactivity timeout AFTER every start: without it the
      // container stops "soon after the DO goes idle" (Cloudflare default),
      // which would sleep the container between cron keep-warm ticks.
      // QA N6: a failed arming must not fail the request that woke the
      // container — log it like the running branch; timeoutArmed stays false
      // so the next request/cron tick retries.
      await this.armInactivityTimeout().catch((error: unknown) =>
        console.error("backend setInactivityTimeout failed (will retry on next request)", error),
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

  private containerPort(
    port: number = CONTAINER_PORT,
  ): ContainerHandle["getTcpPort"] extends (p: number) => infer P ? P : never {
    return this.containerHandle().getTcpPort(port);
  }

  /**
   * Observe container exit even when no request triggered the start, so the
   * next request knows to restart instead of failing on a dead port.
   */
  private armMonitor(): void {
    if (this.monitorArmed) {
      return;
    }
    const container = this.containerHandle();
    this.monitorArmed = true;
    void container
      .monitor()
      .catch((error: unknown) => console.error("backend container exited with error", error))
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
   * `https://` requests. Forwarding the original request as-is makes the
   * runtime attempt TLS on port 8080 and fail every attempt (503), so the
   * URL is rewritten to `http:` — keeping scheme-only differences out of
   * host/path/query, which Laravel then rebuilds via `X-Forwarded-Proto`
   * (trusted in backend/app/Http/Middleware/TrustProxies.php).
   *
   * R1 (redirect): the rebuilt Request uses `redirect: "manual"` so Laravel
   * 3xx answers are returned to the browser as-is instead of being followed
   * inside the Worker (matches the pre-Worker proxy behaviour).
   *
   * R1 (retry): a fetch error cannot tell a pre-send connection failure from
   * a connection lost AFTER the container received the request, so requests
   * with a body (POST/PUT/PATCH — webhooks, broadcasting auth) are never
   * resent: a duplicate could process a webhook twice. A failure surfaces as
   * 503 and the caller decides (LINE/Meta retry webhooks themselves;
   * `webhook_event_id` dedupe guards the rest). Idempotent, bodyless requests
   * (GET/HEAD, WebSocket upgrades) keep the boot-time retry loop.
   *
   * P1 (cold start): before that single send, a request with a body first
   * waits in waitForReady() until the container answers GET /up, so a webhook
   * arriving during the boot window is delivered once the app is up instead
   * of failing immediately. If the container never becomes ready within the
   * timeout budget, the 503 goes out WITHOUT the request being sent at all.
   */
  private async forwardWithRetry(request: Request, port: number = CONTAINER_PORT): Promise<Response> {
    const timeoutMs = Math.max(0, Number(this.env.BACKEND_FORWARD_TIMEOUT_MS ?? FORWARD_TIMEOUT_MS));
    let lastError: unknown = null;

    const url = new URL(request.url);
    const originalProto = url.protocol.replace(":", "");
    url.protocol = "http:";
    const headers = new Headers(request.headers);
    headers.set("X-Forwarded-Proto", originalProto);
    // QA 2026-12-09 (Important): the client is untrusted. Laravel trusts all
    // proxies (backend/app/Http/Middleware/TrustProxies.php), so a client
    // could spoof X-Forwarded-For to dodge the login rate limiter, or poison
    // X-Forwarded-Host/Port used for URL generation. The edge sets
    // CF-Connecting-IP to the real client IP: overwrite XFF with it and drop
    // client-supplied XFH/XFP. No CF-Connecting-IP (non-edge request) fails
    // closed: the client XFF is removed entirely. X-Forwarded-Proto stays
    // worker-set above (the real scheme, B1); Railway is untouched — this
    // code runs only on the Cloudflare Workers.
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
    // so a slow client upload (e.g. a KB document over a slow link) cannot
    // exhaust it before the readiness probe runs. Bodyless requests never
    // await here, so their budget is unchanged.
    const deadline = Date.now() + timeoutMs;
    const makeContainerRequest = () =>
      new Request(url, {
        method: request.method,
        headers,
        body: body !== undefined && body.byteLength > 0 ? body : undefined,
        redirect: "manual",
      });

    if (hasBody) {
      // P1: wait for the app to answer /up first, then send the body request
      // exactly once. On timeout the request is never sent (503 as before).
      if (!(await this.waitForReady(deadline))) {
        console.error("backend container not ready in time; request with a body not sent (P1)");
        return Response.json({ error: "backend container unavailable" }, { status: 503 });
      }
      try {
        return await this.containerPort(port).fetch(makeContainerRequest());
      } catch (error) {
        console.error("backend container request with a body failed (no retry, R1)", error);
        return Response.json({ error: "backend container unavailable" }, { status: 503 });
      }
    }

    while (Date.now() < deadline) {
      try {
        return await this.containerPort(port).fetch(makeContainerRequest());
      } catch (error) {
        lastError = error;
        await new Promise((resolve) => setTimeout(resolve, RETRY_INTERVAL_MS));
      }
    }

    console.error("backend container unavailable after retries", lastError);
    return Response.json({ error: "backend container unavailable" }, { status: 503 });
  }

  /**
   * Poll GET /up until Laravel answers 2xx (P1). The probe is bodyless and
   * safe to repeat while the container boots; `deadline` is the same budget
   * the bodyless retry loop uses. Returns false on timeout — the caller then
   * answers 503 without sending the pending request with a body.
   */
  private async waitForReady(deadline: number): Promise<boolean> {
    while (Date.now() < deadline) {
      try {
        const res = await this.containerPort().fetch("http://container/up");
        // The probe body is never read: cancel it so the runtime does not
        // keep the /up connection buffered (QA Minor).
        void res.body?.cancel().catch(() => {});
        if (res.ok) {
          return true;
        }
      } catch {
        // Port 8080 not listening yet (boot in progress) — keep polling.
      }
      await new Promise((resolve) => setTimeout(resolve, RETRY_INTERVAL_MS));
    }
    return false;
  }

  /**
   * Environment for the container process. Secrets and vars live in the
   * Worker environment (`wrangler secret put` / vars); this forwards their
   * VALUES, never stores them in code. Non-string entries (bindings, objects)
   * are excluded.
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
 * Worker entry: route all HTTP traffic into the singleton container, and use
 * the cron trigger to keep it warm.
 */
export default {
  async fetch(request: Request, env: Env, _ctx: ExecutionContext): Promise<Response> {
    // Reject invalid WS-host requests at the Worker edge before waking the DO/container.
    const route = classifyWsRequest(request, env.REVERB_WS_HOSTS);
    if (route === "reject-404" || route === "reject-426") {
      return rejectWsResponse(route);
    }
    // APAC placement: the old "primary" DO was created in US-East and a
    // locationHint cannot move an existing DO, so the singleton was renamed —
    // lookups must use the new name + hint or the US copy keeps serving.
    return env.CONTAINER.getByName("primary-apac", { locationHint: "apac-se" }).fetch(request);
  },

  async scheduled(
    _controller: ScheduledController,
    env: Env,
    _ctx: ExecutionContext,
  ): Promise<void> {
    // Same name + hint as fetch(): a bare "primary" lookup from this cron
    // would recreate the US-East DO it is meant to keep warm.
    const result = await env.CONTAINER.getByName("primary-apac", { locationHint: "apac-se" }).ping();
    if (!result.ok) {
      console.error(`keep-warm /up failed (status=${result.status})`);
    }
  },
} satisfies ExportedHandler<Env>;

