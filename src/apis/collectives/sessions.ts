/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { sessionClose, sessionCreate, sessionSync } from '../../client/sdk.gen.ts'
import { clientOptions } from './clientOptions.ts'

/**
 * Create a new session for the current user
 *
 * @param collectiveId - ID of the collective
 */
export function createSession(collectiveId: number) {
	return sessionCreate(clientOptions({ path: { collectiveId } }))
}

/**
 * Update an existing session for the current user
 *
 * @param collectiveId - ID of the collective
 * @param token - Session token
 */
export function updateSession(collectiveId: number, token: string) {
	return sessionSync(clientOptions({
		path: { collectiveId },
		body: { token },
	}))
}

/**
 * Close a session for the current user
 *
 * @param collectiveId - ID of the collective
 * @param token - Session token
 */
export function closeSession(collectiveId: number, token: string) {
	return sessionClose(clientOptions({
		path: { collectiveId },
		query: { token },
	}))
}
