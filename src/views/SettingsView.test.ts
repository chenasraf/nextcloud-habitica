import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock, testRouter } from '@/test-utils'
import SettingsView from './SettingsView.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), delete: vi.fn(), post: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const account = { connected: true, user_id: 'abc', username: 'kumo' }

function respond(status: { synced_lists: number; pending_lists: number }, connected = true) {
  ocs.get.mockImplementation(async (url: string) => {
    switch (url) {
      case '/account':
        return { data: connected ? account : { connected: false, user_id: null, username: null } }
      case '/status':
        return { data: { connected, ...status } }
      case '/lists':
        return { data: { lists: [] } }
      default:
        return { data: { dailies: false, from_priority: [], to_priority: {} } }
    }
  })
}

async function mountSettings() {
  const wrapper = mount(SettingsView, {
    global: { plugins: [testRouter()], stubs: { SyncPreferences: true } },
  })
  await flushPromises()
  return wrapper
}

describe('SettingsView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('asks a new user to connect first', async () => {
    respond({ synced_lists: 0, pending_lists: 0 }, false)
    const wrapper = await mountSettings()

    expect(wrapper.text()).toContain('Connect')
    expect(wrapper.text()).not.toContain('Task lists')
  })

  it('says to choose task lists once connected', async () => {
    respond({ synced_lists: 0, pending_lists: 0 })
    const wrapper = await mountSettings()

    expect(wrapper.text()).toContain('Next, choose the task lists that sync with Habitica.')
  })

  it('points to the review once a list is chosen', async () => {
    respond({ synced_lists: 1, pending_lists: 1 })
    const wrapper = await mountSettings()

    expect(wrapper.text()).toContain('Next, review what the first sync will link and create.')
    expect(wrapper.html()).toContain('href="/sync"')
  })

  it('shows no next step once set up', async () => {
    respond({ synced_lists: 1, pending_lists: 0 })
    const wrapper = await mountSettings()

    expect(wrapper.text()).not.toContain('Next,')
  })

  it('moves on to the task lists straight after connecting', async () => {
    respond({ synced_lists: 0, pending_lists: 0 }, false)
    const wrapper = await mountSettings()
    respond({ synced_lists: 0, pending_lists: 0 })
    ocs.put.mockResolvedValue({ data: account })

    await wrapper.find('input[type="text"]').setValue('abc')
    await wrapper.find('input[type="password"]').setValue('secret')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(wrapper.text()).toContain('Task lists')
    expect(wrapper.text()).toContain('Next, choose the task lists that sync with Habitica.')
  })
})
