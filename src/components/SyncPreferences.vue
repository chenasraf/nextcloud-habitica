<template>
  <div class="sync-preferences">
    <NcLoadingIcon v-if="loading" :size="32" />
    <template v-else>
      <NcCheckboxRadioSwitch
        type="switch"
        :model-value="preferences.due_time_reminder"
        :disabled="saving"
        @update:model-value="save({ due_time_reminder: $event })"
      >
        {{ strings.dueTimeReminder }}
      </NcCheckboxRadioSwitch>
      <p class="muted">{{ strings.dueTimeReminderHelp }}</p>
    </template>

    <NcNoteCard v-if="error" type="error">
      <p>{{ error }}</p>
    </NcNoteCard>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { t } from '@nextcloud/l10n'

import { ocs } from '@/axios'

export interface Preferences {
  due_time_reminder: boolean
}

export default defineComponent({
  name: 'SyncPreferences',
  components: { NcCheckboxRadioSwitch, NcLoadingIcon, NcNoteCard },
  data() {
    return {
      loading: true,
      saving: false,
      error: '',
      preferences: { due_time_reminder: false } as Preferences,
      strings: {
        dueTimeReminder: t('habitica', 'Remind me in Habitica at the due time'),
        dueTimeReminderHelp: t(
          'habitica',
          'Habitica shows only the day a To-Do is due. For tasks due at a time of day without reminders of their own, add a Habitica reminder at that time.',
        ),
        loadErr: t('habitica', 'Could not load your preferences.'),
        saveErr: t('habitica', 'Could not save your preferences.'),
      },
    }
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      try {
        const resp = await ocs.get('/preferences')
        this.preferences = resp.data
      } catch (e) {
        console.error('Failed to load preferences', e)
        this.error = this.strings.loadErr
      } finally {
        this.loading = false
      }
    },
    async save(changes: Partial<Preferences>) {
      try {
        this.saving = true
        this.error = ''
        const resp = await ocs.put('/preferences', changes)
        this.preferences = resp.data
      } catch (e) {
        console.error('Failed to save preferences', e)
        this.error = this.strings.saveErr
      } finally {
        this.saving = false
      }
    },
  },
})
</script>

<style scoped lang="scss">
.muted {
  color: var(--color-text-maxcontrast);
  margin-inline-start: 44px;
  max-width: 600px;
}
</style>
