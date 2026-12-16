/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { collectivePagePath } from '../../util/collectivePagePath.ts'

describe('collectivePagePath', () => {
	it('returns the collective path for the landing page', () => {
		const landingPage = { id: 10, parentId: 0, slug: '', title: 'Landing page' }
		expect(collectivePagePath('/Collective-1', landingPage)).toBe('/Collective-1')
	})

	it('uses slug and id for pages with a slug', () => {
		const page = { id: 12, parentId: 10, slug: 'my-page', title: 'My page' }
		expect(collectivePagePath('/Collective-1', page)).toBe('/Collective-1/my-page-12')
	})

	it('uses the encoded title for pages without a slug', () => {
		const page = { id: 12, parentId: 10, slug: null, title: 'My page?' }
		expect(collectivePagePath('/Collective-1', page)).toBe('/Collective-1/My%20page%3F')
	})
})
