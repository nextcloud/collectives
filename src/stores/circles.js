/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { showError, TOAST_UNDO_TIMEOUT } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { useLocalStorage } from '@vueuse/core'
import { defineStore } from 'pinia'
import { keepaliveOcsRequest } from '../apis/keepaliveRequest.ts'
import { circlesMemberTypes } from '../constants.js'
import { sortMembersByLevelAndType } from '../util/circles.ts'
import { flushOnPageHide, PendingActions } from '../util/pendingActions.ts'
import { useCollectivesStore } from './collectives.js'
import { useRootStore } from './root.js'

const STORE_PREFIX = 'collectives/pinia/circles/'

const pendingLeaves = new PendingActions(TOAST_UNDO_TIMEOUT)
flushOnPageHide(pendingLeaves)

export const useCirclesStore = defineStore('circles', {
	state: () => ({
		circles: useLocalStorage(STORE_PREFIX + 'circles', []),
		circlesMembers: {},
		circlesMembersFullyLoaded: {},
		circlesMembersPending: {},
	}),

	getters: {
		availableCircles(state) {
			const collectivesStore = useCollectivesStore()
			return state.circles
				.filter((circle) => circle.initiator) // only circles I am a member of
				.filter((circle) => {
					const matchCircleId = (c) => {
						return (c.circleId === circle.id)
					}
					const alive = collectivesStore.collectives.find(matchCircleId)
					const trashed = collectivesStore.trashCollectives.find(matchCircleId)
					return !alive && !trashed
				})
		},

		currentCircleMembers: (state) => {
			const collectivesStore = useCollectivesStore()
			const currentCircleId = collectivesStore.currentCollective?.circleId
			return state.circlesMembers[currentCircleId]
		},

		circleMembers: (state) => (circleId) => state.circlesMembers[circleId] || [],

		currentCircleMembersSorted: (state) => state.currentCircleMembers.toSorted(sortMembersByLevelAndType),

		circleMembersSorted: (state) => (circleId) => {
			return state.circleMembers(circleId)
				.toSorted(sortMembersByLevelAndType)
		},

		currentCircleUserMembersSorted: (state) => {
			const users = {}
			for (const member of state.currentCircleMembersSorted) {
				if (member.userType === circlesMemberTypes.TYPE_USER) {
					users[member.userId] = member.displayName
				}
			}
			return users
		},

		circleMembersFullyLoaded: (state) => (circleId) => state.circlesMembersFullyLoaded[circleId] || false,

		currentCircleMembersFullyLoaded: (state) => {
			const collectivesStore = useCollectivesStore()
			const currentCircleId = collectivesStore.currentCollective?.circleId
			return state.circlesMembersFullyLoaded[currentCircleId] || false
		},
	},

	actions: {
		deleteCircleForCollectiveFromState(collective) {
			this.circles.splice(this.circles.findIndex((c) => c.id === collective.circleId), 1)
		},

		/**
		 * Get list of all teams
		 */
		async getCircles() {
			const rootStore = useRootStore()
			if (rootStore.isPublic) {
				return
			}
			const response = await axios.get(generateOcsUrl('apps/circles/circles'))
			this.circles = response.data.ocs.data
		},

		/**
		 * Rename a team
		 *
		 * @param {object} collective the collective with circleId and name
		 */
		async renameCircle(collective) {
			const collectivesStore = useCollectivesStore()
			const response = await axios.put(
				generateOcsUrl('apps/circles/circles/' + collective.circleId + '/name'),
				{ value: collective.name },
			)
			this.circles.splice(
				this.circles.findIndex((c) => c.id === response.data.ocs.data.id),
				1,
				response.data.ocs.data,
			)

			if (collective.id === collectivesStore.currentCollective?.id) {
				// Update page list, properties like `collectivePath` might have changed
				// TODO: use pagesStore
				// await dispatch(GET_PAGES, false)
				// await dispatch(GET_TRASH_PAGES)
			}
			collectivesStore.patchCollectiveWithCircle(response.data.ocs.data)
		},

		/**
		 * Get members of a team
		 *
		 * @param {string} circleId ID of the team
		 * @param {number} limit Limit of members to fetch, 0 for all members
		 */
		async getCircleMembers(circleId, limit = 0) {
			// Skip if already fully loaded or request is pending
			if (this.circlesMembersFullyLoaded[circleId] || this.circlesMembersPending[circleId]) {
				return
			}
			this.circlesMembersPending[circleId] = true
			try {
				const response = await axios.get(generateOcsUrl(`apps/circles/circles/${circleId}/members?fullDetails=true&limit=${limit}`))
				this.circlesMembers[circleId] = response.data.ocs.data
				if (limit === 0) {
					this.circlesMembersFullyLoaded[circleId] = true
				}
			} finally {
				this.circlesMembersPending[circleId] = false
			}
		},

		/**
		 * Add a single member to a team
		 *
		 * @param {object} params the params object
		 * @param {string} params.circleId ID of the team
		 * @param {string} params.userId User ID of the member to be added
		 * @param {number} params.type Type of the member to be added
		 */
		async addMemberToCircle({ circleId, userId, type }) {
			const response = await axios.post(
				generateOcsUrl('apps/circles/circles/' + circleId + '/members'),
				{ userId, type },
			)
			if (this.circlesMembers[circleId]) {
				this.circlesMembers[circleId].push(response.data.ocs.data)
			}
			return response.data.ocs.data
		},

		/**
		 * Add multiple members to a team
		 *
		 * @param {object} params the params object
		 * @param {string} params.circleId ID of the team
		 * @param {object} params.members Object with members to be added
		 */
		async addMembersToCircle({ circleId, members }) {
			const response = await axios.post(
				generateOcsUrl('apps/circles/circles/' + circleId + '/members/multi'),
				{ members },
			)
			return response.data.ocs.data
		},

		/**
		 * Remove a single member to a team
		 *
		 * @param {object} params the params object
		 * @param {string} params.circleId ID of the team
		 * @param {string} params.memberId Team member ID of the member to be removed
		 */
		async removeMemberFromCircle({ circleId, memberId }) {
			const response = await axios.delete(generateOcsUrl('apps/circles/circles/' + circleId + '/members/' + memberId))
			if (this.circlesMembers[circleId]) {
				this.circlesMembers[circleId] = this.circlesMembers[circleId].filter((m) => m.id !== memberId)
			}
			return response.data.ocs.data
		},

		/**
		 * Change a member level in a team
		 *
		 * @param {object} params the params object
		 * @param {string} params.circleId ID of the team
		 * @param {string} params.memberId Team member ID of the member to be changed
		 * @param {number} params.level Level of the member to be changed
		 */
		async changeCircleMemberLevel({ circleId, memberId, level }) {
			const response = await axios.put(
				generateOcsUrl('apps/circles/circles/' + circleId + '/members/' + memberId + '/level'),
				{ level },
			)
			if (this.circlesMembers[circleId]) {
				const member = this.circlesMembers[circleId].find((m) => m.id === memberId)
				if (member) {
					member.level = level
				}
			}
			return response.data.ocs.data
		},

		/**
		 * Leave a team with given collective
		 *
		 * @param {object} collective the collective with id and circleId
		 */
		/**
		 * Hide a collective and leave its circle once it can't be undone anymore
		 *
		 * Leaving runs early if the page gets hidden or closed.
		 *
		 * @param {object} collective the collective to leave
		 * @param {string} message message of the undo toast
		 */
		leaveCircleWithUndo(collective, message) {
			const collectivesStore = useCollectivesStore()
			collectivesStore.markCollectiveDeleted(collective)
			pendingLeaves.scheduleWithUndo(
				collective.id,
				message,
				(unloading) => this._leaveCircle(collective, unloading),
				() => collectivesStore.unmarkCollectiveDeleted(collective),
			)
		},

		async _leaveCircle(collective, unloading) {
			const collectivesStore = useCollectivesStore()
			const url = generateOcsUrl(`apps/circles/circles/${collective.circleId}/leave`)
			try {
				if (unloading) {
					await keepaliveOcsRequest('PUT', url)
				} else {
					await axios.put(url)
				}
			} catch (error) {
				console.error('Failed to leave collective', error)
				const errorMessage = error.response?.data?.ocs?.meta?.message ?? ''
				showError(t('collectives', 'Could not leave the collective. {errorMessage}', { errorMessage }))
				collectivesStore.unmarkCollectiveDeleted(collective)
				return
			}
			this.circles.splice(this.circles.findIndex((c) => c.id === collective.circleId), 1)
			collectivesStore.removeCollectiveFromState(collective)
		},

	},
})
