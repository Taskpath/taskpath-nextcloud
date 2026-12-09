<template>
	<NcNoteCard type="warning" class="filing-account">
		<p><strong>{{ account.problem }}</strong></p>
		<p>{{ account.consequence }}</p>
		<template v-if="account.may_change">
			<p v-if="!people">
				<NcButton variant="primary" @click="load">{{ t('taskpath', 'Pick another filing account') }}</NcButton>
			</p>
			<div v-else class="filing-account__pick">
				<label for="taskpath-filing-account">{{ t('taskpath', 'Act as') }}</label>
				<select id="taskpath-filing-account" v-model="chosen">
					<option v-for="person in people" :key="person.id" :value="person.id"
						:disabled="!!person.why_not" :title="person.why_not || ''">
						{{ person.why_not ? t('taskpath', '{name} (no access to the folders)', { name: person.name }) : person.name }}
					</option>
				</select>
				<NcButton variant="primary" :disabled="!chosen || busy" @click="save">{{ t('taskpath', 'Use this account') }}</NcButton>
			</div>
			<p v-if="people" class="muted">{{ t('taskpath', 'Pick someone who sees the intake folder and may add to the archive. Their name appears in Activity for documents filed automatically.') }}</p>
		</template>
		<p v-else class="muted">{{ t('taskpath', 'The people who manage this folder can pick another filing account.') }}</p>
	</NcNoteCard>
</template>

<script setup>
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api } from '../api.js'

defineProps({ account: { type: Object, required: true } })
const emit = defineEmits(['changed'])

const people = ref(null)
const chosen = ref('')
const busy = ref(false)

async function load() {
	try {
		const answer = await api.filingAccount()
		people.value = answer.people
		chosen.value = answer.people.find((person) => !person.why_not && person.id !== answer.current)?.id || ''
	} catch (error) {
		showError(error.message)
	}
}

async function save() {
	busy.value = true
	try {
		const answer = await api.changeFilingAccount(chosen.value)
		showSuccess(t('taskpath', '{name} is the filing account now. Taskpath goes on within a few minutes.', { name: answer.name }))
		emit('changed')
	} catch (error) {
		showError(error.message)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped lang="scss">
.filing-account {
	margin-bottom: calc(var(--default-grid-baseline, 4px) * 4);

	p { margin: 4px 0; }

	&__pick {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 8px;
		margin: 8px 0;
	}
}

.muted { color: var(--color-text-maxcontrast); }
</style>
