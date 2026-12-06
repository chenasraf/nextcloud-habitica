import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import DailiesReview, { type DailiesPreview } from './DailiesReview.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const preview: DailiesPreview = {
  matched: [{ title: 'Meditate', list: 'Home' }],
  to_nextcloud: [
    { title: 'Stretch', list: 'Home' },
    { title: 'Therapy', list: 'Health' },
  ],
  to_habitica: [
    { title: 'Physio', list: 'Health', approximate: false },
    { title: 'Pay rent', list: 'Home', approximate: true },
  ],
  replaced: [{ title: 'Water plants', list: 'Home', approximate: false }],
  never_due: ['Paused'],
}

describe('DailiesReview', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('lists what syncing Dailies would link, add and leave out', async () => {
    ocs.get.mockResolvedValue({ data: preview })
    const wrapper = mount(DailiesReview)
    await flushPromises()

    expect(ocs.get).toHaveBeenCalledWith('/dailies/preview')
    expect(wrapper.text()).toContain(
      '1 repeating task matches a Daily with the same name and will be linked to it',
    )
    expect(wrapper.text()).toContain(
      '2 Dailies will be added to your task lists as repeating tasks',
    )
    expect(wrapper.text()).toContain('1 Daily is not due on any day and stays in Habitica only')
    expect(wrapper.text()).toContain('Therapy · Health')
    expect(wrapper.text()).toContain('2 repeating tasks will be added to Habitica as Dailies')
    expect(wrapper.text()).toContain(
      'Pay rent · Home· Habitica cannot repeat it exactly, so its Daily is due on the nearest days it can',
    )
    expect(wrapper.text()).not.toContain('Physio · Health·')
    expect(wrapper.text()).toContain(
      '1 repeating task has a To-Do in Habitica, which a Daily will replace',
    )
    expect(wrapper.text()).toContain('Water plants · Home')
  })

  it('starts syncing Dailies when confirmed', async () => {
    ocs.get.mockResolvedValue({ data: preview })
    const result = { result: { ran: true, linked: 1, created_in_nextcloud: 2 } }
    ocs.post.mockResolvedValue({ data: result })
    const wrapper = mount(DailiesReview)
    await flushPromises()

    await wrapper
      .findAll('button')
      .find((b) => b.text() === 'Sync Dailies')!
      .trigger('click')
    await flushPromises()

    expect(ocs.post).toHaveBeenCalledWith('/dailies')
    expect(wrapper.emitted('enabled')).toEqual([[result]])
  })

  it('shows why the review could not be worked out', async () => {
    ocs.get.mockRejectedValue({
      response: { data: { ocs: { meta: { message: 'Habitica could not be reached.' } } } },
    })
    const wrapper = mount(DailiesReview)
    await flushPromises()

    expect(wrapper.text()).toContain('Habitica could not be reached.')
  })
})
