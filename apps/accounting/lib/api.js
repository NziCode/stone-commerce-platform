const endpoint = process.env.NEXT_PUBLIC_ACCOUNTING_API || 'http://localhost:8000/api/v1'

export const apiUrl = path => endpoint + path
export const panelUrl = path => (process.env.NEXT_PUBLIC_REMOTE_TRIAL === '1' ? '/trial' : '') + path

export async function request(path, { method = 'GET', body, etag, idempotencyKey, signal } = {}) {
  const headers = { Accept: 'application/json' }
  if (body !== undefined && !(body instanceof FormData)) headers['Content-Type'] = 'application/json'
  if (idempotencyKey) headers['Idempotency-Key'] = idempotencyKey
  if (etag) headers['If-Match'] = etag
  if (method !== 'GET') {
    const token = document.cookie.split('; ').find(pair => pair.startsWith('XSRF-TOKEN='))
    if (token) headers['X-XSRF-TOKEN'] = decodeURIComponent(token.slice(11))
  }
  const response = await fetch(endpoint + path, { method, headers, credentials: 'include', cache: 'no-store', signal, body: body instanceof FormData ? body : body === undefined ? undefined : JSON.stringify(body) })
  if (response.status === 204) return {}
  const data = await response.json()
  if (!response.ok) {
    const error = new Error(data.title || 'درخواست انجام نشد.')
    error.status = response.status
    error.fields = data.errors?.map(field => field.field) || []
    error.validation = data.errors || []
    throw error
  }
  return { data, etag: response.headers.get('ETag') }
}

export async function download(path) {
  const result = await fetch(endpoint + path, { credentials: 'include', cache: 'no-store' })
  if (!result.ok) throw new Error('دریافت فایل انجام نشد.')
  const name = result.headers.get('Content-Disposition')?.match(/filename="([^"]+)"/)?.[1] || 'finance.xml'
  const url = URL.createObjectURL(await result.blob())
  const link = document.createElement('a')
  link.href = url
  link.download = name
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
