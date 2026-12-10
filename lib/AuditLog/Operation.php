<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Admin audit log operations of the app, in the form `app.entity.action`.
 */
enum Operation: string {
	case CollectiveCreated = 'collectives.collective.created';
	case CollectiveTrashed = 'collectives.collective.trashed';
	case CollectiveRestored = 'collectives.collective.restored';
	case CollectiveDeleted = 'collectives.collective.deleted';
	case CollectivePurged = 'collectives.collective.purged';
	case CollectivePermissionUpdated = 'collectives.collective_permission.updated';
	case PageDeleted = 'collectives.page.deleted';

	/**
	 * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
	 * Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $this->value;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
