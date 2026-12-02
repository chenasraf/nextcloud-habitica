import vue from '@vitejs/plugin-vue'
import path from 'path'
import { defineConfig } from 'vitest/config'

export default defineConfig({
  plugins: [vue()],
  resolve: {
    alias: {
      '@': path.resolve(__dirname, 'src'),
      '@icons': path.resolve(__dirname, 'node_modules/vue-material-design-icons'),
    },
  },
  test: {
    globals: true,
    environment: 'happy-dom',
    include: ['src/**/*.{test,spec}.{js,ts}'],
    // @nextcloud/vue components import their own stylesheets, which Node can't load unprocessed
    server: { deps: { inline: [/@nextcloud\/vue/] } },
  },
})
