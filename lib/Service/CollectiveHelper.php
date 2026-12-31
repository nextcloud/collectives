<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Service;

use Exception;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Db\CollectiveUserSettings;
use OCA\Collectives\Db\CollectiveUserSettingsMapper;

class CollectiveHelper {
	public function __construct(
		private readonly CollectiveMapper $collectiveMapper,
		private readonly CollectiveUserSettingsMapper $collectiveUserSettingsMapper,
		private readonly CircleHelper $circleHelper,
	) {
	}

	/**
	 * @throws CircleException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function getCollectivesForUser(string $userId, bool $getLevel = true, bool $getUserSettings = true, bool $getCanLeave = false): array {
		$circles = $this->circleHelper->getCircles($userId);
		$cids = array_map(static fn ($circle) => $circle->getSingleId(), $circles);
		$circles = array_combine($cids, $circles);
		/** @var Collective[] $collectives */
		$collectives = $this->collectiveMapper->findByCircleIds($cids);
		foreach ($collectives as $c) {
			$cid = $c->getCircleId();
			$circle = $circles[$cid];
			$c->setName($circle->getSanitizedName());
			try {
				$c->setLevel($getLevel ? $circle->getInitiator()->getLevel(): 0);
			} catch (Exception $e) {
				throw new CircleException($e->getMessage(), 0, $e);
			}
			if ($getCanLeave) {
				$c->setCanLeave($this->circleHelper->canLeave($circle));
			}
			if ($getUserSettings) {
				// TODO: merge queries for collective and user settings into one?
				$settings = $this->collectiveUserSettingsMapper->findByCollectiveAndUser($c->getId(), $userId);
				$c->setUserPageOrder(($settings ? $settings->getSetting('page_order') : null) ?? Collective::defaultPageOrder);
				$c->setUserShowMembers(($settings ? $settings->getSetting('show_members') : null) ?? Collective::defaultShowMembers);
				$c->setUserShowRecentPages(($settings ? $settings->getSetting('show_recent_pages') : null) ?? Collective::defaultShowRecentPages);
				$c->setUserFavoritePages(($settings ? $settings->getSetting('favorite_pages') : null) ?? []);
				$c->setUserNotify(($settings ? $settings->getSetting('notify') : null) ?? CollectiveUserSettings::NOTIFY_MENTION);
			}
		}
		return $collectives;
	}

	/**
	 * @throws CircleException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function getCollectivesTrashForUser(string $userId): array {
		$circles = $this->circleHelper->getCircles($userId);
		$cids = array_map(static fn ($circle) => $circle->getSingleId(), $circles);
		$circles = array_combine($cids, $circles);
		$collectives = $this->collectiveMapper->findTrashByCircleIdsAndUser($cids, $userId);
		foreach ($collectives as $c) {
			$cid = $c->getCircleId();
			$circle = $circles[$cid];
			$c->setName($circle->getSanitizedName());
			try {
				$c->setLevel($circle->getInitiator()->getLevel());
			} catch (Exception $e) {
				throw new CircleException($e->getMessage(), 0, $e);
			}
		}
		return $collectives;
	}

	public static function getCollectiveNameWithEmoji(Collective $collective): string {
		$emoji = $collective->getEmoji();
		return $emoji
			? $emoji . ' ' . $collective->getName()
			: $collective->getName();
	}
}
