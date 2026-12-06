import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import SyncPreferences, { type Preferences } from './SyncPreferences.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const defaults: Preferences = {
  dailies: false,
  move_missed: true,
  note_missed: true,
  due_time_reminder: false,
  from_priority: [
    'trivial',
    'hard',
    'hard',
    'hard',
    'hard',
    'medium',
    'easy',
    'easy',
    'easy',
    'easy',
  ],
  to_priority: { trivial: 0, easy: 9, medium: 5, hard: 1 },
}

type Vm = {
  save: (c: Partial<Preferences>) => Promise<void>
  setFromPriority: (priority: number, option: { id: string; label: string }) => void
  setToPriority: (difficulty: string, option: { id: number; label: string }) => void
  preferences: Preferences
}

async function mountWith(preferences: Preferences) {
  ocs.get.mockResolvedValue({ data: preferences })
  const wrapper = mount(SyncPreferences)
  await flushPromises()
  return wrapper
}

describe('SyncPreferences', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('shows the due-time reminder and both directions of the difficulty map', async () => {
    const wrapper = await mountWith(defaults)

    expect(wrapper.text()).toContain('Remind me in Habitica at the due time')
    expect(wrapper.text()).toContain('Task priority → Habitica difficulty')
    expect(wrapper.text()).toContain('Habitica difficulty → task priority')
    expect(wrapper.text()).toContain('Priority 1 (highest)')
    expect(wrapper.text()).toContain('No priority')
  })

  it('saves the due-time reminder', async () => {
    const wrapper = await mountWith(defaults)
    ocs.put.mockResolvedValue({ data: { ...defaults, due_time_reminder: true } })

    await (wrapper.vm as unknown as Vm).save({ due_time_reminder: true })

    expect(ocs.put).toHaveBeenCalledWith('/preferences', { due_time_reminder: true })
    expect((wrapper.vm as unknown as Vm).preferences.due_time_reminder).toBe(true)
  })

  it('overrides the difficulty for one priority', async () => {
    const wrapper = await mountWith(defaults)
    ocs.put.mockResolvedValue({ data: defaults })

    ;(wrapper.vm as unknown as Vm).setFromPriority(0, { id: 'easy', label: 'Easy' })
    await flushPromises()

    const sent = ocs.put.mock.calls[0][1] as { from_priority: string[] }
    expect(sent.from_priority[0]).toBe('easy')
    expect(sent.from_priority.slice(1)).toEqual(defaults.from_priority.slice(1))
  })

  it('overrides the priority written back for one difficulty', async () => {
    const wrapper = await mountWith(defaults)
    ocs.put.mockResolvedValue({ data: defaults })

    ;(wrapper.vm as unknown as Vm).setToPriority('easy', { id: 7, label: 'Priority 7' })
    await flushPromises()

    expect(ocs.put).toHaveBeenCalledWith('/preferences', {
      to_priority: { trivial: 0, easy: 7, medium: 5, hard: 1 },
    })
  })

  it('says so when saving fails', async () => {
    const wrapper = await mountWith(defaults)
    ocs.put.mockRejectedValue(new Error('nope'))

    await (wrapper.vm as unknown as Vm).save({ due_time_reminder: true })

    expect(wrapper.text()).toContain('Could not save your preferences.')
  })

  describe('Dailies', () => {
    type DailiesVm = { toggleDailies: (on: boolean) => Promise<void> }
    const preview = {
      matched: [{ title: 'Meditate', list: 'Home' }],
      to_nextcloud: [{ title: 'Stretch', list: 'Home' }],
      to_habitica: [],
      replaced: [],
      never_due: [],
    }

    async function mountDailies(dailies: boolean) {
      ocs.get.mockImplementation(async (url: string) =>
        url === '/dailies/preview' ? { data: preview } : { data: { ...defaults, dailies } },
      )
      const wrapper = mount(SyncPreferences)
      await flushPromises()
      return wrapper
    }

    it('reviews before turning Dailies on, and changes nothing until confirmed', async () => {
      const wrapper = await mountDailies(false)

      await (wrapper.vm as unknown as DailiesVm).toggleDailies(true)
      await flushPromises()

      expect(wrapper.text()).toContain('Review before syncing Dailies')
      expect(ocs.post).not.toHaveBeenCalled()
      expect(ocs.delete).not.toHaveBeenCalled()
    })

    it('turns Dailies on once the review is confirmed', async () => {
      ocs.post.mockResolvedValue({ data: { result: { linked: 1, created_in_nextcloud: 1 } } })
      const wrapper = await mountDailies(false)
      await (wrapper.vm as unknown as DailiesVm).toggleDailies(true)
      await flushPromises()

      await wrapper
        .findAll('button')
        .find((b) => b.text() === 'Sync Dailies')!
        .trigger('click')
      await flushPromises()

      expect(ocs.post).toHaveBeenCalledWith('/dailies')
      expect(wrapper.text()).not.toContain('Review before syncing Dailies')
      expect(wrapper.text()).toContain('Dailies now sync. 2 repeating tasks were added or linked.')
      expect((wrapper.vm as unknown as Vm).preferences.dailies).toBe(true)
    })

    it('cancelling the review leaves Dailies off', async () => {
      const wrapper = await mountDailies(false)
      await (wrapper.vm as unknown as DailiesVm).toggleDailies(true)
      await flushPromises()

      await wrapper
        .findAll('button')
        .find((b) => b.text() === 'Cancel')!
        .trigger('click')
      await flushPromises()

      expect(wrapper.text()).not.toContain('Review before syncing Dailies')
      expect((wrapper.vm as unknown as Vm).preferences.dailies).toBe(false)
    })

    it('switching off during the review just closes it', async () => {
      const wrapper = await mountDailies(false)
      await (wrapper.vm as unknown as DailiesVm).toggleDailies(true)
      await flushPromises()

      await (wrapper.vm as unknown as DailiesVm).toggleDailies(false)
      await flushPromises()

      expect(wrapper.text()).not.toContain('Review before syncing Dailies')
      expect(ocs.delete).not.toHaveBeenCalled()
    })

    it('turns Dailies off right away', async () => {
      ocs.delete.mockResolvedValue({ data: { dailies: false } })
      const wrapper = await mountDailies(true)

      await (wrapper.vm as unknown as DailiesVm).toggleDailies(false)
      await flushPromises()

      expect(ocs.delete).toHaveBeenCalledWith('/dailies')
      expect((wrapper.vm as unknown as Vm).preferences.dailies).toBe(false)
    })

    it('offers what happens to missed Dailies only while Dailies sync', async () => {
      expect((await mountDailies(false)).text()).not.toContain('Move missed Dailies')

      const wrapper = await mountDailies(true)

      expect(wrapper.text()).toContain('Move missed Dailies to their next occurrence')
      expect(wrapper.text()).toContain('Show missed Dailies in recent activity')
    })

    it('saves both missed-Daily settings', async () => {
      const wrapper = await mountDailies(true)
      ocs.put.mockResolvedValue({ data: { ...defaults, dailies: true, move_missed: false } })

      await (wrapper.vm as unknown as Vm).save({ move_missed: false })
      await (wrapper.vm as unknown as Vm).save({ note_missed: false })

      expect(ocs.put).toHaveBeenCalledWith('/preferences', { move_missed: false })
      expect(ocs.put).toHaveBeenCalledWith('/preferences', { note_missed: false })
    })
  })
})
