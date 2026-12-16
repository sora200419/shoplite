import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import HomeView from '../HomeView.vue'

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('HomeView', () => {
  it('shows the API as up when /up answers 200', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('', { status: 200 })))
    const wrapper = mount(HomeView)
    await flushPromises()
    expect(wrapper.get('[data-test="api-status"]').text()).toBe('API: up')
  })

  it('shows the API as down with the status code on an error response', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('', { status: 503 })))
    const wrapper = mount(HomeView)
    await flushPromises()
    expect(wrapper.get('[data-test="api-status"]').text()).toBe('API: down HTTP 503')
  })

  it('shows the API as down when the request fails', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    const wrapper = mount(HomeView)
    await flushPromises()
    expect(wrapper.get('[data-test="api-status"]').text()).toBe('API: down TypeError')
  })
})
