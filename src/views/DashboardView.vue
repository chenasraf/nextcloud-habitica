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
        <NcButton variant="primary" :to="{ name: 'settings' }">{{ strings.openSettings }}</NcButton>
      </template>
    </NcEmptyContent>

    <template v-else>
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
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { t } from '@nextcloud/l10n'
import SwordIcon from '@icons/Sword.vue'

import { ocs } from '@/axios'
import CharacterPanel from '@/components/CharacterPanel.vue'
import type { SyncStatus } from '@/views/SyncView.vue'

export default defineComponent({
  name: 'DashboardView',
  components: { CharacterPanel, NcButton, NcDateTime, NcEmptyContent, NcLoadingIcon, SwordIcon },
  data() {
    return {
      loading: true,
      status: { connected: false, last_sync_at: null } as Pick<
        SyncStatus,
        'connected' | 'last_sync_at'
      >,
      strings: {
        notConnectedTitle: t('habitica', 'Connect your Habitica account'),
        notConnectedDescription: t(
          'habitica',
          'Sync your Nextcloud tasks with Habitica To-Dos, so finishing a task earns you rewards.',
        ),
        openSettings: t('habitica', 'Open settings'),
        lastSync: t('habitica', 'Last synced'),
        neverSynced: t('habitica', 'Not synced yet.'),
        openSync: t('habitica', 'Sync status and activity'),
      },
    }
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      try {
        const resp = await ocs.get('/status')
        this.status = resp.data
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
