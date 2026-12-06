import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock, testRouter } from '@/test-utils'
import SetupGuide, { isSetUp, type SetupState } from './SetupGuide.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const fresh: SetupState = { connected: false, syncedLists: 0, pendingLists: 0, dailies: false }

function guide(state: SetupState) {
  return mount(SetupGuide, { props: { state }, global: { plugins: [testRouter()] } })
}

/** The step offered as the next one: the only primary button */
function next(state: SetupState): string {
  return guide(state).find('.step.next .name').text()
}

describe('SetupGuide', () => {
  it('starts by connecting the account, offering only that step', () => {
    const wrapper = guide(fresh)

    expect(next(fresh)).toContain('Connect your Habitica account')
    expect(wrapper.html()).toContain('href="/settings"')
    expect(wrapper.html()).not.toContain('href="/sync"')
    expect(wrapper.text()).not.toContain('Turn on Dailies')
  })

  it('moves on to the task lists once connected', () => {
    const wrapper = guide({ ...fresh, connected: true })

    expect(wrapper.find('.step.next .name').text()).toContain('Choose the task lists that sync')
    expect(wrapper.findAll('.step.done')).toHaveLength(1)
    expect(wrapper.html()).toContain('href="/settings#task-lists"')
    expect(wrapper.text()).toContain('Turn on Dailies')
  })

  it('asks for the review while a list waits for it', () => {
    expect(next({ ...fresh, connected: true, syncedLists: 1, pendingLists: 1 })).toContain(
      'Review the first sync',
    )
  })

  it('counts as set up once a list syncs, with Dailies optional', () => {
    expect(isSetUp(fresh)).toBe(false)
    expect(isSetUp({ ...fresh, connected: true })).toBe(false)
    expect(isSetUp({ ...fresh, connected: true, syncedLists: 1, pendingLists: 1 })).toBe(false)
    expect(isSetUp({ ...fresh, connected: true, syncedLists: 1 })).toBe(true)
    expect(guide({ ...fresh, connected: true, syncedLists: 1 }).text()).toContain('(optional)')
  })
})
