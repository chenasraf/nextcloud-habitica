import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import type { Character } from '@/components/CharacterPanel.vue'
import DashboardView, { type SyncResult, type SyncStatus } from './DashboardView.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
vi.mock('@nextcloud/router', () => ({ generateUrl: (path: string) => '/index.php' + path }))

const ocs = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const connected: SyncStatus = {
  connected: true,
  username: 'hero',
  synced_lists: 2,
  pending_lists: 0,
  last_error: null,
  webhook: null,
  last_sync_at: null,
}

function result(overrides: Partial<SyncResult> = {}): SyncResult {
  return {
    ran: true,
    created_in_habitica: 0,
    created_in_nextcloud: 0,
    moved: 0,
    updated_in_habitica: 0,
    updated_in_nextcloud: 0,
    completed_in_habitica: 0,
    deleted_in_habitica: 0,
    deleted_in_nextcloud: 0,
    unlinked: 0,
    linked: 0,
    failed: 0,
    errors: [],
    ...overrides,
  }
}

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

async function respond(url: string, status: SyncStatus) {
  switch (url) {
    case '/activity':
      return { data: { items: [], more: false } }
    case '/character':
      return { data: character }
    default:
      return { data: status }
  }
}

async function mountWith(status: SyncStatus) {
  ocs.get.mockImplementation((url: string) => respond(url, status))
  const wrapper = mount(DashboardView)
  await flushPromises()
  return wrapper
}

describe('DashboardView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('points to settings when no account is connected', async () => {
    const wrapper = await mountWith({ ...connected, connected: false, username: null })

    expect(wrapper.text()).toContain('Connect your Habitica account')
    expect(wrapper.html()).toContain('/index.php/settings/user/habitica')
  })

  it('shows the Habitica character next to the sync status', async () => {
    const wrapper = await mountWith(connected)

    expect(wrapper.text()).toContain('Kumo')
    expect(wrapper.text()).toContain('Level 75 Mage')
  })

  it('does not ask for the character when no account is connected', async () => {
    await mountWith({ ...connected, connected: false, username: null })

    expect(ocs.get).not.toHaveBeenCalledWith('/character')
  })

  it('reloads the character after syncing', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockResolvedValue({ data: { result: result(), status: connected } })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(ocs.get.mock.calls.filter(([url]) => url === '/character')).toHaveLength(2)
  })

  it('shows who is connected and how many lists sync', async () => {
    const wrapper = await mountWith(connected)

    expect(wrapper.text()).toContain('Connected to Habitica as hero.')
    expect(wrapper.text()).toContain('2 task lists sync.')
    expect(wrapper.text()).toContain('Not synced yet.')
  })

  it('counts only lists that already sync, and offers to review the others', async () => {
    ocs.get.mockImplementation(async (url: string) =>
      url === '/first-sync'
        ? { data: { lists: ['Work'], matched: [], to_habitica: [], to_nextcloud: [] } }
        : respond(url, { ...connected, synced_lists: 3, pending_lists: 1 }),
    )
    const wrapper = mount(DashboardView)
    await flushPromises()

    expect(wrapper.text()).toContain('2 task lists sync.')
    expect(wrapper.text()).toContain('Review before the first sync')
  })

  it('says how quickly Habitica changes arrive', async () => {
    const live = await mountWith({ ...connected, webhook: 'registered' })
    expect(live.text()).toContain('within seconds')

    const failing = await mountWith({ ...connected, webhook: 'failing' })
    expect(failing.text()).toContain('Habitica cannot reach this server')

    const none = await mountWith(connected)
    expect(none.text()).toContain('within about 20 minutes')
  })

  it('explains why the last sync failed', async () => {
    const wrapper = await mountWith({
      ...connected,
      last_error: { code: 'invalid_credentials', at: 1 },
    })

    expect(wrapper.text()).toContain('Habitica no longer accepts your User ID and API Token')
  })

  it('syncs and reports what was added', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockResolvedValue({
      data: {
        result: result({ created_in_habitica: 3 }),
        status: { ...connected, last_sync_at: 1 },
      },
    })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(ocs.post).toHaveBeenCalledWith('/sync')
    expect(wrapper.text()).toContain('Added 3 tasks to Habitica.')
  })

  it('reports To-Dos added to the task lists and tasks moved between lists', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockResolvedValue({
      data: { result: result({ created_in_nextcloud: 2, moved: 1 }), status: connected },
    })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(wrapper.text()).toContain('Added 2 To-Dos from Habitica to your tasks.')
    expect(wrapper.text()).toContain('Moved 1 task to the list its Habitica tag names.')
  })

  it('reports completions and updates on both sides', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockResolvedValue({
      data: {
        result: result({
          updated_in_habitica: 3,
          completed_in_habitica: 2,
          updated_in_nextcloud: 1,
        }),
        status: connected,
      },
    })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(wrapper.text()).toContain('Completed 2 To-Dos in Habitica.')
    expect(wrapper.text()).toContain('Updated 1 To-Do in Habitica.')
    expect(wrapper.text()).toContain('Updated 1 task with changes from Habitica.')
  })

  it('reports deletions on both sides', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockResolvedValue({
      data: {
        result: result({ deleted_in_habitica: 1, deleted_in_nextcloud: 2 }),
        status: connected,
      },
    })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(wrapper.text()).toContain('Removed 1 To-Do from Habitica whose task you deleted.')
    expect(wrapper.text()).toContain(
      'Moved 2 tasks to the trash because their To-Dos were deleted in Habitica.',
    )
  })

  it('says so when everything is already in sync', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockResolvedValue({ data: { result: result(), status: connected } })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(wrapper.text()).toContain('Everything is already in sync.')
  })

  it('lists the tasks that failed', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockResolvedValue({
      data: {
        result: result({ created_in_habitica: 1, failed: 1, errors: ['Too long: rejected'] }),
        status: connected,
      },
    })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(wrapper.text()).toContain('1 task could not be synced:')
    expect(wrapper.text()).toContain('Too long: rejected')
  })

  it('shows the server error when syncing fails', async () => {
    const wrapper = await mountWith(connected)
    ocs.post.mockRejectedValue({
      response: { data: { ocs: { meta: { message: 'Habitica could not be reached.' } } } },
    })

    await (wrapper.vm as unknown as { syncNow: () => Promise<void> }).syncNow()
    await flushPromises()

    expect(wrapper.text()).toContain('Habitica could not be reached.')
  })
})
