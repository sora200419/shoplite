import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import LoginView from '../LoginView.vue'

const stub = (text: string) => ({ render: () => h('p', text) })

function json(status: number, body: unknown, headers: Record<string, string> = {}) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  })
}

async function mountLogin() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: stub('home') },
      { path: '/login', component: LoginView },
      { path: '/register', component: stub('register') },
    ],
  })
  await router.push('/login')
  await router.isReady()
  const pinia = createPinia()
  setActivePinia(pinia)

  const wrapper = mount(LoginView, { global: { plugins: [pinia, router] } })
  await wrapper.get('#email').setValue('ada@example.test')
  await wrapper.get('#password').setValue('wrong-password')
  return { wrapper, router }
}

beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=t; path=/'
})
afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

describe('LoginView', () => {
  it("shows the server's field errors under the fields", async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValueOnce(
        json(422, {
          error: { code: 'VALIDATION_FAILED', message: 'Invalid.', fields: { email: ['The email must be valid.'] } },
        }),
      ),
    )
    const { wrapper } = await mountLogin()

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[data-test="email-error"]').text()).toBe('The email must be valid.')
    expect(wrapper.get('#email').attributes('aria-invalid')).toBe('true')
    expect(wrapper.find('[data-test="form-error"]').exists()).toBe(false)
  })

  it('shows the message of a wrong password', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValueOnce(
        json(401, { error: { code: 'INVALID_CREDENTIALS', message: 'The email or password is wrong.' } }),
      ),
    )
    const { wrapper } = await mountLogin()

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[data-test="form-error"]').text()).toBe('The email or password is wrong.')
  })

  it('disables the button while the request runs, then goes home', async () => {
    let answer: (res: Response) => void = () => {}
    vi.stubGlobal(
      'fetch',
      vi.fn().mockReturnValueOnce(
        new Promise<Response>((resolve) => {
          answer = resolve
        }),
      ),
    )
    const { wrapper, router } = await mountLogin()

    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()

    answer(json(200, { data: { id: 1, name: 'Ada', email: 'ada@example.test', role: 'customer' } }))
    await flushPromises()

    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
    expect(router.currentRoute.value.fullPath).toBe('/')
  })

  it('after a 429 shows how long to wait, counts down and keeps the button disabled', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValueOnce(
          json(429, { error: { code: 'TOO_MANY_ATTEMPTS', message: 'Too many.' } }, { 'Retry-After': '42' }),
        ),
    )
    const { wrapper } = await mountLogin()

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[data-test="retry"]').text()).toBe('Too many attempts. Try again in 42 seconds.')
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()

    vi.advanceTimersByTime(1000)
    await flushPromises()
    expect(wrapper.get('[data-test="retry"]').text()).toBe('Too many attempts. Try again in 41 seconds.')

    vi.advanceTimersByTime(41_000)
    await flushPromises()
    expect(wrapper.find('[data-test="retry"]').exists()).toBe(false)
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
  })
})
