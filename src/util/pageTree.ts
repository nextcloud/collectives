/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

interface TreePage {
	id: number
	parentId: number
	subpageOrder?: number[]
}

// Position in the parent's `subpageOrder`, -1 if not in there (used by `byOrder` sort)
export type IndexedPage<T> = T & { index: number }

export interface PageTreeNode<T> {
	page: IndexedPage<T>
	children: PageTreeNode<T>[]
}

/**
 * Build the page tree below `rootParentId`, with subpages sorted by `compare`
 *
 * Groups the pages by parent once, so it scales with large collectives.
 *
 * @param pages All pages of the collective
 * @param rootParentId Parent ID of the top level pages in the tree
 * @param compare Sort function for the subpages of each page
 */
export function buildPageTree<T extends TreePage>(
	pages: T[],
	rootParentId: number,
	compare: (a: IndexedPage<T>, b: IndexedPage<T>) => number,
): PageTreeNode<T>[] {
	const pagesById = new Map(pages.map((p) => [p.id, p]))
	const pagesByParentId = new Map<number, T[]>()
	for (const page of pages) {
		const siblings = pagesByParentId.get(page.parentId)
		if (siblings) {
			siblings.push(page)
		} else {
			pagesByParentId.set(page.parentId, [page])
		}
	}

	const build = (parentId: number): PageTreeNode<T>[] => {
		const customOrder = new Map<number, number>()
		for (const [i, id] of (pagesById.get(parentId)?.subpageOrder ?? []).entries()) {
			// Like `indexOf()`, use the first position of pages listed twice
			if (!customOrder.has(id)) {
				customOrder.set(id, i)
			}
		}
		return (pagesByParentId.get(parentId) ?? [])
			.map((p) => ({ ...p, index: customOrder.get(p.id) ?? -1 }))
			.sort(compare)
			.map((page) => ({ page, children: build(page.id) }))
	}

	return build(rootParentId)
}

/**
 * Flatten a page tree into a list of pages in tree order (depth first)
 *
 * @param nodes Page tree
 */
export function flattenPageTree<T>(nodes: PageTreeNode<T>[]): IndexedPage<T>[] {
	return nodes.flatMap((node) => [node.page, ...flattenPageTree(node.children)])
}

/**
 * IDs of the page in a page tree node and of all its descendants
 *
 * @param node Page tree node
 */
export function subtreePageIds<T extends { id: number }>(node: PageTreeNode<T>): number[] {
	return flattenPageTree([node]).map((page) => page.id)
}
