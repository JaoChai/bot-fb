import path from "path"
import tailwindcss from "@tailwindcss/vite"
import react, { reactCompilerPreset } from "@vitejs/plugin-react"
import babel from "@rolldown/plugin-babel"
import { defineConfig, type Plugin } from "vite"

/**
 * P2 (QA 2026-12-09): dns-prefetch/preconnect ใน index.html เขียนชี้ api.botjao.com
 * ตายตัว ทำให้ build ของ staging (cf-app.botjao.com) เปิดการเชื่อมต่อล่วงหน้าไปยัง
 * ระบบจริง จึงแทนค่า origin ของ backend ของ build นั้นตอน build แทน
 * - ตัวแปร: VITE_API_URL ที่ build ตั้งอยู่แล้ว (แหล่งเดียวกับ import.meta.env ที่ app ใช้)
 * - fallback: production เสมอ เพื่อให้ build ที่ไม่ได้ตั้งตัวแปร (CI, Railway ปัจจุบัน)
 *   ได้ preconnect ไป api.botjao.com เหมือนเดิมทุกประการ
 * - ไม่ใช้ syntax `%CONST%` ของ Vite ใน index.html เอง เพราะตัวแปรที่ไม่ได้ตั้ง
 *   จะหลุด `%...%` ดิบลง HTML ปลั๊กอินนี้แทนค่าทุกครั้งจึงไม่มีทางหลุด
 */
export const DEFAULT_API_ORIGIN = "https://api.botjao.com"
export const API_ORIGIN_MARKER = "%FRONTEND_API_ORIGIN%"

export function resolveApiOrigin(env: Record<string, string | undefined>): string {
  const apiUrl = env.VITE_API_URL?.trim()
  if (!apiUrl) return DEFAULT_API_ORIGIN
  try {
    return new URL(apiUrl).origin
  } catch {
    return DEFAULT_API_ORIGIN
  }
}

export function applyApiOrigin(html: string, origin: string): string {
  return html.split(API_ORIGIN_MARKER).join(origin)
}

function apiOriginPlugin(origin: string): Plugin {
  return {
    name: "botjao:api-origin-for-index-html",
    transformIndexHtml(html) {
      return applyApiOrigin(html, origin)
    },
  }
}

const apiOrigin = resolveApiOrigin({ VITE_API_URL: process.env.VITE_API_URL })

// https://vite.dev/config/
export default defineConfig({
  // React Compiler via @rolldown/plugin-babel (plugin-react >= 6 no longer takes a `babel` option)
  plugins: [apiOriginPlugin(apiOrigin), tailwindcss(), react(), babel({ presets: [reactCompilerPreset()] })],
  resolve: {
    alias: {
      "@": path.resolve(__dirname, "./src"),
    },
  },
  build: {
    // Chunk size warnings
    chunkSizeWarningLimit: 500,
    // Minification (Vite 8 default bundler is Rolldown; oxc replaces esbuild)
    minify: "oxc",
    // Source maps disabled for production
    sourcemap: false,
    // Chunk splitting — Vite 8/Rolldown replaced object-form manualChunks with
    // codeSplitting.groups. `test` matches the full module id path; the explicit
    // `priority` (not array order) decides which group owns a module, and
    // vendor-charts sits lowest so shared deps (clsx, react) land in the eager groups.
    rolldownOptions: {
      output: {
        codeSplitting: {
          groups: [
            { name: "vendor-react", test: /[/\\]node_modules[/\\](react|react-dom|react-router)[/\\]/, priority: 60 },
            { name: "vendor-utils", test: /[/\\]node_modules[/\\](date-fns|clsx|tailwind-merge|class-variance-authority|zod)[/\\]/, priority: 50 },
            { name: "vendor-radix", test: /[/\\]node_modules[/\\](radix-ui|@radix-ui)[/\\]/, priority: 40 },
            { name: "vendor-query", test: /[/\\]node_modules[/\\](@tanstack[/\\]react-query|@tanstack[/\\]react-virtual|axios)[/\\]/, priority: 40 },
            { name: "vendor-state", test: /[/\\]node_modules[/\\](zustand|react-hook-form|@hookform[/\\]resolvers)[/\\]/, priority: 40 },
            { name: "vendor-icons", test: /[/\\]node_modules[/\\]lucide-react[/\\]/, priority: 40 },
            { name: "vendor-charts", test: /[/\\]node_modules[/\\]recharts[/\\]/, priority: 10 },
          ],
        },
      },
    },
  },
})
