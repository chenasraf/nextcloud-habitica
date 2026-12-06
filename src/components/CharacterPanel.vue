<template>
  <div>
    <aside class="character" :aria-label="strings.title">
      <NcLoadingIcon v-if="loading && !character" :size="32" />

      <p v-else-if="error" class="muted">{{ error }}</p>

      <div v-else-if="character" class="hero">
        <AvatarCanvas
          v-if="character.avatar?.length"
          :layers="character.avatar"
          :label="avatarLabel"
        />

        <div class="hero__info">
          <h3 class="name">{{ character.name }}</h3>
          <p class="muted">{{ summary }}</p>

          <div class="stats">
            <div v-for="bar in bars" :key="bar.key" :class="['stat', `stat--${bar.key}`]">
              <div class="stat__label">
                <component :is="bar.icon" :size="16" />
                <span>{{ bar.label }}</span>
                <span class="stat__value">{{ bar.text }}</span>
              </div>
              <div
                class="stat__track"
                role="progressbar"
                :aria-label="bar.label"
                aria-valuemin="0"
                :aria-valuemax="bar.max"
                :aria-valuenow="bar.value"
              >
                <div class="stat__fill" :style="{ width: `${bar.percent}%` }" />
              </div>
            </div>

            <div class="stat stat--gold">
              <div class="stat__label">
                <CircleMultipleIcon :size="16" />
                <span>{{ strings.gold }}</span>
                <span class="stat__value">{{ whole(character.gold) }}</span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <section v-if="character && quest" class="quest">
        <h4>{{ strings.quest }}</h4>
        <p>{{ quest.name }}</p>

        <div v-if="quest.boss" class="stat stat--boss">
          <div class="stat__label">
            <SkullIcon :size="16" />
            <span>{{ quest.boss.name }}</span>
            <span class="stat__value">{{
              outOf(Math.ceil(quest.boss.hp), quest.boss.max_hp)
            }}</span>
          </div>
          <div
            class="stat__track"
            role="progressbar"
            :aria-label="quest.boss.name"
            aria-valuemin="0"
            :aria-valuemax="quest.boss.max_hp"
            :aria-valuenow="quest.boss.hp"
          >
            <div
              class="stat__fill"
              :style="{ width: `${percent(quest.boss.hp, quest.boss.max_hp)}%` }"
            />
          </div>
        </div>

        <ul v-if="quest.collect.length" class="items">
          <li v-for="item in quest.collect" :key="item.name" class="stat__label">
            <PackageVariantIcon :size="16" />
            <span>{{ item.name }}</span>
            <span class="stat__value">{{ outOf(item.have, item.need) }}</span>
          </li>
        </ul>
      </section>
    </aside>

    <AttributeCards v-if="character?.attributes" :attributes="character.attributes" />
  </div>
</template>

<script lang="ts">
import { defineComponent, type Component } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { t } from '@nextcloud/l10n'
import CircleMultipleIcon from '@icons/CircleMultiple.vue'
import HeartIcon from '@icons/Heart.vue'
import PackageVariantIcon from '@icons/PackageVariant.vue'
import SkullIcon from '@icons/Skull.vue'
import StarIcon from '@icons/Star.vue'
import WaterIcon from '@icons/Water.vue'

import { ocs } from '@/axios'
import { PLAIN } from '@/l10n'
import AttributeCards, { type Attributes } from '@/components/AttributeCards.vue'
import AvatarCanvas, { type AvatarLayer } from '@/components/AvatarCanvas.vue'

export interface Quest {
  name: string
  boss: { name: string; hp: number; max_hp: number } | null
  collect: { name: string; have: number; need: number }[]
}

export interface Character {
  name: string
  username: string | null
  level: number
  class: 'warrior' | 'rogue' | 'wizard' | 'healer' | null
  hp: number
  max_hp: number
  exp: number
  to_next_level: number
  mp: number | null
  max_mp: number | null
  gold: number
  quest: Quest | null
  avatar: AvatarLayer[]
  attributes: Attributes | null
}

interface Bar {
  key: string
  label: string
  icon: Component
  value: number
  max: number
  text: string
  percent: number
}

function errorMessage(e: unknown, fallback: string): string {
  const message = (e as { response?: { data?: { ocs?: { meta?: { message?: unknown } } } } })
    ?.response?.data?.ocs?.meta?.message
  return typeof message === 'string' && message !== '' ? message : fallback
}

