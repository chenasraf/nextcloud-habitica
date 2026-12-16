import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import ActivityFeed, { type ActivityItem } from './ActivityFeed.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

function item(overrides: Partial<ActivityItem> = {}): ActivityItem {
  return {
    id: 1,
    type: 'completed',
    title: 'Buy milk',
    exp: null,
    gp: null,
    level_up: false,
    at: 1_700_000_000,
    ...overrides,
  }
}

describe('ActivityFeed', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('shows what a completion earned', async () => {
    ocs.get.mockResolvedValue({
      data: { items: [item({ exp: 12.5, gp: 3.2 })], more: false },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain('Completed "Buy milk" from Nextcloud')
    expect(wrapper.text()).toContain('+12.5 XP, +3.2 gold')
  })

  it('says which side a completion came from', async () => {
    ocs.get.mockResolvedValue({
      data: {
        items: [item(), item({ id: 2, type: 'completed_from_habitica', title: 'Stretch' })],
        more: false,
      },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain('Completed "Buy milk" from Nextcloud')
    expect(wrapper.text()).toContain('Completed "Stretch" from Habitica')
  })

  it('shows a missed Daily without rewards', async () => {
    ocs.get.mockResolvedValue({
      data: { items: [item({ type: 'missed', title: 'Stretch' })], more: false },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain('Missed "Stretch"')
    expect(wrapper.text()).not.toContain('XP')
  })

  it('says when a Daily only approximates its task', async () => {
    ocs.get.mockResolvedValue({
      data: { items: [item({ type: 'approximated', title: 'Pay rent' })], more: false },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain(
      'Habitica cannot repeat "Pay rent" exactly; its Daily is due on the nearest days it can',
    )
  })

  it('says when a task swapped between a To-Do and a Daily', async () => {
    ocs.get.mockResolvedValue({
      data: {
        items: [
          item({ type: 'became_daily', title: 'Water plants' }),
          item({ id: 2, type: 'became_todo', title: 'Call mum' }),
        ],
        more: false,
      },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain('"Water plants" repeats now, so its To-Do became a Daily')
    expect(wrapper.text()).toContain('"Call mum" no longer repeats, so its Daily became a To-Do')
  })

  it('says when a series ended', async () => {
    ocs.get.mockResolvedValue({
      data: { items: [item({ type: 'series_ended', title: 'Physio' })], more: false },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain(
      '"Physio" stopped repeating, so its Daily is no longer due on any day',
    )
  })

  it('shows quotes and ampersands in titles and errors as they are', async () => {
    ocs.get.mockResolvedValue({
      data: {
        items: [
          item({ title: 'Tom & Jerry' }),
          item({ id: 2, type: 'failed', title: 'Task B: violates "habitica_links_object"' }),
        ],
        more: false,
      },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain('Completed "Tom & Jerry" from Nextcloud')
    expect(wrapper.text()).toContain('Could not sync: Task B: violates "habitica_links_object"')
    expect(wrapper.html()).not.toContain('&amp;quot;')
  })

  it('reports a level-up instead of experience', async () => {
    ocs.get.mockResolvedValue({
      data: { items: [item({ level_up: true, gp: 2 })], more: false },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain('Level up! +2 gold')
    expect(wrapper.text()).not.toContain('XP')
  })

  it('loads older entries on request', async () => {
    ocs.get.mockResolvedValueOnce({ data: { items: [item()], more: true } })
    ocs.get.mockResolvedValueOnce({
      data: { items: [item({ id: 2, type: 'failed', title: 'Habitica said no' })], more: false },
    })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    await wrapper.find('button').trigger('click')
    await flushPromises()

    expect(ocs.get).toHaveBeenLastCalledWith('/activity', { params: { limit: 20, offset: 1 } })
    expect(wrapper.text()).toContain('Could not sync: Habitica said no')
    expect(wrapper.find('button').exists()).toBe(false)
  })

  it('says when nothing has synced', async () => {
    ocs.get.mockResolvedValue({ data: { items: [], more: false } })
    const wrapper = mount(ActivityFeed)
    await flushPromises()

    expect(wrapper.text()).toContain('Nothing has synced yet.')
  })
})
