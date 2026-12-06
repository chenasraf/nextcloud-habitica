<template>
  <div class="sync-preferences">
    <NcLoadingIcon v-if="loading" :size="32" />
    <template v-else>
      <NcCheckboxRadioSwitch
        type="switch"
        :model-value="preferences.dailies || reviewingDailies"
        :disabled="saving"
        @update:model-value="toggleDailies($event)"
      >
        {{ strings.dailies }}
      </NcCheckboxRadioSwitch>
      <p class="muted help">{{ strings.dailiesHelp }}</p>
      <DailiesReview
        v-if="reviewingDailies"
        @enabled="onDailiesEnabled"
        @dismiss="reviewingDailies = false"
      />
      <NcNoteCard v-if="dailiesMessage" type="success" class="help">
        <p>{{ dailiesMessage }}</p>
      </NcNoteCard>
      <div v-if="preferences.dailies" class="dailies-options">
        <NcCheckboxRadioSwitch
          type="switch"
          :model-value="preferences.move_missed"
          :disabled="saving"
          @update:model-value="save({ move_missed: $event })"
        >
          {{ strings.moveMissed }}
        </NcCheckboxRadioSwitch>
        <p class="muted help">{{ strings.moveMissedHelp }}</p>
        <NcCheckboxRadioSwitch
          type="switch"
          :model-value="preferences.note_missed"
          :disabled="saving"
          @update:model-value="save({ note_missed: $event })"
        >
          {{ strings.noteMissed }}
        </NcCheckboxRadioSwitch>
        <p class="muted help">{{ strings.noteMissedHelp }}</p>
      </div>

      <NcCheckboxRadioSwitch
        type="switch"
        :model-value="preferences.due_time_reminder"
        :disabled="saving"
        @update:model-value="save({ due_time_reminder: $event })"
      >
        {{ strings.dueTimeReminder }}
      </NcCheckboxRadioSwitch>
      <p class="muted help">{{ strings.dueTimeReminderHelp }}</p>

      <h3>{{ strings.difficultyTitle }}</h3>
      <p class="muted">{{ strings.difficultyHelp }}</p>

      <div class="maps">
        <table>
          <caption>
            {{
              strings.fromPriorityCaption
            }}
          </caption>
          <tr v-for="(difficulty, priority) in preferences.from_priority" :key="priority">
            <th scope="row">{{ priorityLabel(priority) }}</th>
            <td>
              <NcSelect
                :model-value="difficultyOption(difficulty)"
                :options="difficultyOptions"
                :clearable="false"
                :disabled="saving"
                :input-label="priorityLabel(priority)"
                label-outside
                @update:model-value="setFromPriority(priority, $event)"
              />
            </td>
          </tr>
        </table>

        <table>
          <caption>
            {{
              strings.toPriorityCaption
            }}
          </caption>
          <tr v-for="difficulty in difficulties" :key="difficulty">
            <th scope="row">{{ difficultyLabel(difficulty) }}</th>
            <td>
              <NcSelect
                :model-value="priorityOption(preferences.to_priority[difficulty] ?? 0)"
                :options="priorityOptions"
                :clearable="false"
                :disabled="saving"
                :input-label="difficultyLabel(difficulty)"
                label-outside
                @update:model-value="setToPriority(difficulty, $event)"
              />
            </td>
          </tr>
        </table>
      </div>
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
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { n, t } from '@nextcloud/l10n'

import { ocs } from '@/axios'
import DailiesReview from '@/components/DailiesReview.vue'

export type Difficulty = 'trivial' | 'easy' | 'medium' | 'hard'

export interface Preferences {
  /** Whether Habitica Dailies sync with repeating tasks */
  dailies: boolean
  /** Whether a repeating task moves on when Habitica counts its Daily as missed */
  move_missed: boolean
  /** Whether missed Dailies show in the activity feed */
  note_missed: boolean
  due_time_reminder: boolean
  /** Habitica difficulty for each Nextcloud priority, indexed 0 (none) to 9 */
  from_priority: Difficulty[]
  /** Nextcloud priority written back for each Habitica difficulty, 0 meaning none */
  to_priority: Record<Difficulty, number>
}

interface Option<T> {
  id: T
  label: string
}

const DIFFICULTIES: Difficulty[] = ['trivial', 'easy', 'medium', 'hard']

