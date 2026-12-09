import { describe, expect, it, vi } from 'vitest';
import worker, { type Env } from './index';

const makeRequest = (path: string): Request =>
  new Request(`https://www.botjao.com${path}`);

const makeEnv = (assetsFetch: Env['ASSETS']['fetch']): Env => ({
  ASSETS: { fetch: assetsFetch },
});

describe('bot-fb frontend worker', () => {
  it('GET /health คืน 200 {"status":"ok"} เป็น JSON โดยไม่ผ่าน static assets', async () => {
    const assetsFetch = vi.fn();
    const response = await worker.fetch(makeRequest('/health'), makeEnv(assetsFetch));

    expect(response.status).toBe(200);
    expect(response.headers.get('content-type')).toContain('application/json');
    await expect(response.json()).resolves.toEqual({ status: 'ok' });
    expect(assetsFetch).not.toHaveBeenCalled();
  });

  it('ทุก path อื่นส่งต่อให้ static assets (SPA fallback) พร้อม request เดิม', async () => {
    const assetResponse = new Response('<!doctype html>index', { status: 200 });
    const assetsFetch = vi.fn().mockResolvedValue(assetResponse);
    const request = makeRequest('/conversations/123');

    const response = await worker.fetch(request, makeEnv(assetsFetch));

    expect(assetsFetch).toHaveBeenCalledTimes(1);
    expect(assetsFetch).toHaveBeenCalledWith(request);
    expect(response).toBe(assetResponse);
  });
});
