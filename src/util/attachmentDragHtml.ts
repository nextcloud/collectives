/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Escape a value for a double-quoted HTML attribute
 *
 * @param value - the value
 */
function escapeAttribute(value: string): string {
	return value
		.replace(/&/g, '&amp;')
		.replace(/"/g, '&quot;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
}

/**
 * HTML for dragging an attachment into the editor
 *
 * A figure makes the editor insert a block image, like it does for uploaded attachments
 *
 * @param attachment - the attachment
 * @param attachment.src - its src relative to the page
 * @param attachment.name - its name
 */
export function attachmentDragHtml({ src, name }: { src: string, name: string }): string {
	return `<figure><img src="${escapeAttribute(src)}" alt="${escapeAttribute(name)}"></figure>`
}
