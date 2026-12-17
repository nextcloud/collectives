/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError, TOAST_UNDO_TIMEOUT } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { useLocalStorage } from '@vueuse/core'
import { defineStore } from 'pinia'
import * as api from '../apis/collectives/index.js'
import { flushOnPageHide, PendingActions } from '../util/pendingActions.ts'
import { useCollectivesStore } from './collectives.js'
import { useRootStore } from './root.js'

const STORE_PREFIX = 'collectives/pinia/shares/'

const pendingDeletions = new PendingActions(TOAST_UNDO_TIMEOUT)
flushOnPageHide(pendingDeletions)

export const useSharesStore = defineStore('shares', {
	state: () => ({
		allShares: useLocalStorage(STORE_PREFIX + 'allShares', {}),
		// IDs of pages per collective whose shares got loaded, 0 for the collective itself
		loadedPageIds: useLocalStorage(STORE_PREFIX + 'loadedPageIds', {}),
		pendingDeletionIds: [],
	}),

	getters: {
		collectiveId() {
			const collectivesStore = useCollectivesStore()
			return collectivesStore.currentCollective.id
		},

		shares: (state) => {
			return (state.allShares[state.collectiveId] || [])
				.filter((s) => !state.pendingDeletionIds.includes(s.id))
		},

		sharesByPageId: (state) => {
			return (pageId) => state.shares.filter((s) => s.pageId === pageId)
		},

		sharesLoaded: (state) => {
			return (pageId) => state.loadedPageIds[state.collectiveId]?.includes(pageId) ?? false
		},
	},

	actions: {
		/**
		 * Get shares of a page
		 *
		 * @param {number} pageId ID of the page, 0 for the collective itself
		 */
		async getShares(pageId) {
			const rootStore = useRootStore()
			rootStore.load(`shares-${pageId}`)
			// Remember this.collectiveId from before the await to avoid a race condition.
			// Another collective may have been opened in the meantime.
			const collectiveId = this.collectiveId
			try {
				const response = await api.getShares(collectiveId, pageId)
				const otherPagesShares = (this.allShares[collectiveId] ?? []).filter((s) => s.pageId !== pageId)
				this.allShares[collectiveId] = [...otherPagesShares, ...response.data.ocs.data]
				const loadedPageIds = this.loadedPageIds[collectiveId] ?? []
				if (!loadedPageIds.includes(pageId)) {
					this.loadedPageIds[collectiveId] = [...loadedPageIds, pageId]
				}
			} finally {
				rootStore.done(`shares-${pageId}`)
			}
		},

		_addOrUpdateShareState(share) {
			if (!this.allShares[this.collectiveId]) {
				this.allShares[this.collectiveId] = []
			}
			const shares = this.allShares[this.collectiveId]
			const idx = shares.findIndex((s) => s.id === share.id)
			if (idx === -1) {
				shares.unshift(share)
			} else {
				shares.splice(idx, 1, share)
			}
		},

		/**
		 * Create a public collective/page share
		 *
		 * @param {object} object the property object
		 * @param {number} object.collectiveId ID of the collective to be shared
		 * @param {number} object.pageId ID of the page to be shared
		 * @param {string} object.password optional password for the share
		 */
		async createShare({ collectiveId, pageId = 0, password }) {
			const rootStore = useRootStore()
			rootStore.load('share')
			const response = pageId
				? await api.createPageShare(collectiveId, pageId, password)
				: await api.createCollectiveShare(collectiveId, password)
			this._addOrUpdateShareState(response.data.ocs.data)
			rootStore.done('share')
		},

		/**
		 * Update a public collective/page share
		 *
		 * @param {object} share the share to be updated
		 */
		async updateShare(share) {
			const rootStore = useRootStore()
			rootStore.load('share')
			const response = await api.updateShare(share)
			this._addOrUpdateShareState(response.data.ocs.data)
			rootStore.done('share')
		},

		/**
		 * Hide a public collective/page share and delete it once it can't be undone anymore
		 *
		 * The deletion runs early if the page gets hidden or closed.
		 *
		 * @param {object} share the share to be deleted
		 * @param {string} message message of the undo toast
		 */
		deleteShareWithUndo(share, message) {
			if (!this.pendingDeletionIds.includes(share.id)) {
				this.pendingDeletionIds.push(share.id)
			}
			pendingDeletions.scheduleWithUndo(
				share.id,
				message,
				(unloading) => this._deleteShare(share, unloading),
				() => this._removePendingDeletionId(share.id),
			)
		},

		async _deleteShare(share, unloading) {
			try {
				if (unloading) {
					await api.deleteShareKeepalive(share)
				} else {
					await api.deleteShare(share)
				}
				const shares = this.allShares[share.collectiveId]
				const idx = shares?.findIndex((s) => s.id === share.id) ?? -1
				if (idx !== -1) {
					shares.splice(idx, 1)
				}
			} catch (error) {
				console.error('Failed to unshare', error)
				const responseError = error.response?.data?.ocs?.meta?.message ?? ''
				showError(t('collectives', 'Failed to unshare: {responseError}', { responseError }))
			} finally {
				this._removePendingDeletionId(share.id)
			}
		},

		_removePendingDeletionId(id) {
			const idx = this.pendingDeletionIds.indexOf(id)
			if (idx !== -1) {
				this.pendingDeletionIds.splice(idx, 1)
			}
		},
	},
})
