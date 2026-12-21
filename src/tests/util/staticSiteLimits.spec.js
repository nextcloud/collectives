/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { describe, expect, test, vi } from 'vitest'
import { bytesToMebibytes, getStaticSiteMaxCount, isPositiveInteger, isStaticSiteMaxCountReached, mebibytesToBytes } from '../../util/staticSiteLimits.js'

vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn() }))

describe('bytesToMebibytes', () => {
	test.each([
		[100 * 1024 * 1024, 100],
		[1024 * 1024, 1],
		[1024 * 1024 + 1, 1],
		[0, 0],
	])('converts %j bytes to %j MiB', (bytes, mebibytes) => {
		expect(bytesToMebibytes(bytes)).toBe(mebibytes)
	})
})

describe('mebibytesToBytes', () => {
	test.each([
		[100, 100 * 1024 * 1024],
		[1, 1024 * 1024],
	])('converts %j MiB to %j bytes', (mebibytes, bytes) => {
		expect(mebibytesToBytes(mebibytes)).toBe(bytes)
	})
})

describe('isPositiveInteger', () => {
	test.each([
		1,
		100,
		'1',
		'250',
	])('accepts %j', (value) => {
		expect(isPositiveInteger(value)).toBe(true)
	})

	test.each([
		0,
		'0',
		-1,
		'-1',
		1.5,
		'1.5',
		'',
		' ',
		'abc',
		'1e3',
	])('rejects %j', (value) => {
		expect(isPositiveInteger(value)).toBe(false)
	})
})

describe('isPositiveInteger with max', () => {
	test.each([
		['1', true],
		['10', true],
		['11', false],
	])('checks %j against max 10', (value, expected) => {
		expect(isPositiveInteger(value, 10)).toBe(expected)
	})
})

describe('getStaticSiteMaxCount', () => {
	test.each([
		[5, 5],
		[1, 1],
		[0, 1],
	])('turns %j into %j', (maxCount, expected) => {
		vi.mocked(loadState).mockReturnValueOnce(maxCount)
		expect(getStaticSiteMaxCount()).toBe(expected)
	})
})

describe('isStaticSiteMaxCountReached', () => {
	const site = (status) => ({ status })

	test('is not reached below the maximum', () => {
		expect(isStaticSiteMaxCountReached([site('published')], 2)).toBe(false)
	})

	test('is reached at the maximum', () => {
		expect(isStaticSiteMaxCountReached([site('published'), site('failed')], 2)).toBe(true)
	})

	test('is reached above a lowered maximum', () => {
		expect(isStaticSiteMaxCountReached([site('published'), site('published'), site('failed')], 2)).toBe(true)
	})

	test('does not count websites being deleted', () => {
		expect(isStaticSiteMaxCountReached([site('published'), site('deleting')], 2)).toBe(false)
	})
})
