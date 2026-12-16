/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { createClient } from '../../client/client/client.gen.js'

const client = createClient({ axios })
const headers = { 'OCS-APIRequest': true }
const path = Object.freeze({ apiVersion: '1.0' })
const defaultOptions = Object.freeze({
	client,
	headers,
	path,
	throwOnError: true,
})

/**
 *
 * @param options Additional options
 * @param options.path attributes to add to the path
 * @param options.body body if needed
 * @param options.query if needed
 */
export function clientOptions<
	B extends object | undefined = undefined,
	Q extends object | undefined = undefined,
	P extends object = object,
>(options: { path?: P, body?: B, query?: Q } = {}) {
	return {
		...defaultOptions,
		path: { ...path, ...(options.path ?? {} as P) },
		body: options.body as B,
		query: options.query as Q,
	}
}
