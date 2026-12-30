import { AxiosError } from 'axios'
import { useSyncExternalStore } from 'react'
import { api, isPlatform, readError, session } from './api'

/**
 * Selling without internet. Two things are kept in this browser: the last answers the till needs to start and sell,
 * and the bills that were made while the server could not be reached. The bills are sent as soon as it can be.
 */
export type OfflineBill = {
  uuid: string; shop: string; number: string; sold_at: number; total: string; currency: string
  payload: Record<string, unknown> & { lines: { product_unit_id: number; quantity: string }[] }
  /** The server refused to take it. It is tried again, and somebody has to look at it. */
  problem?: string
}
type State = { offline: boolean; sending: boolean; bills: OfflineBill[] }

let state: State = { offline: false, sending: false, bills: [] }
const listeners = new Set<() => void>()
const change = (patch: Partial<State>) => { state = { ...state, ...patch }; listeners.forEach((l) => l()) }
export const useOffline = () => useSyncExternalStore((l) => { listeners.add(l); return () => listeners.delete(l) }, () => state)
export const isOffline = () => state.offline

/** No answer at all, or only one from a gateway whose server is down. */
export const unreachable = (e: unknown) => e instanceof AxiosError && e.code !== AxiosError.ERR_CANCELED && (!e.response || [502, 503, 504].includes(e.response.status))

api.interceptors.response.use((r) => { if (state.offline) change({ offline: false }); return r }, (e) => {
  if (unreachable(e)) { if (!state.offline) change({ offline: true }) } else if (e.response && state.offline) change({ offline: false })
  return Promise.reject(e)
})

// --- storage in the browser

let opened: Promise<IDBDatabase> | undefined
function database() {
  opened ??= new Promise<IDBDatabase>((resolve, reject) => {
    const request = indexedDB.open('pos-offline', 1)
    request.onupgradeneeded = () => {
      request.result.createObjectStore('answers') // the last answers of the server
      request.result.createObjectStore('bills', { keyPath: 'uuid' })
      request.result.createObjectStore('counters')
    }
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error)
  }).catch((e) => { opened = undefined; throw e })
  return opened
}
/** Runs one transaction. It is over, and safely on the disk, when the promise resolves. */
async function transact<T>(stores: string[], mode: IDBTransactionMode, work: (tx: IDBTransaction, done: (v: T) => void) => void): Promise<T> {
  const db = await database()
  return new Promise<T>((resolve, reject) => {
    let result: T
    const tx = db.transaction(stores, mode, { durability: mode === 'readwrite' ? 'strict' : 'default' })
    tx.oncomplete = () => resolve(result)
    tx.onerror = tx.onabort = () => reject(tx.error)
    work(tx, (v) => { result = v })
  })
}

// The answers belong to one sign-in: another person on this computer must not see them.
const owner = `${session.shop}|${session.id}|`
export const forget = () => transact<void>(['answers'], 'readwrite', (tx) => { tx.objectStore('answers').clear() }).catch(() => undefined)

/** Asks the server, and falls back to its last answer while it cannot be reached. */
export async function kept<T>(key: string, get: () => Promise<T>): Promise<T> {
  const last = () => transact<T | undefined>(['answers'], 'readonly', (tx, done) => { const r = tx.objectStore('answers').get(owner + key); r.onsuccess = () => done(r.result) }).catch(() => undefined)
  if (state.offline) { // known already, so nobody waits. sendBills() finds out when the server is back.
    const old = await last()
    if (old !== undefined) return old
  }
  try {
    const value = await get()
    void transact<void>(['answers'], 'readwrite', (tx) => { tx.objectStore('answers').put(value, owner + key) }).catch(() => undefined)
    return value
  } catch (e) {
    if (!unreachable(e)) throw e
    const old = await last()
    if (old === undefined) throw e
    return old
  }
}

// --- bills

/** The bills of this shop on this computer. */
export const loadBills = async () => change({ bills: await transact<OfflineBill[]>(['bills'], 'readonly', (tx, done) => { const r = tx.objectStore('bills').getAll(); r.onsuccess = () => done((r.result as OfflineBill[]).filter((b) => b.shop === session.shop).sort((a, b) => a.sold_at - b.sold_at)) }) })

/** Two letters that tell this computer apart from others, should the same shift be open on more than one. */
function device() {
  const letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ'
  let id = localStorage.getItem('till-device')
  if (!id) { id = [...crypto.getRandomValues(new Uint8Array(2))].map((b) => letters[b % letters.length]).join(''); localStorage.setItem('till-device', id) }
  return id
}

/** Gives the bill its number and stores both together. Only then may the customer leave. */
export async function saveBill(branchCode: string, shiftId: number, bill: Omit<OfflineBill, 'number' | 'shop' | 'sold_at'>): Promise<OfflineBill> {
  const saved = await transact<OfflineBill>(['bills', 'counters'], 'readwrite', (tx, done) => {
    const counters = tx.objectStore('counters')
    const key = `${session.shop}|${shiftId}`
    const request = counters.get(key)
    request.onsuccess = () => {
      const next = ((request.result as number | undefined) ?? 0) + 1
      const full = { ...bill, shop: session.shop!, sold_at: Date.now(), number: `${branchCode}-OFF-${shiftId}-${device()}${String(next).padStart(3, '0')}` }
      counters.put(next, key)
      tx.objectStore('bills').put(full)
      done(full)
    }
  })
  await loadBills()
  return saved
}

let running: Promise<boolean> | undefined
/** Sends what is waiting, oldest first. True when at least one bill arrived. Sending one twice does no harm. */
export function sendBills(): Promise<boolean> {
  running ??= (async () => {
    let any = false
    try {
      await loadBills()
      if (!state.bills.length) {
        if (state.offline) await api.get('user', { timeout: 8000 }).catch(() => undefined) // is it back?
        return false
      }
      change({ sending: true })
      for (const bill of state.bills) {
        try {
          const now = Date.now()
          await api.post('offline-bills', { ...bill.payload, number: bill.number, sold_at: Math.min(bill.sold_at, now), sent_at: now }, { timeout: 20_000 })
          await transact<void>(['bills'], 'readwrite', (tx) => { tx.objectStore('bills').delete(bill.uuid) })
          any = true
        } catch (e) {
          const status = e instanceof AxiosError ? e.response?.status : undefined
          if (!status || status >= 500 || status === 401 || status === 429) break // not now: later
          await transact<void>(['bills'], 'readwrite', (tx) => { tx.objectStore('bills').put({ ...bill, problem: readError(e).message }) })
        }
      }
      await loadBills()
    } catch { /* the browser's storage failed: the next round tries again */ } finally { change({ sending: false }); running = undefined }
    return any
  })()
  return running
}

/** Prepares the browser once: storage that is not thrown away, and the program itself for a start without internet. */
export function prepareOffline() {
  if (isPlatform) return
  void navigator.storage?.persist?.().catch(() => undefined)
  // Browsers allow this with https and on this computer itself only.
  if (import.meta.env.PROD && 'serviceWorker' in navigator) void navigator.serviceWorker.register('/sw.js').catch(() => undefined)
}
