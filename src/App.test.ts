import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock, testRouter } from '@/test-utils'
import App from './App.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

describe('App', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('links to the dashboard, the sync page and the settings', async () => {
    ocs.get.mockResolvedValue({ data: { pending_lists: 0 } })
    const router = testRouter()
    router.push('/')
    await router.isReady()
    const wrapper = mount(App, {
      global: {
        plugins: [router],
        stubs: {
          RouterView: true,
          NcContent: { template: '<div><slot /></div>' },
          NcAppContent: true,
        },
      },
    })
    await flushPromises()

    expect(wrapper.text()).toContain('Dashboard')
    expect(wrapper.text()).toContain('Sync')
    expect(wrapper.text()).toContain('Settings')
    for (const href of ['href="/"', 'href="/sync"', 'href="/settings"']) {
      expect(wrapper.html()).toContain(href)
    }
  })

  it('counts the task lists waiting for their first sync review', async () => {
    ocs.get.mockResolvedValue({ data: { pending_lists: 2 } })
    const router = testRouter()
    router.push('/')
    await router.isReady()
    const wrapper = mount(App, {
      global: {
        plugins: [router],
        stubs: {
          RouterView: true,
          NcContent: { template: '<div><slot /></div>' },
          NcAppContent: true,
        },
      },
    })
    await flushPromises()

    expect(wrapper.find('.counter-bubble__counter').text()).toBe('2')
  })
})
