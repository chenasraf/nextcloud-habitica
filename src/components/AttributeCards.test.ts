import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

import { nextcloudL10nMock } from '@/test-utils'
import AttributeCards, { type Attribute, type Attributes } from './AttributeCards.vue'

vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)

function attribute(overrides: Partial<Attribute> = {}): Attribute {
  return { total: 37, level: 37, equipment: 0, allocated: 0, buffs: 0, ...overrides }
}

const attributes: Attributes = {
  str: attribute({ total: 39, allocated: 2 }),
  int: attribute({ total: 130, equipment: 61, allocated: 32 }),
  con: attribute({ total: 88.5, equipment: 25, allocated: 14, buffs: 12.5 }),
  per: attribute({ total: 110, equipment: 46, allocated: 27 }),
}

function card(wrapper: ReturnType<typeof mount>, key: string) {
  return wrapper.find(`.card--${key}`)
}

function row(wrapper: ReturnType<typeof mount>, key: string, label: string): string {
  const entry = card(wrapper, key)
    .findAll('dl > div')
    .find((div) => div.find('dt').text() === label)
  return entry?.find('dd').text() ?? ''
}

describe('AttributeCards', () => {
  it('shows one card per attribute, in Habitica order, with its total', () => {
    const wrapper = mount(AttributeCards, { props: { attributes } })

    expect(wrapper.find('h3').text()).toBe('Stats')
    expect(wrapper.findAll('.card__name').map((name) => name.text())).toEqual([
      'Strength',
      'Intelligence',
      'Constitution',
      'Perception',
    ])
    expect(card(wrapper, 'int').find('.card__total').text()).toBe('130')
    expect(card(wrapper, 'con').find('.card__total').text()).toBe('88')
  })

  it('breaks each total down', () => {
    const wrapper = mount(AttributeCards, { props: { attributes } })

    expect(row(wrapper, 'int', 'Level:')).toBe('37')
    expect(row(wrapper, 'int', 'Equipment:')).toBe('+61')
    expect(row(wrapper, 'int', 'Allocated:')).toBe('32')
    expect(row(wrapper, 'int', 'Buffs:')).toBe('0')
    expect(row(wrapper, 'con', 'Buffs:')).toBe('+12')
  })

  it('marks gains from gear and buffs, and nothing else', () => {
    const wrapper = mount(AttributeCards, { props: { attributes } })

    expect(
      card(wrapper, 'int')
        .findAll('.gain')
        .map((gain) => gain.text()),
    ).toEqual(['+61'])
    expect(card(wrapper, 'str').findAll('.gain')).toHaveLength(0)
    expect(row(wrapper, 'str', 'Equipment:')).toBe('0')
  })
})
