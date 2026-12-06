<template>
  <details class="webhook-deliveries mt-16">
    <summary>{{ strings.title }}</summary>
    <p class="muted">{{ strings.intro }}</p>

    <NcLoadingIcon v-if="loading" :size="24" />
    <p v-else-if="deliveries.length === 0" class="muted">{{ strings.none }}</p>
    <ul v-else class="deliveries">
      <li v-for="(delivery, index) in deliveries" :key="index" class="delivery">
        <NcDateTime :timestamp="delivery.at * 1000" class="muted" />
        <span :class="['outcome', delivery.outcome]">{{ outcomeLabel(delivery.outcome) }}</span>
        <span class="muted">{{ durationLabel(delivery.duration_ms) }}</span>
        <span v-if="delivery.error" class="error">{{ delivery.error }}</span>
      </li>
    </ul>

    <NcButton variant="secondary" class="mt-8" :disabled="checking" @click="check">
      <template v-if="checking" #icon>
        <NcLoadingIcon :size="20" />
      </template>
      {{ strings.check }}
    </NcButton>
    <NcNoteCard v-if="checked" type="success" class="mt-8">
      <p>{{ strings.checked }}</p>
    </NcNoteCard>
    <NcNoteCard v-if="error" type="error" class="mt-8">
      <p>{{ error }}</p>
    </NcNoteCard>
  </details>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { t } from '@nextcloud/l10n'

import { ocs } from '@/axios'

export type WebhookState = 'registered' | 'failing' | 'missing' | null

export interface Delivery {
  /** When the call arrived, as a Unix timestamp */
  at: number
  /** "busy" when another sync was already running, which covers the change */
  outcome: 'synced' | 'busy' | 'failed'
  duration_ms: number
  error: string | null
}

function errorMessage(e: unknown, fallback: string): string {
  const message = (e as { response?: { data?: { ocs?: { meta?: { message?: unknown } } } } })
    ?.response?.data?.ocs?.meta?.message
  return typeof message === 'string' && message !== '' ? message : fallback
}

export default defineComponent({
  name: 'WebhookDeliveries',
  components: { NcButton, NcDateTime, NcLoadingIcon, NcNoteCard },
  emits: ['state'],
  data() {
    return {
      loading: true,
      checking: false,
      checked: false,
      error: '',
      deliveries: [] as Delivery[],
      strings: {
        title: t('habitica', 'Recent updates from Habitica'),
        intro: t(
          'habitica',
          'Habitica tells this server about changes as they happen. These are its most recent calls.',
        ),
        none: t('habitica', 'Habitica has not called yet.'),
        // TRANSLATORS: Button that checks Habitica's connection back to this server and repairs it
        check: t('habitica', 'Check webhook'),
        checked: t('habitica', 'The webhook is checked and set up.'),
        synced: t('habitica', 'Synced'),
        busy: t('habitica', 'Already syncing'),
        // TRANSLATORS: A sync that could not finish
        failed: t('habitica', 'Failed'),
        loadErr: t('habitica', 'Could not load the recent updates.'),
        checkErr: t('habitica', 'Could not check the webhook.'),
      },
    }
  },
  created() {
    this.load()
  },
  methods: {
    outcomeLabel(outcome: Delivery['outcome']): string {
      return this.strings[outcome]
    },
    durationLabel(ms: number): string {
      return ms < 1000
        ? t('habitica', '{ms} ms', { ms })
        : t('habitica', '{seconds} s', { seconds: (ms / 1000).toFixed(1) })
    },
    async load() {
      try {
        this.loading = true
        const resp = await ocs.get('/webhook')
        this.deliveries = resp.data?.deliveries ?? []
      } catch (e) {
        console.error('Failed to load webhook deliveries', e)
        this.error = this.strings.loadErr
      } finally {
        this.loading = false
      }
    },
    async check() {
      try {
        this.checking = true
        this.checked = false
        this.error = ''
        const resp = await ocs.post('/webhook')
        this.deliveries = resp.data?.deliveries ?? []
        this.checked = true
        this.$emit('state', resp.data.state as WebhookState)
      } catch (e) {
        console.error('Failed to check the webhook', e)
        this.error = errorMessage(e, this.strings.checkErr)
      } finally {
        this.checking = false
      }
    },
  },
})
</script>

<style scoped lang="scss">
summary {
  cursor: pointer;
  font-weight: bold;
}

.muted {
  color: var(--color-text-maxcontrast);
}

.deliveries {
  list-style: none;
  padding: 0;
}

.delivery {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 4px 0;
  border-bottom: 1px solid var(--color-border);
}

.outcome.failed,
.error {
  color: var(--color-error-text);
}

.mt-8 {
  margin-top: 8px;
}

.mt-16 {
  margin-top: 16px;
}
</style>
