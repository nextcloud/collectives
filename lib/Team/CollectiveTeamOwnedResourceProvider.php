<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Team;

use OCA\Collectives\AppInfo\Application;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Service\CircleHelper;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\GuestHelper;
use OCA\Collectives\Service\NotFoundException as CollectiveNotFoundException;
use OCA\Collectives\Service\NotPermittedException as CollectiveNotPermittedException;
use OCA\Collectives\Service\UnprocessableEntityException;
use OCP\Common\Exception\NotPermittedException;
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
	private const CREATE_COLLECTIVE_ACTION = 'create-collective';

	public function __construct(
		CollectiveMapper $collectiveMapper,
		CollectiveService $collectiveService,
		IURLGenerator $urlGenerator,
		?string $userId,
		private readonly CircleHelper $circleHelper,
		private readonly IUserManager $userManager,
		private readonly IFactory $l10nFactory,
	) {
		parent::__construct($collectiveMapper, $collectiveService, $urlGenerator, $userId);
	}

	/**
	 * @param list<string> $resourceIds
	 * @return list<TeamResource>
	 */
	public function getOwnedByTeam(string $teamId, array $resourceIds): array {
		if ($this->userId === null) {
			return [];
		}

		$resources = [];
		foreach ($resourceIds as $resourceId) {
			if (!ctype_digit($resourceId) || (int)$resourceId < 1) {
				continue;
			}

			try {
				$collective = $this->collectiveService->getCollective((int)$resourceId, $this->userId);
			} catch (CollectiveNotFoundException|CollectiveNotPermittedException) {
				continue;
			}

			if ($collective->getCircleId() === $teamId) {
				$resources[] = $this->toTeamResource($collective);
			}
		}

		return $resources;
	}

	/** @return list<array{id: string, label: string}> */
	public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array {
		if (!$this->canCreateCollective($teamId, $userId)) {
			return [];
		}

		$user = $this->userManager->get($userId);
		if ($user === null) {
			return [];
		}

		$l10n = $this->l10nFactory->get(
			Application::APP_NAME,
			$this->l10nFactory->getUserLanguage($user),
		);
		return [[
			'id' => self::CREATE_COLLECTIVE_ACTION,
			'label' => $l10n->t('Create a collective'),
		]];
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws NotPermittedException
	 */
	public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource {
		if ($actionId !== self::CREATE_COLLECTIVE_ACTION) {
			throw new \InvalidArgumentException('Unknown collective creation action');
		}

		try {
			$canCreate = $this->canCreateCollective($teamId, $userId);
		} catch (CollectiveNotPermittedException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
		if (!$canCreate) {
			throw new NotPermittedException('Cannot add a collective to this team');
		}

		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new NotPermittedException('User not found');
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
		} catch (CollectiveNotPermittedException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
		return $this->toTeamResource($collective);
	}

	public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource {
		throw new NotPermittedException('Renaming collectives from teams is not supported');
	}

	public function deleteResource(string $teamId, string $resourceId, string $userId): void {
		throw new NotPermittedException('Deleting collectives from teams is not supported');
	}

	public function getOwningTeamId(string $objectType, string $objectId): ?string {
		if ($objectType !== 'collective') {
			return null;
		}

		$collectiveId = (int)$objectId;
		if ($collectiveId < 1 || (string)$collectiveId !== $objectId) {
			return null;
		}

		return $this->collectiveMapper->findByIdAndUser($collectiveId)?->getCircleId();
	}

	private function canCreateCollective(string $teamId, string $userId): bool {
		return !GuestHelper::isGuest($userId)
			&& $this->circleHelper->isAdmin($teamId, $userId)
			&& $this->collectiveMapper->findByCircleId($teamId, true) === null;
	}
}
