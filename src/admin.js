/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function () {
	'use strict'
	const root = document.getElementById('librefinance-akaunting-db')
	if (!root) {
		return
	}
	const form = root.querySelector('#lfa-form')
	const out = root.querySelector('#lfa-output')
	const url = (path) => OC.generateUrl('/apps/librefinance_akaunting' + path)
	const headers = () => ({ 'Content-Type': 'application/json', requesttoken: OC.requestToken })
	const show = (value) => { out.textContent = typeof value === 'string' ? value : JSON.stringify(value, null, 2) }
	const fields = () => {
		const data = Object.fromEntries(new FormData(form).entries())
		data.companies = String(data.companies || '').split(',').map((s) => s.trim()).filter((s) => s !== '')
		return data
	}
	const post = async (path, body) => fetch(url(path), { method: 'POST', headers: headers(), body: JSON.stringify(body || {}) })
	const json = async (response) => {
		const body = await response.json()
		show(response.ok ? body : { error: body.error || 'request_failed', problems: body.problems })
	}

	form.addEventListener('submit', async (event) => {
		event.preventDefault()
		const response = await post('/connection', fields())
		form.elements.password.value = ''
		await json(response)
	})
	root.addEventListener('click', async (event) => {
		const action = event.target && event.target.dataset ? event.target.dataset.lfa : undefined
		if (!action) {
			return
		}
		if (action === 'export') {
			const response = await post('/connection/export')
			if (!response.ok) {
				await json(response)
				return
			}
			const link = document.createElement('a')
			link.href = URL.createObjectURL(await response.blob())
			link.download = 'akaunting-neutral-bundle.json'
			link.click()
			URL.revokeObjectURL(link.href)
			show('Bundle downloaded. Supply it to the LibreFinance import review.')
			return
		}
		const map = {
			test: ['/connection/test'],
			companies: ['/connection/companies'],
			preview: ['/connection/preview'],
			'remove-password': ['/connection/remove', { scope: 'password' }],
			'remove-all': ['/connection/remove', { scope: 'all' }],
		}
		if (map[action]) {
			await json(await post(map[action][0], map[action][1]))
		}
	})
})()
