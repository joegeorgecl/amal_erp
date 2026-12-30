import axios, { AxiosError } from 'axios'

/** Super Admin and the shops share one address. Super Admin is everything under /admin and has a sign-in of its own. */
export const isPlatform = /^\/admin(\/|$)/.test(window.location.pathname)
export const home = isPlatform ? '/admin' : '/'

const TOKEN = isPlatform ? 'admin-token' : 'token'
const SHOP = 'shop-id'

// Read once, when the page opens. If another tab signs in to another shop, this tab must not start working in that shop.
const token = localStorage.getItem(TOKEN)
const shop = isPlatform ? null : localStorage.getItem(SHOP)

export const session = {
  /** The Shop ID used last on this computer. It stays after signing out, so staff do not type it every day. */
  shop,
  active: !!token && (isPlatform || !!shop),
  /** The number of this sign-in, not the secret part. */
  id: token?.split('|')[0] ?? '',
  /** Takes effect when the page is opened again, which every caller does next. */
  start: (newToken: string) => localStorage.setItem(TOKEN, newToken),
  rememberShop: (id: string) => localStorage.setItem(SHOP, id),
  /** Leaves the sign-in of another tab alone. */
  clear: () => { if (localStorage.getItem(TOKEN) === token) localStorage.removeItem(TOKEN) },
}

export const shopHeader = (id: string) => ({ 'X-Shop-Id': id })

/** Arabic keyboards type other digits, and people add spaces. */
export const cleanShopId = (text: string) => text.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x660)).replace(/\D/g, '').slice(0, 9)

export const api = axios.create({ baseURL: '/api/v1', headers: { Accept: 'application/json' } })

api.interceptors.request.use((config) => {
  if (session.active) config.headers.Authorization = `Bearer ${token}`
  if (shop && !config.headers.has('X-Shop-Id')) config.headers.set('X-Shop-Id', shop)
  return config
})
api.interceptors.response.use(undefined, (error: AxiosError) => {
  if (error.response?.status === 401 && session.active) {
    session.clear()
    window.location.assign(home)
  }
  return Promise.reject(error)
})

export type FieldErrors = Record<string, string>

export function readError(error: unknown): { message: string; fields: FieldErrors } {
  if (error instanceof AxiosError && error.response) {
    const data = error.response.data as { message?: string; errors?: Record<string, string[]> }
    const fields = Object.fromEntries(Object.entries(data.errors ?? {}).map(([k, v]) => [k, v[0]]))
    return { message: data.message ?? 'Something went wrong.', fields }
  }
  return { message: 'Cannot reach the server. Check your connection.', fields: {} }
}
