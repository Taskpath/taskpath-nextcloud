import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const url = (path) => generateUrl('/apps/taskpath' + path)

async function call(method, path, data) {
	try {
		const response = await axios({ method, url: url(path), data })
		return response.data
	} catch (error) {
		const failure = new Error(error.response?.data?.error || error.message)
		failure.upgradeUrl = error.response?.data?.upgrade_url || null
		// Why Taskpath refused a rule, per field (0057).
		failure.problems = error.response?.data?.problems || null
		throw failure
	}
}

export const api = {
	state: () => call('get', '/api/state'),
	suggestArchive: () => call('get', '/api/archive-suggestion'),
	rules: () => call('get', '/api/rules'),
	changeRule: (type, folder, name) => call('patch', `/api/rules/${encodeURIComponent(type)}`, { folder, name }),
	resetRule: (type) => call('delete', `/api/rules/${encodeURIComponent(type)}`),
	learnRules: () => call('post', '/api/rules/learn'),
	inbox: () => call('get', '/api/inbox'),
	upload(file) {
		const form = new FormData()
		form.append('file', file)
		return call('post', '/api/inbox/upload', form)
	},
	// Send what's waiting now instead of on the next background run.
	sendNow: () => call('post', '/api/send'),
	startConnect: () => call('post', '/connect/start'),
	setup: (archive) => call('post', '/connect/setup', { archive }),
	approve: (id, edits = {}) => call('post', `/filing/${id}/approve`, edits),
	skip: (id) => call('post', `/filing/${id}/skip`),
	undo: (id) => call('post', `/filing/${id}/undo`),
	grant: (type) => call('post', `/autonomy/${encodeURIComponent(type)}`),
	decline: (type) => call('post', `/autonomy/${encodeURIComponent(type)}/decline`),
	// The spreadsheets jobs add rows to (0074).
	spreadsheets: () => call('get', '/api/spreadsheets'),
	pickSpreadsheet: (job, service, fileId) => call('post', '/api/spreadsheets', { job, service, fileId }),
	filingAccount: () => call('get', '/api/filing-account'),
	changeFilingAccount: (uid) => call('post', '/api/filing-account', { uid }),
}
