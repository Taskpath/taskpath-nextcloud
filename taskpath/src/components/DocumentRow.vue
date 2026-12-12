<template>
	<article class="doc" :class="{ 'doc--look': status === 'needs_look', 'doc--quiet': status === 'skipped' }">
		<div class="doc__top">
			<span class="doc__who">
				<a class="doc__name" :href="doc.file.url">{{ doc.file.name }}</a>
				<span v-if="filing?.dropped_by" class="muted small">{{ t('taskpath', 'from {person}', { person: filing.dropped_by.name }) }}</span>
			</span>
			<span class="pill" :class="'pill--' + pill.kind">
				<NcLoadingIcon v-if="pill.busy" :size="14" inline />{{ pill.text }}
			</span>
		</div>

		<p v-if="!filing && doc.refused" class="muted small">
			{{ t('taskpath', 'Taskpath can\'t read this file: it is larger than 25 MB or incomplete. File it by hand, or drop a smaller copy.') }}
		</p>
		<p v-else-if="!filing && doc.waiting" class="small waiting">
			{{ waitingText }}
			<a v-if="doc.waiting.upgrade_url && doc.waiting.reason === 'allowance_reached'" :href="doc.waiting.upgrade_url"
				target="_blank" rel="noopener">{{ t('taskpath', 'More documents') }} ↗</a>
		</p>
		<ol v-else-if="(!filing && !paused) || ['pending', 'processing'].includes(status)" class="steps" :aria-label="t('taskpath', 'Progress')">
			<li class="steps__done">{{ t('taskpath', 'Received') }}</li>
			<li :class="filing ? 'steps__now' : ''">{{ t('taskpath', 'Reading') }}</li>
			<li>{{ t('taskpath', 'Proposal ready') }}</li>
		</ol>

		<p v-if="status === 'failed' && filing.error" class="muted small">{{ filing.error }}</p>

		<template v-if="proposal">
			<ul v-if="reasons.length" class="reasons">
				<li v-for="reason in reasons" :key="reason">{{ reason }}</li>
			</ul>
			<div v-if="!editing" class="dest">
				<span v-if="filing.destination_hidden" class="dest__path muted">{{ t('taskpath', 'Goes to a folder you don\'t have access to') }}</span>
				<span v-else-if="unplaced" class="dest__path"><span class="muted" aria-hidden="true">→ </span>{{ t('taskpath', 'Choose a folder in {archive}', { archive }) }}</span>
				<span v-else class="dest__path"><span class="muted" aria-hidden="true">→ </span><span class="muted">{{ action.folder }}/</span>{{ action.name }}</span>
				<span v-if="newFolder" class="dest__new">{{ t('taskpath', 'new folder') }}</span>
			</div>
			<div v-else class="edit">
				<NcTextField v-model="name" :label="t('taskpath', 'Name')" />
				<NcTextField v-model="folder" :label="t('taskpath', 'Folder in {archive}', { archive })" />
			</div>
			<ul class="facts">
				<li v-for="fact in facts" :key="fact.label" :title="fact.quote ? '“' + fact.quote + '”' : ''">
					{{ fact.label }} <b>{{ fact.value }}</b>
				</li>
			</ul>
			<p v-if="awaiting && filing.can_decide === false" class="muted small">
				<template v-if="filing.destination_hidden">{{ t('taskpath', 'Waiting for someone who has access to that folder.') }}</template>
				<template v-else>{{ t('taskpath', 'Waiting for someone who has access to {folder}.', { folder: action.folder || archive }) }}</template>
				<a v-if="filing.task_url" class="trail" :href="filing.task_url" target="_blank" rel="noopener">{{ t('taskpath', 'View in Taskpath') }} ↗</a>
			</p>
			<div v-else-if="awaiting" class="buttons">
				<NcButton variant="primary" :disabled="!placed" @click="approve">{{ t('taskpath', 'Approve') }}</NcButton>
				<NcButton v-if="!editing" @click="startEdit">{{ t('taskpath', 'Change') }}</NcButton>
				<NcButton v-else variant="tertiary" @click="editing = false">{{ t('taskpath', 'Cancel change') }}</NcButton>
				<NcButton variant="tertiary" @click="$emit('skip', doc)">{{ t('taskpath', 'Skip') }}</NcButton>
				<a v-if="filing.task_url" class="trail" :href="filing.task_url" target="_blank" rel="noopener">{{ t('taskpath', 'View in Taskpath') }} ↗</a>
			</div>
		</template>
	</article>
