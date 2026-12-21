/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { describe, expect, test, vi } from 'vitest'
import { getStaticSiteAddressPrefix, isValidSlug } from '../../util/staticSiteSlug.js'

vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn() }))

describe('isValidSlug', () => {
	test.each(['abc', 'a-b-c', 'team-2026'])('accepts %s', (slug) => {
		expect(isValidSlug(slug)).toBe(true)
	})

	test.each(['', 'My-Site', 'my site', 'my_site', 'über', '-abc', 'abc-', 'a--b', 'a'.repeat(65)])('rejects %s', (slug) => {
		expect(isValidSlug(slug)).toBe(false)
	})
})

describe('getStaticSiteAddressPrefix', () => {
	test.each([
		['https://sites.example.org/sites/', 'https://sites.example.org/sites/'],
		['https://sites.example.org/sites', 'https://sites.example.org/sites/'],
		['https://sites.example.org/sites//', 'https://sites.example.org/sites/'],
	])('turns %j into %j', (baseUrl, prefix) => {
		vi.mocked(loadState).mockReturnValueOnce(baseUrl)
		expect(getStaticSiteAddressPrefix()).toBe(prefix)
	})
})
