/*
 * Taskpath tab in the Files sidebar.
 * In the intake folder: what was recognised, the proposal, Approve / Skip.
 * Under the archive: how Taskpath filed this document, with Undo.
 */
(function () {
	'use strict'
	const t = (text, vars) => window.t('taskpath', text, vars)
	const url = (path) => window.OC.generateUrl('/apps/taskpath' + path)
	const intake = window.OCP.InitialState.loadState('taskpath', 'intake', null)
	if (!intake) return

	// A document dropped in the intake folder from Files goes to Taskpath now,
	// not on the next background run (which can be minutes away). One request at
	// a time; a drop while one runs asks once more when it's done.
	let sending = false
	let again = false
	const trim = (path) => '/' + String(path || '').replace(/^\/+|\/+$/g, '')
	const sendNow = () => {
		if (sending) { again = true; return }
		sending = true
		fetch(url('/api/send'), { method: 'POST', headers: { requesttoken: window.OC.requestToken } })
			.catch(() => {})
			.finally(() => {
				sending = false
				if (again) { again = false; sendNow() }
			})
	}
	window._nc_event_bus?.subscribe('files:node:created', (node) => {
		if (!node || node.type === 'folder' || trim(node.dirname) !== trim(intake.path)) return
		sendNow()
	})
	// Files' own upload doesn't announce itself on the event bus (Nextcloud 35), so
	// watch for a finished upload into the intake folder: a PUT of the file, or the
	// MOVE that completes a chunked upload, both through WebDAV.
	const uid = window.OC.getCurrentUser?.()?.uid
	const intakeDav = uid ? `/remote.php/dav/files/${uid}${trim(intake.path)}/` : null
	const intoIntake = (where) => {
		if (!intakeDav || !where) return false
		try {
			return decodeURIComponent(new URL(where, window.location.href).pathname).includes(intakeDav)
		} catch (e) {
			return false
		}
	}
	const XHR = window.XMLHttpRequest?.prototype
	if (XHR && intakeDav) {
		const open = XHR.open
		const setHeader = XHR.setRequestHeader
		XHR.open = function (method, where, ...rest) {
			this._taskpath = { method: String(method).toUpperCase(), where }
			return open.call(this, method, where, ...rest)
		}
		XHR.setRequestHeader = function (name, value) {
			if (this._taskpath && String(name).toLowerCase() === 'destination') this._taskpath.destination = value
			return setHeader.call(this, name, value)
		}
		const send = XHR.send
		XHR.send = function (...args) {
			const info = this._taskpath
			if (info && ((info.method === 'PUT' && intoIntake(info.where)) || (info.method === 'MOVE' && intoIntake(info.destination)))) {
				this.addEventListener('load', () => { if (this.status >= 200 && this.status < 300) sendNow() })
			}
			return send.apply(this, args)
		}
	}

	const REASONS = {
		no_text: () => t('There was no text to read in it.'),
		ai_unavailable: () => t('Taskpath couldn\'t read it just now: the AI service didn\'t answer. Try again later.'),
		unsure_type: () => t('It isn\'t clear what kind of document this is.'),
		no_place: () => t('Taskpath doesn\'t know where this goes in the archive. Choose a folder.'),
		missing_fields: () => t('Some details for the name weren\'t found.'),
		party_unsure: () => t('The name was matched to a similar name Taskpath already knows. Check it.'),
		already_there: () => t('A document with this name is already in that folder. It may be a duplicate.'),
		party_unknown: () => t('This name doesn\'t appear in the archive yet for this kind of document. Check that it\'s right.'),
	}
	const FIELDS = { party: () => t('From'), date: () => t('Date'), period: () => t('Period'), reference: () => t('Reference') }

	async function call(method, path, body) {
		const response = await fetch(url(path), {
			method,
			headers: { 'Content-Type': 'application/json', requesttoken: window.OC.requestToken },
			body: body ? JSON.stringify(body) : undefined,
		})
		const data = await response.json().catch(() => ({}))
		if (!response.ok) throw new Error(data.error || t('Something went wrong'))
		return data
	}

	const el = (tag, attrs = {}, ...children) => {
		const node = document.createElement(tag)
		for (const [key, value] of Object.entries(attrs)) {
			if (key === 'class') node.className = value
			else if (key.startsWith('on')) node.addEventListener(key.slice(2), value)
			else node.setAttribute(key, value)
		}
		for (const child of children.flat(Infinity)) if (child != null && child !== false) node.append(child)
		return node
	}

	const dirOf = (fileInfo) => (fileInfo?.path || '').replace(/\/$/, '') || '/'
	const norm = (path) => path.replace(/\/$/, '') || '/'
	const inIntake = (fileInfo) => dirOf(fileInfo) === norm(intake.path)
	const inArchive = (fileInfo) => {
		const archive = norm(intake.archive)
		const dir = dirOf(fileInfo)
		return !inIntake(fileInfo) && (archive === '/' || dir === archive || dir.startsWith(archive + '/'))
	}

	// The document has left the folder on screen: take it out of the file list
	// the way the Files app does for a deletion. Best effort; on an unknown Files
	// version the list just updates on the next reload.
	function removeFromList(fileId) {
		try {
			const node = window._nc_files_pinia?._s?.get('files')?.getNodesById?.(Number(fileId))?.[0]
			if (node) setTimeout(() => window._nc_event_bus?.emit('files:node:deleted', node), 1200)
		} catch (error) {
			console.debug('Taskpath: could not update the file list', error)
		}
	}

	const date = (iso) => new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' })

	class TabView {
		constructor(root) {
			this.root = root
			this.timer = null
			this.picked = false
		}

		async load(fileInfo) {
			if (this.fileInfo?.id !== fileInfo.id) this.picked = false
			this.fileInfo = fileInfo
			clearTimeout(this.timer)
			try {
				let { filing } = await call('GET', '/filing?fileId=' + encodeURIComponent(fileInfo.id))
				if (!filing && inIntake(fileInfo) && !this.picked) {
					this.picked = true
					this.render(this.note(t('Sending it to Taskpath…')))
					filing = (await call('POST', '/filing/pick', { fileId: fileInfo.id })).filing
				}
				inIntake(fileInfo) ? this.showIntake(filing) : this.showArchive(filing)
			} catch (error) {
				this.render(this.note(error.message, 'error'))
			}
		}

		poll(delay = 2500) {
			this.timer = setTimeout(() => this.load(this.fileInfo), delay)
		}

		note(text, kind = 'hint') {
			return el('p', { class: 'taskpath-' + kind }, text)
		}

		render(...children) {
			this.root.replaceChildren(el('div', { class: 'taskpath taskpath-tab' }, ...children))
		}

		showIntake(filing) {
			if (!filing) {
				// Sent by the background job, within a few minutes.
				this.render(el('p', { class: 'taskpath-hint taskpath-busy' }, t('Being read…')))
				return this.poll(10000)
			}
			if (filing.status === 'pending' || filing.status === 'processing') {
				this.render(el('p', { class: 'taskpath-hint taskpath-busy' }, t('Reading the document…')))
				return this.poll()
			}
			if (filing.status === 'filed') return this.render(this.note(t('Filed.'), 'ok'))
			if (filing.status === 'skipped') return this.render(this.note(t('Skipped. It stays here.')))
			if (filing.status === 'failed') return this.render(this.note(filing.error || t('Taskpath couldn\'t read this document.'), 'error'))
			this.proposal(filing)
		}

		showArchive(filing) {
			if (!filing || filing.status !== 'filed') {
				return this.render(this.note(t('Taskpath didn\'t file this document.')))
			}
			const message = el('p', { class: 'taskpath-hint', 'aria-live': 'polite' })
			const undo = filing.undoable
				? el('button', { onclick: async (e) => {
					e.target.disabled = true
					try {
						await call('POST', '/filing/' + filing.id + '/undo')
						this.render(this.note(t('Back in {folder} as {name}, ready to file again.', { folder: intake.path, name: filing.name }), 'ok'))
						removeFromList(this.fileInfo.id)
					} catch (error) {
						e.target.disabled = false
						message.textContent = error.message
					}
				} }, t('Undo: back to the intake folder'))
				: null
			this.render(
				el('p', { class: 'taskpath-ok' }, filing.filed_by_itself ? t('Filed by Taskpath by itself (earned)') : t('Filed by Taskpath')),
				el('dl', { class: 'taskpath-facts' },
					filing.filed_at ? [el('dt', {}, t('On')), el('dd', {}, date(filing.filed_at))] : null,
					filing.approved_by ? [el('dt', {}, t('Approved by')), el('dd', {}, filing.approved_by)] : null,
					[el('dt', {}, t('Arrived as')), el('dd', {}, filing.name)]),
				undo,
				message,
			)
		}

		// "Invoices were right 10 times in a row. File them by itself from now on?"
		offer(offer) {
			if (!offer) return null
			const box = el('div', { class: 'taskpath-offer' })
			const done = (text) => {
				box.replaceChildren(this.note(text, 'ok'))
				removeFromList(this.fileInfo.id)
			}
			box.append(
				el('p', {}, t('Documents of the kind "{kind}" were right {count} times in a row, without changes.', { kind: offer.label, count: offer.streak })),
				el('p', {}, t('Let Taskpath file this kind of document by itself from now on? It still checks each one and asks you when anything is unusual. You can undo each filing, and one undo turns this off.')),
				el('div', { class: 'taskpath-buttons' },
					el('button', { class: 'primary', onclick: async (e) => {
						e.target.disabled = true
						try {
							await call('POST', '/autonomy/' + encodeURIComponent(offer.type))
							done(t('From now on, Taskpath files documents of the kind "{kind}" by itself.', { kind: offer.label }))
						} catch (error) {
							e.target.disabled = false
							box.append(this.note(error.message, 'error'))
						}
					} }, t('Yes, file by itself')),
					el('button', { onclick: async () => {
						await call('POST', '/autonomy/' + encodeURIComponent(offer.type) + '/decline').catch(() => {})
						done(t('Fine. Taskpath keeps asking.'))
					} }, t('Not now'))))
			return box
		}

		proposal(filing) {
			if (filing.destination_hidden) {
				// Going to a folder hidden from this person: not even its name is shown.
				this.render(this.note(t('This document goes to a folder you don\'t have access to. Someone who has access files it.')))
				return
			}
			const action = filing.action || {}
			const reasons = (filing.proposal.reasons || []).map((reason) => REASONS[reason]?.()).filter(Boolean)
			const newFolders = filing.proposal.new_folders || []
			const recognised = Object.entries(FIELDS).filter(([field]) => filing.fields[field])

			const name = el('input', { type: 'text', value: action.name || '', id: 'taskpath-name' })
			const folder = el('input', { type: 'text', value: action.folder || '', id: 'taskpath-folder' })
			const message = el('p', { class: 'taskpath-hint', 'aria-live': 'polite' }, action.state === 'failed' && action.error ? action.error : '')
			const decide = async (path, body, button) => {
				button.disabled = true
				message.textContent = path.endsWith('approve') ? t('Filing…') : ''
				try {
					const result = await call('POST', path, body)
					if (result.path) {
						this.render(this.note(t('Filed as {path}', { path: result.path }), 'ok'), this.offer(result.filing?.offer))
						if (!result.filing?.offer) removeFromList(this.fileInfo.id)
					} else {
						this.showIntake(result.filing)
					}
				} catch (error) {
					button.disabled = false
					message.textContent = error.message
				}
			}
			// No place found: no folder is proposed, and Approve waits until a person types one.
			const unplaced = action.folder == null
			const approve = el('button', { class: 'primary', onclick: (e) => {
				const edits = {}
				if (name.value !== action.name) edits.name = name.value
				if (folder.value !== (action.folder ?? '')) edits.folder = folder.value
				decide('/filing/' + filing.id + '/approve', edits, e.target)
			} }, t('Approve'))
			approve.disabled = unplaced
			if (unplaced) folder.addEventListener('input', () => { approve.disabled = !folder.value.trim() })
			const skip = el('button', { onclick: (e) => decide('/filing/' + filing.id + '/skip', {}, e.target) }, t('Skip'))

			this.render(
				reasons.length ? el('div', { class: 'taskpath-look' }, el('strong', {}, t('Needs a look')), el('ul', {}, reasons.map((r) => el('li', {}, r)))) : null,
				el('section', {},
					el('h4', {}, t('File as')),
					el('label', { for: 'taskpath-name' }, t('Name')), name,
					el('label', { for: 'taskpath-folder' }, t('Folder in {archive}', { archive: intake.archive })), folder,
					newFolders.length ? el('p', { class: 'taskpath-hint taskpath-small' }, t('Creates a new folder: {folder}', { folder: newFolders[0] })) : null,
					unplaced ? el('p', { class: 'taskpath-hint taskpath-small' }, t('Choose a folder first.')) : null,
					el('div', { class: 'taskpath-buttons' }, approve, skip),
					message),
				el('section', {},
					el('h4', {}, t('Recognised')),
					recognised.length
						? el('dl', { class: 'taskpath-facts' }, recognised.map(([field, label]) => [
							el('dt', {}, label()),
							el('dd', {}, filing.fields[field],
								filing.evidence[field] ? el('span', { class: 'taskpath-evidence', title: t('Where it says so') }, '“' + filing.evidence[field] + '”') : null),
						]))
						: this.note(t('Nothing recognised.'))),
			)
		}
	}

	const ICON = '<svg viewBox="-84 -8 440 440" xmlns="http://www.w3.org/2000/svg"><g fill="currentColor"><path d="M 55 405 C 120 425, 215 414, 241 377 C 272 333, 224 312, 158 299 C 110 290, 68 285, 63 268 C 58 247, 95 239, 157 230 C 205 223, 249 207, 248 180 C 247 154, 211 146, 166 139 C 145 136, 132 132, 140 126 C 150 117, 177 112, 210 110 C 164 106, 114 111, 101 124 C 83 142, 114 158, 160 166 C 196 174, 214 180, 209 191 C 201 206, 165 210, 122 217 C 66 226, 24 240, 27 270 C 31 304, 82 315, 132 327 C 179 338, 191 347, 177 358 C 159 372, 106 389, 55 405 Z"/><path transform="translate(-18,-52)" fill-rule="evenodd" d="M 183 52 C 165 52, 151 66, 151 84 C 151 100, 164 116, 183 137 C 202 116, 215 100, 215 84 C 215 66, 201 52, 183 52 Z M 183 72 C 176 72, 170 78, 170 85 C 170 92, 176 98, 183 98 C 190 98, 196 92, 196 85 C 196 78, 190 72, 183 72 Z"/></g></svg>'
	const available = (fileInfo) => fileInfo && fileInfo.type !== 'dir' && (inIntake(fileInfo) || inArchive(fileInfo))

	// Nextcloud 35 and later: the Files app reads tabs registered through
	// @nextcloud/files (registerSidebarTab), which keeps them in this shared
	// scope. Each tab is a web component that gets the selected node as a property.
	const TAG = 'taskpath-files-sidebar-tab'
	const asFileInfo = (node) => node && {
		id: node.fileid,
		path: node.dirname,
		name: node.basename,
		type: node.type === 'folder' ? 'dir' : 'file',
	}

	function registerTab() {
		if (!window.customElements.get(TAG)) {
			window.customElements.define(TAG, class extends HTMLElement {
				set node(node) {
					this._node = node
					if (this.isConnected) this.show()
				}

				get node() {
					return this._node
				}

				connectedCallback() {
					this.show()
				}

				disconnectedCallback() {
					clearTimeout(this._tab?.timer)
				}

				// The Files app also sets "view", "folder" and "active" on this
				// element, so the tab's own state lives under another name.
				show() {
					const fileInfo = asFileInfo(this._node)
					if (!fileInfo || this._tab?.fileInfo?.id === fileInfo.id) return
					this._tab ??= new TabView(this)
					this._tab.load(fileInfo)
				}
			})
		}
		window._nc_files_scope ??= {}
		window._nc_files_scope.v4_0 ??= {}
		const tabs = (window._nc_files_scope.v4_0.filesSidebarTabs ??= new Map())
		if (tabs.has('taskpath')) return
		tabs.set('taskpath', {
			id: 'taskpath',
			displayName: t('Taskpath'),
			iconSvgInline: ICON,
			order: 90,
			tagName: TAG,
			enabled: ({ node }) => available(asFileInfo(node)),
		})
	}

	// Nextcloud 33 and 34: the legacy OCA.Files.Sidebar API.
	function registerLegacyTab(Sidebar) {
		let view = null
		Sidebar.registerTab(new Sidebar.Tab({
			id: 'taskpath',
			name: t('Taskpath'),
			iconSvg: ICON,
			enabled: available,
			mount(root, fileInfo) {
				view = new TabView(root)
				view.load(fileInfo)
			},
			update(fileInfo) {
				view?.load(fileInfo)
			},
			destroy() {
				clearTimeout(view?.timer)
				view = null
			},
		}))
	}

	window.addEventListener('DOMContentLoaded', () => {
		const Sidebar = window.OCA?.Files?.Sidebar
		if (Sidebar?.registerTab && Sidebar.Tab) registerLegacyTab(Sidebar)
		else registerTab()
	})
})()
