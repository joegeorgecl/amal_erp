import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'
import { offline } from './vite.offline.ts'

export default defineConfig({
  plugins: [react(), tailwindcss(), offline()],
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
    proxy: { '/api': { target: 'http://127.0.0.1:8010' } },
  },
})
