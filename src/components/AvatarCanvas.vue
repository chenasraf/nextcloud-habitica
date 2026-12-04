<template>
  <canvas
    ref="canvas"
    class="avatar"
    role="img"
    :aria-label="label"
    :width="width * scale"
    :height="height * scale"
  />
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue'
import { generateUrl } from '@nextcloud/router'

export interface AvatarLayer {
  sprite: string
  x: number
  y: number
  anchor: 'top' | 'bottom'
}

/** Habitica's avatar box. */
export const AVATAR_WIDTH = 141
export const AVATAR_HEIGHT = 147
/** Drawn at twice the size so the pixel art stays sharp on high-density screens. */
const SCALE = 2

export function spriteUrl(file: string): string {
  return generateUrl('/apps/habitica/sprites/{file}', { file })
}

function loadSprite(url: string): Promise<HTMLImageElement | null> {
  return new Promise((resolve) => {
    const image = new Image()
    image.onload = () => resolve(image)
    image.onerror = () => resolve(null)
    image.src = url
  })
}

export default defineComponent({
  name: 'AvatarCanvas',
  props: {
    layers: {
      type: Array as PropType<AvatarLayer[]>,
      required: true,
    },
    label: {
      type: String,
      required: true,
    },
  },
  data() {
    return {
      width: AVATAR_WIDTH,
      height: AVATAR_HEIGHT,
      scale: SCALE,
      drawing: 0,
    }
  },
  watch: {
    layers() {
      this.draw()
    },
  },
  mounted() {
    this.draw()
  },
  methods: {
    async draw() {
      const drawing = ++this.drawing
      const layers = this.layers
      const images = await Promise.all(layers.map((layer) => loadSprite(spriteUrl(layer.sprite))))
      // A newer avatar arrived while these loaded; it draws instead.
      if (drawing !== this.drawing) {
        return
      }
      const context = (this.$refs.canvas as HTMLCanvasElement | undefined)?.getContext('2d')
      if (!context) {
        return
      }
      context.setTransform(SCALE, 0, 0, SCALE, 0, 0)
      context.imageSmoothingEnabled = false
      context.clearRect(0, 0, AVATAR_WIDTH, AVATAR_HEIGHT)
      layers.forEach((layer, i) => {
        const image = images[i]
        if (!image) {
          return
        }
        const y =
          layer.anchor === 'bottom' ? AVATAR_HEIGHT - image.naturalHeight - layer.y : layer.y
        context.drawImage(image, layer.x, y)
      })
    },
  },
})
</script>

<style scoped lang="scss">
.avatar {
  flex: none;
  width: 141px;
  height: 147px;
  border-radius: var(--border-radius);
  image-rendering: pixelated;
}
</style>
