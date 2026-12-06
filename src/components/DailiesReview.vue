<template>
  <section class="dailies-review">
    <h4>{{ strings.title }}</h4>

    <NcLoadingIcon v-if="loading" :size="32" />

    <template v-else-if="preview">
      <p>{{ strings.intro }}</p>

      <ul class="groups">
        <li v-for="group in groups" :key="group.key">
          <details v-if="group.items.length">
            <summary>{{ group.label }}</summary>
            <ul class="items">
              <li v-for="(item, index) in group.items" :key="index">
                {{ item.title }} <span v-if="item.list" class="muted">· {{ item.list }}</span>
                <span v-if="item.note" class="muted">· {{ item.note }}</span>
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
          {{ strings.cancel }}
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
import type { PreviewItem } from '@/components/SyncPreview.vue'

export interface DailiesPreview {
  matched: PreviewItem[]
  to_nextcloud: PreviewItem[]
  /** Repeating tasks that will get a Daily; an approximate one repeats in a way Habitica can't */
  to_habitica: (PreviewItem & { approximate: boolean })[]
  /** Repeating tasks linked to a To-Do, which a Daily will replace */
  replaced: (PreviewItem & { approximate: boolean })[]
  never_due: string[]
}

type ReviewItem = PreviewItem & { note?: string }

function errorMessage(e: unknown, fallback: string): string {
  const message = (e as { response?: { data?: { ocs?: { meta?: { message?: unknown } } } } })
    ?.response?.data?.ocs?.meta?.message
  return typeof message === 'string' && message !== '' ? message : fallback
}

export default defineComponent({
  name: 'DailiesReview',
  components: { NcButton, NcLoadingIcon, NcNoteCard },
  emits: ['enabled', 'dismiss'],
  data() {
    return {
      loading: true,
      confirming: false,
      preview: null as DailiesPreview | null,
      error: '',
      strings: {
        title: t('habitica', 'Review before syncing Dailies'),
        intro: t('habitica', 'Nothing changes until you start syncing Dailies.'),
        // TRANSLATORS: Button that turns on syncing Habitica Dailies after reviewing what will happen
        confirm: t('habitica', 'Sync Dailies'),
        cancel: t('habitica', 'Cancel'),
        loadErr: t('habitica', 'Could not work out what syncing Dailies would do.'),
        confirmErr: t('habitica', 'Could not start syncing Dailies. Please try again.'),
        approximate: t(
          'habitica',
          'Habitica cannot repeat it exactly, so its Daily is due on the nearest days it can',
        ),
      },
    }
  },
  computed: {
    groups(): { key: string; label: string; items: ReviewItem[] }[] {
      const preview = this.preview
      if (!preview) {
        return []
      }
      return [
        {
          key: 'matched',
          label: n(
            'habitica',
            '%n repeating task matches a Daily with the same name and will be linked to it',
            '%n repeating tasks match Dailies with the same name and will be linked to them',
            preview.matched.length,
          ),
          items: preview.matched,
        },
        {
          key: 'to-nextcloud',
          label: n(
            'habitica',
            '%n Daily will be added to your task lists as a repeating task',
            '%n Dailies will be added to your task lists as repeating tasks',
            preview.to_nextcloud.length,
          ),
          items: preview.to_nextcloud,
        },
        {
          key: 'to-habitica',
          label: n(
            'habitica',
            '%n repeating task will be added to Habitica as a Daily',
            '%n repeating tasks will be added to Habitica as Dailies',
            preview.to_habitica.length,
          ),
          items: preview.to_habitica.map((item) => this.withNote(item)),
        },
        {
          key: 'replaced',
          label: n(
            'habitica',
            '%n repeating task has a To-Do in Habitica, which a Daily will replace',
            '%n repeating tasks have To-Dos in Habitica, which Dailies will replace',
            preview.replaced.length,
          ),
          items: preview.replaced.map((item) => this.withNote(item)),
        },
        {
          key: 'never-due',
          label: n(
            'habitica',
            '%n Daily is not due on any day and stays in Habitica only',
            '%n Dailies are not due on any day and stay in Habitica only',
            preview.never_due.length,
          ),
          items: preview.never_due.map((title) => ({ title, list: '' })),
        },
      ]
    },
  },
  created() {
    this.load()
  },
  methods: {
    withNote(item: PreviewItem & { approximate: boolean }): ReviewItem {
      return {
        title: item.title,
        list: item.list,
        note: item.approximate ? this.strings.approximate : undefined,
      }
    },
    async load() {
      try {
        this.loading = true
        const resp = await ocs.get('/dailies/preview')
        this.preview = resp.data
      } catch (e) {
        console.error('Failed to load the Dailies preview', e)
        this.error = errorMessage(e, this.strings.loadErr)
      } finally {
        this.loading = false
      }
    },
    async confirm() {
      try {
        this.confirming = true
        this.error = ''
        const resp = await ocs.post('/dailies')
        this.$emit('enabled', resp.data)
      } catch (e) {
        console.error('Turning on Dailies sync failed', e)
        this.error = errorMessage(e, this.strings.confirmErr)
      } finally {
        this.confirming = false
      }
    },
  },
})
</script>

<style scoped lang="scss">
.dailies-review {
  margin: 12px 0 0 44px;
  padding: 16px;
  max-width: 600px;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);

  h4 {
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
