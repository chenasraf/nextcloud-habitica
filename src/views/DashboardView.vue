<template>
  <div class="dashboard">
    <NcLoadingIcon v-if="loading" :size="48" />

    <template v-else>
      <SetupGuide v-if="!setUp" :state="setupState" />
    </template>

    <template v-if="!loading && status.connected">
      <CharacterPanel />
      <p class="muted mt-16">
        <template v-if="status.last_sync_at">
          {{ strings.lastSync }}
          <NcDateTime :timestamp="status.last_sync_at * 1000" />
        </template>
        <template v-else>{{ strings.neverSynced }}</template>
        ·
        <router-link :to="{ name: 'sync' }" class="link">{{ strings.openSync }}</router-link>
      </p>
    </template>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { t } from '@nextcloud/l10n'

import { ocs } from '@/axios'
import CharacterPanel from '@/components/CharacterPanel.vue'
import SetupGuide, { isSetUp, type SetupState } from '@/components/SetupGuide.vue'
import type { SyncStatus } from '@/views/SyncView.vue'

export default defineComponent({
  name: 'DashboardView',
  components: { CharacterPanel, NcDateTime, NcLoadingIcon, SetupGuide },
  data() {
    return {
      loading: true,
      status: {
        connected: false,
        last_sync_at: null,
        synced_lists: 0,
        pending_lists: 0,
      } as Pick<SyncStatus, 'connected' | 'last_sync_at' | 'synced_lists' | 'pending_lists'>,
      dailies: false,
      strings: {
        lastSync: t('habitica', 'Last synced'),
        neverSynced: t('habitica', 'Not synced yet.'),
        openSync: t('habitica', 'Sync status and activity'),
      },
    }
  },
  computed: {
    setupState(): SetupState {
      return {
        connected: this.status.connected,
        syncedLists: this.status.synced_lists,
        pendingLists: this.status.pending_lists,
        dailies: this.dailies,
      }
    },
    setUp(): boolean {
      return isSetUp(this.setupState)
    },
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      try {
        const resp = await ocs.get('/status')
        this.status = resp.data
        if (this.status.connected && !this.setUp) {
          const preferences = await ocs.get('/preferences')
          this.dailies = preferences.data.dailies === true
        }
      } catch (e) {
        console.error('Failed to load sync status', e)
      } finally {
        this.loading = false
      }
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

.muted {
  color: var(--color-text-maxcontrast);
}

.mt-16 {
  margin-top: 16px;
}

.link {
  color: var(--color-main-text);
  text-decoration: underline;
}
</style>
