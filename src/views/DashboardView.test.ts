import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock, testRouter } from '@/test-utils'
import type { Character } from '@/components/CharacterPanel.vue'
import DashboardView from './DashboardView.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => '/index.php' + path }))

const ocs = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const character: Character = {
  name: 'Kumo',
  username: 'kumo',
  level: 75,
  class: 'wizard',
  hp: 50,
  max_hp: 50,
  exp: 328,
  to_next_level: 2300,
  mp: 366,
  max_mp: 366,
  gold: 7145,
  quest: null,
  avatar: [],
  attributes: null,
}

async function mountWith(connected: boolean, syncedLists = 1, pendingLists = 0) {
  ocs.get.mockImplementation(async (url: string) => {
    switch (url) {
      case '/character':
        return { data: character }
      case '/preferences':
        return { data: { dailies: false } }
      default:
        return {
          data: {
            connected,
            last_sync_at: null,
            username: connected ? 'kumo' : null,
            synced_lists: syncedLists,
            pending_lists: pendingLists,
          },
        }
    }
  })
  const wrapper = mount(DashboardView, { global: { plugins: [testRouter()] } })
  await flushPromises()
  return wrapper
}

describe('DashboardView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('shows the Habitica character and links to the sync page', async () => {
    const wrapper = await mountWith(true)

    expect(wrapper.text()).not.toContain('Set up Habitica Sync')
    expect(wrapper.text()).toContain('Kumo')
    expect(wrapper.text()).toContain('Level 75 Mage')
    expect(wrapper.text()).toContain('Not synced yet.')
    expect(wrapper.html()).toContain('href="/sync"')
  })

  it('guides a new user, without asking for the character', async () => {
    const wrapper = await mountWith(false, 0)

    expect(wrapper.text()).toContain('Set up Habitica Sync')
    expect(wrapper.text()).toContain('Connect your Habitica account')
    expect(wrapper.html()).toContain('href="/settings"')
    expect(ocs.get).not.toHaveBeenCalledWith('/character')
  })

  it('keeps guiding until the first sync is reviewed', async () => {
    const wrapper = await mountWith(true, 1, 1)

    expect(wrapper.text()).toContain('Set up Habitica Sync')
    expect(wrapper.find('.step.next .name').text()).toContain('Review the first sync')
    expect(wrapper.text()).toContain('Kumo')
  })
})
