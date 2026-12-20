/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, test } from 'vitest'
import { bytesToMebibytes, isPositiveInteger, mebibytesToBytes } from '../../util/staticSiteLimits.js'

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
