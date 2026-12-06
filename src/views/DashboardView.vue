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

    <template v-else>
      <CharacterPanel ref="character" />

      <section class="status">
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
        <p class="muted">{{ webhookLine }}</p>

        <NcButton
          variant="primary"
          class="mt-16"
          :disabled="syncing || activeLists === 0"
          @click="syncNow"
        >
          <template #icon>
            <NcLoadingIcon v-if="syncing" :size="20" />
            <SyncIcon v-else :size="20" />
          </template>
          {{ syncing ? strings.syncing : strings.syncNow }}
        </NcButton>

        <NcNoteCard v-if="lastError && !message" type="warning" class="mt-16">
          <p>{{ lastError }}</p>
        </NcNoteCard>

        <NcNoteCard v-if="message" :type="messageType" class="mt-16">
          <p>{{ message }}</p>
          <ul v-if="errors.length" class="errors">
            <li v-for="error in errors" :key="error">{{ error }}</li>
          </ul>
        </NcNoteCard>

        <SyncPreview
          v-if="status.pending_lists > 0 && !previewDismissed"
          @synced="onFirstSync"
          @dismiss="previewDismissed = true"
        />
        <p v-else-if="status.pending_lists > 0" class="muted mt-16">
          {{ pendingLine }}
          <a href="#" @click.prevent="previewDismissed = false">{{ strings.review }}</a>
        </p>

        <WebhookDeliveries @state="status.webhook = $event" />

        <ActivityFeed ref="activity" />
      </section>
    </template>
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
import ActivityFeed from '@/components/ActivityFeed.vue'
import CharacterPanel from '@/components/CharacterPanel.vue'
import SyncPreview from '@/components/SyncPreview.vue'
import WebhookDeliveries from '@/components/WebhookDeliveries.vue'

export interface SyncStatus {
  connected: boolean
  username: string | null
  synced_lists: number
  pending_lists: number
  last_sync_at: number | null
  last_error: {
    code: 'invalid_credentials' | 'rate_limited' | 'unreachable' | 'failed'
    at: number
  } | null
  webhook: 'registered' | 'failing' | 'missing' | null
}

export interface SyncResult {
  ran: boolean
  created_in_habitica: number
  created_in_nextcloud: number
  moved: number
  updated_in_habitica: number
  updated_in_nextcloud: number
  completed_in_habitica: number
  deleted_in_habitica: number
  deleted_in_nextcloud: number
  unlinked: number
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
    ActivityFeed,
    CharacterPanel,
    NcButton,
    NcDateTime,
    NcEmptyContent,
    NcLoadingIcon,
    NcNoteCard,
    SwordIcon,
    SyncIcon,
    SyncPreview,
    WebhookDeliveries,
  },
  data() {
    return {
      loading: true,
      syncing: false,
      status: {
        connected: false,
        username: null,
        synced_lists: 0,
        pending_lists: 0,
        last_sync_at: null,
        last_error: null,
        webhook: null,
      } as SyncStatus,
      previewDismissed: false,
      message: '',
      messageType: 'success' as 'success' | 'warning' | 'error' | 'info',
      errors: [] as string[],
      settingsUrl: generateUrl('/settings/user/habitica'),
      strings: {
        title: t('habitica', 'Habitica Sync'),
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
        review: t('habitica', 'Review the first sync'),
      },
    }
  },
  computed: {
    webhookLine(): string {
      switch (this.status.webhook) {
        case 'registered':
          return t('habitica', 'Changes you make in Habitica show up here within seconds.')
        case 'failing':
          return t(
            'habitica',
            'Habitica cannot reach this server, so changes you make in Habitica show up here within about 20 minutes.',
          )
        default:
          return t('habitica', 'Changes you make in Habitica show up here within about 20 minutes.')
      }
    },
    lastError(): string {
      switch (this.status.last_error?.code) {
        case 'invalid_credentials':
          return t(
            'habitica',
            'The last sync failed because Habitica no longer accepts your User ID and API Token. Connect your account again in the settings.',
          )
        case 'rate_limited':
          return t(
            'habitica',
            'The last sync was paused because Habitica limits how many requests can be made in a short time. It will be tried again automatically.',
          )
        case 'unreachable':
          return t(
            'habitica',
            'The last sync could not reach Habitica. It will be tried again automatically.',
          )
        case 'failed':
          return t(
            'habitica',
            'The last sync failed. It will be tried again automatically; if this keeps happening, ask your administrator to check the server log.',
          )
        default:
          return ''
      }
    },
    pendingLine(): string {
      return n(
        'habitica',
        '%n task list waits for its first sync and is not synced until you review it.',
        '%n task lists wait for their first sync and are not synced until you review them.',
        this.status.pending_lists,
      )
    },
    connectedAs(): string {
      return this.status.username
        ? t('habitica', 'Connected to Habitica as {username}.', { username: this.status.username })
        : t('habitica', 'Connected to Habitica.')
    },
    activeLists(): number {
      return this.status.synced_lists - this.status.pending_lists
    },
    listsLine(): string {
      return this.activeLists === 0
        ? t('habitica', 'No task lists sync yet.')
        : n('habitica', '%n task list syncs.', '%n task lists sync.', this.activeLists)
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
        this.reloadAfterSync()
      }
    },
    onFirstSync(data: { result: SyncResult; status: SyncStatus }) {
      this.status = data.status
      this.errors = []
      this.describe(data.result)
      this.reloadAfterSync()
    },
    // A sync can complete tasks, which changes the character's experience and gold.
    reloadAfterSync() {
      ;(this.$refs.activity as InstanceType<typeof ActivityFeed> | undefined)?.reload()
      ;(this.$refs.character as InstanceType<typeof CharacterPanel> | undefined)?.reload()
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
      if (result.completed_in_habitica > 0) {
        parts.push(
          n(
            'habitica',
            'Completed %n To-Do in Habitica.',
            'Completed %n To-Dos in Habitica.',
            result.completed_in_habitica,
          ),
        )
      }
      const otherHabiticaUpdates = result.updated_in_habitica - result.completed_in_habitica
      if (otherHabiticaUpdates > 0) {
        parts.push(
          n(
            'habitica',
            'Updated %n To-Do in Habitica.',
            'Updated %n To-Dos in Habitica.',
            otherHabiticaUpdates,
          ),
        )
      }
      if (result.updated_in_nextcloud > 0) {
        parts.push(
          n(
            'habitica',
            'Updated %n task with changes from Habitica.',
            'Updated %n tasks with changes from Habitica.',
            result.updated_in_nextcloud,
          ),
        )
      }
      if (result.deleted_in_habitica > 0) {
        parts.push(
          n(
            'habitica',
            'Removed %n To-Do from Habitica whose task you deleted.',
            'Removed %n To-Dos from Habitica whose tasks you deleted.',
            result.deleted_in_habitica,
          ),
        )
      }
      if (result.deleted_in_nextcloud > 0) {
        parts.push(
          n(
            'habitica',
            'Moved %n task to the trash because its To-Do was deleted in Habitica.',
            'Moved %n tasks to the trash because their To-Dos were deleted in Habitica.',
            result.deleted_in_nextcloud,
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
  box-sizing: border-box;
  width: 100%;
  max-width: 880px;
  margin-inline: auto;
  padding: 24px;
}

.status {
  margin-top: 32px;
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
