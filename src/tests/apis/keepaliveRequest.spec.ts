/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { keepaliveOcsRequest } from '../../apis/keepaliveRequest.ts'

vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'csrf-token' }))

describe('keepaliveOcsRequest', () => {
	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('sends an authenticated OCS request with keepalive', async () => {
		const fetch = vi.fn().mockResolvedValue(new Response(null, { status: 200 }))
		vi.stubGlobal('fetch', fetch)

		await keepaliveOcsRequest('DELETE', '/ocs/v2.php/apps/collectives/api/v1.0/collectives/1/shares/token')

		expect(fetch).toHaveBeenCalledExactlyOnceWith('/ocs/v2.php/apps/collectives/api/v1.0/collectives/1/shares/token', {
			method: 'DELETE',
			keepalive: true,
			headers: {
				Accept: 'application/json',
				'OCS-APIRequest': 'true',
				requesttoken: 'csrf-token',
			},
		})
	})

	it('throws if the request fails', async () => {
		vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { status: 403, statusText: 'Forbidden' })))

		await expect(keepaliveOcsRequest('PUT', '/ocs/v2.php/apps/circles/circles/abc/leave'))
			.rejects.toThrow('Request failed: 403 Forbidden')
	})
})
