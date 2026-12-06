<template>
  <div id="habitica-content" class="settings-page">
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

    <NcSettingsSection
      v-if="account.connected && !editing"
      id="task-lists"
      :name="strings.listsTitle"
    >
      <NcNoteCard v-if="nextStep === 'lists'" type="info">
        <p>{{ strings.nextLists }}</p>
      </NcNoteCard>
      <NcNoteCard v-else-if="nextStep === 'review'" type="info">
        <p>
          {{ strings.nextReview }}
          <router-link :to="{ name: 'sync' }" class="link">{{ strings.openSync }}</router-link>
        </p>
      </NcNoteCard>
      <SyncedLists @changed="loadStatus" />
    </NcSettingsSection>

    <NcSettingsSection
      v-if="account.connected && !editing"
      id="preferences"
      :name="strings.preferencesTitle"
    >
      <SyncPreferences />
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
import { PLAIN } from '@/l10n'
import SyncedLists from '@/components/SyncedLists.vue'
import SyncPreferences from '@/components/SyncPreferences.vue'

export default {
  name: 'SettingsView',
  components: {
    SyncedLists,
    SyncPreferences,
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
      status: null,
      form: { userId: '', apiToken: '' },
      flash: {
        type: 'success', // 'success' | 'error' | 'warning' | 'info'
        message: '',
      },
      strings: {
        // Titles / headers
        accountTitle: t('habitica', 'Habitica account'),
        listsTitle: t('habitica', 'Task lists'),
        preferencesTitle: t('habitica', 'Preferences'),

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
        nextLists: t(
          'habitica',
          'Next, choose the task lists that sync with Habitica. Their tasks become Habitica To-Dos once you review the first sync.',
        ),
        nextReview: t(
          'habitica',
          'Next, review what the first sync will link and create. Nothing syncs before you start it.',
        ),
        openSync: t('habitica', 'Review the first sync'),
      },
    }
  },
  computed: {
    connectedAs() {
      return this.account.username
        ? t(
            'habitica',
            'Connected to Habitica as {username}.',
            { username: this.account.username },
            undefined,
            PLAIN,
          )
        : this.strings.connected
    },
    userIdLine() {
      return t(
        'habitica',
        'User ID: {userId}',
        { userId: this.account.user_id ?? '' },
        undefined,
        PLAIN,
      )
    },
    // The step a new user is on, once their account is connected
    nextStep() {
      if (!this.status) {
        return null
      }
      if (this.status.synced_lists === 0) {
        return 'lists'
      }
      return this.status.pending_lists > 0 ? 'review' : null
    },
    canSave() {
      return !this.saving && this.form.userId.trim() !== '' && this.form.apiToken.trim() !== ''
    },
  },
  created() {
    this.load()
    this.loadStatus()
  },
  methods: {
    async loadStatus() {
      try {
        const resp = await ocs.get('/status')
        this.status = resp.data
      } catch (e) {
        console.error('Failed to load sync status', e)
      }
    },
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
        this.loadStatus()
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
  },
}
</script>

<style scoped lang="scss">
.settings-page {
  box-sizing: border-box;
  width: 100%;
  max-width: 880px;
  margin-inline: auto;
  padding: 8px 24px 24px;
}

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

  .link {
    color: var(--color-main-text);
    text-decoration: underline;
  }
}
</style>
