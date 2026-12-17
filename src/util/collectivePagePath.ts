/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { PageInfo } from '../types.ts'

/**
 * Get the route path of a page, with the landing page living at the collective path itself.
 *
 * @param collectivePath Route path of the collective, e.g. `/Collective-1`
 * @param page Page to get the route path for
 */
export function collectivePagePath(collectivePath: string, page: Pick<PageInfo, 'id' | 'parentId' | 'slug' | 'title'>): string {
	if (page.parentId === 0) {
		return collectivePath
	}

	const pagePath = page.slug
		? `${page.slug}-${page.id}`
		: encodeURIComponent(page.title)
	return `${collectivePath}/${pagePath}`
}
