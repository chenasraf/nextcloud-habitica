<template>
  <div class="synced-lists">
    <p>{{ strings.intro }}</p>

    <NcLoadingIcon v-if="loading" :size="32" class="mt-12" />

    <template v-else>
      <p v-if="lists.length === 0" class="muted mt-12">{{ strings.noLists }}</p>

      <ul v-else class="lists mt-12">
        <li v-for="list in lists" :key="list.id" class="list-row">
          <span
            class="color-dot"
            :style="{ backgroundColor: list.color || 'var(--color-primary-element)' }"
          ></span>
          <NcCheckboxRadioSwitch
            :model-value="list.synced"
            :disabled="saving"
            @update:model-value="toggle(list, $event)"
          >
            {{ list.name }}
            <span v-if="list.shared" class="muted">{{ strings.shared }}</span>
          </NcCheckboxRadioSwitch>
          <NcCheckboxRadioSwitch
            v-if="list.synced"
            type="radio"
            name="habitica-default-list"
            :value="String(list.id)"
            :model-value="defaultId"
            :disabled="saving"
            class="default-choice"
            @update:model-value="setDefault(list.id)"
          >
            {{ strings.default }}
          </NcCheckboxRadioSwitch>
        </li>
      </ul>

      <p v-if="hasSynced" class="muted mt-8">{{ strings.defaultHelp }}</p>

      <NcButton
        v-if="!hasHabiticaList"
        variant="secondary"
        class="mt-12"
        :disabled="saving"
        @click="createList"
      >
        {{ strings.create }}
      </NcButton>
    </template>

    <NcNoteCard v-if="error" type="error" class="mt-12">
      <p>{{ error }}</p>
    </NcNoteCard>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { t } from '@nextcloud/l10n'

import { ocs } from '@/axios'

export interface TaskList {
  id: number
  name: string
  color: string | null
  shared: boolean
  synced: boolean
  default: boolean
}

function errorMessage(e: unknown, fallback: string): string {
  const message = (e as { response?: { data?: { ocs?: { meta?: { message?: unknown } } } } })
    ?.response?.data?.ocs?.meta?.message
  return typeof message === 'string' && message !== '' ? message : fallback
}

export default defineComponent({
  name: 'SyncedLists',
  components: { NcButton, NcCheckboxRadioSwitch, NcLoadingIcon, NcNoteCard },
  data() {
    return {
      lists: [] as TaskList[],
      loading: true,
      saving: false,
      error: '',
      strings: {
        intro: t(
          'habitica',
          'Choose the task lists that sync with Habitica. Each one gets a matching tag in Habitica.',
        ),
        noLists: t('habitica', 'You have no task lists yet. Create one below to get started.'),
        // TRANSLATORS: Shown next to a task list that another account shared with you
        shared: t('habitica', '(shared with you)'),
        // TRANSLATORS: Radio button marking the task list that receives new To-Dos created in Habitica
        default: t('habitica', 'Default'),
        defaultHelp: t(
          'habitica',
          'To-Dos you create in Habitica without a list tag are added to the default list.',
        ),
        create: t('habitica', 'Create a Habitica task list'),
        loadErr: t('habitica', 'Could not load your task lists.'),
        saveErr: t('habitica', 'Could not update which task lists sync.'),
      },
    }
  },
  computed: {
    hasSynced(): boolean {
      return this.lists.some((list) => list.synced)
    },
    defaultId(): string {
      const list = this.lists.find((l) => l.default)
      return list ? String(list.id) : ''
    },
    hasHabiticaList(): boolean {
      const name = t('habitica', 'Habitica')
      return this.lists.some((list) => list.name === name)
    },
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      try {
        this.loading = true
        const resp = await ocs.get('/lists')
        this.lists = resp.data.lists
      } catch (e) {
        console.error('Failed to load task lists', e)
        this.error = this.strings.loadErr
      } finally {
        this.loading = false
      }
    },
    async save(ids: number[], defaultId: number | null) {
      try {
        this.saving = true
        this.error = ''
        const resp = await ocs.put('/lists', { lists: ids, default: defaultId })
        this.lists = resp.data.lists
      } catch (e) {
        console.error('Failed to update synced lists', e)
        this.error = errorMessage(e, this.strings.saveErr)
      } finally {
        this.saving = false
      }
    },
    toggle(list: TaskList, synced: boolean) {
      const ids = this.lists.filter((l) => (l.id === list.id ? synced : l.synced)).map((l) => l.id)
      const current = this.lists.find((l) => l.default)
      this.save(ids, current ? current.id : null)
    },
    setDefault(id: number) {
      const ids = this.lists.filter((l) => l.synced).map((l) => l.id)
      this.save(ids, id)
    },
    async createList() {
      try {
        this.saving = true
        this.error = ''
        const resp = await ocs.post('/lists', { name: t('habitica', 'Habitica') })
        this.lists = resp.data.lists
      } catch (e) {
        console.error('Failed to create task list', e)
        this.error = errorMessage(e, this.strings.saveErr)
      } finally {
        this.saving = false
      }
    },
  },
})
</script>

<style scoped lang="scss">
.lists {
  list-style: none;
  padding: 0;
  max-width: 520px;
}

.list-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.color-dot {
  flex: none;
  width: 12px;
  height: 12px;
  border-radius: 50%;
}

.default-choice {
  margin-inline-start: auto;
}

.muted {
  color: var(--color-text-maxcontrast);
}

.mt-8 {
  margin-top: 8px;
}

.mt-12 {
  margin-top: 12px;
}
</style>
