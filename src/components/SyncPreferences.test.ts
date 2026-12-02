import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import SyncPreferences from './SyncPreferences.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

describe('SyncPreferences', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('loads and saves the due-time reminder', async () => {
    ocs.get.mockResolvedValue({ data: { due_time_reminder: false } })
    ocs.put.mockResolvedValue({ data: { due_time_reminder: true } })
    const wrapper = mount(SyncPreferences)
    await flushPromises()

    expect(wrapper.text()).toContain('Remind me in Habitica at the due time')
    await (
      wrapper.vm as unknown as { save: (c: { due_time_reminder: boolean }) => Promise<void> }
    ).save({ due_time_reminder: true })

    expect(ocs.put).toHaveBeenCalledWith('/preferences', { due_time_reminder: true })
    expect(
      (wrapper.vm as unknown as { preferences: { due_time_reminder: boolean } }).preferences,
    ).toEqual({ due_time_reminder: true })
  })

  it('says so when saving fails', async () => {
    ocs.get.mockResolvedValue({ data: { due_time_reminder: false } })
    ocs.put.mockRejectedValue(new Error('nope'))
    const wrapper = mount(SyncPreferences)
    await flushPromises()

    await (
      wrapper.vm as unknown as { save: (c: { due_time_reminder: boolean }) => Promise<void> }
    ).save({ due_time_reminder: true })

    expect(wrapper.text()).toContain('Could not save your preferences.')
  })
})