export default defineComponent({
  name: 'SyncPreferences',
  components: { DailiesReview, NcCheckboxRadioSwitch, NcLoadingIcon, NcNoteCard, NcSelect },
  data() {
    return {
      loading: true,
      saving: false,
      reviewingDailies: false,
      dailiesMessage: '',
      error: '',
      difficulties: DIFFICULTIES,
      preferences: {
        dailies: false,
        move_missed: true,
        note_missed: true,
        due_time_reminder: false,
        from_priority: [],
        to_priority: { trivial: 0, easy: 9, medium: 5, hard: 1 },
      } as Preferences,
      strings: {
        dailies: t('habitica', 'Sync Dailies with repeating tasks'),
        dailiesHelp: t(
          'habitica',
          'Your Habitica Dailies appear in your task lists as repeating tasks, placed the same way as To-Dos. You can review what will change before anything does.',
        ),
        dailiesOffErr: t('habitica', 'Could not stop syncing Dailies.'),
        moveMissed: t('habitica', 'Move missed Dailies to their next occurrence'),
        moveMissedHelp: t(
          'habitica',
          'When Habitica starts a new day and counts a Daily as missed, its repeating task moves on to the next time it is due. Turn this off to keep the missed occurrence open.',
        ),
        noteMissed: t('habitica', 'Show missed Dailies in recent activity'),
        noteMissedHelp: t(
          'habitica',
          'Add an entry to the recent activity on the Sync page for each Daily Habitica counts as missed.',
        ),
        dueTimeReminder: t('habitica', 'Remind me in Habitica at the due time'),
        dueTimeReminderHelp: t(
          'habitica',
          'Habitica shows only the day a To-Do is due. For tasks due at a time of day without reminders of their own, add a Habitica reminder at that time.',
        ),
        difficultyTitle: t('habitica', 'Priority and difficulty'),
        difficultyHelp: t(
          'habitica',
          "A task's priority sets how hard its To-Do is in Habitica, and harder To-Dos earn more experience and gold.",
        ),
        fromPriorityCaption: t('habitica', 'Task priority → Habitica difficulty'),
        toPriorityCaption: t('habitica', 'Habitica difficulty → task priority'),
        // TRANSLATORS: A task without a priority set
        noPriority: t('habitica', 'No priority'),
        // TRANSLATORS: Habitica's easiest difficulty level
        trivial: t('habitica', 'Trivial'),
        // TRANSLATORS: A Habitica difficulty level
        easy: t('habitica', 'Easy'),
        // TRANSLATORS: A Habitica difficulty level
        medium: t('habitica', 'Medium'),
        // TRANSLATORS: Habitica's hardest difficulty level
        hard: t('habitica', 'Hard'),
        loadErr: t('habitica', 'Could not load your preferences.'),
        saveErr: t('habitica', 'Could not save your preferences.'),
      },
    }
  },
  computed: {
    difficultyOptions(): Option<Difficulty>[] {
      return DIFFICULTIES.map((id) => ({ id, label: this.difficultyLabel(id) }))
    },
    priorityOptions(): Option<number>[] {
      return Array.from({ length: 10 }, (_, id) => ({ id, label: this.priorityLabel(id) }))
    },
  },
  created() {
    this.load()
  },
  methods: {
    difficultyLabel(difficulty: Difficulty): string {
      return this.strings[difficulty]
    },
    priorityLabel(priority: number): string {
      if (priority === 0) {
        return this.strings.noPriority
      }
      if (priority === 1) {
        return t('habitica', 'Priority {priority} (highest)', { priority })
      }
      if (priority === 9) {
        return t('habitica', 'Priority {priority} (lowest)', { priority })
      }
      return t('habitica', 'Priority {priority}', { priority })
    },
    difficultyOption(difficulty: Difficulty): Option<Difficulty> | undefined {
      return this.difficultyOptions.find((o) => o.id === difficulty)
    },
    priorityOption(priority: number): Option<number> | undefined {
      return this.priorityOptions.find((o) => o.id === priority)
    },
    setFromPriority(priority: number, option: Option<Difficulty> | null) {
      if (!option) {
        return
      }
      const fromPriority = [...this.preferences.from_priority]
      fromPriority[priority] = option.id
      this.save({ from_priority: fromPriority })
    },
    setToPriority(difficulty: Difficulty, option: Option<number> | null) {
      if (!option) {
        return
      }
      this.save({ to_priority: { ...this.preferences.to_priority, [difficulty]: option.id } })
    },
    async toggleDailies(on: boolean) {
      this.dailiesMessage = ''
      if (on) {
        this.reviewingDailies = true
        return
      }
      if (this.reviewingDailies) {
        this.reviewingDailies = false
        return
      }
      try {
        this.saving = true
        this.error = ''
        await ocs.delete('/dailies')
        this.preferences = { ...this.preferences, dailies: false }
      } catch (e) {
        console.error('Failed to turn off Dailies sync', e)
        this.error = this.strings.dailiesOffErr
      } finally {
        this.saving = false
      }
    },
    onDailiesEnabled(data: { result: { linked: number; created_in_nextcloud: number } }) {
      this.reviewingDailies = false
      this.preferences = { ...this.preferences, dailies: true }
      this.dailiesMessage = n(
        'habitica',
        'Dailies now sync. %n repeating task was added or linked.',
        'Dailies now sync. %n repeating tasks were added or linked.',
        data.result.linked + data.result.created_in_nextcloud,
      )
    },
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
  max-width: 600px;
}

.help {
  margin-inline-start: 44px;
  margin-bottom: 16px;
}

.dailies-options {
  margin-inline-start: 44px;
}

h3 {
  margin-top: 24px;
}

.maps {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 32px;
  margin-top: 12px;

  caption {
    text-align: start;
    font-weight: bold;
    padding-bottom: 8px;
  }

  th {
    text-align: start;
    font-weight: normal;
    padding-inline-end: 12px;
    white-space: nowrap;
  }

  td {
    min-width: 200px;
    padding: 2px 0;
  }
}
</style>
