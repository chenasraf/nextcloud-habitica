<template>
  <section class="activity-feed">
    <h3>{{ strings.title }}</h3>

    <NcLoadingIcon v-if="loading && items.length === 0" :size="32" />
    <p v-else-if="items.length === 0" class="muted">{{ strings.empty }}</p>

    <ul v-else class="items">
      <li v-for="item in items" :key="item.id" :class="['item', `item--${item.type}`]">
        <component :is="icon(item)" class="icon" :size="20" />
        <span class="text">{{ describe(item) }}</span>
        <span v-if="rewards(item)" class="rewards">{{ rewards(item) }}</span>
        <NcDateTime class="muted when" :timestamp="item.at * 1000" />
      </li>
    </ul>

    <NcButton v-if="more" variant="tertiary" :disabled="loading" @click="loadMore">
      {{ strings.showMore }}
    </NcButton>

    <NcNoteCard v-if="error" type="error">
      <p>{{ error }}</p>
    </NcNoteCard>
  </section>
</template>

<script lang="ts">
import { type Component, defineComponent } from 'vue'
import AlertCircleIcon from '@icons/AlertCircle.vue'
import CalendarAlertIcon from '@icons/CalendarAlert.vue'
import CalendarEndIcon from '@icons/CalendarEnd.vue'
import CalendarRemoveIcon from '@icons/CalendarRemove.vue'
import CheckCircleIcon from '@icons/CheckCircle.vue'
import CloudDownloadIcon from '@icons/CloudDownload.vue'
import CloudRemoveIcon from '@icons/CloudRemove.vue'
import CloudUploadIcon from '@icons/CloudUpload.vue'
import DeleteIcon from '@icons/Delete.vue'
import FolderMoveIcon from '@icons/FolderMove.vue'
import InformationIcon from '@icons/Information.vue'
import RepeatIcon from '@icons/Repeat.vue'
import RepeatOffIcon from '@icons/RepeatOff.vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { t } from '@nextcloud/l10n'

import { ocs } from '@/axios'
import { PLAIN } from '@/l10n'

export interface ActivityItem {
  id: number
  type: string
  title: string
  exp: number | null
  gp: number | null
  level_up: boolean
  at: number
}

const PAGE = 20

const ICONS: Record<string, Component> = {
  completed: CheckCircleIcon,
  completed_from_habitica: CheckCircleIcon,
  added_to_habitica: CloudUploadIcon,
  added_from_habitica: CloudDownloadIcon,
  removed_from_habitica: CloudRemoveIcon,
  trashed: DeleteIcon,
  moved: FolderMoveIcon,
  failed: AlertCircleIcon,
  approximated: CalendarAlertIcon,
  became_daily: RepeatIcon,
  became_todo: RepeatOffIcon,
  series_ended: CalendarEndIcon,
  missed: CalendarRemoveIcon,
}

