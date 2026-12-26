import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// The browser only ever talks to one origin. In development Vite forwards API
// calls to Laravel; in production Laravel serves the built files itself.
const api = 'http://127.0.0.1:8000'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
    proxy: { '/api': api, '/sanctum': api },
  },
  build: { outDir: '../backend/public/app', emptyOutDir: true, chunkSizeWarningLimit: 1200 },
  base: process.env.NODE_ENV === 'production' ? '/app/' : '/',
})
