import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock, testRouter } from '@/test-utils'
import SyncedLists, { type TaskList } from './SyncedLists.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

function list(id: number, name: string, synced = false, isDefault = false): TaskList {
  return { id, name, color: null, shared: false, synced, default: isDefault }
}

async function mountWith(lists: TaskList[]) {
  ocs.get.mockResolvedValue({ data: { lists: lists } })
  const wrapper = mount(SyncedLists, { global: { plugins: [testRouter()] } })
  await flushPromises()
  return wrapper
}

describe('SyncedLists', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('shows every task list with its sync state', async () => {
    const wrapper = await mountWith([list(1, 'Personal', true, true), list(2, 'Work')])

    expect(ocs.get).toHaveBeenCalledWith('/lists')
    const vm = wrapper.vm as unknown as { lists: TaskList[]; defaultId: string; hasSynced: boolean }
    expect(vm.lists.map((l) => l.name)).toEqual(['Personal', 'Work'])
    expect(vm.defaultId).toBe('1')
    expect(vm.hasSynced).toBe(true)
    expect(wrapper.text()).toContain('Personal')
    expect(wrapper.text()).toContain('Work')
  })

  it('syncs a list when it is switched on, keeping the default', async () => {
    const wrapper = await mountWith([list(1, 'Personal', true, true), list(2, 'Work')])
    ocs.put.mockResolvedValue({
      data: { lists: [list(1, 'Personal', true, true), list(2, 'Work', true)] },
    })

    const vm = wrapper.vm as unknown as { toggle: (l: TaskList, s: boolean) => void }
    vm.toggle(list(2, 'Work'), true)
    await flushPromises()

    expect(ocs.put).toHaveBeenCalledWith('/lists', { lists: [1, 2], default: 1 })
  })

  it('stops syncing a list when it is switched off', async () => {
    const wrapper = await mountWith([list(1, 'Personal', true, true), list(2, 'Work', true)])
    ocs.put.mockResolvedValue({ data: { lists: [] } })

    const vm = wrapper.vm as unknown as { toggle: (l: TaskList, s: boolean) => void }
    vm.toggle(list(2, 'Work', true), false)
    await flushPromises()

    expect(ocs.put).toHaveBeenCalledWith('/lists', { lists: [1], default: 1 })
  })

  it('changes the default list', async () => {
    const wrapper = await mountWith([list(1, 'Personal', true, true), list(2, 'Work', true)])
    ocs.put.mockResolvedValue({ data: { lists: [] } })

    const vm = wrapper.vm as unknown as { setDefault: (id: number) => void }
    vm.setDefault(2)
    await flushPromises()

    expect(ocs.put).toHaveBeenCalledWith('/lists', { lists: [1, 2], default: 2 })
  })

  it('offers to create a Habitica list only when there is none', async () => {
    const without = await mountWith([list(1, 'Personal')])
    expect(without.text()).toContain('Create a Habitica task list')

    const withList = await mountWith([list(1, 'Habitica', true, true)])
    expect(withList.text()).not.toContain('Create a Habitica task list')
  })

  it('creates a Habitica list', async () => {
    const wrapper = await mountWith([])
    ocs.post.mockResolvedValue({ data: { lists: [list(5, 'Habitica', true, true)] } })

    const vm = wrapper.vm as unknown as { createList: () => Promise<void>; lists: TaskList[] }
    await vm.createList()

    expect(ocs.post).toHaveBeenCalledWith('/lists', { name: 'Habitica' })
    expect(vm.lists).toEqual([list(5, 'Habitica', true, true)])
  })

  it('shows the server error when saving fails', async () => {
    const wrapper = await mountWith([list(1, 'Personal')])
    ocs.put.mockRejectedValue({
      response: { data: { ocs: { meta: { message: 'Connect your Habitica account first.' } } } },
    })

    const vm = wrapper.vm as unknown as { toggle: (l: TaskList, s: boolean) => void }
    vm.toggle(list(1, 'Personal'), true)
    await flushPromises()

    expect(wrapper.text()).toContain('Connect your Habitica account first.')
  })

  it('resets links only once confirmed', async () => {
    const wrapper = await mountWith([list(1, 'Personal', true, true)])
    expect(wrapper.text()).toContain('Reset links')
    expect(ocs.delete).not.toHaveBeenCalled()
    ocs.delete.mockResolvedValue({ data: { removed: 3 } })

    const buttons = (wrapper.vm as unknown as { resetButtons: { callback: () => void }[] })
      .resetButtons
    buttons[1].callback()
    await flushPromises()

    expect(ocs.delete).toHaveBeenCalledWith('/links')
    expect(wrapper.text()).toContain('Links reset.')
  })

  it('leaves links alone when the reset is cancelled', async () => {
    const wrapper = await mountWith([list(1, 'Personal', true, true)])

    ;(
      wrapper.vm as unknown as { resetButtons: { callback: () => void }[] }
    ).resetButtons[0].callback()
    await flushPromises()

    expect(ocs.delete).not.toHaveBeenCalled()
  })
})
