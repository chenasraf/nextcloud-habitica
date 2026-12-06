import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock, testRouter } from '@/test-utils'
import App from './App.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

describe('App', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('links to the dashboard, the sync page and the settings', async () => {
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
})
