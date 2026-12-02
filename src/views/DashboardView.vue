<template>
  <div class="dashboard">
    <NcLoadingIcon v-if="loading" :size="48" />

    <NcEmptyContent
      v-else-if="!status.connected"
      :name="strings.notConnectedTitle"
      :description="strings.notConnectedDescription"
    >
      <template #icon>
        <SwordIcon />
      </template>
      <template #action>
        <NcButton variant="primary" :href="settingsUrl">{{ strings.openSettings }}</NcButton>
      </template>
    </NcEmptyContent>

    <section v-else class="status">
      <h2>{{ strings.title }}</h2>
      <p>{{ connectedAs }}</p>
      <p class="muted">
        {{ listsLine }}
        <a :href="settingsUrl">{{ strings.changeLists }}</a>
      </p>
      <p class="muted">
        <template v-if="status.last_sync_at">
          {{ strings.lastSync }}
          <NcDateTime :timestamp="status.last_sync_at * 1000" />
        </template>
        <template v-else>{{ strings.neverSynced }}</template>
      </p>

      <NcButton
        variant="primary"
        class="mt-16"
        :disabled="syncing || status.synced_lists === 0"
        @click="syncNow"
      >
        <template #icon>
          <NcLoadingIcon v-if="syncing" :size="20" />
          <SyncIcon v-else :size="20" />
        </template>
        {{ syncing ? strings.syncing : strings.syncNow }}
      </NcButton>

      <NcNoteCard v-if="message" :type="messageType" class="mt-16">
        <p>{{ message }}</p>
        <ul v-if="errors.length" class="errors">
          <li v-for="error in errors" :key="error">{{ error }}</li>
        </ul>
      </NcNoteCard>
    </section>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import SwordIcon from '@icons/Sword.vue'
import SyncIcon from '@icons/Sync.vue'

import { ocs } from '@/axios'

export interface SyncStatus {
  connected: boolean
  username: string | null
  synced_lists: number
  last_sync_at: number | null
}

export interface SyncResult {
  ran: boolean
  created_in_habitica: number
  created_in_nextcloud: number
  moved: number
  linked: number
  failed: number
  errors: string[]
}

function errorMessage(e: unknown, fallback: string): string {
  const message = (e as { response?: { data?: { ocs?: { meta?: { message?: unknown } } } } })
    ?.response?.data?.ocs?.meta?.message
  return typeof message === 'string' && message !== '' ? message : fallback
}

export default defineComponent({
  name: 'DashboardView',
  components: {
    NcButton,
    NcDateTime,
    NcEmptyContent,
    NcLoadingIcon,
    NcNoteCard,
    SwordIcon,
    SyncIcon,
  },
  data() {
    return {
      loading: true,
      syncing: false,
      status: {
        connected: false,
        username: null,
        synced_lists: 0,
        last_sync_at: null,
      } as SyncStatus,
      message: '',
      messageType: 'success' as 'success' | 'warning' | 'error' | 'info',
      errors: [] as string[],
      settingsUrl: generateUrl('/settings/user/habitica'),
      strings: {
        title: t('habitica', 'Habitica sync'),
        notConnectedTitle: t('habitica', 'Connect your Habitica account'),
        notConnectedDescription: t(
          'habitica',
          'Sync your Nextcloud tasks with Habitica To-Dos, so finishing a task earns you rewards.',
        ),
        openSettings: t('habitica', 'Open settings'),
        changeLists: t('habitica', 'Choose task lists'),
        lastSync: t('habitica', 'Last synced'),
        neverSynced: t('habitica', 'Not synced yet.'),
        // TRANSLATORS: Button that syncs tasks with Habitica right away
        syncNow: t('habitica', 'Sync now'),
        syncing: t('habitica', 'Syncing …'),
        loadErr: t('habitica', 'Could not load the sync status.'),
        syncErr: t('habitica', 'Sync failed. Please try again.'),
        alreadyRunning: t('habitica', 'A sync is already running. Please try again in a moment.'),
        nothingNew: t('habitica', 'Everything is already in sync.'),
      },
    }
  },
  computed: {
    connectedAs(): string {
      return this.status.username
        ? t('habitica', 'Connected to Habitica as {username}.', { username: this.status.username })
        : t('habitica', 'Connected to Habitica.')
    },
    listsLine(): string {
      return this.status.synced_lists === 0
        ? t('habitica', 'No task lists sync yet.')
        : n('habitica', '%n task list syncs.', '%n task lists sync.', this.status.synced_lists)
    },
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      try {
        this.loading = true
        const resp = await ocs.get('/status')
        this.status = resp.data
      } catch (e) {
        console.error('Failed to load sync status', e)
        this.message = this.strings.loadErr
        this.messageType = 'error'
      } finally {
        this.loading = false
      }
    },
    async syncNow() {
      try {
        this.syncing = true
        this.message = ''
        this.errors = []
        const resp = await ocs.post('/sync')
        const { result, status } = resp.data as { result: SyncResult; status: SyncStatus }
        this.status = status
        this.describe(result)
      } catch (e) {
        console.error('Sync failed', e)
        this.message = errorMessage(e, this.strings.syncErr)
        this.messageType = 'error'
      } finally {
        this.syncing = false
      }
    },
    describe(result: SyncResult) {
      if (!result.ran) {
        this.message = this.strings.alreadyRunning
        this.messageType = 'info'
        return
      }
      const parts: string[] = []
      if (result.created_in_habitica > 0) {
        parts.push(
          n(
            'habitica',
            'Added %n task to Habitica.',
            'Added %n tasks to Habitica.',
            result.created_in_habitica,
          ),
        )
      }
      if (result.created_in_nextcloud > 0) {
        parts.push(
          n(
            'habitica',
            'Added %n To-Do from Habitica to your tasks.',
            'Added %n To-Dos from Habitica to your tasks.',
            result.created_in_nextcloud,
          ),
        )
      }
      if (result.moved > 0) {
        parts.push(
          n(
            'habitica',
            'Moved %n task to the list its Habitica tag names.',
            'Moved %n tasks to the lists their Habitica tags name.',
            result.moved,
          ),
        )
      }
      if (result.linked > 0) {
        parts.push(
          n(
            'habitica',
            'Matched %n task already in Habitica.',
            'Matched %n tasks already in Habitica.',
            result.linked,
          ),
        )
      }
      if (result.failed > 0) {
        parts.push(
          n(
            'habitica',
            '%n task could not be synced:',
            '%n tasks could not be synced:',
            result.failed,
          ),
        )
      }
      this.message = parts.length ? parts.join(' ') : this.strings.nothingNew
      this.messageType = result.failed > 0 ? 'warning' : 'success'
      this.errors = result.errors
    },
  },
})
</script>

<style scoped lang="scss">
.dashboard {
  padding: 24px;
  max-width: 720px;
}

.status h2 {
  margin-top: 0;
}

.muted {
  color: var(--color-text-maxcontrast);
}

.mt-16 {
  margin-top: 16px;
}

.errors {
  margin-top: 8px;
  padding-inline-start: 20px;
  list-style: disc;
}
</style>
