import type { ApiErrorBody, ListParams } from '@/types/api'

/**
 * HTTP client for the backend API (docs/api-contract.md).
 *
 * - Session: HttpOnly cookie set by the API, sent with `credentials: 'include'`.
 *   Nothing about the session or any credential is stored in localStorage.
 * - CSRF: the token from GET /auth/csrf (or /auth/me) is kept in memory and sent as
 *   `X-CSRF-Token` on every non-GET request.
 * - Demo mode (VITE_API_MODE=demo): requests go to an in-memory fake backend with synthetic
 *   data, for UI development before the real backend exists. The app shows a banner.
 */

export const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL ?? '/api/v1').replace(/\/$/, '')
export const DEMO_MODE = import.meta.env.VITE_API_MODE === 'demo'

export class ApiError extends Error {
  readonly status: number
  readonly code: string
  readonly fields: Record<string, string[]>

  constructor(status: number, code: string, message: string, fields: Record<string, string[]> = {}) {
    super(message)
    this.status = status
    this.code = code
    this.fields = fields
  }
}

let csrfToken: string | null = null

export function setCsrfToken(token: string | null) {
  csrfToken = token
}

type Method = 'GET' | 'POST' | 'PUT' | 'DELETE'

export interface RequestOptions {
  params?: ListParams | Record<string, string | number | boolean | undefined>
  body?: unknown
  signal?: AbortSignal
}

export function buildQuery(params?: RequestOptions['params']): string {
  if (!params) return ''
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== '' && value !== null) search.set(key, String(value))
  }
  const query = search.toString()
  return query ? `?${query}` : ''
}

async function ensureCsrf() {
  if (csrfToken) return
  const res = await request<{ csrf_token: string }>('GET', '/auth/csrf')
  csrfToken = res.csrf_token
}

export async function request<T>(method: Method, path: string, options: RequestOptions = {}, retried = false): Promise<T> {
  if (DEMO_MODE) {
    const { demoRequest } = await import('./demo/server')
    return demoRequest<T>(method, path, options)
  }
  if (method !== 'GET' && path !== '/auth/csrf') await ensureCsrf()

  const headers: Record<string, string> = { Accept: 'application/json' }
  if (options.body !== undefined) headers['Content-Type'] = 'application/json'
  if (method !== 'GET' && csrfToken) headers['X-CSRF-Token'] = csrfToken

  let res: Response
  try {
    res = await fetch(`${API_BASE_URL}${path}${buildQuery(options.params)}`, {
      method,
      headers,
      credentials: 'include',
      body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
      signal: options.signal,
    })
  } catch (err) {
    if (err instanceof DOMException && err.name === 'AbortError') throw err
    throw new ApiError(0, 'network_error', 'The server could not be reached. Check your connection and try again.')
  }

  if (res.status === 204) return undefined as T
  const text = await res.text()
  let data: unknown = null
  if (text) {
    try {
      data = JSON.parse(text)
    } catch {
      throw new ApiError(res.status, 'invalid_response', `Unexpected response from the server (HTTP ${res.status}).`)
    }
  }
  if (!res.ok) {
    const body = (data as ApiErrorBody | null)?.error
    if (res.status === 419 || body?.code === 'csrf_failed') {
      csrfToken = null
      // The session was renewed or expired: fetch a fresh token and try once more.
      if (!retried && method !== 'GET') return request<T>(method, path, options, true)
    }
    throw new ApiError(
      res.status,
      body?.code ?? `http_${res.status}`,
      body?.message ?? `Request failed (HTTP ${res.status}).`,
      body?.fields ?? {},
    )
  }
  return data as T
}

/** Downloads a file (CSV export) with the session cookie and saves it in the browser. */
export async function download(path: string, params: RequestOptions['params'], filename: string) {
  if (DEMO_MODE) {
    const { demoDownload } = await import('./demo/server')
    saveBlob(await demoDownload(path, params), filename)
    return
  }
  const res = await fetch(`${API_BASE_URL}${path}${buildQuery(params)}`, { credentials: 'include' })
  if (!res.ok) throw new ApiError(res.status, `http_${res.status}`, 'The export could not be downloaded.')
  saveBlob(await res.blob(), filename)
}

function saveBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}
