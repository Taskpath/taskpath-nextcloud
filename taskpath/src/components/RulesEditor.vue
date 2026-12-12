<template>
	<div class="rules-editor">
		<p v-if="!view" class="muted busy"><NcLoadingIcon :size="16" /> {{ t('taskpath', 'Loading…') }}</p>
		<p v-else-if="view.source === 'learning'" class="muted busy"><NcLoadingIcon :size="16" /> {{ t('taskpath', 'Learning…') }}</p>
		<template v-else>
			<p v-if="!learnedOnly || changeHint" class="muted">
				<template v-if="!learnedOnly">
					{{ view.source === 'learned'
						? t('taskpath', 'From the folder and file names in the archive, Taskpath worked out where each kind of document goes and how it\'s named.')
						: t('taskpath', 'There wasn\'t enough in the archive yet to learn from, so Taskpath uses these defaults.') }}
				</template>
				<template v-if="changeHint">{{ ' ' + t('taskpath', 'Change any of them; learning again never overwrites what you set.') }}</template>
			</p>
			<p v-if="!shown.length" class="muted" data-testid="rules-none">{{ t('taskpath', 'Nothing learned from the archive yet. Taskpath uses its defaults until it has.') }}</p>
			<table v-else class="rules">
				<template v-for="rule in shown" :key="rule.type">
					<tr :class="{ 'rules__row--default': rule.default }">
						<th>
							{{ sentence(rule.label) }}
							<span v-if="rule.derived" class="muted small">({{ t('taskpath', 'filed with invoices') }})</span>
							<span v-else-if="rule.default && view.source === 'learned'" class="muted small">({{ t('taskpath', 'not in the archive yet, default') }})</span>
						</th>
						<td>
							<code class="pattern"><span v-for="(part, i) in parts(rule.pattern.folder, rule.label, '/')" :key="i" :class="{ pattern__word: part.word }">{{ part.text }}</span></code>
							<span class="muted">·</span>
							<code class="pattern"><span v-for="(part, i) in parts(rule.pattern.name, rule.label, '')" :key="i" :class="{ pattern__word: part.word }">{{ part.text }}</span></code>
							<span v-if="rule.set_by" class="set-by" data-testid="set-by">
								{{ t('taskpath', 'set by {name}, {date}', { name: rule.set_by.name, date: when(rule.set_by.at) }) }}
							</span>
						</td>
						<td v-if="mayEdit" class="actions">
							<NcButton v-if="editing !== rule.type" variant="tertiary" @click="edit(rule)">{{ t('taskpath', 'Edit') }}</NcButton>
						</td>
					</tr>
					<tr v-if="editing === rule.type" class="rules__editor">
						<td :colspan="mayEdit ? 3 : 2">
							<form class="form" @submit.prevent="save(rule)">
								<label>
									<span>{{ t('taskpath', 'Folder, inside the archive') }}</span>
									<input ref="folderInput" v-model="draft.folder" type="text" spellcheck="false" autocomplete="off"
										data-testid="rule-folder" @focus="field = 'folder'">
								</label>
								<label>
									<span>{{ t('taskpath', 'Name') }}</span>
									<input v-model="draft.name" type="text" spellcheck="false" autocomplete="off"
										data-testid="rule-name" @focus="field = 'name'">
								</label>
								<div class="blocks" role="group" :aria-label="t('taskpath', 'Building blocks')">
									<span class="muted small">{{ t('taskpath', 'Add to the {field}:', { field: field === 'folder' ? t('taskpath', 'folder') : t('taskpath', 'name') }) }}</span>
									<button v-for="block in blocks(rule)" :key="block.key" type="button" class="block" @click="add(block)">
										{{ block.word }}
									</button>
								</div>
								<div class="example" data-testid="rule-example">
									<span class="muted small">{{ t('taskpath', 'For example') }}</span>
									<code>{{ example(rule).folder }}</code>
									<code>{{ example(rule).name }}</code>
								</div>
								<NcNoteCard v-if="rule.files_itself" type="warning"
									:text="t('taskpath', '{kind} documents are filed by themselves now. After this change they wait for your approval until they have earned it again.', { kind: sentence(rule.label) })" />
								<NcNoteCard v-if="problems.length" type="error">
									<ul class="problems"><li v-for="problem in problems" :key="problem">{{ problem }}</li></ul>
								</NcNoteCard>
								<div class="buttons">
									<NcButton type="submit" variant="primary" :disabled="busy">{{ t('taskpath', 'Save') }}</NcButton>
									<NcButton variant="tertiary" :disabled="busy" @click="editing = null">{{ t('taskpath', 'Cancel') }}</NcButton>
									<NcButton v-if="rule.set_by" variant="tertiary" :disabled="busy" @click="reset(rule)">
										{{ t('taskpath', 'Back to learned: {folder} · {name}', { folder: plainText(rule.learned?.folder, rule.label) || '/', name: plainText(rule.learned?.name, rule.label) }) }}
									</NcButton>
								</div>
							</form>
						</td>
					</tr>
				</template>
			</table>
			<div v-if="mayEdit" class="buttons">
				<NcButton variant="secondary" :disabled="busy" @click="learn">{{ t('taskpath', 'Learn again from the archive') }}</NcButton>
			</div>
			<p v-if="error" class="error">{{ error }}</p>
		</template>
	</div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api } from '../api.js'

