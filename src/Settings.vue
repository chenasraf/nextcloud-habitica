<template>
  <div id="habitica-content" class="section">
    <h2>{{ strings.title }}</h2>

    <!-- Info / quick start -->
    <!-- <NcAppSettingsSection :name="strings.infoTitle">
</NcAppSettingsSection> -->

    <!-- Credentials -->
    <NcAppSettingsSection :name="strings.credentialsTitle">
      <p v-html="strings.infoIntro"></p>

      <ol class="ol">
        <li v-for="li in strings.gettingStartedList" :key="li" v-html="li"></li>
      </ol>

      <NcNoteCard type="info" class="mt-12">
        <p v-html="strings.helpNote"></p>
      </NcNoteCard>
      <form @submit.prevent="save">
        <div class="row align-start gap-16">
          <div style="max-width: 420px; width: 100%">
            <NcTextField
              v-model="userId"
              :label="strings.userIdLabel"
              :placeholder="strings.userIdPlaceholder"
              autocomplete="off"
            />
            <div class="mt-12"></div>
            <NcTextField
              v-model="apiKey"
              :label="strings.apiKeyLabel"
              :placeholder="strings.apiKeyPlaceholder"
              autocomplete="off"
              type="password"
            />
            <p class="mt-12 muted" v-html="strings.privacyNote"></p>
          </div>
        </div>

        <div class="row gap-16 align-center mt-16">
          <NcButton native-type="submit" :disabled="loading" @click="save">{{
            strings.save
          }}</NcButton>
          <span>
            <span v-if="loading">{{ strings.loading }}</span>
          </span>
        </div>
      </form>

      <NcNoteCard v-if="flash.message" :type="flash.type" class="mt-12">
        <p>{{ flash.message }}</p>
      </NcNoteCard>
    </NcAppSettingsSection>
  </div>
</template>

<script>
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { ocs } from '@/axios'
import { t } from '@nextcloud/l10n'

export default {
  name: 'HabiticaSettings',
  components: {
    NcAppSettingsSection,
    NcButton,
    NcDateTime,
    NcNoteCard,
    NcTextField,
  },
  data() {
    return {
      loading: false,
      userId: '',
      apiKey: '',
      flash: {
        type: 'success', // 'success' | 'error' | 'warning' | 'info'
        message: '',
      },
      strings: {
        // Titles / headers
        title: t('habitica', 'Habitica Integration'),
        infoTitle: t('habitica', 'Information'),
        credentialsTitle: t('habitica', 'Credentials'),

        // Info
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
          t('habitica', 'Paste your values below and click Save.'),
        ],
        helpNote: t(
          'habitica',
          'Your credentials are stored securely and used only to communicate with Habitica on your behalf.',
        ),

        // Fields
        userIdLabel: t('habitica', 'User ID'),
        userIdPlaceholder: t('habitica', 'Paste your Habitica User ID'),
        apiKeyLabel: t('habitica', 'API Token'),
        apiKeyPlaceholder: t('habitica', 'Paste your Habitica API Token'),

        // Footer / save
        save: t('habitica', 'Save'),
        loading: t('habitica', 'Saving…'),

        // Notes
        privacyNote: t(
          'habitica',
          'We will only use these values to make API calls to Habitica. You can revoke the token at any time from Habitica.',
        ),

        // Flash
        savedOk: t('habitica', 'Settings saved successfully.'),
        savedErr: t('habitica', 'Failed to save settings. Please try again.'),
        loadErr: t('habitica', 'Failed to load your current settings.'),
      },
    }
  },
  created() {
    this.load()
  },
  methods: {
    async load() {
      // GET /settings  -> expects OCS envelope with { user_id, api_key }
      try {
        this.loading = true
        const resp = await ocs.get('/settings')
        const data = resp.data
        this.userId = data.user_id ?? ''
        this.apiKey = data.api_key ?? ''
        this.flash = { type: 'info', message: '' }
      } catch (e) {
        console.error('Failed to load settings', e)
        this.flash = { type: 'error', message: this.strings.loadErr }
      } finally {
        this.loading = false
      }
    },
    async save() {
      // POST /settings with { data: { user_id, api_key } } (OCS style)
      try {
        this.loading = true
        const payload = {
          user_id: this.userId.trim() || null,
          api_key: this.apiKey.trim() || null,
        }
        const resp = await ocs.post('/settings', { data: payload })
        const data = resp.data
        this.flash = { type: 'success', message: this.strings.savedOk }
      } catch (e) {
        console.error('Failed to save settings', e)
        this.flash = { type: 'error', message: this.strings.savedErr }
      } finally {
        this.loading = false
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
}
</style>
