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
		// Lines are validated again by the server; a malformed line is sent as-is so it is rejected there.
		data.evidence = String(data.evidence || '').split('\n').map((s) => s.trim()).filter((s) => s !== '').map((line) => {
			const parts = line.split(':')
			const [company, country, currency, precision, region, catalogCurrency, catalogPrecision] = parts
			const evidence = { company, country, currency, precision, region: region || '' }
			if (parts.length === 7) Object.assign(evidence, { catalogCurrency, catalogPrecision })
			else if (parts.length !== 4 && parts.length !== 5) evidence.invalid = true
			return evidence
		})
		return data
	}
	// A network failure resolves to null so the previous result never stays on screen as if current.
	const post = async (path, body) => {
		try {
			return await fetch(url(path), { method: 'POST', headers: headers(), body: JSON.stringify(body || {}) })
		} catch (e) {
			return null
		}
	}
	const parse = async (response) => {
		try {
			const body = await response.clone().json()
			return body !== null && typeof body === 'object' ? body : {}
		} catch (e) {
			return {}
		}
	}
	const json = async (response) => {
		if (response === null) {
			show({ error: 'network_error' })
			return
		}
		const body = await parse(response)
		show(response.ok ? body : { error: body.error || 'request_failed', problems: body.problems })
	}

	let reviewedRevision = ''
	// Submission stays disabled until this handler exists, so a native GET/POST can never carry the password.
	form.addEventListener('submit', (event) => event.preventDefault())
	form.addEventListener('submit', async (event) => {
		event.preventDefault()
		reviewedRevision = ''
		const response = await post('/connection', fields())
		if (response !== null) {
			form.elements.password.value = ''
		}
		await json(response)
	})
	const submit = form.querySelector('[data-lfa-submit]')
	if (submit) {
		submit.disabled = false
	}
	root.addEventListener('click', async (event) => {
		const action = event.target && event.target.dataset ? event.target.dataset.lfa : undefined
		if (!action) {
			return
		}
		if (action === 'export') {
			if (!reviewedRevision) {
				show({ error: 'preview_required' })
				return
			}
			const response = await post('/connection/export', { revision: reviewedRevision })
			if (response === null || !response.ok) {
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
			inventory: ['/connection/inventory'],
			preview: ['/connection/preview'],
			'remove-password': ['/connection/remove', { scope: 'password' }],
			'remove-all': ['/connection/remove', { scope: 'all' }],
		}
		if (map[action]) {
			const response = await post(map[action][0], map[action][1])
			if (action === 'preview') {
				const body = response === null ? {} : await parse(response)
				reviewedRevision = response !== null && response.ok && typeof body.revision === 'string' ? body.revision : ''
			} else {
				reviewedRevision = ''
			}
			await json(response)
		}
	})
})()
