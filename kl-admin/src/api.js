const BASE_URL = globalThis.window?.abilitiesKL?.rest?.url || '/wp-json/abilities-kl/v1'
const NONCE = globalThis.window?.abilitiesKL?.rest?.nonce || ''

export function buildApiUrl(endpoint) {
  const queryIndex = endpoint.indexOf('?')
  const endpointPath = (queryIndex >= 0 ? endpoint.slice(0, queryIndex) : endpoint).replace(/^\/+/, '')
  const endpointQuery = queryIndex >= 0 ? endpoint.slice(queryIndex + 1) : ''
  const origin = globalThis.window?.location?.origin || 'http://localhost'
  const url = new URL(BASE_URL, origin)

  if (url.searchParams.has('rest_route')) {
    const route = (url.searchParams.get('rest_route') || '').replace(/\/+$/, '')
    url.searchParams.set('rest_route', `${route}/${endpointPath}`)
  } else {
    url.pathname = `${url.pathname.replace(/\/+$/, '')}/${endpointPath}`
  }

  for (const [key, value] of new URLSearchParams(endpointQuery)) {
    url.searchParams.set(key, value)
  }

  return url.toString()
}

async function fetchResponse(endpoint, options = {}) {
  const url = buildApiUrl(endpoint)
  const headers = {
    'Content-Type': 'application/json',
    'X-WP-Nonce': NONCE,
    ...options.headers,
  }

  // Method override for PUT/DELETE (WordPress compatibility).
  let method = options.method || 'GET'
  if (['PUT', 'PATCH', 'DELETE'].includes(method)) {
    headers['X-HTTP-Method-Override'] = method
    method = 'POST'
  }

  const response = await fetch(url, { ...options, method, headers })
  if (!response.ok) {
    const text = await response.text()
    throw responseError(response, text)
  }
  return response
}

export function responseError(response, text) {
  const fallback = text.trim() || `Request failed (${response.status}).`
  let payload = null

  try {
    payload = JSON.parse(text)
  } catch {
    // Non-JSON failures (proxies and WordPress fatal-error pages) remain plain text.
  }

  const message = typeof payload?.message === 'string' && payload.message.trim()
    ? payload.message.trim()
    : fallback
  const error = new Error(message)
  error.status = response.status
  if (typeof payload?.code === 'string') error.code = payload.code
  if (payload?.data !== undefined) error.data = payload.data
  return error
}

async function request(endpoint, options = {}) {
  const response = await fetchResponse(endpoint, options)
  return response.status === 204 ? null : response.json()
}

function countHeader(value) {
  if (value === null || value === '') return null
  const parsed = Number(value)
  return Number.isFinite(parsed) && parsed >= 0 ? parsed : null
}

export function collectionResult(payload, headers) {
  const items = Array.isArray(payload) ? payload : (payload?.items || [])
  const headerTotal = countHeader(headers?.get('X-WP-Total'))
  const headerTotalPages = countHeader(headers?.get('X-WP-TotalPages'))
  const bodyTotal = countHeader(Array.isArray(payload) ? null : payload?.total)
  const bodyTotalPages = countHeader(Array.isArray(payload) ? null : payload?.total_pages)

  return {
    items,
    total: headerTotal ?? bodyTotal ?? items.length,
    totalPages: headerTotalPages ?? bodyTotalPages,
  }
}

export const api = {
  get(endpoint, params) {
    const qs = params ? '?' + new URLSearchParams(params).toString() : ''
    return request(endpoint + qs)
  },
  async getCollection(endpoint, params) {
    const qs = params ? '?' + new URLSearchParams(params).toString() : ''
    const response = await fetchResponse(endpoint + qs)
    const payload = await response.json()
    return collectionResult(payload, response.headers)
  },
  post(endpoint, data) {
    return request(endpoint, { method: 'POST', body: JSON.stringify(data) })
  },
  put(endpoint, data) {
    return request(endpoint, { method: 'PUT', body: JSON.stringify(data) })
  },
  del(endpoint) {
    return request(endpoint, { method: 'DELETE' })
  },
}