const props = defineProps({
	// Defaults are shown too unless only the learned rules matter (first run).
	learnedOnly: { type: Boolean, default: false },
})
// The rules as they stand after each load or change ("learning" at first).
const emit = defineEmits(['loaded', 'changed'])

const view = ref(null)
const editing = ref(null)
const draft = ref({ folder: '', name: '' })
const field = ref('folder')
const folderInput = ref(null)
const problems = ref([])
const error = ref('')
const busy = ref(false)

const mayEdit = computed(() => !!view.value?.may_edit)
// "Change any of them": not over an empty list, nor on the first run with only
// defaults, where the first-run page says so in its own words.
const changeHint = computed(() => mayEdit.value && shown.value.length > 0 && !(props.learnedOnly && view.value?.source === 'default'))
// With nothing learned at all (source "default") the defaults are the rules, so they show.
const shown = computed(() => (view.value?.rules || []).filter((rule) => !props.learnedOnly || view.value.source === 'default' || !rule.default || rule.set_by))

// The building blocks, in the person's language. Typed text stays as it is.
const WORDS = {
	party: () => t('taskpath', 'party'),
	year: () => t('taskpath', 'year'),
	month: () => t('taskpath', 'month'),
	'yyyy-mm': () => t('taskpath', 'year-month'),
	date: () => t('taskpath', 'date'),
	reference: () => t('taskpath', 'number'),
	original: () => t('taskpath', 'original name'),
}
// The same building blocks in plain words, for reading a rule (not for typing one).
const PLAIN = {
	party: () => t('taskpath', 'the sender'),
	year: () => t('taskpath', 'the year'),
	month: () => t('taskpath', 'the month'),
	'yyyy-mm': () => t('taskpath', 'the year and month'),
	date: () => t('taskpath', 'the date'),
	reference: () => t('taskpath', 'the number'),
	original: () => t('taskpath', 'the original name'),
}
const SAMPLE = { party: 'Acme', year: '2026', month: '03', 'yyyy-mm': '2026-03', date: '2026-03-14', reference: 'INV-1042', original: 'scan_0042' }

function blocks(rule) {
	return [...Object.keys(WORDS).map((key) => ({ key, word: WORDS[key](), text: `{${WORDS[key]()}}` })),
		{ key: 'label', word: rule.label, text: rule.label }]
}

// Readable ({jaar}) to stored ({year}); Taskpath keeps the stored form.
function stored(pattern) {
	return Object.keys(WORDS).reduce((out, key) => out.split(`{${WORDS[key]()}}`).join(`{${key}}`), pattern.trim())
}

// A kind's own word in sentence case: "Invoice", "Payslip".
function sentence(label) {
	const text = String(label || '')
	return text.charAt(0).toUpperCase() + text.slice(1)
}

// A stored rule ({year}/{party}) as plain words to read, block by block.
function parts(pattern, label, empty) {
	const text = String(pattern || '')
	if (!text) return [{ text: empty, word: false }]
	return text.split(/(\{[^}]+\})/).filter((piece) => piece !== '').map((piece) => {
		const key = piece.match(/^\{([^}]+)\}$/)?.[1]
		if (key === 'label') return { text: label, word: false }
		return key && PLAIN[key] ? { text: PLAIN[key](), word: true } : { text: piece, word: false }
	})
}

// A readable rule ({jaar}) as one line of plain words.
function plainText(pattern, label) {
	return parts(stored(String(pattern || '')), label, '').map((part) => part.text).join('')
}

function readable(pattern, label) {
	return pattern.replace(/\{([^}]+)\}/g, (match, key) => (key === 'label' ? label : (WORDS[key] ? `{${WORDS[key]()}}` : match)))
}