export default defineComponent({
  name: 'CharacterPanel',
  components: {
    AttributeCards,
    AvatarCanvas,
    CircleMultipleIcon,
    NcLoadingIcon,
    PackageVariantIcon,
    SkullIcon,
  },
  data() {
    return {
      character: null as Character | null,
      loading: false,
      error: '',
      strings: {
        title: t('habitica', 'Your Habitica character'),
        // TRANSLATORS: Habitica character stat, the hit points shown as a red bar
        health: t('habitica', 'Health'),
        // TRANSLATORS: Habitica character stat, points earned towards the next level
        experience: t('habitica', 'Experience'),
        // TRANSLATORS: Habitica character stat, the points spent on class skills
        mana: t('habitica', 'Mana'),
        // TRANSLATORS: Habitica currency
        gold: t('habitica', 'Gold'),
        // TRANSLATORS: Heading for the quest the user's Habitica party is on
        quest: t('habitica', 'Party quest'),
        loadErr: t('habitica', 'Could not load your Habitica character.'),
      },
    }
  },
  computed: {
    quest(): Quest | null {
      return this.character?.quest ?? null
    },
    avatarLabel(): string {
      return t(
        'habitica',
        'Avatar of {name}',
        { name: this.character?.name ?? '' },
        undefined,
        PLAIN,
      )
    },
    summary(): string {
      const character = this.character
      if (!character) {
        return ''
      }
      const level = character.class
        ? t(
            'habitica',
            'Level {level} {class}',
            { level: character.level, class: this.className(character.class) },
            undefined,
            PLAIN,
          )
        : t('habitica', 'Level {level}', { level: character.level })
      return character.username ? `@${character.username} · ${level}` : level
    },
    bars(): Bar[] {
      const character = this.character
      if (!character) {
        return []
      }
      const bars: Bar[] = [
        this.bar(
          'health',
          this.strings.health,
          HeartIcon,
          Math.ceil(character.hp),
          character.max_hp,
        ),
        this.bar(
          'experience',
          this.strings.experience,
          StarIcon,
          Math.floor(character.exp),
          character.to_next_level,
        ),
      ]
      if (character.mp !== null && character.max_mp !== null) {
        bars.push(
          this.bar(
            'mana',
            this.strings.mana,
            WaterIcon,
            Math.floor(character.mp),
            character.max_mp,
          ),
        )
      }
      return bars
    },
  },
  created() {
    this.reload()
  },
  methods: {
    async reload() {
      try {
        this.loading = true
        this.error = ''
        const resp = await ocs.get('/character')
        this.character = resp.data as Character
      } catch (e) {
        console.error('Failed to load the Habitica character', e)
        this.character = null
        this.error = errorMessage(e, this.strings.loadErr)
      } finally {
        this.loading = false
      }
    },
    bar(key: string, label: string, icon: Component, value: number, max: number): Bar {
      return {
        key,
        label,
        icon,
        value,
        max,
        text: this.outOf(value, max),
        percent: this.percent(value, max),
      }
    },
    percent(value: number, max: number): number {
      return max > 0 ? Math.max(0, Math.min(100, (value / max) * 100)) : 0
    },
    outOf(value: number, max: number): string {
      return t('habitica', '{value} / {max}', { value: this.whole(value), max: this.whole(max) })
    },
    whole(value: number): string {
      return Math.floor(value).toLocaleString()
    },
    className(characterClass: NonNullable<Character['class']>): string {
      switch (characterClass) {
        case 'warrior':
          // TRANSLATORS: Habitica character class
          return t('habitica', 'Warrior')
        case 'rogue':
          // TRANSLATORS: Habitica character class
          return t('habitica', 'Rogue')
        case 'wizard':
          // TRANSLATORS: Habitica character class, called "wizard" internally
          return t('habitica', 'Mage')
        case 'healer':
          // TRANSLATORS: Habitica character class
          return t('habitica', 'Healer')
      }
    },
  },
})
</script>

<style scoped lang="scss">
.character {
  padding: 16px;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);
}

.hero {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 16px 24px;
}

.hero__info {
  flex: 1 1 280px;
  min-width: 0;
}

.name {
  margin: 0;
}

.muted {
  color: var(--color-text-maxcontrast);
}

.stats {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 12px 24px;
  margin-top: 12px;
}

.quest .stat {
  margin-top: 12px;
}

.stat__label {
  display: flex;
  align-items: center;
  gap: 6px;
}

.stat__value {
  margin-inline-start: auto;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}

.stat__track {
  height: 8px;
  margin-top: 4px;
  border-radius: 4px;
  background-color: var(--color-background-darker);
  overflow: hidden;
}

.stat__fill {
  height: 100%;
  border-radius: 4px;
  background-color: var(--stat-color);
}

.stat--health {
  --stat-color: #f74e52;
}

.stat--experience {
  --stat-color: #ffa623;
}

.stat--mana {
  --stat-color: #50b5e9;
}

.stat--gold {
  --stat-color: #ffa623;
}

.stat--boss {
  --stat-color: #f74e52;
}

.stat__label > .material-design-icon {
  color: var(--stat-color, currentColor);
}

.quest {
  margin-top: 20px;
  padding-top: 12px;
  border-top: 1px solid var(--color-border);

  h4 {
    margin: 0;
  }

  p {
    margin: 4px 0 0;
  }
}

.items {
  list-style: none;
  padding: 0;
  margin: 8px 0 0;

  li + li {
    margin-top: 6px;
  }
}
</style>
