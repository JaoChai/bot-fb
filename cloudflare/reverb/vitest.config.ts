import { fileURLToPath } from "node:url";
import { defineConfig } from "vitest/config";

export default defineConfig({
  resolve: {
    alias: {
      // Swap the runtime-provided module for the Node test stand-in.
      "cloudflare:workers": fileURLToPath(
        new URL("./src/__mocks__/cloudflare-workers.ts", import.meta.url),
      ),
    },
  },
  test: {
    include: ["src/**/*.test.ts"],
  },
});
