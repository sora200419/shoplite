import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import AdminProductsView from '../AdminProductsView.vue'
import type { Product, UploadForm } from '@/types/api'

const STORAGE_URL = 'http://localhost:8333/shoplite'
const uploadForm: UploadForm = {
  key: 'products/0b5c2a64-8f0e-4f7b-9d6a-1f2e3d4c5b6a.png',
  url: STORAGE_URL,
  fields: { key: 'products/0b5c2a64-8f0e-4f7b-9d6a-1f2e3d4c5b6a.png', 'Content-Type': 'image/png' },
  max_bytes: 2097152,
  expires_in: 300,
}
const lamp: Product = {
  id: 7,
  name: 'Desk lamp',
  description: null,
  price_cents: 2599,
  stock: 2,
  image_url: null,
}

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}
const listOf = (products: Product[]) =>
  json(200, { data: products, meta: { page: 1, last_page: 1, total: products.length } })

type Handler = (init?: RequestInit) => Response | Promise<Response>

/** Answers fetch by "METHOD url"; fails the test on any request it does not expect. */
function stubApi(handlers: Record<string, Handler>) {
  const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
    const key = `${init?.method ?? 'GET'} ${String(input)}`
    const handler = handlers[key]
    if (!handler) throw new Error(`unexpected request ${key}`)
    return handler(init)
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

const requests = (fetchMock: ReturnType<typeof stubApi>) =>
  fetchMock.mock.calls.map(([input, init]) => `${init?.method ?? 'GET'} ${String(input)}`)

function bodyOf(fetchMock: ReturnType<typeof stubApi>, key: string): unknown {
  const call = fetchMock.mock.calls.find(
    ([input, init]) => `${init?.method ?? 'GET'} ${String(input)}` === key,
  )
  return JSON.parse(String(call?.[1]?.body))
}

async function chooseFile(wrapper: VueWrapper, file: File) {
  const input = wrapper.get('[data-test="image"]')
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  await input.trigger('change')
}

async function fillNewProduct(wrapper: VueWrapper, price: string) {
  await wrapper.get('#name').setValue('Notebook')
  await wrapper.get('#price').setValue(price)
  await wrapper.get('#stock').setValue('7')
}

beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=t; path=/'
})
afterEach(() => vi.unstubAllGlobals())

