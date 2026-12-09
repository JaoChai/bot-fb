import { describe, expect, it } from "vitest";
import { API_ORIGIN_MARKER, DEFAULT_API_ORIGIN, applyApiOrigin, resolveApiOrigin } from "../vite.config";

describe("resolveApiOrigin", () => {
  it("คืน origin ของ VITE_API_URL เมื่อ build แบบ staging", () => {
    expect(resolveApiOrigin({ VITE_API_URL: "https://cf-api.botjao.com/api" })).toBe("https://cf-api.botjao.com");
  });

  it("คืน origin ของ VITE_API_URL เมื่อเป็นค่าระบบจริง", () => {
    expect(resolveApiOrigin({ VITE_API_URL: "https://api.botjao.com/api" })).toBe("https://api.botjao.com");
  });

  it("fallback เป็น production เมื่อไม่ได้ตั้งตัวแปร (เช่น CI และ Railway build) เพื่อไม่ให้พฤติกรรมเปลี่ยนจากเดิม", () => {
    expect(resolveApiOrigin({})).toBe(DEFAULT_API_ORIGIN);
    expect(resolveApiOrigin({ VITE_API_URL: "" })).toBe(DEFAULT_API_ORIGIN);
    expect(resolveApiOrigin({ VITE_API_URL: "   " })).toBe(DEFAULT_API_ORIGIN);
  });

  it("fallback เป็น production เมื่อค่าไม่ใช่ URL ที่อ่าน origin ได้", () => {
    expect(resolveApiOrigin({ VITE_API_URL: "not-a-url" })).toBe(DEFAULT_API_ORIGIN);
  });
});

describe("applyApiOrigin", () => {
  const html = [
    '<link rel="dns-prefetch" href="%FRONTEND_API_ORIGIN%">',
    '<link rel="preconnect" href="%FRONTEND_API_ORIGIN%" crossorigin>',
  ].join("\n");

  it("แทนที่ marker ทุกตำแหน่งด้วย origin ของ build นั้น", () => {
    const out = applyApiOrigin(html, "https://cf-api.botjao.com");
    expect(out).not.toContain(API_ORIGIN_MARKER);
    expect((out.match(/https:\/\/cf-api\.botjao\.com/g) ?? []).length).toBe(2);
  });

  it("ไม่เหลือ %...% ดิบลง HTML หลังแทนค่า", () => {
    const out = applyApiOrigin(html, DEFAULT_API_ORIGIN);
    expect(out.match(/%[A-Z_]+%/g)).toBeNull();
  });

  it("HTML ที่ไม่มี marker คงเดิม", () => {
    const plain = "<!doctype html><html><head></head></html>";
    expect(applyApiOrigin(plain, "https://cf-api.botjao.com")).toBe(plain);
  });
});
