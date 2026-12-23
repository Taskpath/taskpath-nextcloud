// PROBE for design 0083. Not product code.
(function () {
	const log = (m) => { document.getElementById('probe-log').textContent += m + '\n' }
	const token = () => document.head.dataset.requesttoken
	const url = OC.generateUrl('/apps/taskpath/open')
	async function mint(delay = 0) {
		const r = await fetch(url, {
			method: 'POST',
			headers: { requesttoken: token(), 'Content-Type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({ format: 'json', return_to: '/landing', delay }),
		})
		log('mint ' + r.status)
		return r.json()
	}
	function submit(action, ticket, target) {
		const f = document.createElement('form')
		f.method = 'post'; f.action = action; f.target = target
		const i = document.createElement('input')
		i.type = 'hidden'; i.name = 'ticket'; i.value = ticket
		f.appendChild(i); document.body.appendChild(f); f.submit()
	}
	window.addEventListener('DOMContentLoaded', () => {
		document.getElementById('probe-b').addEventListener('click', async () => {
			log('B click')
			try {
				const { action, ticket } = await mint()
				submit(action, ticket, '_blank')
				log('B submitted')
			} catch (e) { log('B failed: ' + e) }
		})
		document.getElementById('probe-b-slow').addEventListener('click', async () => {
			log('B-slow click')
			try {
				const { action, ticket } = await mint(6)
				submit(action, ticket, '_blank')
				log('B-slow submitted')
			} catch (e) { log('B-slow failed: ' + e) }
		})
		document.getElementById('probe-c').addEventListener('click', async () => {
			const w = window.open('about:blank', 'taskpath-c')
			log('C window ' + (w ? 'opened' : 'blocked'))
			try {
				const { action, ticket } = await mint()
				submit(action, ticket, 'taskpath-c')
				log('C submitted')
			} catch (e) { log('C failed: ' + e) }
		})
	})
})()
