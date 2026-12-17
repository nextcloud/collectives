/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getRequestToken } from '@nextcloud/auth'

/**
 * Send an OCS request that outlives the page, e.g. when it gets hidden or closed
 *
 * Axios uses XMLHttpRequest, which gets aborted when the page gets closed.
 *
 * @param method HTTP method
 * @param url OCS URL
 */
export async function keepaliveOcsRequest(method: 'DELETE' | 'PUT', url: string): Promise<void> {
	const response = await fetch(url, {
		method,
		keepalive: true,
		headers: {
			Accept: 'application/json',
			'OCS-APIRequest': 'true',
			requesttoken: getRequestToken() ?? '',
		},
	})
	if (!response.ok) {
		throw new Error(`Request failed: ${response.status} ${response.statusText}`)
	}
}
