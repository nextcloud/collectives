/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'

const BYTES_PER_MEBIBYTE = 1024 * 1024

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
 * @return {boolean} whether the value is an integer of at least 1
 */
export function isPositiveInteger(value) {
	return /^\d+$/.test(String(value).trim()) && Number(value) >= 1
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
