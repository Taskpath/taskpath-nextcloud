import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('../../src/api.js', async () => ({ api: (await import('./setup.js')).api }))
vi.mock('@nextcloud/l10n', async () => ({ t: (await import('./setup.js')).t }))
vi.mock('@nextcloud/dialogs', () => ({ getFilePickerBuilder: vi.fn() }))
const stub = (name) => ({ default: defineComponent({ name, setup: (props, { slots }) => () => h('div', { class: name }, slots.default?.()) }) })
vi.mock('@nextcloud/vue/components/NcButton', () => stub('NcButton'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard'))

const { api } = await import('./setup.js')
const { default: FirstRun } = await import('../../src/components/FirstRun.vue')
const { default: RulesEditor } = await import('../../src/components/RulesEditor.vue')

const rule = (type, extra = {}) => ({ type, label: type, pattern: { folder: `{year}/${type}`, name: '{date} {party}' }, ...extra })
const DEFAULTS = [rule('invoice', { default: true }), rule('payslip', { default: true })]

// Through step 2: connected, archive chosen, rules loaded.
async function firstRun(view) {
	api.suggestArchive.mockResolvedValue({ suggestion: null })
	api.setup.mockResolvedValue({ archive: '/Archive', intake: '/To file' })
	api.rules.mockResolvedValue(view)
	const wrapper = mount(FirstRun, { props: { state: { connected: true, workspace: 'Acme', is_admin: true } } })
	await flushPromises()
	await wrapper.vm.$.setupState.setup('/Archive')
	await flushPromises()
	return wrapper
}

const rows = (wrapper) => wrapper.findAll('table.rules th').map((th) => th.text())

describe('FirstRun step 2', () => {
	beforeEach(() => vi.clearAllMocks())

	it('shows the rules Taskpath starts with when the archive was too small to learn from', async () => {
		const wrapper = await firstRun({ source: 'default', may_edit: true, rules: DEFAULTS })
		const text = wrapper.text()
		expect(text).toContain('How Taskpath will file to start with')
		expect(text).toContain('There\'s too little in /Archive to learn from yet, so Taskpath starts with these.')
		expect(text).not.toContain('This is what Taskpath learned')
		expect(text).not.toContain('From the folder and file names in')
		// The page says it can be changed in its own words; no second line about it.
		expect(text).not.toContain('Change any of them; learning again')
		expect(rows(wrapper)).toEqual(['Invoice', 'Payslip'])
		expect(wrapper.find('[data-testid="rules-none"]').exists()).toBe(false)
	})

	it('keeps the learned wording and shows only the learned rules once Taskpath learned', async () => {
		const wrapper = await firstRun({ source: 'learned', may_edit: true, rules: [rule('invoice'), rule('payslip', { default: true })] })
		const text = wrapper.text()
		expect(text).toContain('This is what Taskpath learned')
		expect(text).toContain('From the folder and file names in /Archive, not their contents:')
		expect(text).toContain('Change any of them; learning again never overwrites what you set.')
		expect(text).not.toContain('How Taskpath will file to start with')
		expect(rows(wrapper)).toEqual(['Invoice'])
	})
})

describe('RulesEditor, learned only', () => {
	beforeEach(() => vi.clearAllMocks())

	it('says nothing was learned instead of an empty table', async () => {
		api.rules.mockResolvedValue({ source: 'learned', may_edit: true, rules: DEFAULTS })
		const wrapper = mount(RulesEditor, { props: { learnedOnly: true } })
		await flushPromises()
		expect(wrapper.find('table').exists()).toBe(false)
		expect(wrapper.find('[data-testid="rules-none"]').text()).toBe('Nothing learned from the archive yet. Taskpath uses its defaults until it has.')
		expect(wrapper.text()).not.toContain('Change any of them')
	})

	it('shows every rule outside the first run, defaults included', async () => {
		api.rules.mockResolvedValue({ source: 'default', may_edit: true, rules: DEFAULTS })
		const wrapper = mount(RulesEditor)
		await flushPromises()
		expect(rows(wrapper)).toEqual(['Invoice', 'Payslip'])
		expect(wrapper.text()).toContain('There wasn\'t enough in the archive yet to learn from, so Taskpath uses these defaults.')
		expect(wrapper.text()).toContain('Change any of them; learning again never overwrites what you set.')
	})
})
