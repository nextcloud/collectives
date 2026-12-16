/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { scrollToPage } from '../../util/scrollToElement.js'

class FakeElement {
	top: number
	bottom: number
	children: Record<string, FakeElement>
	scrollIntoView = vi.fn()

	constructor(top: number, bottom: number, children: Record<string, FakeElement> = {}) {
		this.top = top
		this.bottom = bottom
		this.children = children
	}

	getBoundingClientRect() {
		return { top: this.top, bottom: this.bottom }
	}

	querySelector(selector: string) {
		return this.children[selector] ?? null
	}
}

describe('scrollToPage', () => {
	let elements: Record<string, FakeElement>

	beforeEach(() => {
		elements = {}
		vi.stubGlobal('Element', FakeElement)
		vi.stubGlobal('window', { innerHeight: 800 })
		vi.stubGlobal('document', { getElementById: (id: string) => elements[id] ?? null })
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('scrolls the entry row of a page that is out of view', () => {
		const entry = new FakeElement(2200, 2234)
		elements['page-1'] = new FakeElement(2200, 2234, { '.app-navigation-entry': entry })

		scrollToPage(1)

		expect(entry.scrollIntoView).toHaveBeenCalledWith({ behavior: 'auto', block: 'center', inline: 'nearest' })
		expect(elements['page-1'].scrollIntoView).not.toHaveBeenCalled()
	})

	it('does not scroll a visible page whose expanded subpages overflow the viewport', () => {
		const entry = new FakeElement(266, 300)
		elements['page-1'] = new FakeElement(266, 1300, { '.app-navigation-entry': entry })

		scrollToPage(1)

		expect(entry.scrollIntoView).not.toHaveBeenCalled()
		expect(elements['page-1'].scrollIntoView).not.toHaveBeenCalled()
	})

	it('falls back to the list item if it has no entry row', () => {
		elements['page-1'] = new FakeElement(-100, -66)

		scrollToPage(1)

		expect(elements['page-1'].scrollIntoView).toHaveBeenCalled()
	})
})
