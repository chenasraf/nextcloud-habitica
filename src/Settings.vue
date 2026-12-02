<template>
  <div id="habitica-content">
    <NcSettingsSection :name="strings.accountTitle">
      <NcLoadingIcon v-if="loading" :size="32" />

      <div v-else-if="account.connected && !editing" class="account">
        <p>
          {{ connectedAs }}
        </p>
        <p class="muted mt-8">{{ userIdLine }}</p>
        <div class="row gap-8 mt-16">
          <NcButton variant="secondary" @click="startEditing">{{ strings.change }}</NcButton>
          <NcButton variant="error" :disabled="saving" @click="disconnect">
            {{ strings.disconnect }}
          </NcButton>
        </div>
      </div>

      <form v-else @submit.prevent="save">
        <p v-html="strings.infoIntro"></p>
        <ol class="ol">
          <li v-for="li in strings.gettingStartedList" :key="li" v-html="li"></li>
        </ol>

        <div class="fields mt-12">
          <NcTextField
            v-model="form.userId"
            :label="strings.userIdLabel"
            :placeholder="strings.userIdPlaceholder"
            autocomplete="off"
          />
          <NcPasswordField
            v-model="form.apiToken"
            class="mt-12"
            :label="strings.apiTokenLabel"
            :placeholder="strings.apiTokenPlaceholder"
            autocomplete="off"
          />
          <p class="mt-12 muted">{{ strings.privacyNote }}</p>
        </div>

        <div class="row gap-8 align-center mt-16">
          <NcButton type="submit" variant="primary" :disabled="!canSave">
            {{ saving ? strings.checking : strings.connect }}
          </NcButton>
          <NcButton v-if="account.connected" variant="tertiary" @click="editing = false">
            {{ strings.cancel }}
          </NcButton>
        </div>
      </form>

      <NcNoteCard v-if="flash.message" :type="flash.type" class="mt-12">
        <p>{{ flash.message }}</p>
      </NcNoteCard>
    </NcSettingsSection>

    <NcSettingsSection v-if="account.connected && !editing" :name="strings.listsTitle">
      <SyncedLists />
    </NcSettingsSection>

    <NcSettingsSection v-if="account.connected" :name="strings.syncTitle">
      <p>{{ strings.syncIntro }}</p>

      <div class="mt-16">
        <label class="sync-direction-label">{{ strings.syncDirectionLabel }}</label>
        <div class="radio-group mt-8">
          <label class="radio-option">
            <input type="radio" v-model="sync.direction" value="both" />
            <span>{{ strings.syncDirectionBoth }}</span>
          </label>
          <label class="radio-option">
            <input type="radio" v-model="sync.direction" value="caldav-to-habitica" />
            <span>{{ strings.syncDirectionCalDAVToHabitica }}</span>
          </label>
          <label class="radio-option">
            <input type="radio" v-model="sync.direction" value="habitica-to-caldav" />
            <span>{{ strings.syncDirectionHabiticaToCalDAV }}</span>
          </label>
        </div>
      </div>

      <div class="row gap-16 align-center mt-16">
        <NcButton :disabled="sync.syncing" @click="triggerSync">
          {{ strings.syncButton }}
        </NcButton>
        <span>
          <span v-if="sync.syncing">{{ strings.syncing }}</span>
        </span>
      </div>

      <NcNoteCard v-if="sync.flash.message" :type="sync.flash.type" class="mt-12">
        <p>{{ sync.flash.message }}</p>
      </NcNoteCard>

      <div v-if="sync.results" class="mt-12">
        <h3>{{ strings.syncResultsTitle }}</h3>

        <!-- CalDAV to Habitica results -->
        <div v-if="sync.results.caldav_to_habitica" class="sync-direction-results">
          <h4>{{ strings.syncCalDAVToHabiticaResults }}</h4>
          <ul class="sync-results">
            <li>{{ strings.syncCreated }}: {{ sync.results.caldav_to_habitica.created }}</li>
            <li>{{ strings.syncFailed }}: {{ sync.results.caldav_to_habitica.failed }}</li>
            <li>{{ strings.syncSkipped }}: {{ sync.results.caldav_to_habitica.skipped }}</li>
          </ul>
        </div>

        <!-- Habitica to CalDAV results -->
        <div v-if="sync.results.habitica_to_caldav" class="sync-direction-results">
          <h4>{{ strings.syncHabiticaToCalDAVResults }}</h4>
          <ul class="sync-results">
            <li>{{ strings.syncCreated }}: {{ sync.results.habitica_to_caldav.created }}</li>
            <li>{{ strings.syncUpdated }}: {{ sync.results.habitica_to_caldav.updated }}</li>
            <li>{{ strings.syncFailed }}: {{ sync.results.habitica_to_caldav.failed }}</li>
            <li>{{ strings.syncSkipped }}: {{ sync.results.habitica_to_caldav.skipped }}</li>
          </ul>
        </div>
      </div>
    </NcSettingsSection>
  </div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { ocs } from '@/axios'
