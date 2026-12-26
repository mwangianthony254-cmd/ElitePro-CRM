export type Row = Record<string, any>

export class ApiError extends Error {
  constructor(message: string, public status: number, public errors: Record<string, string[]> = {}, public code?: string) {
    super(message)
  }
}

const cookie = (name: string) => decodeURIComponent(document.cookie.split('; ').find(c => c.startsWith(name + '='))?.split('=')[1] ?? '')

/** Some hosts refuse large requests, so large files go straight to private storage and the form carries a ticket for each. */
async function sendLargeFiles(form: FormData): Promise<FormData> {
  const files = [...form.entries()].filter((e): e is [string, File] => e[1] instanceof File && e[1].size > 0)
  if (files.reduce((n, [, f]) => n + f.size, 0) < 4_000_000) return form
  const out = new FormData()
  for (const [k, v] of form.entries()) if (!(v instanceof File)) out.append(k, v)
  let n = 0
  for (const [field, file] of files) {
    const type = file.type || 'application/octet-stream'
    const { upload } = await send('POST', 'uploads', { name: file.name, type, size: file.size })
    if (!upload) return form // this server takes them with the form
    const res = await fetch(upload.url, { method: 'PUT', body: file, headers: { 'Content-Type': type } }).catch(() => null)
    if (!res?.ok) throw new ApiError(`${file.name} could not be uploaded. Check your connection and try again.`, 0)
    out.append(`direct[${n}][field]`, field)
    out.append(`direct[${n++}][ticket]`, upload.ticket)
  }
  return out
}

async function send(method: string, path: string, body?: unknown, retried = false): Promise<any> {
  const write = method !== 'GET'
  if (write && !cookie('XSRF-TOKEN')) await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' })
  if (body instanceof FormData && !retried) body = await sendLargeFiles(body)
  const form = body instanceof FormData ? body : null
  let res: Response
  try {
    res = await fetch('/api/' + path, {
      method,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        ...(write ? { 'X-XSRF-TOKEN': cookie('XSRF-TOKEN') } : {}),
        ...(body && !form ? { 'Content-Type': 'application/json' } : {}),
      },
      body: form ?? (body ? JSON.stringify(body) : undefined),
    })
  } catch {
    throw new ApiError('The server could not be reached. Check your connection and try again.', 0)
  }
  if (res.status === 419 && !retried) {
    await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' })
    return send(method, path, body, true)
  }
  if (res.status === 204) return null
  const data = await res.json().catch(() => ({}))
  if (!res.ok) {
    const first = Object.values(data.errors ?? {})[0] as string[] | undefined
    const message = res.status === 429 ? 'Too many attempts. Wait a minute and try again.'
      : res.status === 403 && !data.code ? 'You do not have permission to do that.'
      : first?.[0] ?? data.message ?? 'Something went wrong. Please try again.'
    if (res.status === 401 && path !== 'me') window.dispatchEvent(new Event('signed-out'))
    throw new ApiError(message, res.status, data.errors, data.code)
  }
  return data
}

export const api = {
  get: (p: string) => send('GET', p),
  post: (p: string, b?: unknown) => send('POST', p, b ?? {}),
  put: (p: string, b: unknown) => send('PUT', p, b),
  patch: (p: string, b: unknown) => send('PATCH', p, b),
  del: (p: string) => send('DELETE', p),
}

export const query = (params: Row) => {
  const q = new URLSearchParams()
  for (const [k, v] of Object.entries(params)) if (v !== '' && v != null && v !== false) q.set(k, v === true ? '1' : String(v))
  return q.toString()
}

export const toForm = (values: Row) => {
  const f = new FormData()
  for (const [k, v] of Object.entries(values)) if (Array.isArray(v)) v.forEach(x => f.append(k + '[]', x))
  else if (v != null && v !== '') f.append(k, v)
  return f
}
