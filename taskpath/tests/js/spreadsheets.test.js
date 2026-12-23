import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('../../src/api.js', async () => ({ api: (await import('./setup.js')).api }))
vi.mock('@nextcloud/l10n', async () => ({ t: (await import('./setup.js')).t }))
vi.mock('@nextcloud/dialogs', () => ({ getFilePickerBuilder: vi.fn(), showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: defineComponent({ name: 'NcButton', emits: ['click'], setup: (props, { slots, emit }) => () => h('button', { onClick: () => emit('click') }, slots.default?.()) }),
}))

const { api } = await import('./setup.js')
const { getFilePickerBuilder, showSuccess } = await import('@nextcloud/dialogs')
const { default: Spreadsheets } = await import('../../src/components/Spreadsheets.vue')

const JOB = { job: 12, name: 'Keep the order log in a Nextcloud spreadsheet', service: 'nextcloud_files', file: null, here: false }
const PICKED = { ...JOB, file: { name: 'Order log.xlsx', path: '/Orders/Order log.xlsx' }, here: true }

async function page(answer) {
	api.spreadsheets.mockResolvedValue(answer)
	const wrapper = mount(Spreadsheets)
	await flushPromises()
	return wrapper
}

describe('Spreadsheets', () => {
	beforeEach(() => vi.clearAllMocks())

	it('shows nothing when no job adds rows to a spreadsheet', async () => {
		const wrapper = await page({ jobs: [], may_pick: true })
		expect(wrapper.find('[data-testid="spreadsheets"]').exists()).toBe(false)
	})

	it('says a job waits for a spreadsheet, and lets the people who manage the folder pick one', async () => {
		const wrapper = await page({ jobs: [JOB], may_pick: true })
		expect(wrapper.text()).toContain('No spreadsheet picked yet. Rows wait until one is.')
		expect(wrapper.find('button').text()).toBe('Pick a spreadsheet')
		expect(wrapper.text()).not.toContain('—')
	})

	it('opens the file picker for .xlsx, .ods and .csv files, and sends the picked file', async () => {
		let picked
		const builder = {
			setMimeTypeFilter: vi.fn(() => builder), setMultiSelect: vi.fn(() => builder),
			addButton: vi.fn((button) => { picked = button.callback; return builder }),
			build: vi.fn(() => ({ pick: vi.fn().mockResolvedValue([]) })),
		}
		getFilePickerBuilder.mockReturnValue(builder)
		api.pickSpreadsheet.mockResolvedValue({ jobs: [PICKED], may_pick: true })
		const wrapper = await page({ jobs: [JOB], may_pick: true })

		await wrapper.find('button').trigger('click')
		expect(builder.setMimeTypeFilter).toHaveBeenCalledWith([
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.oasis.opendocument.spreadsheet', 'text/csv'])
		picked([{ fileid: 4711, basename: 'Order log.xlsx' }])
		await flushPromises()

		expect(api.pickSpreadsheet).toHaveBeenCalledWith(12, 'nextcloud_files', 4711)
		expect(showSuccess).toHaveBeenCalledWith('"Keep the order log in a Nextcloud spreadsheet" adds its rows to Order log.xlsx from now on.')
		expect(wrapper.text()).toContain('Adds rows to Order log.xlsx')
		expect(wrapper.text()).toContain('/Orders/Order log.xlsx')
		expect(wrapper.find('button').text()).toBe('Pick another')
	})

	it('shows what is picked to everyone else, without a button', async () => {
		const wrapper = await page({ jobs: [PICKED], may_pick: false })
		expect(wrapper.find('button').exists()).toBe(false)
		expect(wrapper.text()).toContain('The people who manage this folder pick the spreadsheet.')
	})

	it('says when the spreadsheet was picked in another Nextcloud', async () => {
		const wrapper = await page({ jobs: [{ ...PICKED, here: false }], may_pick: true })
		expect(wrapper.text()).toContain('picked in another Nextcloud. Pick a file here to add the rows here instead.')
	})
})