function example(rule) {
	const fill = (pattern) => stored(pattern).replace(/\{([^}]+)\}/g, (match, key) => SAMPLE[key] ?? match)
	const folder = fill(draft.value.folder).replace(/^\/+|\/+$/g, '')
	return { folder: folder || '/', name: `${fill(draft.value.name)}.pdf` }
}

function when(at) {
	const date = new Date(at)
	return Number.isNaN(date.getTime()) ? at : date.toLocaleDateString()
}

async function edit(rule) {
	editing.value = rule.type
	problems.value = []
	draft.value = { folder: readable(rule.pattern.folder, rule.label), name: readable(rule.pattern.name, rule.label) }
	field.value = 'folder'
	await nextTick()
	folderInput.value?.[0]?.focus()
}

function add(block) {
	const current = draft.value[field.value]
	const glue = field.value === 'folder' ? (current && !current.endsWith('/') ? '/' : '') : (current && !current.endsWith(' ') ? ' ' : '')
	draft.value[field.value] = current + glue + block.text
}

async function run(work) {
	busy.value = true
	error.value = ''
	problems.value = []
	try {
		view.value = await work()
		emit('loaded', view.value)
		// Waiting documents follow a changed rule (0057 §7); the page shows them again.
		emit('changed')
		return true
	} catch (e) {
		problems.value = Object.entries(e.problems || {}).flatMap(([name, list]) => list.map((problem) =>
			`${name === 'folder' ? t('taskpath', 'Folder') : t('taskpath', 'Name')}: ${problem}`))
		if (!problems.value.length) error.value = e.message
		return false
	} finally {
		busy.value = false
	}
}

async function save(rule) {
	if (await run(() => api.changeRule(rule.type, stored(draft.value.folder), stored(draft.value.name)))) editing.value = null
}

async function reset(rule) {
	if (await run(() => api.resetRule(rule.type))) editing.value = null
}

// Learning takes a few seconds; show the rules once it's done.
async function load(tries = 20) {
	view.value = await api.rules()
	emit('loaded', view.value)
	if (view.value.source === 'learning' && tries > 0) {
		await new Promise((resolve) => setTimeout(resolve, 1500))
		return load(tries - 1)
	}
}

async function learn() {
	if (await run(() => api.learnRules())) await load()
}

onMounted(() => load().catch((e) => { error.value = e.message }))
</script>

<style scoped lang="scss">
.rules-editor { display: flex; flex-direction: column; gap: 10px; width: 100%; }
.muted { color: var(--color-text-maxcontrast); }
.small { font-size: .92em; }
.busy { display: flex; align-items: center; gap: 8px; }
.error { color: var(--color-error-text); }
.rules {
	border-collapse: collapse; width: 100%; table-layout: auto;
	th { text-align: left; padding: 8px 16px 8px 0; vertical-align: top; white-space: nowrap; font-weight: bold; }
	td { padding: 8px 0; border-top: 1px solid var(--color-border); overflow-wrap: anywhere; vertical-align: top; }
	tr:first-child td { border-top: 0; }
	code { font-size: .88em; background: var(--color-background-hover); padding: 1px 5px; border-radius: 4px; white-space: normal; }
	&__row--default th { font-weight: normal; }
	&__editor td { border-top: 0; padding-top: 0; }
}
.actions { text-align: right; width: 1%; white-space: nowrap; }
.set-by {
	display: inline-block; margin-left: 6px; padding: 0 8px; border-radius: var(--border-radius-pill);
	font-size: .85em; background: var(--color-primary-element-light); color: var(--color-primary-element-light-text);
}
.form {
	display: flex; flex-direction: column; gap: 10px; padding: 14px; border-radius: var(--border-radius-large);
	background: var(--color-background-hover);
	label { display: flex; flex-direction: column; gap: 4px; }
	input { width: 100%; font-family: var(--font-face-monospace, monospace); }
}
.blocks { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.block {
	padding: 2px 10px; min-height: 28px; border-radius: var(--border-radius-pill);
	border: 1px solid var(--color-border-dark); background: var(--color-main-background); cursor: pointer;
	&:hover, &:focus-visible { border-color: var(--color-primary-element); }
}
.example {
	display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px;
	code { font-size: .9em; background: var(--color-main-background); padding: 2px 6px; border-radius: 4px; }
}
.pattern__word { font-family: var(--font-face, sans-serif); font-style: italic; }
.problems { margin: 0; padding-left: 18px; }
.buttons { display: flex; flex-wrap: wrap; gap: 8px; }
</style>
