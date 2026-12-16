import { fileURLToPath, URL } from 'node:url'

import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import vueDevTools from 'vite-plugin-vue-devtools'
import tailwindcss from '@tailwindcss/vite'

// In Docker Compose the API is reachable as http://nginx:80; outside Docker, as localhost:8080.
const apiTarget = process.env.API_PROXY_TARGET ?? 'http://localhost:8080'

// https://vite.dev/config/
export default defineConfig({
  plugins: [vue(), vueDevTools(), tailwindcss()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    // The SPA and the API share one origin through this proxy, so Sanctum's
    // session cookie works without CORS.
    proxy: {
      '/api': { target: apiTarget },
      '/sanctum': { target: apiTarget },
      '/up': { target: apiTarget },
    },
  },
})
