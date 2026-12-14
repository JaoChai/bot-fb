// Minimal stand-in for the `cloudflare:workers` runtime module, used by
// vitest (Node) so src/index.ts can be imported and tested. The real
// runtime provides these classes natively; this file is never deployed.
export class DurableObject {
  ctx: unknown;
  env: unknown;

  constructor(ctx: unknown, env: unknown) {
    this.ctx = ctx;
    this.env = env;
  }
}
