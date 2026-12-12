import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'

// The page's unit tests (tests/js), apart from the Nextcloud build config.
export default defineConfig({
	plugins: [vue()],
	test: {
		environment: 'happy-dom',
		include: ['tests/js/**/*.test.js'],
	},
})
