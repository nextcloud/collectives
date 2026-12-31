/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
const { registerWidget, registerCustomPickerElement, loaded } = vi.hoisted(() => ({
	registerWidget: vi.fn(),
	registerCustomPickerElement: vi.fn(),
	loaded: vi.fn(),
}))
vi.mock('@nextcloud/vue/components/NcRichText', () => ({
	registerWidget,
	registerCustomPickerElement,
	NcCustomPickerRenderResult: class {},
}))
vi.mock('../views/PagePicker.vue', () => {
	loaded('picker')
	return { __esModule: true, default: () => null }
})
vi.mock('../views/PageReferenceWidget.vue', () => {
	loaded('widget')
	return { __esModule: true, default: () => null }
})
// Render the async Vue root without a browser DOM.
vi.mock(import('vue'), async (importOriginal) => {
	const vue = await importOriginal()
	const { renderToString } = await import('vue/server-renderer')
	return {
		...vue,
		createApp(component: Parameters<typeof vue.createApp>[0]) {
			const app = vue.createSSRApp(component)
			return Object.assign(app, { mount: () => renderToString(app) })
		},
	}
})
describe('Collectives references', () => {
	it.each([
		['picker', registerCustomPickerElement],
		['widget', registerWidget],
	] as const)('loads only the %s when requested', async (view, register) => {
		vi.resetModules()
		vi.clearAllMocks()
		await import('../reference.ts')
		expect(loaded).not.toHaveBeenCalled()
		const [, render] = register.mock.calls[0]!
		render({}, {})
		await vi.dynamicImportSettled()
		expect(loaded).toHaveBeenCalledExactlyOnceWith(view)
	})
})
