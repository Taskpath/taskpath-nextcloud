import { vi } from 'vitest'

// The page talks to the app's API and Nextcloud's libraries; tests stand in for both.
export const api = {
	rules: vi.fn(),
	setup: vi.fn(),
	suggestArchive: vi.fn(),
	startConnect: vi.fn(),
	changeRule: vi.fn(),
	resetRule: vi.fn(),
	learnRules: vi.fn(),
	spreadsheets: vi.fn(),
	pickSpreadsheet: vi.fn(),
}

// English as written, with {placeholders} filled in.
export const t = (app, text, vars = {}) => text.replace(/\{(\w+)\}/g, (match, key) => (key in vars ? vars[key] : match))
