import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
    // The original Host header is kept: Laravel uses it to find the customer.
    proxy: { '/api': { target: 'http://127.0.0.1:8010', changeOrigin: false } },
  },
})
