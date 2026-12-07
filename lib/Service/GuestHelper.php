<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Service;

use OCA\Guests\GuestManager;
use OCP\Server;

class GuestHelper {
	public static function isGuest(?string $userId): bool {
		return $userId !== null
			&& class_exists(GuestManager::class)
			&& Server::get(GuestManager::class)->isGuest($userId);
	}
}
