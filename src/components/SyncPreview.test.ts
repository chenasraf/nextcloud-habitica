import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import SyncPreview, { type SyncPreviewData } from './SyncPreview.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const preview: SyncPreviewData = {
  lists: ['Work'],
  matched: [{ title: 'Report', list: 'Work' }],
  to_habitica: [
    { title: 'Slides', list: 'Work' },
    { title: 'Budget', list: 'Work' },
  ],
  to_nextcloud: [],
}

async function mountWith(data: SyncPreviewData) {
  ocs.get.mockResolvedValue({ data })
  const wrapper = mount(SyncPreview)
  await flushPromises()
  return wrapper
}

describe('SyncPreview', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('summarises what the first sync will do', async () => {
    const wrapper = await mountWith(preview)

    expect(ocs.get).toHaveBeenCalledWith('/first-sync')
    expect(wrapper.text()).toContain('These task lists have not synced yet: Work.')
    expect(wrapper.text()).toContain('1 task matches a To-Do with the same name')
    expect(wrapper.text()).toContain('2 tasks will be added to Habitica')
    expect(wrapper.text()).toContain('0 To-Dos will be added to your task lists')
    expect(wrapper.text()).toContain('Slides')
  })

  it('starts syncing when confirmed', async () => {
    const wrapper = await mountWith(preview)
    const synced = { result: { ran: true }, status: { pending_lists: 0 } }
    ocs.post.mockResolvedValue({ data: synced })

    await (wrapper.vm as unknown as { confirm: () => Promise<void> }).confirm()

    expect(ocs.post).toHaveBeenCalledWith('/first-sync')
    expect(wrapper.emitted('synced')?.[0]).toEqual([synced])
  })

  it('changes nothing when dismissed', async () => {
    const wrapper = await mountWith(preview)

    await wrapper
      .findAll('button')
      .find((b) => b.text() === 'Not now')!
      .trigger('click')

    expect(wrapper.emitted('dismiss')).toHaveLength(1)
    expect(ocs.post).not.toHaveBeenCalled()
  })

  it('shows the server error when loading fails', async () => {
    ocs.get.mockRejectedValue({
      response: { data: { ocs: { meta: { message: 'Habitica could not be reached.' } } } },
    })
    const wrapper = mount(SyncPreview)
    await flushPromises()

    expect(wrapper.text()).toContain('Habitica could not be reached.')
  })
})
