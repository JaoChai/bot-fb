/**
 * bot-fb Frontend Worker — Workers Static Assets + /health
 *
 * คุมพฤติกรรมให้ตรงกับ server.js เดิมบน Railway:
 * - GET /health → 200 {"status":"ok"} (JSON) — สำหรับ CI smoke test
 * - ทุก path อื่น → static assets โดย wrangler จัดการ SPA fallback
 *   (not_found_handling: "single-page-application" ใน wrangler.jsonc)
 *
 * หมายเหตุ cache: ไฟล์ static ได้ default `public, max-age=0, must-revalidate`
 * + ETag (เทียบเท่า no-cache ของ HTML ใน server.js เดิม) และ /assets/*
 * ได้ immutable จากไฟล์ _headers ที่ `npm run sync:headers` ก๊อปเข้า dist
 */

export interface Env {
  /** Static Assets binding (ดู `assets.binding` ใน wrangler.jsonc) */
  ASSETS: { fetch: (request: Request) => Promise<Response> };
}

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const { pathname } = new URL(request.url);

    if (pathname === '/health') {
      return Response.json({ status: 'ok' });
    }

    return env.ASSETS.fetch(request);
  },
};
