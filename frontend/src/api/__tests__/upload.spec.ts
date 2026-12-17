import { afterEach, describe, expect, it, vi } from 'vitest'
import { ApiError, uploadToStorage } from '../http'
import type { UploadForm } from '@/types/api'

const form: UploadForm = {
  key: 'products/0b5c2a64-8f0e-4f7b-9d6a-1f2e3d4c5b6a.png',
  url: 'http://localhost:8333/shoplite',
  fields: {
    key: 'products/0b5c2a64-8f0e-4f7b-9d6a-1f2e3d4c5b6a.png',
    'Content-Type': 'image/png',
    Policy: 'p',
  },
  max_bytes: 2097152,
  expires_in: 300,
}
const file = new File([new Uint8Array([137, 80, 78, 71])], 'photo.png', { type: 'image/png' })

function s3Error(status: number, code: string) {
  return new Response(
    `<?xml version="1.0"?><Error><Code>${code}</Code><Message>x</Message></Error>`,
    {
      status,
      headers: { 'Content-Type': 'application/xml' },
    },
  )
}

afterEach(() => {
  vi.unstubAllGlobals()
  document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'
})

describe('uploadToStorage', () => {
  it('posts the signed fields, then the file last, without cookies or the CSRF token', async () => {
    document.cookie = 'XSRF-TOKEN=secret-token; path=/'
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(new Response(null, { status: 204 }))
    vi.stubGlobal('fetch', fetchMock)

    await uploadToStorage(form, file)

    const [url, init] = fetchMock.mock.calls[0]!
    expect(url).toBe(form.url)
    expect(init?.method).toBe('POST')
    expect(init?.credentials).toBe('omit')
    expect(init?.headers).toBeUndefined()
    const body = init?.body as FormData
    expect([...body.keys()]).toEqual(['key', 'Content-Type', 'Policy', 'file'])
    expect(body.get('file')).toBeInstanceOf(File)
  })

  it('explains a file that storage found too big', async () => {
    vi.stubGlobal('fetch', vi.fn<typeof fetch>().mockResolvedValue(s3Error(400, 'EntityTooLarge')))

    const err = await uploadToStorage(form, file).catch((e: unknown) => e)

    expect(err).toBeInstanceOf(ApiError)
    expect(err).toMatchObject({ status: 400, code: 'UPLOAD_FAILED' })
    expect((err as ApiError).message).toContain('larger than 2 MB')
  })

  it('explains a refused or expired form', async () => {
    vi.stubGlobal('fetch', vi.fn<typeof fetch>().mockResolvedValue(s3Error(403, 'AccessDenied')))

    await expect(uploadToStorage(form, file)).rejects.toThrow('the upload form may have expired')
  })

  it('names an unknown storage error by its status and code', async () => {
    vi.stubGlobal('fetch', vi.fn<typeof fetch>().mockResolvedValue(s3Error(500, 'InternalError')))

    await expect(uploadToStorage(form, file)).rejects.toThrow('HTTP 500, InternalError')
  })

  it('reports a timeout and a network failure separately', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn<typeof fetch>()
        .mockRejectedValueOnce(new DOMException('timed out', 'TimeoutError'))
        .mockRejectedValueOnce(new TypeError('Failed to fetch')),
    )

    await expect(uploadToStorage(form, file)).rejects.toMatchObject({ code: 'TIMEOUT' })
    await expect(uploadToStorage(form, file)).rejects.toMatchObject({ code: 'NETWORK_ERROR' })
  })
})
