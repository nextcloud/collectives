/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'

const BYTES_PER_MEBIBYTE = 1024 * 1024

// 1 TiB, keeps the size in bytes far below the integer limits of JavaScript and PHP
export const STATIC_SITE_MAX_SIZE_LIMIT_MEBIBYTES = 1024 * 1024

/**
 * @param {number} bytes size in bytes
 * @return {number} size in MiB, rounded down to whole MiB
 */
export function bytesToMebibytes(bytes) {
	return Math.floor(bytes / BYTES_PER_MEBIBYTE)
}

/**
 * @param {number} mebibytes size in MiB
 * @return {number} size in bytes
 */
export function mebibytesToBytes(mebibytes) {
	return mebibytes * BYTES_PER_MEBIBYTE
}

/**
 * @param {string|number} value the value of a number input
 * @param {number} max the largest accepted value
 * @return {boolean} whether the value is an integer between 1 and max
 */
export function isPositiveInteger(value, max = Number.MAX_SAFE_INTEGER) {
	return /^\d+$/.test(String(value).trim()) && Number(value) >= 1 && Number(value) <= max
}

/**
 * @return {number} the configured maximum number of websites per collective, at least 1
 */
export function getStaticSiteMaxCount() {
	return Math.max(1, loadState('collectives', 'static_site_max_count'))
}

/**
 * Websites being deleted don't count, like in the backend.
 *
 * @param {Array<{status: string}>} staticSites static sites of the collective
 * @param {number} maxCount maximum number of websites per collective
 * @return {boolean} whether no further website may be created
 */
export function isStaticSiteMaxCountReached(staticSites, maxCount) {
	return staticSites.filter((staticSite) => staticSite.status !== 'deleting').length >= maxCount
}
