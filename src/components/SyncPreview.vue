<template>
  <section class="sync-preview">
    <h3>{{ strings.title }}</h3>

    <NcLoadingIcon v-if="loading" :size="32" />

    <template v-else-if="preview">
      <p>{{ intro }}</p>

      <ul class="groups">
        <li v-for="group in groups" :key="group.key">
          <details v-if="group.items.length">
            <summary>{{ group.label }}</summary>
            <ul class="items">
              <li v-for="(item, index) in group.items" :key="index">
                {{ item.title }} <span class="muted">· {{ item.list }}</span>
              </li>
            </ul>
          </details>
          <span v-else class="muted">{{ group.label }}</span>
        </li>
      </ul>

      <div class="actions">
        <NcButton variant="primary" :disabled="confirming" @click="confirm">
          <template v-if="confirming" #icon>
            <NcLoadingIcon :size="20" />
          </template>
          {{ strings.confirm }}
        </NcButton>
        <NcButton variant="tertiary" :disabled="confirming" @click="$emit('dismiss')">
          {{ strings.notNow }}
        </NcButton>
      </div>
    </template>

    <NcNoteCard v-if="error" type="error">
      <p>{{ error }}</p>
    </NcNoteCard>
  </section>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { n, t } from '@nextcloud/l10n'

import { ocs } from '@/axios'

export interface PreviewItem {
  title: string
  list: string
}

export interface SyncPreviewData {
  lists: string[]
  matched: PreviewItem[]
  to_habitica: PreviewItem[]
  to_nextcloud: PreviewItem[]
}

function errorMessage(e: unknown, fallback: string): string {
  const message = (e as { response?: { data?: { ocs?: { meta?: { message?: unknown } } } } })
    ?.response?.data?.ocs?.meta?.message
  return typeof message === 'string' && message !== '' ? message : fallback
}

export default defineComponent({
  name: 'SyncPreview',
  components: { NcButton, NcLoadingIcon, NcNoteCard },
  emits: ['synced', 'dismiss'],
  data() {
    return {
      loading: true,
      confirming: false,
      preview: null as SyncPreviewData | null,
      error: '',
      strings: {
        title: t('habitica', 'Review before the first sync'),
        // TRANSLATORS: Button that starts syncing task lists after reviewing what will happen
        confirm: t('habitica', 'Start syncing'),
        notNow: t('habitica', 'Not now'),
        loadErr: t('habitica', 'Could not work out what the first sync would do.'),
        confirmErr: t('habitica', 'The first sync failed. Please try again.'),
      },
    }
  },
  computed: {
    intro(): string {
      const lists = this.preview?.lists.filter((name) => name !== '').join(', ') ?? ''
      return t(
        'habitica',
        'These task lists have not synced yet: {lists}. Nothing changes until you start syncing.',
        { lists },
      )
    },
    groups(): { key: string; label: string; items: PreviewItem[] }[] {
      const preview = this.preview
      if (!preview) {
        return []
      }
      return [
        {
          key: 'matched',
          label: n(
            'habitica',
            '%n task matches a To-Do with the same name and will be linked to it',
            '%n tasks match To-Dos with the same name and will be linked to them',
            preview.matched.length,
          ),
          items: preview.matched,
        },
        {
          key: 'to-habitica',
          label: n(
            'habitica',
            '%n task will be added to Habitica',
            '%n tasks will be added to Habitica',
            preview.to_habitica.length,
          ),
          items: preview.to_habitica,
        },
        {
          key: 'to-nextcloud',
          label: n(
            'habitica',
            '%n To-Do will be added to your task lists',
            '%n To-Dos will be added to your task lists',
            preview.to_nextcloud.length,
          ),
          items: preview.to_nextcloud,
        },
      ]
    },
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      try {
        this.loading = true
        const resp = await ocs.get('/first-sync')
        this.preview = resp.data
      } catch (e) {
        console.error('Failed to load the sync preview', e)
        this.error = errorMessage(e, this.strings.loadErr)
      } finally {
        this.loading = false
      }
    },
    async confirm() {
      try {
        this.confirming = true
        this.error = ''
        const resp = await ocs.post('/first-sync')
        this.$emit('synced', resp.data)
      } catch (e) {
        console.error('First sync failed', e)
        this.error = errorMessage(e, this.strings.confirmErr)
      } finally {
        this.confirming = false
      }
    },
  },
})
</script>

<style scoped lang="scss">
.sync-preview {
  margin-top: 24px;
  padding: 16px;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);

  h3 {
    margin-top: 0;
  }
}

.groups {
  margin: 12px 0;
  list-style: none;
  padding: 0;

  > li {
    padding: 4px 0;
  }
}

.items {
  margin: 4px 0 0;
  padding-inline-start: 20px;
  list-style: disc;
  max-height: 240px;
  overflow-y: auto;
}

summary {
  cursor: pointer;
}

.muted {
  color: var(--color-text-maxcontrast);
}

.actions {
  display: flex;
  gap: 8px;
}
</style>