import { t } from '@nextcloud/l10n'
import SyncedLists from '@/components/SyncedLists.vue'

export default {
  name: 'HabiticaSettings',
  components: {
    SyncedLists,
    NcButton,
    NcLoadingIcon,
    NcNoteCard,
    NcPasswordField,
    NcSettingsSection,
    NcTextField,
  },
  data() {
    return {
      loading: true,
      saving: false,
      editing: false,
      account: { connected: false, user_id: null, username: null },
      form: { userId: '', apiToken: '' },
      flash: {
        type: 'success', // 'success' | 'error' | 'warning' | 'info'
        message: '',
      },
      sync: {
        syncing: false,
        direction: 'both',
        results: null,
        flash: {
          type: 'info',
          message: '',
        },
      },
      strings: {
        // Titles / headers
        accountTitle: t('habitica', 'Habitica account'),
        listsTitle: t('habitica', 'Task lists'),

        infoIntro: t(
          'habitica',
          'Connect your Habitica account to enable syncing. You will need your {bStart}User ID{bEnd} and {bStart}API Token{bEnd}.',
          { bStart: '<b>', bEnd: '</b>' },
          undefined,
          { escape: false },
        ),
        gettingStartedList: [
          t(
            'habitica',
            'Open {aStart}Habitica → Settings → Site Data{aEnd} to find your credentials.',
            {
              aStart:
                '<a style="text-decoration:underline;" href="https://habitica.com/user/settings/siteData" target="_blank" rel="noopener noreferrer">',
              aEnd: '</a>',
            },
            undefined,
            { escape: false },
          ),
          t('habitica', 'Paste them below and click Connect.'),
        ],

        userIdLabel: t('habitica', 'User ID'),
        userIdPlaceholder: t('habitica', 'Paste your Habitica User ID'),
        apiTokenLabel: t('habitica', 'API Token'),
        apiTokenPlaceholder: t('habitica', 'Paste your Habitica API Token'),
        privacyNote: t(
          'habitica',
          'Your API Token is stored encrypted and only used to talk to Habitica for you. You can reset it at any time in Habitica, which disconnects this app.',
        ),

        // TRANSLATORS: Verb, button that links a Habitica account using the entered credentials
        connect: t('habitica', 'Connect'),
        checking: t('habitica', 'Checking …'),
        cancel: t('habitica', 'Cancel'),
        change: t('habitica', 'Change credentials'),
        // TRANSLATORS: Verb, button that unlinks the Habitica account
        disconnect: t('habitica', 'Disconnect'),
        connected: t('habitica', 'Connected to Habitica.'),

        connectedOk: t('habitica', 'Your Habitica account is connected.'),
        disconnectedOk: t('habitica', 'Your Habitica account was disconnected.'),
        saveErr: t('habitica', 'Could not connect your Habitica account.'),
        disconnectErr: t('habitica', 'Could not disconnect your Habitica account.'),
        loadErr: t('habitica', 'Could not load your Habitica account.'),

        // Sync
        syncTitle: t('habitica', 'Sync Tasks'),
        syncIntro: t('habitica', 'Sync tasks between CalDAV and Habitica.'),
        syncDirectionLabel: t('habitica', 'Sync Direction'),
        syncDirectionBoth: t('habitica', 'Both directions (CalDAV ↔ Habitica)'),
        syncDirectionCalDAVToHabitica: t('habitica', 'CalDAV → Habitica only'),
        syncDirectionHabiticaToCalDAV: t('habitica', 'Habitica → CalDAV only'),
        syncButton: t('habitica', 'Sync Now'),
        syncing: t('habitica', 'Syncing…'),
        syncSuccessOk: t('habitica', 'Sync completed successfully.'),
        syncSuccessErr: t('habitica', 'Sync failed. Please try again.'),
        syncResultsTitle: t('habitica', 'Sync Results'),
        syncCalDAVToHabiticaResults: t('habitica', 'CalDAV → Habitica'),
        syncHabiticaToCalDAVResults: t('habitica', 'Habitica → CalDAV'),
        syncCreated: t('habitica', 'Created'),
        syncUpdated: t('habitica', 'Updated'),
        syncFailed: t('habitica', 'Failed'),
        syncSkipped: t('habitica', 'Skipped'),
      },
    }
  },
  computed: {
    connectedAs() {
      return this.account.username
        ? t('habitica', 'Connected to Habitica as {username}.', { username: this.account.username })
        : this.strings.connected
    },
    userIdLine() {
      return t('habitica', 'User ID: {userId}', { userId: this.account.user_id ?? '' })
    },
    canSave() {
      return !this.saving && this.form.userId.trim() !== '' && this.form.apiToken.trim() !== ''
    },
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      try {
        this.loading = true
        const resp = await ocs.get('/account')
        this.account = resp.data
      } catch (e) {
        console.error('Failed to load Habitica account', e)
        this.flash = { type: 'error', message: this.strings.loadErr }
      } finally {
        this.loading = false
      }
    },
    startEditing() {
      this.form = { userId: this.account.user_id ?? '', apiToken: '' }
      this.flash = { type: 'info', message: '' }
      this.editing = true
    },
    async save() {
      if (!this.canSave) {
        return
      }
      try {
        this.saving = true
        const resp = await ocs.put('/account', {
          user_id: this.form.userId.trim(),
          api_token: this.form.apiToken.trim(),
        })
        this.account = resp.data
        this.form.apiToken = ''
        this.editing = false
        this.flash = { type: 'success', message: this.strings.connectedOk }
      } catch (e) {
        console.error('Failed to connect Habitica account', e)
        this.flash = {
          type: 'error',
          message: e?.response?.data?.ocs?.meta?.message || this.strings.saveErr,
        }
      } finally {
        this.saving = false
      }
    },
    async disconnect() {
      try {
        this.saving = true
        const resp = await ocs.delete('/account')
        this.account = resp.data
        this.form = { userId: '', apiToken: '' }
        this.flash = { type: 'success', message: this.strings.disconnectedOk }
      } catch (e) {
        console.error('Failed to disconnect Habitica account', e)
        this.flash = { type: 'error', message: this.strings.disconnectErr }
      } finally {
        this.saving = false
      }
    },
    async triggerSync() {
      try {
        this.sync.syncing = true
        this.sync.results = null
        this.sync.flash = { type: 'info', message: '' }

        const resp = await ocs.post('/sync', {
          data: {
            direction: this.sync.direction,
          },
        })
        const data = resp.data

        if (data.success) {
          // Store results from both directions
          this.sync.results = {
            direction: data.direction,
            caldav_to_habitica: data.caldav_to_habitica || null,
            habitica_to_caldav: data.habitica_to_caldav || null,
          }
          this.sync.flash = { type: 'success', message: this.strings.syncSuccessOk }
        } else {
          this.sync.flash = { type: 'error', message: data.error || this.strings.syncSuccessErr }
        }

        console.log('Sync response:', data)
      } catch (e) {
        console.error('Failed to trigger sync', e)
        this.sync.flash = { type: 'error', message: this.strings.syncSuccessErr }
      } finally {
        this.sync.syncing = false
      }
    },
  },
}
</script>

