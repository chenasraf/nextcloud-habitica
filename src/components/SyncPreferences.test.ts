import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import SyncPreferences, { type Preferences } from './SyncPreferences.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const defaults: Preferences = {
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
})