</template>

<script setup>
import { computed, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const props = defineProps({ doc: { type: Object, required: true }, archive: { type: String, default: '' }, paused: { type: Boolean, default: false } })
const emit = defineEmits(['approve', 'skip'])

const REASONS = {
	no_text: () => t('taskpath', 'There was no text to read in it.'),
	ai_unavailable: () => t('taskpath', 'Taskpath couldn\'t read it just now: the AI service didn\'t answer. Try again later.'),
	unsure_type: () => t('taskpath', 'It isn\'t clear what kind of document this is.'),
	no_place: () => t('taskpath', 'Taskpath doesn\'t know where this goes in the archive. Choose a folder.'),
	missing_fields: () => t('taskpath', 'Some details for the name weren\'t found.'),
	party_unsure: () => t('taskpath', 'The name was matched to a similar name Taskpath already knows. Check it.'),
	party_unknown: () => t('taskpath', 'This name doesn\'t appear in the archive yet for this kind of document. Check that it\'s right.'),
	party_unproven: () => t('taskpath', 'Taskpath isn\'t sure yet that this archive keeps a folder per sender for this kind of document. Check the folder, or choose one.'),
	addressed_elsewhere: () => t('taskpath', 'It is addressed to another organisation. Check that it belongs in this archive.'),
	already_there: () => t('taskpath', 'A document with this name is already in that folder. It may be a duplicate.'),
	similar_elsewhere: () => t('taskpath', 'Documents named like this one are filed in more than one place. Check where this one goes.'),
}
const LABELS = { party: () => t('taskpath', 'From'), addressee: () => t('taskpath', 'To'), date: () => t('taskpath', 'Date'), period: () => t('taskpath', 'Period'), reference: () => t('taskpath', 'Reference') }

const filing = computed(() => props.doc.filing)
const status = computed(() => filing.value?.status)
const action = computed(() => filing.value?.action || {})
const proposal = computed(() => ['proposed', 'needs_look'].includes(status.value) ? filing.value.proposal : null)
const awaiting = computed(() => ['awaiting_approval', 'failed'].includes(action.value.state))
const newFolder = computed(() => (proposal.value?.new_folders || []).length > 0)
// No place found (10 Dec 2026): no folder is proposed, and Approve waits until a person types one.
const unplaced = computed(() => action.value.folder == null)
const reasons = computed(() => (proposal.value?.reasons || []).map((r) => REASONS[r]?.()).filter(Boolean))
const facts = computed(() => Object.entries(LABELS).filter(([field]) => filing.value?.fields?.[field])
	.map(([field, label]) => ({ label: label(), value: filing.value.fields[field], quote: filing.value.evidence?.[field] })))

const pill = computed(() => {
	// Not sent yet. While filing is paused (design 0054) nothing is read, so it's waiting.
	if (!filing.value && props.doc.refused) return { kind: 'look', text: t('taskpath', 'Can\'t be read') }
	// The plan's documents are used up: it isn't sent, it waits here (0024 §4, #9).
	if (!filing.value && props.doc.waiting) return { kind: 'quiet', text: t('taskpath', 'Waiting') }
	if (!filing.value && props.paused) return { kind: 'quiet', text: t('taskpath', 'Waiting: filing is paused') }
	if (!filing.value && props.doc.later) return { kind: 'quiet', text: t('taskpath', 'Waiting: Taskpath can\'t read it just now and tries again by itself') }
	if (!filing.value) return { kind: 'busy', busy: true, text: t('taskpath', 'Being read…') }
	if (['pending', 'processing'].includes(status.value)) return { kind: 'busy', busy: true, text: t('taskpath', 'Reading…') }
	if (['approved', 'executing'].includes(action.value.state)) return { kind: 'busy', busy: true, text: t('taskpath', 'Filing…') }
	if (status.value === 'needs_look') return { kind: 'look', text: t('taskpath', 'Needs a look') }
	if (status.value === 'skipped') return { kind: 'quiet', text: t('taskpath', 'Skipped, stays here') }
	if (status.value === 'failed') return { kind: 'look', text: t('taskpath', 'Couldn\'t be read') }
	return { kind: 'ready', text: t('taskpath', 'Proposal ready') }
})

// Over the allowance a document isn't sent: it waits here, untouched (0024 §4, #9).
const waitingText = computed(() => {
	const w = props.doc.waiting || {}
	if (w.reason === 'ai_budget_reached') return t('taskpath', 'Taskpath can\'t read more documents right now. This one stays here and is sent again later.')
	if (w.resets_at) {
		return t('taskpath', 'This month\'s documents are used up. This one stays here and is read from {date}.',
			{ date: new Date(w.resets_at).toLocaleDateString(undefined, { day: 'numeric', month: 'long' }) })
	}
	return t('taskpath', 'The trial\'s documents are used up. This one stays here until there are more.')
})

const editing = ref(false)
const name = ref('')
const folder = ref('')
const placed = computed(() => !unplaced.value || (editing.value && folder.value.trim() !== ''))
function startEdit() {
	name.value = action.value.name
	folder.value = action.value.folder ?? ''
	editing.value = true
}
function approve() {
	const edits = {}
	if (editing.value && name.value !== action.value.name) edits.name = name.value
	if (editing.value && folder.value !== (action.value.folder ?? '')) edits.folder = folder.value
	editing.value = false
	emit('approve', props.doc, edits)
}
</script>

<style scoped lang="scss">
.muted { color: var(--color-text-maxcontrast); }
.small { font-size: .88em; margin: 0; }
.doc {
	display: flex; flex-direction: column; gap: 8px; padding: 12px 14px;
	border: 1px solid var(--color-border); border-radius: var(--border-radius-large); background: var(--color-main-background);
	&--look { border-color: var(--color-warning); }
	&--quiet { opacity: .65; }
	&__top { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
	&__name { font-weight: bold; overflow-wrap: anywhere; }
	&__who { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 8px; min-width: 0; }
}
.pill {
	display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px; border-radius: var(--border-radius-pill, 999px);
	font-size: .88em; font-weight: bold; white-space: nowrap;
	&--busy, &--quiet { background: var(--color-background-hover); color: var(--color-text-maxcontrast); }
	&--ready { background: var(--color-primary-element-light); color: var(--color-primary-element-light-text, var(--color-primary-element)); }
	&--look { background: var(--color-warning); color: var(--color-warning-text, var(--color-main-text)); }
}
.steps {
	display: flex; flex-wrap: wrap; gap: 4px 14px; margin: 0; padding: 0; list-style: none; font-size: .9em; color: var(--color-text-maxcontrast);
	&__done::before { content: "✓ "; color: var(--color-success); }
	&__now { color: var(--color-main-text); font-weight: bold; }
}
.waiting { color: var(--color-text-maxcontrast); a { text-decoration: underline; margin-inline-start: 4px; } }
.reasons { margin: 0; padding-left: 18px; color: var(--color-warning-text, var(--color-main-text)); }
.dest {
	display: flex; flex-wrap: wrap; gap: 6px 8px; align-items: baseline; padding: 8px 10px;
	border-radius: var(--border-radius-element, 8px); background: var(--color-background-hover);
	&__path { font-family: var(--font-face-monospace, monospace); font-size: .9em; overflow-wrap: anywhere; }
	&__new { font-size: .85em; font-weight: bold; color: var(--color-primary-element); }
}
.edit { display: flex; flex-direction: column; gap: 8px; }
.facts {
	display: flex; flex-wrap: wrap; gap: 6px; margin: 0; padding: 0; list-style: none;
	li { font-size: .88em; padding: 2px 8px; border: 1px solid var(--color-border); border-radius: 6px; color: var(--color-text-maxcontrast); }
	b { color: var(--color-main-text); }
}
.buttons { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.trail {
	margin-inline-start: auto; font-size: .88em; color: var(--color-text-maxcontrast); text-decoration: underline;
	&:hover, &:focus-visible { color: var(--color-main-text); }
}
</style>
