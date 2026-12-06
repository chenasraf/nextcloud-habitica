<template>
  <NcContent app-name="habitica">
    <NcAppNavigation :aria-label="strings.navigation">
      <template #list>
        <NcAppNavigationItem :name="strings.dashboard" :to="{ name: 'dashboard' }" :exact="true">
          <template #icon>
            <ViewDashboardIcon :size="20" />
          </template>
        </NcAppNavigationItem>
        <NcAppNavigationItem :name="strings.sync" :to="{ name: 'sync' }">
          <template #icon>
            <HistoryIcon :size="20" />
          </template>
          <template v-if="pendingLists > 0" #counter>
            <NcCounterBubble :count="pendingLists" type="highlighted" :title="strings.pending" />
          </template>
        </NcAppNavigationItem>
      </template>
      <template #footer>
        <ul class="app-navigation-entry__settings">
          <NcAppNavigationItem :name="strings.settings" :to="{ name: 'settings' }">
            <template #icon>
              <CogIcon :size="20" />
            </template>
          </NcAppNavigationItem>
        </ul>
      </template>
    </NcAppNavigation>
    <NcAppContent>
      <router-view />
    </NcAppContent>
  </NcContent>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import { t } from '@nextcloud/l10n'
import CogIcon from '@icons/Cog.vue'
import HistoryIcon from '@icons/History.vue'
import ViewDashboardIcon from '@icons/ViewDashboard.vue'

import { ocs } from '@/axios'

export default defineComponent({
  name: 'HabiticaApp',
  components: {
    CogIcon,
    HistoryIcon,
    NcAppContent,
    NcAppNavigation,
    NcAppNavigationItem,
    NcContent,
    NcCounterBubble,
    ViewDashboardIcon,
  },
  data() {
    return {
      pendingLists: 0,
      strings: {
        navigation: t('habitica', 'Habitica Sync navigation'),
        // TRANSLATORS: Navigation entry for the page with the Habitica character
        dashboard: t('habitica', 'Dashboard'),
        // TRANSLATORS: Navigation entry for the page with the sync status and recent activity
        sync: t('habitica', 'Sync'),
        // TRANSLATORS: Navigation entry for the app's settings
        settings: t('habitica', 'Settings'),
        pending: t('habitica', 'Task lists waiting for their first sync review'),
      },
    }
  },
  watch: {
    // A step on any page can change what still waits for review.
    $route() {
      this.loadPending()
    },
  },
  created() {
    this.loadPending()
  },
  methods: {
    async loadPending() {
      try {
        const resp = await ocs.get('/status')
        this.pendingLists = resp.data?.pending_lists ?? 0
      } catch (e) {
        console.error('Failed to load sync status', e)
      }
    },
  },
})
</script>

<style scoped lang="scss">
.app-navigation-entry__settings {
  padding: calc(var(--default-grid-baseline) * 2);
}
</style>
