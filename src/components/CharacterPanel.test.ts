import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import CharacterPanel, { type Character } from './CharacterPanel.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

const ocs = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/axios', () => ({ ocs }))

function character(overrides: Partial<Character> = {}): Character {
  return {
    name: 'Kumo',
    username: 'kumo',
    level: 75,
    class: 'wizard',
    hp: 42.3,
    max_hp: 50,
    exp: 328.6,
    to_next_level: 2300,
    mp: 120.9,
    max_mp: 366,
    gold: 71.8,
    quest: null,
    avatar: [],
    attributes: null,
    ...overrides,
  }
}

async function mountWith(data: Character) {
  ocs.get.mockResolvedValue({ data })
  const wrapper = mount(CharacterPanel)
  await flushPromises()
  return wrapper
}

function bar(wrapper: Awaited<ReturnType<typeof mountWith>>, key: string) {
  return wrapper.find(`.stat--${key}`)
}

describe('CharacterPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  it('shows name, level and class', async () => {
    const wrapper = await mountWith(character())

    expect(ocs.get).toHaveBeenCalledWith('/character')
    expect(wrapper.text()).toContain('Kumo')
    expect(wrapper.text()).toContain('@kumo · Level 75 Mage')
  })

  it('shows health, experience, mana and gold the way Habitica rounds them', async () => {
    const wrapper = await mountWith(character())

    expect(bar(wrapper, 'health').text()).toContain('43 / 50')
    expect(bar(wrapper, 'experience').text()).toContain('328 / 2,300')
    expect(bar(wrapper, 'mana').text()).toContain('120 / 366')
    expect(bar(wrapper, 'gold').text()).toContain('71')
    expect(bar(wrapper, 'health').find('[role="progressbar"]').attributes('aria-valuenow')).toBe(
      '43',
    )
    expect(bar(wrapper, 'experience').find('.stat__fill').attributes('style')).toContain(
      'width: 14.26',
    )
  })

  it('has no mana bar or class without a class', async () => {
    const wrapper = await mountWith(character({ class: null, mp: null, max_mp: null, level: 4 }))

    expect(bar(wrapper, 'mana').exists()).toBe(false)
    expect(wrapper.text()).toContain('@kumo · Level 4')
    expect(wrapper.text()).not.toContain('Mage')
  })

  it('shows a boss quest', async () => {
    const wrapper = await mountWith(
      character({
        quest: {
          name: 'Vice, Part 1',
          boss: { name: "Vice's Shade", hp: 512.2, max_hp: 750 },
          collect: [],
        },
      }),
    )

    expect(wrapper.text()).toContain('Party quest')
    expect(wrapper.text()).toContain('Vice, Part 1')
    expect(bar(wrapper, 'boss').text()).toContain("Vice's Shade")
    expect(bar(wrapper, 'boss').text()).toContain('513 / 750')
  })

  it('shows a collection quest', async () => {
    const wrapper = await mountWith(
      character({
        quest: {
          name: 'Message in a Bottle',
          boss: null,
          collect: [
            { name: 'Fire Coral', have: 7, need: 20 },
            { name: 'Blue Fins', have: 0, need: 20 },
          ],
        },
      }),
    )

    expect(bar(wrapper, 'boss').exists()).toBe(false)
    expect(wrapper.text()).toContain('Fire Coral')
    expect(wrapper.text()).toContain('7 / 20')
    expect(wrapper.text()).toContain('0 / 20')
  })

  it('draws the avatar beside the name', async () => {
    const wrapper = await mountWith(
      character({ avatar: [{ sprite: 'head_0.png', x: 24, y: 24, anchor: 'top' }] }),
    )

    const avatar = wrapper.findComponent({ name: 'AvatarCanvas' })
    expect(avatar.exists()).toBe(true)
    expect(avatar.props('label')).toBe('Avatar of Kumo')
  })

  it('shows the attribute cards below the character card', async () => {
    const attribute = { total: 37, level: 37, equipment: 0, allocated: 0, buffs: 0 }
    const wrapper = await mountWith(
      character({ attributes: { str: attribute, int: attribute, con: attribute, per: attribute } }),
    )

    const cards = wrapper.findComponent({ name: 'AttributeCards' })
    expect(cards.exists()).toBe(true)
    expect(wrapper.find('aside.character + .attributes').exists()).toBe(true)
  })

  it('has no attribute cards when they could not be worked out', async () => {
    const wrapper = await mountWith(character())

    expect(wrapper.findComponent({ name: 'AttributeCards' }).exists()).toBe(false)
  })

  it('has no avatar without layers', async () => {
    const wrapper = await mountWith(character())

    expect(wrapper.findComponent({ name: 'AvatarCanvas' }).exists()).toBe(false)
  })

  it('has no quest section without a quest', async () => {
    const wrapper = await mountWith(character())

    expect(wrapper.text()).not.toContain('Party quest')
  })

  it('shows why the character could not be loaded', async () => {
    ocs.get.mockRejectedValue({
      response: { data: { ocs: { meta: { message: 'Habitica could not be reached.' } } } },
    })
    const wrapper = mount(CharacterPanel)
    await flushPromises()

    expect(wrapper.text()).toContain('Habitica could not be reached.')
  })

  it('falls back to a general message', async () => {
    ocs.get.mockRejectedValue(new Error('network'))
    const wrapper = mount(CharacterPanel)
    await flushPromises()

    expect(wrapper.text()).toContain('Could not load your Habitica character.')
  })
})