describe('AdminProductsView', () => {
  it('uploads the image straight to storage, then creates the product with its key', async () => {
    let releaseUpload!: (res: Response) => void
    const fetchMock = stubApi({
      'GET /api/products': () => listOf([]),
      'POST /api/admin/uploads': () => json(201, uploadForm),
      [`POST ${STORAGE_URL}`]: () => new Promise<Response>((resolve) => (releaseUpload = resolve)),
      'POST /api/admin/products': () => json(201, { data: { ...lamp, id: 8, name: 'Notebook' } }),
    })
    const wrapper = mount(AdminProductsView)
    await flushPromises()

    await fillNewProduct(wrapper, '12.50')
    await chooseFile(wrapper, new File([new Uint8Array(10)], 'n.png', { type: 'image/png' }))
    await wrapper.get('[data-test="product-form"]').trigger('submit')
    await flushPromises()

    // While the file is on its way, the form cannot be sent twice.
    const save = wrapper.get('[data-test="save"]')
    expect(save.text()).toBe('Uploading image…')
    expect(save.attributes('disabled')).toBeDefined()

    releaseUpload(new Response(null, { status: 204 }))
    await flushPromises()

    expect(requests(fetchMock)).toEqual([
      'GET /api/products',
      'POST /api/admin/uploads',
      `POST ${STORAGE_URL}`,
      'POST /api/admin/products',
      'GET /api/products',
    ])
    expect(bodyOf(fetchMock, 'POST /api/admin/uploads')).toEqual({
      content_type: 'image/png',
      size: 10,
    })
    expect(bodyOf(fetchMock, 'POST /api/admin/products')).toEqual({
      name: 'Notebook',
      description: null,
      price_cents: 1250,
      stock: 7,
      image_key: uploadForm.key,
    })
    expect(wrapper.get('[data-test="notice"]').text()).toBe('Created “Notebook”.')
  })

  it('does not create the product when storage refuses the image', async () => {
    const fetchMock = stubApi({
      'GET /api/products': () => listOf([]),
      'POST /api/admin/uploads': () => json(201, uploadForm),
      [`POST ${STORAGE_URL}`]: () =>
        new Response('<Error><Code>EntityTooLarge</Code></Error>', { status: 400 }),
    })
    const wrapper = mount(AdminProductsView)
    await flushPromises()

    await fillNewProduct(wrapper, '3')
    await chooseFile(wrapper, new File([new Uint8Array(10)], 'n.png', { type: 'image/png' }))
    await wrapper.get('[data-test="product-form"]').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[data-test="form-error"]').text()).toContain('larger than 2 MB')
    expect(requests(fetchMock)).not.toContain('POST /api/admin/products')
    expect(wrapper.get('[data-test="save"]').attributes('disabled')).toBeUndefined()
  })

  it('refuses an ambiguous price like 4,500 without sending anything', async () => {
    const fetchMock = stubApi({ 'GET /api/products': () => listOf([]) })
    const wrapper = mount(AdminProductsView)
    await flushPromises()

    await fillNewProduct(wrapper, '4,500')
    await wrapper.get('[data-test="product-form"]').trigger('submit')
    await flushPromises()

    expect(wrapper.get('#price-error').text()).toContain('4,500 is unclear')
    expect(requests(fetchMock)).toEqual(['GET /api/products'])
  })

  it('refuses a file type that is not an allowed image before uploading', async () => {
    const fetchMock = stubApi({ 'GET /api/products': () => listOf([]) })
    const wrapper = mount(AdminProductsView)
    await flushPromises()

    await chooseFile(wrapper, new File(['<svg/>'], 'x.svg', { type: 'image/svg+xml' }))

    expect(wrapper.get('[data-test="image-error"]').text()).toBe(
      'Choose a JPEG, PNG or WebP image.',
    )
    expect(requests(fetchMock)).toEqual(['GET /api/products'])
  })

  it('shows the server refusal when a stock change would go below 0, keeping the stock shown', async () => {
    stubApi({
      'GET /api/products': () => listOf([lamp]),
      'POST /api/admin/products/7/stock': () =>
        json(409, {
          error: {
            code: 'INSUFFICIENT_STOCK',
            message: 'Not possible: this change would take the stock below 0.',
          },
        }),
    })
    const wrapper = mount(AdminProductsView)
    await flushPromises()

    const delta = wrapper.get<HTMLInputElement>('[data-test="delta-7"]')
    await delta.setValue('-3')
    delta.element.form!.dispatchEvent(new Event('submit'))
    await flushPromises()

    expect(wrapper.get('[data-test="row-error-7"]').text()).toContain('below 0')
    expect(wrapper.get('[data-test="row-stock"]').text()).toBe('2')
  })

  it('Edit moves to the form: its heading into view and the focus into the name', async () => {
    stubApi({ 'GET /api/products': () => listOf([lamp]) })
    const scrolled: Element[] = []
    // jsdom has no layout and therefore no scrollIntoView.
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this)
    }
    const wrapper = mount(AdminProductsView, { attachTo: document.body })
    await flushPromises()

    await wrapper.get('[data-test="edit-7"]').trigger('click')
    await flushPromises()

    const name = wrapper.get<HTMLInputElement>('#name').element
    expect(document.activeElement).toBe(name)
    expect(name.value).toBe('Desk lamp')
    expect(scrolled).toEqual([wrapper.get('[data-test="product-form"]').element])

    // Cancel removes itself, so the focus goes back to where editing started.
    await wrapper.get('[data-test="cancel-edit"]').trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(wrapper.get('[data-test="edit-7"]').element)
    wrapper.unmount()
  })

  it('shows the page before after the last product of the last page is deleted', async () => {
    vi.stubGlobal('confirm', () => true)
    let deleted = false
    const answer = (products: Product[], page: number, last_page: number) =>
      json(200, { data: products, meta: { page, last_page, total: deleted ? 12 : 13 } })
    const fetchMock = stubApi({
      'GET /api/products': () => answer([{ ...lamp, id: 1, name: 'Mug' }], 1, deleted ? 1 : 2),
      'GET /api/products?page=2': () => answer(deleted ? [] : [lamp], 2, deleted ? 1 : 2),
      'DELETE /api/admin/products/7': () => {
        deleted = true
        return new Response(null, { status: 204 })
      },
    })
    const wrapper = mount(AdminProductsView)
    await flushPromises()
    await wrapper.get('[data-test="next"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="rows"]').text()).toContain('Desk lamp')

    await wrapper.get('[data-test="delete-7"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="empty"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="rows"]').text()).toContain('Mug')
    expect(requests(fetchMock).slice(-2)).toEqual([
      'GET /api/products?page=2',
      'GET /api/products',
    ])
  })

  it.each([
    ['a timeout', () => Promise.reject(new DOMException('timed out', 'TimeoutError'))],
    ['a lost connection', () => Promise.reject(new TypeError('Failed to fetch'))],
    ['a 502 from the proxy', () => Promise.resolve(new Response('Bad Gateway', { status: 502 }))],
  ])(
    'after %s on a stock change, says the outcome is unknown, reloads the stock and does not resend',
    async (_label, failure) => {
      const fetchMock = stubApi({
        'GET /api/products': () => listOf([lamp]),
        'POST /api/admin/products/7/stock': failure as Handler,
        // The change did reach the database before the answer was lost.
        'GET /api/products/7': () => json(200, { data: { ...lamp, stock: 1 } }),
      })
      const wrapper = mount(AdminProductsView)
      await flushPromises()

      const delta = wrapper.get<HTMLInputElement>('[data-test="delta-7"]')
      await delta.setValue('-1')
      delta.element.form!.dispatchEvent(new Event('submit'))
      await flushPromises()

      const message = wrapper.get('[data-test="row-error-7"]').text()
      expect(message).toContain('may or may not have been applied')
      expect(message).not.toMatch(/try again/i)
      expect(wrapper.get('[data-test="row-stock"]').text()).toBe('1')
      expect(delta.element.value).toBe('')

      // Pressing Apply again sends nothing: the change is not repeated by accident.
      delta.element.form!.dispatchEvent(new Event('submit'))
      await flushPromises()
      expect(
        requests(fetchMock).filter((r) => r === 'POST /api/admin/products/7/stock'),
      ).toHaveLength(1)
    },
  )
})
