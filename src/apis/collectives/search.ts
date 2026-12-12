/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { searchSearchRecentPages } from '../../client/sdk.gen.ts'
import { clientOptions } from './clientOptions.ts'

/**
 * Search recent pages across collectives
 *
 * @param query - the search query
 */
export function searchRecentPages(query: string) {
	return searchSearchRecentPages(clientOptions({ query: { query } }))
}
