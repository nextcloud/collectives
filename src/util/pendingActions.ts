/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showUndo } from '@nextcloud/dialogs'

/**
 * Runs an action. `unloading` is true if the page is about to be hidden or closed,
 * the action then has to use a request that outlives the page, e.g. `fetch()` with `keepalive`.
 */
type PendingAction = (unloading: boolean) => Promise<void>

/**
 * Actions that run after a delay unless they get cancelled in the meantime, e.g. to undo a deletion
 */
export class PendingActions<K> {
	private readonly pending = new Map<K, { action: PendingAction, timeout: ReturnType<typeof setTimeout> }>()

	constructor(private readonly delay: number) {}

	/**
	 * Schedule an action, replacing a pending action with the same key
	 *
	 * @param key Key to cancel the action
	 * @param action Action to run
	 */
	schedule(key: K, action: PendingAction): void {
		this.cancel(key)
		const timeout = setTimeout(() => this.run(key, false), this.delay)
		this.pending.set(key, { action, timeout })
	}

	/**
	 * Schedule an action and show a toast to undo it until the action runs
	 *
	 * The toast gets hidden once the action runs, also when it runs early because the page got hidden.
	 *
	 * @param key Key to cancel the action
	 * @param message Message of the undo toast
	 * @param action Action to run
	 * @param onUndo Called if the action got undone
	 */
	scheduleWithUndo(key: K, message: string, action: PendingAction, onUndo: () => void): void {
		const toast = showUndo(message, () => {
			if (this.cancel(key)) {
				onUndo()
			}
		})
		this.schedule(key, (unloading) => {
			toast.hideToast()
			return action(unloading)
		})
	}

	/**
	 * Cancel a pending action
	 *
	 * @param key Key of the action
	 * @return Whether the action was still pending
	 */
	cancel(key: K): boolean {
		const entry = this.pending.get(key)
		if (!entry) {
			return false
		}
		clearTimeout(entry.timeout)
		this.pending.delete(key)
		return true
	}

	/**
	 * Run all pending actions right away, as the page is about to be hidden or closed
	 */
	async flush(): Promise<void> {
		await Promise.all([...this.pending.keys()].map((key) => this.run(key, true)))
	}

	private async run(key: K, unloading: boolean): Promise<void> {
		const entry = this.pending.get(key)
		if (!entry) {
			return
		}
		clearTimeout(entry.timeout)
		this.pending.delete(key)
		await entry.action(unloading)
	}
}

/**
 * Flush pending actions when the page gets hidden or closed
 *
 * Browsers don't reliably fire `pagehide` on mobile when a hidden page gets discarded,
 * so flush on `visibilitychange` to hidden as well.
 *
 * @param actions Pending actions to flush
 * @param win Window to listen on
 * @param doc Document to listen on
 */
export function flushOnPageHide<K>(actions: PendingActions<K>, win: Window = window, doc: Document = document): void {
	win.addEventListener('pagehide', () => actions.flush())
	doc.addEventListener('visibilitychange', () => {
		if (doc.visibilityState === 'hidden') {
			actions.flush()
		}
	})
}
