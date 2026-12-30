import { createHash } from 'node:crypto'
import type { Plugin } from 'vite'

/** Writes sw.js, which keeps the built program in the browser so that the till also starts without internet. */
export function offline(): Plugin {
  return {
    name: 'offline',
    apply: 'build',
    generateBundle(_, bundle) {
      const files = Object.keys(bundle).filter((f) => f.startsWith('assets/')).map((f) => `/${f}`).sort()
      const version = createHash('sha256').update(files.join()).digest('hex').slice(0, 12)
      this.emitFile({ type: 'asset', fileName: 'sw.js', source: worker(version, ['/', '/favicon.svg', ...files]) })
    },
  }
}

const worker = (version: string, files: string[]) => `const CACHE = 'pos-${version}'
const FILES = ${JSON.stringify(files)}
self.addEventListener('install', (e) => e.waitUntil(caches.open(CACHE).then((c) => c.addAll(FILES.map((f) => new Request(f, { cache: 'reload' })))).then(() => self.skipWaiting())))
self.addEventListener('activate', (e) => e.waitUntil(caches.keys().then((all) => Promise.all(all.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim())))
self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url)
  if (e.request.method !== 'GET' || url.origin !== location.origin || /^\\/(api|admin)(\\/|$)/.test(url.pathname)) return
  // The page itself comes from the server, so that updates arrive. Its files never change under the same name.
  if (e.request.mode === 'navigate') e.respondWith(page(e.request))
  else if (FILES.includes(url.pathname)) e.respondWith(caches.match(url.pathname).then((hit) => hit || fetch(e.request)))
})
async function page(request) {
  const stop = new AbortController()
  const timer = setTimeout(() => stop.abort(), 5000)
  try {
    const answer = await fetch(request.url, { signal: stop.signal, credentials: 'same-origin' })
    if (answer.status < 500) return answer
  } catch {} finally { clearTimeout(timer) }
  return (await caches.match('/')) || Response.error()
}
`