<style scoped lang="scss">
#habitica-content {
  h2:first-child {
    margin-top: 0;
  }

  .mt-8 {
    margin-top: 8px;
  }

  .mt-12 {
    margin-top: 12px;
  }

  .mt-16 {
    margin-top: 16px;
  }

  .row {
    display: flex;

    &.align-start {
      align-items: flex-start;
    }

    &.align-center {
      align-items: center;
    }

    &.gap-8 {
      gap: 8px;
    }

    &.gap-16 {
      gap: 16px;
    }
  }

  .muted {
    color: var(--color-text-maxcontrast);
    opacity: 0.7;
  }

  .ol {
    padding-left: 2.5em;
  }

  .fields {
    max-width: 420px;
  }

  .sync-direction-label {
    display: block;
    font-weight: bold;
    margin-bottom: 8px;
  }

  .radio-group {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .radio-option {
    display: flex;
    align-items: center;
    gap: 8px;
    cursor: pointer;

    input[type='radio'] {
      cursor: pointer;
    }

    span {
      cursor: pointer;
    }
  }

  .sync-direction-results {
    margin-top: 16px;

    h4 {
      margin: 0 0 8px 0;
      font-weight: 600;
      color: var(--color-text-light);
    }
  }

  .sync-results {
    list-style: none;
    padding-left: 0;

    li {
      padding: 4px 0;
    }
  }
}
</style>
