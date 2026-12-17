/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createRandomUser } from '@nextcloud/e2e-test-server/playwright'
import { expect, mergeTests } from '@playwright/test'
import { test as createCollectiveTest } from '../support/fixtures/create-collectives.ts'
import { test as navigationTest } from '../support/fixtures/navigation.ts'
import { loginAsUser } from '../support/fixtures/random-user.ts'
import { test as titleBarTest } from '../support/fixtures/titleBar.ts'
import { randomString } from '../support/helpers/randomString.ts'
import { deleteCollectiveOrTeam } from '../support/helpers/teams.ts'
import { apiUrl, ocsHeaders } from '../support/helpers/urls.ts'
import { NavigationSection } from '../support/sections/NavigationSection.ts'

const test = mergeTests(createCollectiveTest, navigationTest, titleBarTest)

const specialCharsTest = test.extend({
	// eslint-disable-next-line no-empty-pattern
	collectiveConfigs: async ({}, use) => use([
		{ name: 'many !@#$%^&()_ special chars 🚀' },
	]),
})

test.describe('Collective', () => {
	test('Can create a collective with members', async ({ collective, page, navigation, titleBar }) => {
		const name = `Created just now ${randomString()}`
		const members = [await createRandomUser(), await createRandomUser()]
		await collective.openCollective()

		try {
			await navigation.openNewCollectiveDialog()
			// The dialog name changes when advancing to the member picker
			const dialog = page.getByRole('dialog')
			await dialog.getByRole('textbox', { name: 'Name of the collective' }).fill(name)
			await dialog.getByRole('button', { name: 'Add members' }).click()
			const memberSearch = dialog.getByRole('textbox', { name: 'Search accounts, groups, teams' })
			for (const member of members) {
				await memberSearch.fill(member.userId)
				await dialog.getByRole('button', { name: member.userId, exact: true }).click()
				await expect(dialog.locator('.selected-members')).toContainText(member.userId)
			}
			await dialog.getByRole('button', { name: 'Create', exact: true }).click()

			await expect(titleBar.title).toHaveValue(name)
			await expect(titleBar.title).toBeDisabled()
			const heading = page.locator('[data-cy-collectives="reader"] .ProseMirror h1')
			await expect(heading).toContainText('Welcome')
			await expect(heading).toContainText(name)
			await expect(page.locator('.page-list-headerbar').getByRole('button', { name: 'Add a page' }))
				.toBeVisible()
		} finally {
			await deleteCollectiveOrTeam({ name, page })
		}
	})

	test('Member can leave collective and undo', async ({ collective, browser, baseURL }) => {
		const name = collective.data.name
		const memberPage = await loginAsUser(browser, baseURL, await collective.addMember())
		const navigation = new NavigationSection(memberPage)
		await memberPage.goto(`/index.php/apps/collectives/${collective.getCollectiveUrlPart()}`)

		await navigation.clickCollectiveMenu(name, 'Leave collective')
		await navigation.openCollectiveSelector()
		await expect(navigation.getCollectiveItem(name)).toBeHidden()

		await memberPage.getByRole('alert')
			.filter({ hasText: `You left collective ${name}` })
			.getByRole('button', { name: 'Undo' })
			.click()
		// Clicking the toast closes the selector, wait for it before opening it again
		await expect(memberPage.locator('.collective-selector-list')).toBeHidden()
		await navigation.openCollectiveSelector()
		await expect(navigation.getCollectiveItem(name)).toBeVisible()

		const leaveResponse = memberPage.waitForResponse(
			(response) => response.request().method() === 'PUT'
				&& response.url().endsWith(`/apps/circles/circles/${collective.data.circleId}/leave`),
			// The collective is left after an undo period of 10 seconds
			{ timeout: 20000 },
		)
		await navigation.clickCollectiveMenu(name, 'Leave collective')
		await navigation.openCollectiveSelector()
		await expect(navigation.getCollectiveItem(name)).toBeHidden()
		expect((await leaveResponse).ok()).toBe(true)
		await expect(navigation.getCollectiveItem(name)).toHaveCount(0)

		await memberPage.close()
	})

	test('Member leaves collective right away when leaving the page', async ({ collective, browser, baseURL }) => {
		const name = collective.data.name
		const memberPage = await loginAsUser(browser, baseURL, await collective.addMember())
		const navigation = new NavigationSection(memberPage)
		await memberPage.goto(`/index.php/apps/collectives/${collective.getCollectiveUrlPart()}`)

		await navigation.clickCollectiveMenu(name, 'Leave collective')
		await expect(memberPage.getByRole('alert').filter({ hasText: `You left collective ${name}` })).toBeVisible()
		await memberPage.goto('about:blank')

		// Well before the undo period of 10 seconds
		await expect.poll(async () => {
			const response = await memberPage.request.get(apiUrl('v1.0', 'collectives'), { headers: ocsHeaders, failOnStatusCode: true })
			const json = await response.json()
			return json.ocs.data.collectives.some((c: { id: number }) => c.id === collective.data.id)
		}, { timeout: 5000 }).toBe(false)

		await memberPage.close()
	})

	test('Member leaves collective right away when the page gets hidden', async ({ collective, browser, baseURL }) => {
		const name = collective.data.name
		const memberPage = await loginAsUser(browser, baseURL, await collective.addMember())
		const navigation = new NavigationSection(memberPage)
		await memberPage.goto(`/index.php/apps/collectives/${collective.getCollectiveUrlPart()}`)

		await navigation.clickCollectiveMenu(name, 'Leave collective')
		const toast = memberPage.getByRole('alert').filter({ hasText: `You left collective ${name}` })
		await expect(toast).toBeVisible()

		// Simulate switching to another browser tab
		await memberPage.evaluate(() => {
			Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true })
			document.dispatchEvent(new Event('visibilitychange'))
		})

		// Undo isn't offered anymore once the collective got left
		await expect(toast).toHaveCount(0)
		await expect.poll(async () => {
			const response = await memberPage.request.get(apiUrl('v1.0', 'collectives'), { headers: ocsHeaders, failOnStatusCode: true })
			const json = await response.json()
			return json.ocs.data.collectives.some((c: { id: number }) => c.id === collective.data.id)
		}, { timeout: 5000 }).toBe(false)

		await memberPage.close()
	})

	test('Last member cannot leave collective', async ({ collective, page }) => {
		await collective.openCollective()
		await page.getByRole('button', { name: 'Collective actions' }).click()
		const popover = page.locator('.action-item__popper:visible')
		await expect(popover.getByRole('button', { name: 'Settings', exact: true })).toBeVisible()
		await expect(popover.getByRole('button', { name: 'Leave collective' })).toHaveCount(0)
	})

	test('Reloading keeps the collective open', async ({ collective, page, titleBar }) => {
		await collective.openCollective()
		await expect(titleBar.title).toHaveValue(collective.data.name)
		await page.reload()
		await expect(titleBar.title).toHaveValue(collective.data.name)
	})
})

specialCharsTest.describe('Collective with special chars', () => {
	specialCharsTest('Can handle special chars in collective name', async ({ collective, titleBar }) => {
		await collective.openCollective()
		await expect(collective.page).toHaveTitle(`${collective.data.name} - Collectives - Nextcloud`)
		await expect(titleBar.title).toHaveValue(collective.data.name)
	})
})
