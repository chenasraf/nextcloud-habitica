import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import WebhookDeliveries, { type Delivery } from './WebhookDeliveries.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

const deliveries: Delivery[] = [
  { at: 1_800_000_000, outcome: 'synced', duration_ms: 420, error: null },
  { at: 1_799_990_000, outcome: 'busy', duration_ms: 3, error: null },
  {
    at: 1_799_980_000,
    outcome: 'failed',
    duration_ms: 2500,
    error: 'Habitica could not be reached',
  },
]

describe('WebhookDeliveries', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('lists the most recent deliveries with how they went', async () => {
    ocs.get.mockResolvedValue({ data: { state: 'registered', deliveries } })
    const wrapper = mount(WebhookDeliveries)
    await flushPromises()

    expect(ocs.get).toHaveBeenCalledWith('/webhook')
    expect(wrapper.text()).toContain('Synced')
    expect(wrapper.text()).toContain('420 ms')
    expect(wrapper.text()).toContain('Already syncing')
    expect(wrapper.text()).toContain('2.5 s')
    expect(wrapper.text()).toContain('Habitica could not be reached')
  })

  it('says when Habitica has not called yet', async () => {
    ocs.get.mockResolvedValue({ data: { state: 'registered', deliveries: [] } })
    const wrapper = mount(WebhookDeliveries)
    await flushPromises()

    expect(wrapper.text()).toContain('Habitica has not called yet.')
  })

  it('checks the webhook and reports its state', async () => {
    ocs.get.mockResolvedValue({ data: { state: 'missing', deliveries: [] } })
    ocs.post.mockResolvedValue({ data: { state: 'registered', deliveries: [] } })
    const wrapper = mount(WebhookDeliveries)
    await flushPromises()

    await (wrapper.vm as unknown as { check: () => Promise<void> }).check()

    expect(ocs.post).toHaveBeenCalledWith('/webhook')
    expect(wrapper.emitted('state')).toEqual([['registered']])
    expect(wrapper.text()).toContain('The webhook is checked and set up.')
  })

  it('shows why a check failed', async () => {
    ocs.get.mockResolvedValue({ data: { state: 'missing', deliveries: [] } })
    ocs.post.mockRejectedValue({
      response: {
        data: {
          ocs: { meta: { message: 'Habitica could not be reached. Please try again later.' } },
        },
      },
    })
    const wrapper = mount(WebhookDeliveries)
    await flushPromises()

    await (wrapper.vm as unknown as { check: () => Promise<void> }).check()

    expect(wrapper.text()).toContain('Habitica could not be reached. Please try again later.')
  })
})
