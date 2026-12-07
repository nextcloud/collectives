/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { attachmentDragHtml } from '../../util/attachmentDragHtml.ts'

describe('attachmentDragHtml', () => {
	it('wraps the attachment in a figure', () => {
		expect(attachmentDragHtml({ src: '.attachments.42/sheet.xlsx', name: 'sheet.xlsx' }))
			.toBe('<figure><img src=".attachments.42/sheet.xlsx" alt="sheet.xlsx"></figure>')
	})

	it('escapes quotes and markup in the name', () => {
		expect(attachmentDragHtml({ src: '.attachments.42/a.png', name: 'say "hi" & <b>.png' }))
			.toBe('<figure><img src=".attachments.42/a.png" alt="say &quot;hi&quot; &amp; &lt;b&gt;.png"></figure>')
	})
})
