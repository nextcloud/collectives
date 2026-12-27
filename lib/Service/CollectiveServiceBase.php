<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Service;

use OCA\Circles\Model\Member;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;

class CollectiveServiceBase {
	public function __construct(
		protected CollectiveMapper $collectiveMapper,
		protected CircleHelper $circleHelper,
	) {
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function getCollective(int $id, string $userId): Collective {
		$collective = $this->collectiveMapper->findByIdAndUser($id);
		if ($collective === null || !$this->loadCircleDetails($collective, $userId, Member::LEVEL_MEMBER)) {
			throw new NotFoundException('Collective not found: ' . $id);
		}

		return $collective;
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function getCollectiveFromTrash(int $id, string $userId): Collective {
		$collective = $this->collectiveMapper->findTrashById($id);
		if ($collective === null || !$this->loadCircleDetails($collective, $userId, Member::LEVEL_ADMIN)) {
			throw new NotFoundException('Collective not found in trash: ' . $id);
		}

		return $collective;
	}

	/**
	 * Load the circle once for the permission check and for the name and level of the collective
	 *
	 * @return bool Whether the user has at least the given level in the circle
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	private function loadCircleDetails(Collective $collective, string $userId, int $minimumLevel): bool {
		$circle = $this->circleHelper->getCircle($collective->getCircleId(), $userId);
		$level = $circle->getInitiator()->getLevel();
		if ($level < $minimumLevel) {
			return false;
		}

		$collective->setName($circle->getSanitizedName());
		$collective->setLevel($level);
		return true;
	}
}
