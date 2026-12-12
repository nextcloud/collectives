<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Team;

use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\GuestHelper;
use OCA\Collectives\Service\ServiceException;
use OCA\Collectives\Service\UnprocessableEntityException;
use OCP\Files\NotPermittedException as FilesNotPermittedException;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

/**
 * Only registered on Nextcloud versions that ship ITeamOwnedResourceProvider.
 */
class CollectiveTeamOwnedResourceProvider extends CollectiveTeamResourceProvider implements ITeamOwnedResourceProvider {
	public function __construct(
		CollectiveMapper $collectiveMapper,
		CollectiveService $collectiveService,
		IURLGenerator $urlGenerator,
		?string $userId,
		private readonly IUserManager $userManager,
		private readonly IFactory $l10nFactory,
	) {
		parent::__construct($collectiveMapper, $collectiveService, $urlGenerator, $userId);
	}

	/** @return list<TeamResource> */
	public function getOwnedByTeam(string $teamId, string $userId, bool $isAdmin, ?TeamFolder $folder): array {
		$collective = $this->collectiveMapper->findByCircleId($teamId);
		if ($collective === null) {
			return [];
		}
		$collective = $this->collectiveService->getCollective($collective->getId(), $userId);
		return [$this->toTeamResource($collective)];
	}

	public function canCreateResource(string $teamId, string $userId, bool $isAdmin, ?TeamFolder $folder): bool {
		return $isAdmin
			&& !GuestHelper::isGuest($userId)
			&& $this->collectiveMapper->findByCircleId($teamId, true) === null;
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws FilesNotPermittedException
	 */
	public function createResource(string $teamId, string $teamName, string $userId, bool $isAdmin, ?TeamFolder $folder): string {
		if (!$this->canCreateResource($teamId, $userId, $isAdmin, $folder)) {
			throw new FilesNotPermittedException('Cannot add a collective to this team');
		}
		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new FilesNotPermittedException('User not found');
		}
		try {
			[$collective] = $this->collectiveService->createCollective(
				$userId,
				$this->l10nFactory->getUserLanguage($user),
				$teamName,
				null,
				$teamId,
			);
		} catch (UnprocessableEntityException $e) {
			throw new \InvalidArgumentException($e->getMessage(), 0, $e);
		} catch (ServiceException $e) {
			throw new FilesNotPermittedException($e->getMessage(), 0, $e);
		}
		return (string)$collective->getId();
	}
}