export default defineComponent({
  name: 'ActivityFeed',
  components: { NcButton, NcDateTime, NcLoadingIcon, NcNoteCard },
  data() {
    return {
      items: [] as ActivityItem[],
      more: false,
      loading: false,
      error: '',
      strings: {
        title: t('habitica', 'Recent activity'),
        empty: t('habitica', 'Nothing has synced yet.'),
        // TRANSLATORS: Button that loads older entries of the activity list
        showMore: t('habitica', 'Show more'),
        loadErr: t('habitica', 'Could not load the recent activity.'),
      },
    }
  },
  created() {
    this.reload()
  },
  methods: {
    async reload() {
      this.items = []
      await this.fetch(0)
    },
    async loadMore() {
      await this.fetch(this.items.length)
    },
    async fetch(offset: number) {
      try {
        this.loading = true
        this.error = ''
        const resp = await ocs.get('/activity', { params: { limit: PAGE, offset } })
        const data = resp.data as { items: ActivityItem[]; more: boolean }
        this.items = offset === 0 ? data.items : [...this.items, ...data.items]
        this.more = data.more
      } catch (e) {
        console.error('Failed to load activity', e)
        this.error = this.strings.loadErr
      } finally {
        this.loading = false
      }
    },
    icon(item: ActivityItem): Component {
      return ICONS[item.type] ?? InformationIcon
    },
    describe(item: ActivityItem): string {
      const vars = { title: item.title }
      switch (item.type) {
        case 'completed':
          return t('habitica', 'Completed "{title}" from Nextcloud', vars, undefined, PLAIN)
        case 'completed_from_habitica':
          return t('habitica', 'Completed "{title}" from Habitica', vars, undefined, PLAIN)
        case 'added_to_habitica':
          return t('habitica', 'Added "{title}" to Habitica', vars, undefined, PLAIN)
        case 'added_from_habitica':
          return t('habitica', 'Added "{title}" from Habitica', vars, undefined, PLAIN)
        case 'removed_from_habitica':
          return t('habitica', 'Removed "{title}" from Habitica', vars, undefined, PLAIN)
        case 'trashed':
          return t('habitica', 'Moved "{title}" to the trash', vars, undefined, PLAIN)
        case 'moved':
          return t('habitica', 'Moved "{title}" to another task list', vars, undefined, PLAIN)
        case 'failed':
          return t('habitica', 'Could not sync: {title}', vars, undefined, PLAIN)
        case 'approximated':
          // TRANSLATORS: A Habitica Daily ("Daily" is a Habitica term) made from a repeating task Habitica cannot repeat exactly
          return t(
            'habitica',
            'Habitica cannot repeat "{title}" exactly; its Daily is due on the nearest days it can',
            vars,
            undefined,
            PLAIN,
          )
        case 'became_daily':
          // TRANSLATORS: "To-Do" and "Daily" are Habitica task types
          return t(
            'habitica',
            '"{title}" repeats now, so its To-Do became a Daily',
            vars,
            undefined,
            PLAIN,
          )
        case 'became_todo':
          // TRANSLATORS: "To-Do" and "Daily" are Habitica task types
          return t(
            'habitica',
            '"{title}" no longer repeats, so its Daily became a To-Do',
            vars,
            undefined,
            PLAIN,
          )
        case 'series_ended':
          // TRANSLATORS: "Daily" is a Habitica task type
          return t(
            'habitica',
            '"{title}" stopped repeating, so its Daily is no longer due on any day',
            vars,
            undefined,
            PLAIN,
          )
        case 'missed':
          // TRANSLATORS: A Habitica Daily that was not done on the day it was due
          return t('habitica', 'Missed "{title}"', vars, undefined, PLAIN)
        default:
          return item.title
      }
    },
    rewards(item: ActivityItem): string {
      if (item.type !== 'completed') {
        return ''
      }
      const gold = item.gp !== null && item.gp > 0 ? item.gp : null
      if (item.level_up) {
        return gold !== null
          ? t('habitica', 'Level up! +{gold} gold', { gold })
          : t('habitica', 'Level up!')
      }
      if (item.exp !== null && item.exp > 0) {
        return gold !== null
          ? t('habitica', '+{exp} XP, +{gold} gold', { exp: item.exp, gold })
          : t('habitica', '+{exp} XP', { exp: item.exp })
      }
      return ''
    },
  },
})
</script>

<style scoped lang="scss">
.activity-feed {
  margin-top: 32px;
}

.items {
  list-style: none;
  padding: 0;
}

.item {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 8px;
  padding: 6px 0;
  border-bottom: 1px solid var(--color-border);
}

.text {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}

.icon {
  align-self: center;
  color: var(--color-text-maxcontrast);
}

.item--completed .icon,
.item--completed_from_habitica .icon {
  color: var(--color-success-text);
}

.item--missed .icon {
  color: var(--color-warning-text);
}

.item--failed .text,
.item--failed .icon {
  color: var(--color-error-text);
}

.rewards {
  color: var(--color-success-text);
  font-weight: bold;
}

.when {
  margin-inline-start: auto;
}

.muted {
  color: var(--color-text-maxcontrast);
}
</style>
