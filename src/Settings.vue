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

    <!-- Sync -->
    <NcAppSettingsSection :name="strings.syncTitle">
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
    </NcAppSettingsSection>

    <!-- Webhook Debugging -->
    <NcAppSettingsSection :name="strings.webhookDebugTitle">
      <p>{{ strings.webhookDebugIntro }}</p>

      <form @submit.prevent="sendWebhook">
        <div class="row align-start gap-16">
          <div style="max-width: 600px; width: 100%">
            <NcTextField
              v-model="webhook.clientId"
              :label="strings.webhookClientIdLabel"
              :placeholder="strings.webhookClientIdPlaceholder"
              autocomplete="off"
            />
            <div class="mt-12"></div>
            <NcTextField
              v-model="webhook.webhookId"
              :label="strings.webhookIdLabel"
              :placeholder="strings.webhookIdPlaceholder"
              autocomplete="off"
            />
            <div class="mt-12"></div>
            <label class="textarea-label">{{ strings.webhookPayloadLabel }}</label>
            <NcTextArea
              v-model="webhook.payload"
              :placeholder="strings.webhookPayloadPlaceholder"
              class="mt-8"
            />
            <p class="mt-8 muted">{{ strings.webhookPayloadNote }}</p>
          </div>
        </div>

        <div class="row gap-16 align-center mt-16">
          <NcButton native-type="submit" :disabled="webhook.sending" @click="sendWebhook">{{
            strings.webhookSend
          }}</NcButton>
          <span>
            <span v-if="webhook.sending">{{ strings.webhookSending }}</span>
          </span>
        </div>
      </form>

      <NcNoteCard v-if="webhook.flash.message" :type="webhook.flash.type" class="mt-12">
        <p>{{ webhook.flash.message }}</p>
      </NcNoteCard>
    </NcAppSettingsSection>
  </div>
</template>

<script>
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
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
    NcTextArea,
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
      webhook: {
        clientId: 'test-client-id',
        webhookId: 'test-webhook-id',
        payload:
          '{\n  "type": "scored",\n  "task": {\n    "id": "abc123",\n    "text": "Test Task"\n  }\n}',
        sending: false,
        flash: {
          type: 'info',
          message: '',
        },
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

        // Webhook Debugging
        webhookDebugTitle: t('habitica', 'Webhook Debugging'),
        webhookDebugIntro: t('habitica', 'Test the webhook endpoint by sending custom payloads.'),
        webhookClientIdLabel: t('habitica', 'X-Client-ID Header'),
        webhookClientIdPlaceholder: t('habitica', 'test-client-id'),
        webhookIdLabel: t('habitica', 'X-Webhook-ID Header'),
        webhookIdPlaceholder: t('habitica', 'test-webhook-id'),
        webhookPayloadLabel: t('habitica', 'JSON Payload'),
        webhookPayloadPlaceholder: t('habitica', 'Paste your JSON payload here...'),
        webhookPayloadNote: t(
          'habitica',
          'Enter a valid JSON object to send as the webhook payload.',
        ),
        webhookSend: t('habitica', 'Send Webhook'),
        webhookSending: t('habitica', 'Sending…'),
        webhookSentOk: t('habitica', 'Webhook sent successfully. Check logs for details.'),
        webhookSentErr: t('habitica', 'Failed to send webhook. Check console for details.'),
        webhookInvalidJson: t('habitica', 'Invalid JSON payload. Please check your syntax.'),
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
    async sendWebhook() {
      // Parse and validate JSON payload
      let parsedPayload
      try {
        parsedPayload = JSON.parse(this.webhook.payload)
      } catch (e) {
        this.webhook.flash = { type: 'error', message: this.strings.webhookInvalidJson }
        return
      }

      // Send webhook to our public endpoint
      try {
        this.webhook.sending = true
        const resp = await ocs.post(
          '/webhook',
          { data: parsedPayload },
          {
            headers: {
              'x-client-id': this.webhook.clientId,
              'x-webhook-id': this.webhook.webhookId,
              'Content-Type': 'application/json',
            },
          },
        )
        console.log('Webhook response:', resp.data)
        this.webhook.flash = { type: 'success', message: this.strings.webhookSentOk }
      } catch (e) {
        console.error('Failed to send webhook', e)
        this.webhook.flash = { type: 'error', message: this.strings.webhookSentErr }
      } finally {
        this.webhook.sending = false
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

  .textarea-label {
    display: block;
    font-weight: bold;
    margin-bottom: 4px;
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
