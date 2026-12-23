<template>
	<section v-if="jobs.length" class="sheets" data-testid="spreadsheets" :aria-label="t('taskpath', 'Spreadsheets')">
		<h3>{{ t('taskpath', 'Spreadsheets') }}</h3>
		<p class="muted">{{ t('taskpath', 'These Taskpath jobs add rows to a spreadsheet in a folder here. Each row is added as the person who approved it, and never while the file is open for editing.') }}</p>
		<ul>
			<li v-for="job in jobs" :key="job.job + ':' + job.service" class="sheet" :data-testid="'spreadsheet-' + job.job">
				<div class="sheet__text">
					<strong>{{ job.name }}</strong>
					<span v-if="job.file && job.here">
						{{ t('taskpath', 'Adds rows to {name}', { name: job.file.name }) }}
						<span class="muted">{{ job.file.path }}</span>
					</span>
					<span v-else-if="job.file" class="muted">
						{{ t('taskpath', 'Adds rows to {name}, picked in another Nextcloud. Pick a file here to add the rows here instead.', { name: job.file.name }) }}
					</span>
					<span v-else class="muted">{{ t('taskpath', 'No spreadsheet picked yet. Rows wait until one is.') }}</span>
				</div>
				<NcButton v-if="mayPick" :variant="job.file && job.here ? 'tertiary' : 'primary'" :disabled="busy" @click="choose(job)">
					{{ job.file && job.here ? t('taskpath', 'Pick another') : t('taskpath', 'Pick a spreadsheet') }}
				</NcButton>
			</li>
		</ul>
		<p v-if="!mayPick" class="muted small">{{ t('taskpath', 'The people who manage this folder pick the spreadsheet.') }}</p>
	</section>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import { api } from '../api.js'

/** The kinds of file a row can be added to: .xlsx, .ods and .csv. */
const SPREADSHEETS = [
	'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
	'application/vnd.oasis.opendocument.spreadsheet',
	'text/csv',
]

const jobs = ref([])
const mayPick = ref(false)
const busy = ref(false)

function show(answer) {
	jobs.value = answer.jobs || []
	mayPick.value = !!answer.may_pick
}

async function load() {
	try {
		show(await api.spreadsheets())
	} catch {
		// Not connected yet, or Taskpath briefly away: nothing to pick now.
		jobs.value = []
	}
}

async function choose(job) {
	const picker = getFilePickerBuilder(t('taskpath', 'Which spreadsheet does "{job}" add rows to?', { job: job.name }))
		.setMimeTypeFilter(SPREADSHEETS).setMultiSelect(false)
		.addButton({ label: t('taskpath', 'Pick'), callback: (nodes) => nodes[0] && use(job, nodes[0]) })
		.build()
	try { await picker.pick() } catch { /* closed */ }
}

async function use(job, node) {
	busy.value = true
	try {
		show(await api.pickSpreadsheet(job.job, job.service, node.fileid))
		showSuccess(t('taskpath', '"{job}" adds its rows to {name} from now on.', { job: job.name, name: node.basename }))
	} catch (error) {
		showError(error.message)
	} finally {
		busy.value = false
	}
}

onMounted(load)
defineExpose({ load, use })
</script>

<style scoped lang="scss">
.muted { color: var(--color-text-maxcontrast); }
.small { font-size: .9em; }
.sheets {
	margin-top: 24px; padding: 12px 16px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
	h3 { margin: 0 0 4px; font-size: 1.1em; }
	p { margin: 0 0 8px; }
	ul { display: flex; flex-direction: column; gap: 8px; margin: 0; padding: 0; list-style: none; }
}
.sheet {
	display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px;
	&__text { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
}
</style>
