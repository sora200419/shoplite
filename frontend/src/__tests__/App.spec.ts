import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import App from '../App.vue'
import { useAuthStore } from '@/stores/auth'

beforeEach(() => {
  setActivePinia(createPinia())
  vi.stubGlobal('fetch', vi.fn<typeof fetch>().mockRejectedValue(new TypeError('offline')))
})
afterEach(() => vi.unstubAllGlobals())

describe('navigation', () => {
  // jsdom has no layout, so this only checks the classes that keep a phone from scrolling
  // sideways; the widths themselves were measured in a browser at 375 px.
  it('wraps, and cuts a long name short but keeps it readable in full', () => {
    const name = 'Bartholomew Featherstonehaugh-Cholmondeley'
    const auth = useAuthStore()
    auth.loaded = true
    auth.user = { id: 1, name, email: 'b@example.test', role: 'admin' }
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/:any(.*)*', component: { render: () => h('p') } }],
    })

    const wrapper = mount(App, { global: { plugins: [router] } })

    const user = wrapper.get('[data-test="nav-user"]')
    expect(user.classes()).toContain('truncate')
    expect(user.attributes('title')).toBe(name)
    expect(user.element.parentElement!.className.split(' ')).toContain('flex-wrap')
  })
})
