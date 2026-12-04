import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import AvatarCanvas, { type AvatarLayer } from './AvatarCanvas.vue'

vi.mock('@nextcloud/router', () => ({
  generateUrl: (path: string, params: Record<string, string>) =>
    '/index.php' + path.replace('{file}', encodeURIComponent(params.file)),
}))

/** Sprites the fake image host has, by file name, with their height. */
const heights: Record<string, number> = {}

class FakeImage {
  naturalHeight = 0
  onload: (() => void) | null = null
  onerror: (() => void) | null = null
  private url = ''

  set src(url: string) {
    this.url = url
    const file = decodeURIComponent(url.split('/').pop() ?? '')
    setTimeout(() => {
      if (file in heights) {
        this.naturalHeight = heights[file]
        this.onload?.()
      } else {
        this.onerror?.()
      }
    })
  }

  get src(): string {
    return this.url
  }
}

const context = {
  setTransform: vi.fn(),
  clearRect: vi.fn(),
  drawImage: vi.fn(),
  imageSmoothingEnabled: true,
}

function layer(overrides: Partial<AvatarLayer> = {}): AvatarLayer {
  return { sprite: 'head_0.png', x: 24, y: 24, anchor: 'top', ...overrides }
}

function drawn(): [string, number, number][] {
  return context.drawImage.mock.calls.map(([image, x, y]) => [
    decodeURIComponent((image as FakeImage).src.split('/').pop() ?? ''),
    x as number,
    y as number,
  ])
}

async function settle() {
  await flushPromises()
  await new Promise((resolve) => setTimeout(resolve))
  await flushPromises()
}

describe('AvatarCanvas', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    for (const key of Object.keys(heights)) {
      delete heights[key]
    }
    vi.stubGlobal('Image', FakeImage)
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(
      context as unknown as CanvasRenderingContext2D,
    )
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('draws every layer in order from the sprite route, with crisp pixels', async () => {
    Object.assign(heights, {
      'background_purple.png': 147,
      'skin_f5a76e.png': 90,
      'head_0.png': 90,
    })
    const wrapper = mount(AvatarCanvas, {
      props: {
        label: 'Avatar of Kumo',
        layers: [
          layer({ sprite: 'background_purple.png', x: 0, y: 0 }),
          layer({ sprite: 'skin_f5a76e.png' }),
          layer({ sprite: 'head_0.png' }),
        ],
      },
    })
    await settle()

    expect(drawn()).toEqual([
      ['background_purple.png', 0, 0],
      ['skin_f5a76e.png', 24, 24],
      ['head_0.png', 24, 24],
    ])
    expect((context.drawImage.mock.calls[0][0] as FakeImage).src).toBe(
      '/index.php/apps/habitica/sprites/background_purple.png',
    )
    expect(context.imageSmoothingEnabled).toBe(false)
    expect(context.setTransform).toHaveBeenCalledWith(2, 0, 0, 2, 0, 0)
    expect(wrapper.attributes('aria-label')).toBe('Avatar of Kumo')
    expect(wrapper.attributes('width')).toBe('282')
  })

  it('stands the pet on the bottom edge whatever its height', async () => {
    Object.assign(heights, { 'Pet-Spider-Shade.png': 99, 'Pet-Wolf-Veteran.png': 96 })
    mount(AvatarCanvas, {
      props: {
        label: 'Avatar',
        layers: [layer({ sprite: 'Pet-Spider-Shade.png', x: 0, y: 0, anchor: 'bottom' })],
      },
    })
    await settle()

    expect(drawn()).toEqual([['Pet-Spider-Shade.png', 0, 48]])
  })

  it('leaves out a sprite that does not load', async () => {
    Object.assign(heights, { 'head_0.png': 90 })
    mount(AvatarCanvas, {
      props: { label: 'Avatar', layers: [layer({ sprite: 'missing.png' }), layer()] },
    })
    await settle()

    expect(drawn()).toEqual([['head_0.png', 24, 24]])
  })

  it('redraws when the avatar changes', async () => {
    Object.assign(heights, { 'head_0.png': 90, 'zzz.png': 90 })
    const wrapper = mount(AvatarCanvas, { props: { label: 'Avatar', layers: [layer()] } })
    await settle()
    context.drawImage.mockClear()

    await wrapper.setProps({ layers: [layer({ sprite: 'zzz.png' })] })
    await settle()

    expect(drawn()).toEqual([['zzz.png', 24, 24]])
  })
})
