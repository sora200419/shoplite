import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, request } from '../http'

function clearCookies() {
  for (const part of document.cookie.split('; ')) {
    const name = part.split('=')[0]
    if (name) document.cookie = `${name}=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`
  }
}

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  })
}

/** What /sanctum/csrf-cookie does: set the XSRF-TOKEN cookie (URL-encoded), answer 204. */
function csrfCookieResponse(token: string) {
  document.cookie = `XSRF-TOKEN=${encodeURIComponent(token)}; path=/`
  return new Response(null, { status: 204 })
}

function sentHeader(call: unknown[] | undefined, name: string): string | undefined {
  const init = call?.[1] as RequestInit | undefined
  return (init?.headers as Record<string, string> | undefined)?.[name]
}

beforeEach(clearCookies)
afterEach(() => {
  vi.unstubAllGlobals()
  clearCookies()
})

describe('request', () => {
  it('gets the CSRF cookie before the first POST and sends it back as X-XSRF-TOKEN', async () => {
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockImplementationOnce(async () => csrfCookieResponse('tok=en'))
      .mockResolvedValueOnce(json(200, { data: { id: 1 } }))
    vi.stubGlobal('fetch', fetchMock)

    await expect(request('POST', '/api/login', { email: 'ada@example.test' })).resolves.toEqual({
      data: { id: 1 },
    })

    expect(fetchMock.mock.calls.map((call) => call[0])).toEqual(['/sanctum/csrf-cookie', '/api/login'])
    expect(sentHeader(fetchMock.mock.calls[1], 'X-XSRF-TOKEN')).toBe('tok=en')
    expect(fetchMock.mock.calls[1]?.[1]?.credentials).toBe('same-origin')
  })

  it('does not ask for a CSRF cookie for a GET', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(json(200, { data: 'ok' }))
    vi.stubGlobal('fetch', fetchMock)

    await request('GET', '/api/user')

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(sentHeader(fetchMock.mock.calls[0], 'X-XSRF-TOKEN')).toBeUndefined()
  })

  it('on 419 renews the CSRF cookie and retries exactly once', async () => {
    document.cookie = 'XSRF-TOKEN=old; path=/'
    const expired = () => json(419, { error: { code: 'CSRF_TOKEN_MISMATCH', message: 'Session expired.' } })
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockResolvedValueOnce(expired())
      .mockImplementationOnce(async () => csrfCookieResponse('new'))
      .mockResolvedValueOnce(expired())
    vi.stubGlobal('fetch', fetchMock)

    await expect(request('POST', '/api/logout')).rejects.toMatchObject({
      status: 419,
      code: 'CSRF_TOKEN_MISMATCH',
    })

    expect(fetchMock.mock.calls.map((call) => call[0])).toEqual([
      '/api/logout',
      '/sanctum/csrf-cookie',
      '/api/logout',
    ])
    expect(sentHeader(fetchMock.mock.calls[0], 'X-XSRF-TOKEN')).toBe('old')
    expect(sentHeader(fetchMock.mock.calls[2], 'X-XSRF-TOKEN')).toBe('new')
  })

  it('returns undefined for 204', async () => {
    document.cookie = 'XSRF-TOKEN=t; path=/'
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(new Response(null, { status: 204 })))

    await expect(request('POST', '/api/logout')).resolves.toBeUndefined()
  })

  it('turns the error envelope into an ApiError with fields and Retry-After', async () => {
    document.cookie = 'XSRF-TOKEN=t; path=/'
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValueOnce(
        json(
          429,
          { error: { code: 'TOO_MANY_ATTEMPTS', message: 'Too many attempts.', fields: { email: ['x'] } } },
          { 'Retry-After': '42' },
        ),
      ),
    )

    const error = await request('POST', '/api/login', {}).catch((err: unknown) => err)

    expect(error).toBeInstanceOf(ApiError)
    expect(error).toMatchObject({
      status: 429,
      code: 'TOO_MANY_ATTEMPTS',
      message: 'Too many attempts.',
      fields: { email: ['x'] },
      retryAfter: 42,
    })
  })

  it('reports an error page without an envelope by its status', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(new Response('<h1>Bad Gateway</h1>', { status: 502 })))

    await expect(request('GET', '/api/user')).rejects.toMatchObject({
      status: 502,
      code: 'SERVER_ERROR',
      message: 'The server answered HTTP 502.',
    })
  })

  it('reports a failed connection as NETWORK_ERROR', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValueOnce(new TypeError('Failed to fetch')))

    await expect(request('GET', '/api/user')).rejects.toMatchObject({ status: 0, code: 'NETWORK_ERROR' })
  })

  it('reports a timeout as TIMEOUT', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValueOnce(new DOMException('timed out', 'TimeoutError')))

    await expect(request('GET', '/api/user')).rejects.toMatchObject({ status: 0, code: 'TIMEOUT' })
  })
})
