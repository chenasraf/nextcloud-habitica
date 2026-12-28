import { createMemoryHistory, createRouter } from 'vue-router'

/**
 * Test utilities and mock factories for Nextcloud dependencies.
 *
 * Usage in test files:
 *
 *   import { vi } from 'vitest'
 *   import { nextcloudL10nMock, createIconMock } from '@/test-utils'
 *
 *   vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
 *   vi.mock('@icons/Check.vue', () => createIconMock('CheckIcon'))
 */

/**
 * Mock implementation for @nextcloud/l10n.
 *
 * - `t()` returns the text as-is, with variable substitution for {key} patterns
 * - `n()` returns singular or plural based on count, with `%n` and {key} substitution
 * - Locale helpers return fixed English values, so components that format
 *   dates (e.g. NcDateTimePicker) render deterministically
 *
 * @example
 * vi.mock('@nextcloud/l10n', () => nextcloudL10nMock)
 */
function escapeHtml(text: string): string {
  return text
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;')
}

export const nextcloudL10nMock = {
  // Like the real t(), inserted values are HTML-escaped unless options.escape is false.
  t: (
    _app: string,
    text: string,
    vars?: Record<string, unknown> | number,
    options?: { escape?: boolean },
  ) => {
    if (vars && typeof vars === 'object') {
      return Object.entries(vars).reduce(
        (acc, [key, value]) =>
          acc.replace(
            `{${key}}`,
            options?.escape === false ? String(value) : escapeHtml(String(value)),
          ),
        text,
      )
    }
    return text
  },
  n: (
    _app: string,
    singular: string,
    plural: string,
    count: number,
    vars?: Record<string, unknown>,
  ) => {
    const text = (count === 1 ? singular : plural).replace('%n', String(count))
    return Object.entries(vars ?? {}).reduce(
      (acc, [key, value]) => acc.replace(`{${key}}`, String(value)),
      text,
    )
  },
  getFirstDay: () => 1, // Monday
  getDayNamesShort: () => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
  getDayNames: () => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
  getDayNamesMin: () => ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
  getCanonicalLocale: () => 'en',
  formatRelativeTime: () => 'a moment ago',
  getLanguage: () => 'en',
  isRTL: () => false,
}

/**
 * Create a mock for an icon component from vue-material-design-icons.
 *
 * @param name - Component name (e.g., 'CheckIcon')
 * @param className - Optional CSS class (defaults to 'mock-{kebab-case-name}')
 * @returns Mock factory object for vi.mock()
 *
 * @example
 * vi.mock('@icons/Check.vue', () => createIconMock('CheckIcon'))
 * // Creates: <span class="mock-check-icon" />
 *
 * vi.mock('@icons/Alert.vue', () => createIconMock('AlertIcon', 'my-alert'))
 * // Creates: <span class="my-alert" />
 */
export function createIconMock(name: string, className?: string) {
  const cssClass = className ?? `mock-${name.replace(/([a-z])([A-Z])/g, '$1-$2').toLowerCase()}`
  return {
    default: {
      name,
      template: `<span class="${cssClass}" data-icon="${name}" />`,
      props: ['size'],
    },
  }
}

/**
 * A router with the app's named pages, for mounting components that link to them.
 *
 * @example
 * mount(SyncView, { global: { plugins: [testRouter()] } })
 */
export function testRouter() {
  const page = { template: '<div />' }
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'dashboard', component: page },
      { path: '/sync', name: 'sync', component: page },
      { path: '/settings', name: 'settings', component: page },
    ],
  })
}
