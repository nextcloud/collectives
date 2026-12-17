/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showUndo } from '@nextcloud/dialogs'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushOnPageHide, PendingActions } from '../../util/pendingActions.ts'

vi.mock('@nextcloud/dialogs', () => ({ showUndo: vi.fn() }))

describe('PendingActions', () => {
	beforeEach(() => {
		vi.useFakeTimers()
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it('runs an action after the delay', async () => {
		const actions = new PendingActions<number>(1000)
		const action = vi.fn().mockResolvedValue(undefined)
		actions.schedule(1, action)

		await vi.advanceTimersByTimeAsync(999)
		expect(action).not.toHaveBeenCalled()
		await vi.advanceTimersByTimeAsync(1)
		expect(action).toHaveBeenCalledOnce()
		expect(action).toHaveBeenCalledWith(false)
	})

	it('does not run a cancelled action', async () => {
		const actions = new PendingActions<number>(1000)
		const action = vi.fn().mockResolvedValue(undefined)
		actions.schedule(1, action)

		expect(actions.cancel(1)).toBe(true)
		await vi.advanceTimersByTimeAsync(1000)
		expect(action).not.toHaveBeenCalled()
		expect(actions.cancel(1)).toBe(false)
	})

	it('replaces a pending action with the same key', async () => {
		const actions = new PendingActions<number>(1000)
		const first = vi.fn().mockResolvedValue(undefined)
		const second = vi.fn().mockResolvedValue(undefined)
		actions.schedule(1, first)
		actions.schedule(1, second)

		await vi.advanceTimersByTimeAsync(1000)
		expect(first).not.toHaveBeenCalled()
		expect(second).toHaveBeenCalledOnce()
	})

	it('runs all pending actions once when flushed', async () => {
		const actions = new PendingActions<number>(1000)
		const first = vi.fn().mockResolvedValue(undefined)
		const second = vi.fn().mockResolvedValue(undefined)
		actions.schedule(1, first)
		actions.schedule(2, second)

		await actions.flush()
		expect(first).toHaveBeenCalledExactlyOnceWith(true)
		expect(second).toHaveBeenCalledExactlyOnceWith(true)

		await vi.advanceTimersByTimeAsync(1000)
		expect(first).toHaveBeenCalledOnce()
		expect(second).toHaveBeenCalledOnce()
		expect(actions.cancel(1)).toBe(false)
	})
})

describe('PendingActions.scheduleWithUndo', () => {
	const hideToast = vi.fn()

	beforeEach(() => {
		vi.useFakeTimers()
		vi.mocked(showUndo).mockReturnValue({ hideToast } as unknown as ReturnType<typeof showUndo>)
	})

	afterEach(() => {
		vi.useRealTimers()
		vi.clearAllMocks()
	})

	/**
	 * Click the undo button of the toast shown last
	 */
	function clickUndo() {
		const onUndo = vi.mocked(showUndo).mock.lastCall![1]
		onUndo({} as MouseEvent)
	}

	it('cancels the action when undone', async () => {
		const actions = new PendingActions<number>(1000)
		const action = vi.fn().mockResolvedValue(undefined)
		const onUndo = vi.fn()
		actions.scheduleWithUndo(1, 'Deleted', action, onUndo)
		expect(showUndo).toHaveBeenCalledWith('Deleted', expect.any(Function))

		clickUndo()
		expect(onUndo).toHaveBeenCalledOnce()
		await vi.advanceTimersByTimeAsync(1000)
		expect(action).not.toHaveBeenCalled()
	})

	it('hides the toast when the action runs after the delay', async () => {
		const actions = new PendingActions<number>(1000)
		actions.scheduleWithUndo(1, 'Deleted', vi.fn().mockResolvedValue(undefined), vi.fn())

		await vi.advanceTimersByTimeAsync(1000)
		expect(hideToast).toHaveBeenCalledOnce()
	})

	it('hides the toast and ignores undo when the action runs early', async () => {
		const actions = new PendingActions<number>(1000)
		const onUndo = vi.fn()
		actions.scheduleWithUndo(1, 'Deleted', vi.fn().mockResolvedValue(undefined), onUndo)

		await actions.flush()
		expect(hideToast).toHaveBeenCalledOnce()
		clickUndo()
		expect(onUndo).not.toHaveBeenCalled()
	})
})

describe('flushOnPageHide', () => {
	function setup() {
		const actions = new PendingActions<number>(1000)
		const flush = vi.spyOn(actions, 'flush').mockResolvedValue()
		const win = new EventTarget() as Window
		const doc = Object.assign(new EventTarget(), { visibilityState: 'visible' }) as Document
		flushOnPageHide(actions, win, doc)
		return { flush, win, doc }
	}

	it('flushes on pagehide', () => {
		const { flush, win } = setup()
		win.dispatchEvent(new Event('pagehide'))
		expect(flush).toHaveBeenCalledOnce()
	})

	it('flushes when the page gets hidden', () => {
		const { flush, doc } = setup()
		Object.assign(doc, { visibilityState: 'hidden' })
		doc.dispatchEvent(new Event('visibilitychange'))
		expect(flush).toHaveBeenCalledOnce()
	})

	it('does not flush when the page gets visible', () => {
		const { flush, doc } = setup()
		doc.dispatchEvent(new Event('visibilitychange'))
		expect(flush).not.toHaveBeenCalled()
	})
})
