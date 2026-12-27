import axios, { AxiosError } from 'axios'

const TOKEN = 'token'

export const session = {
  get: () => localStorage.getItem(TOKEN),
  set: (token: string) => localStorage.setItem(TOKEN, token),
  clear: () => localStorage.removeItem(TOKEN),
}

export const api = axios.create({ baseURL: '/api/v1', headers: { Accept: 'application/json' } })

api.interceptors.request.use((config) => {
  const token = session.get()
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})
api.interceptors.response.use(undefined, (error: AxiosError) => {
  if (error.response?.status === 401 && session.get()) {
    session.clear()
    window.location.assign('/')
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
