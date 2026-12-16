/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type {
	ShareDeletePageShareData,
	ShareUpdatePageShareData,
} from '../../client/types.gen.ts'

import {
	shareCreateCollectiveShare,
	shareCreatePageShare,
	shareDeleteCollectiveShare,
	shareDeletePageShare,
	shareGetCollectiveShares,
	shareUpdateCollectiveShare,
	shareUpdatePageShare,
} from '../../client/sdk.gen.ts'
import { clientOptions } from './clientOptions.ts'

/**
 * Get shares of a collective and its pages
 *
 * @param collectiveId Id of the collective
 */
export function getShares(collectiveId: number) {
	return shareGetCollectiveShares(clientOptions({ path: { collectiveId } }))
}

/**
 * Create a public collective share
 *
 * @param collectiveId Id of the collective to be shared
 * @param password Optional password for the share
 */
export function createCollectiveShare(collectiveId: number, password?: string) {
	return shareCreateCollectiveShare(clientOptions({
		path: { collectiveId },
		body: { password },
	}))
}

/**
 * Create a public page share
 *
 * @param collectiveId Id of the collective the page belongs to
 * @param pageId Id of the page to be shared
 * @param password Optional password for the share
 */
export function createPageShare(collectiveId: number, pageId: number, password: string) {
	return shareCreatePageShare(clientOptions({
		path: { collectiveId, pageId },
		body: { password },
	}))
}

/**
 * Update a public collective share
 *
 * @param share Share to update
 */
export function updateShare(share: ShareUpdatePageShareData['body'] & ShareUpdatePageShareData['path']) {
	const options = clientOptions({
		path: share,
		body: {
			editable: share.editable,
			password: share.password ?? undefined,
			expirationDate: share.expirationDate ?? undefined,
			label: share.label ?? undefined,
		},
	})
	return share.pageId
		? shareUpdatePageShare(options)
		: shareUpdateCollectiveShare(options)
}

/**
 * Delete a public collective share
 *
 * @param share Share to update
 */
export function deleteShare(share: ShareDeletePageShareData['path']) {
	const options = clientOptions({ path: share })
	return share.pageId
		? shareDeletePageShare(options)
		: shareDeleteCollectiveShare(options)
}
