<template>
  <section class="attributes">
    <h3>{{ strings.title }}</h3>

    <div class="cards">
      <div v-for="card in cards" :key="card.key" :class="['card', `card--${card.key}`]">
        <div class="card__name">{{ card.name }}</div>
        <div class="card__total">{{ whole(card.attribute.total) }}</div>
        <dl class="card__breakdown">
          <div>
            <dt>{{ strings.level }}</dt>
            <dd>{{ whole(card.attribute.level) }}</dd>
          </div>
          <div>
            <dt>{{ strings.equipment }}</dt>
            <dd :class="{ gain: card.attribute.equipment > 0 }">
              {{ signed(card.attribute.equipment) }}
            </dd>
          </div>
          <div>
            <dt>{{ strings.allocated }}</dt>
            <dd>{{ whole(card.attribute.allocated) }}</dd>
          </div>
          <div>
            <dt>{{ strings.buffs }}</dt>
            <dd :class="{ gain: card.attribute.buffs > 0 }">{{ signed(card.attribute.buffs) }}</dd>
          </div>
        </dl>
      </div>
    </div>
  </section>
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue'
import { t } from '@nextcloud/l10n'

export interface Attribute {
  total: number
  level: number
  equipment: number
  allocated: number
  buffs: number
}

export interface Attributes {
  str: Attribute
  int: Attribute
  con: Attribute
  per: Attribute
}

export default defineComponent({
  name: 'AttributeCards',
  props: {
    attributes: {
      type: Object as PropType<Attributes>,
      required: true,
    },
  },
  data() {
    return {
      strings: {
        // TRANSLATORS: Heading for the Habitica character's attributes (strength, intelligence, …)
        title: t('habitica', 'Stats'),
        // TRANSLATORS: The part of a Habitica attribute that comes from the character's level
        level: t('habitica', 'Level:'),
        // TRANSLATORS: The part of a Habitica attribute that comes from worn gear
        equipment: t('habitica', 'Equipment:'),
        // TRANSLATORS: The part of a Habitica attribute from points the player assigned
        allocated: t('habitica', 'Allocated:'),
        // TRANSLATORS: The part of a Habitica attribute from temporary boosts
        buffs: t('habitica', 'Buffs:'),
      },
    }
  },
  computed: {
    cards(): { key: keyof Attributes; name: string; attribute: Attribute }[] {
      return [
        // TRANSLATORS: Habitica character attribute
        { key: 'str', name: t('habitica', 'Strength'), attribute: this.attributes.str },
        // TRANSLATORS: Habitica character attribute
        { key: 'int', name: t('habitica', 'Intelligence'), attribute: this.attributes.int },
        // TRANSLATORS: Habitica character attribute
        { key: 'con', name: t('habitica', 'Constitution'), attribute: this.attributes.con },
        // TRANSLATORS: Habitica character attribute
        { key: 'per', name: t('habitica', 'Perception'), attribute: this.attributes.per },
      ]
    },
  },
  methods: {
    whole(value: number): string {
      return Math.floor(value).toLocaleString()
    },
    signed(value: number): string {
      return value > 0 ? `+${this.whole(value)}` : this.whole(value)
    },
  },
})
</script>

<style scoped lang="scss">
.attributes {
  margin-top: 24px;

  h3 {
    margin: 0 0 12px;
  }
}

.cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
  gap: 16px;
}

.card {
  overflow: hidden;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);
  background-color: var(--color-main-background);
  box-shadow: 0 1px 3px var(--color-box-shadow);
}

.card__name {
  padding: 8px;
  background-color: var(--attribute-color);
  color: #fff;
  font-weight: bold;
  text-align: center;
}

.card__total {
  padding: 12px 8px;
  border-bottom: 1px solid var(--color-border);
  color: var(--attribute-color);
  font-size: 48px;
  font-weight: bold;
  line-height: 1.2;
  text-align: center;
  font-variant-numeric: tabular-nums;
}

.card__breakdown {
  margin: 0;
  padding: 12px 16px;

  div {
    display: flex;
    justify-content: space-between;
    gap: 8px;
  }

  div + div {
    margin-top: 4px;
  }

  // Nextcloud styles every dt/dd as a padded, end-aligned form label.
  dt,
  dd {
    width: auto;
    margin: 0;
    padding: 0;
    text-align: start;
  }

  dt {
    font-weight: bold;
  }

  dd {
    color: var(--color-text-maxcontrast);
    font-variant-numeric: tabular-nums;
  }

  .gain {
    color: var(--color-success-text);
    font-weight: bold;
  }
}

.card--str {
  --attribute-color: #f74e52;
}

.card--int {
  --attribute-color: #2995cd;
}

.card--con {
  --attribute-color: #ffa623;
}

.card--per {
  --attribute-color: #4f2a93;
}
</style>
