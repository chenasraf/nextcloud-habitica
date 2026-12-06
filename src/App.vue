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
import { t } from '@nextcloud/l10n'
import CogIcon from '@icons/Cog.vue'
import HistoryIcon from '@icons/History.vue'
import ViewDashboardIcon from '@icons/ViewDashboard.vue'

export default defineComponent({
  name: 'HabiticaApp',
  components: {
    CogIcon,
    HistoryIcon,
    NcAppContent,
    NcAppNavigation,
    NcAppNavigationItem,
    NcContent,
    ViewDashboardIcon,
  },
  data() {
    return {
      strings: {
        navigation: t('habitica', 'Habitica Sync navigation'),
        // TRANSLATORS: Navigation entry for the page with the Habitica character
        dashboard: t('habitica', 'Dashboard'),
        // TRANSLATORS: Navigation entry for the page with the sync status and recent activity
        sync: t('habitica', 'Sync'),
        // TRANSLATORS: Navigation entry for the app's settings
        settings: t('habitica', 'Settings'),
      },
    }
  },
})
</script>

<style scoped lang="scss">
.app-navigation-entry__settings {
  padding: calc(var(--default-grid-baseline) * 2);
}
</style>
