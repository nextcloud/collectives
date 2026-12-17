/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { test as createCollectiveTest } from '../support/fixtures/create-collectives.ts'
import { randomString } from '../support/helpers/randomString.ts'
import { ocsHeaders } from '../support/helpers/urls.ts'

const test = createCollectiveTest.extend({
	// eslint-disable-next-line no-empty-pattern
	collectiveConfigs: async ({}, use) => use([
		{ name: randomString(), pages: [{ title: 'Page 1' }] },
	]),
})

test.describe('Collectives dashboard widget', () => {
	test('Lists pages in the dashboard widget', async ({ collective, page }) => {
		await page.request.post('/ocs/v2.php/apps/dashboard/api/v3/layout', {
			headers: ocsHeaders,
			data: { layout: ['collectives-recent-pages'] },
			failOnStatusCode: true,
		})

		await page.goto('/index.php/apps/dashboard/')

		const panel = page.locator('.panel')
			.filter({ has: page.getByRole('heading', { name: 'Recent pages' }) })
		const items = panel.locator('.panel--content li')
		await expect(items.filter({ hasText: 'Landing page' })).toContainText(collective.data.name)
		await expect(items.filter({ hasText: 'Page 1' })).toBeVisible()
	})
})
