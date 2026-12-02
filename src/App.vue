<template>
  <NcContent app-name="habitica">
    <NcAppContent>
      <router-view />
    </NcAppContent>
  </NcContent>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcContent from '@nextcloud/vue/components/NcContent'

export default defineComponent({
  name: 'HabiticaApp',
  components: { NcAppContent, NcContent },
})
</script>
