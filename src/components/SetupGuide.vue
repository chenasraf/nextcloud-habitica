<template>
  <section class="setup-guide">
    <h2>{{ strings.title }}</h2>
    <p class="muted">{{ strings.intro }}</p>

    <ol class="steps">
      <li
        v-for="step in steps"
        :key="step.key"
        :class="['step', { done: step.done, next: step.key === nextKey }]"
      >
        <CheckCircleIcon v-if="step.done" :size="24" class="state done" :title="strings.done" />
        <CircleOutlineIcon v-else :size="24" class="state" />
        <div class="body">
          <p class="name">
            {{ step.name }}
            <span v-if="step.optional" class="muted">{{ strings.optional }}</span>
          </p>
          <p class="muted">{{ step.description }}</p>
          <NcButton
            v-if="!step.done && step.key === nextKey"
            variant="primary"
            class="action"
            :to="step.to"
          >
            {{ step.action }}
          </NcButton>
          <router-link
            v-else-if="!step.done && step.optional && state.connected"
            :to="step.to"
            class="link"
          >
            {{ step.action }}
          </router-link>
        </div>
      </li>
    </ol>
  </section>
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import { t } from '@nextcloud/l10n'
import CheckCircleIcon from '@icons/CheckCircle.vue'
import CircleOutlineIcon from '@icons/CircleOutline.vue'

/** What setting up has got to */
export interface SetupState {
  connected: boolean
  /** Task lists chosen to sync, including those still awaiting their First Sync review */
  syncedLists: number
  /** Task lists whose First Sync review is still open */
  pendingLists: number
  dailies: boolean
}

interface Step {
  key: string
  name: string
  description: string
  action: string
  to: RouteLocationRaw
  done: boolean
  optional?: boolean
}

/**
 * Whether the steps sync needs are done; Dailies sync is optional and doesn't count.
 */
export function isSetUp(state: SetupState): boolean {
  return state.connected && state.syncedLists > 0 && state.pendingLists === 0
}

export default defineComponent({
  name: 'SetupGuide',
  components: { CheckCircleIcon, CircleOutlineIcon, NcButton },
  props: {
    state: {
      type: Object as PropType<SetupState>,
      required: true,
    },
  },
  data() {
    return {
      strings: {
        title: t('habitica', 'Set up Habitica Sync'),
        intro: t(
          'habitica',
          'Finish these steps and your Nextcloud tasks become Habitica To-Dos, so ticking one off earns you experience and gold.',
        ),
        optional: t('habitica', '(optional)'),
        done: t('habitica', 'Done'),
      },
    }
  },
  computed: {
    steps(): Step[] {
      const state = this.state
      return [
        {
          key: 'connect',
          name: t('habitica', 'Connect your Habitica account'),
          description: t(
            'habitica',
            "Paste the User ID and API Token from Habitica's Site Data settings.",
          ),
          action: t('habitica', 'Connect account'),
          to: { name: 'settings' },
          done: state.connected,
        },
        {
          key: 'lists',
          name: t('habitica', 'Choose the task lists that sync'),
          description: t('habitica', 'Pick existing task lists, or create one just for Habitica.'),
          action: t('habitica', 'Choose task lists'),
          to: { name: 'settings', hash: '#task-lists' },
          done: state.syncedLists > 0,
        },
        {
          key: 'review',
          name: t('habitica', 'Review the first sync'),
          description: t(
            'habitica',
            'See what will be linked and created on both sides, then start syncing. Nothing changes before that.',
          ),
          action: t('habitica', 'Review the first sync'),
          to: { name: 'sync' },
          done: state.syncedLists > 0 && state.pendingLists === 0,
        },
        {
          key: 'dailies',
          name: t('habitica', 'Sync Dailies with repeating tasks'),
          description: t(
            'habitica',
            'Your Habitica Dailies can appear as repeating tasks too, ticked off from any task app.',
          ),
          action: t('habitica', 'Turn on Dailies'),
          to: { name: 'settings', hash: '#preferences' },
          done: state.dailies,
          optional: true,
        },
      ]
    },
    nextKey(): string | null {
      return this.steps.find((step) => !step.done && !step.optional)?.key ?? null
    },
  },
})
</script>

<style scoped lang="scss">
.setup-guide {
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);
  padding: 16px 24px;
  margin-bottom: 24px;

  h2 {
    margin-top: 0;
  }
}

.muted {
  color: var(--color-text-maxcontrast);
}

.steps {
  list-style: none;
  padding: 0;
  margin-top: 16px;
}

.step {
  display: flex;
  gap: 12px;
  padding: 12px 0;
  border-top: 1px solid var(--color-border);

  &.done .name {
    color: var(--color-text-maxcontrast);
    text-decoration: line-through;
  }
}

.state {
  flex: none;
  color: var(--color-text-maxcontrast);

  &.done {
    color: var(--color-success-text);
  }
}

.name {
  font-weight: bold;
}

.action {
  margin-top: 8px;
}

.link {
  color: var(--color-main-text);
  text-decoration: underline;
}
</style>
