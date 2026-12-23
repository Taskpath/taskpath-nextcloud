<template>
	<div v-if="mayPick && jobs.length" class="sheets" data-testid="spreadsheets">
		<p v-for="job in jobs" :key="job.job + ':' + job.service" class="sheet" :data-testid="'spreadsheet-' + job.job">
			<span>{{ picked(job) }}</span>
			<NcButton variant="tertiary" size="small" :disabled="busy" @click="choose(job)">
				{{ t('taskpath', 'Pick a spreadsheet') }}
			</NcButton>
		</p>
	</div>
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

/** The one line: which file the job adds rows to, here. */
function picked(job) {
	return job.file && job.here
		? t('taskpath', '"{job}" adds rows to {path}', { job: job.name, path: job.file.path || job.file.name })
		: t('taskpath', '"{job}" has no spreadsheet picked here', { job: job.name })
}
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
.sheets { margin-top: 16px; }
.sheet { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
</style>
