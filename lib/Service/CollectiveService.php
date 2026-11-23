<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Service;

use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Collectives\AuditLog\Operation;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Db\CollectiveUserSettingsMapper;
use OCA\Collectives\Db\Page;
use OCA\Collectives\Db\PageMapper;
use OCA\Collectives\Db\TagMapper;
use OCA\Collectives\Fs\NodeHelper;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Trash\PageTrashBackend;
use OCA\Collectives\Versions\VersionsBackend;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Files\File;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\Files\NotPermittedException as FilesNotPermittedException;
use OCP\IL10N;
use OCP\Server;
use Symfony\Component\String\Slugger\SluggerInterface;

class CollectiveService extends CollectiveServiceBase {
	private ?PageTrashBackend $pageTrashBackend = null;
	private ?VersionsBackend $pageVersionsBackend = null;

	public function __construct(
		private readonly IAppManager $appManager,
		CollectiveMapper $collectiveMapper,
		private readonly CollectiveHelper $collectiveHelper,
		private readonly CollectiveFolderManager $collectiveFolderManager,
		CircleHelper $circleHelper,
		private readonly CollectiveShareService $shareService,
		private readonly CollectiveUserSettingsMapper $collectiveUserSettingsMapper,
		private readonly PageMapper $pageMapper,
		private readonly TagMapper $tagMapper,
		private readonly IL10N $l10n,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly NodeHelper $nodeHelper,
		private readonly SluggerInterface $slugger,
	) {
		parent::__construct($collectiveMapper, $circleHelper);
	}

	private function initPageTrashBackend(): void {
		if ($this->appManager->isEnabledForUser('files_trashbin')) {
			$this->pageTrashBackend = Server::get(PageTrashBackend::class);
		}
	}

	private function initPageVersionsBackend(): void {
		if ($this->appManager->isEnabledForUser('files_versions')) {
			$this->pageVersionsBackend = Server::get(VersionsBackend::class);
		}
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function getCollectiveWithShare(int $id, string $userId, ?string $shareToken = null): Collective {
		$collective = $this->getCollective($id, $userId);
		if ($shareToken && null !== $share = $this->shareService->findShareByToken($shareToken)) {
			if ($collective->getId() === $share->getCollectiveId()) {
				$collective->setShareToken($share->getToken());
				$collective->setIsPageShare($share->getPageId() !== 0);
				$collective->setSharePageId($share->getPageId());
				$collective->setShareEditable($share->getEditable());
			} else {
				throw new NotFoundException('Share token does not match collective.');
			}
		}

		return $collective;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function getCollectives(string $userId): array {
		return $this->collectiveHelper->getCollectivesForUser($userId);
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function getCollectivesWithShares(string $userId): array {
		$collectives = $this->collectiveHelper->getCollectivesForUser($userId);
		foreach ($collectives as $c) {
			$c->setCanLeave($this->circleHelper->canLeave($c->getCircleId(), $userId));
			if (null !== $share = $this->shareService->findShare($userId, $c->getId(), 0)) {
				$c->setShareToken($share->getToken());
				$c->setShareEditable($share->getEditable());
			}
		}

		return $collectives;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function getCollectivesTrash(string $userId): array {
		return $this->collectiveHelper->getCollectivesTrashForUser($userId);
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function findCollectiveByName(string $userId, string $name): Collective {
		$collectives = $this->getCollectives($userId);
		$collectives = array_filter($collectives, static fn (Collective $c) => $c->getName() === $name);
		if ($collectives === []) {
			throw new NotFoundException('Unable to find a collective from its name');
		}
		return end($collectives);
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function findCollectiveByShare(string $shareToken): Collective {
		if (null === $share = $this->shareService->findShareByToken($shareToken, false)) {
			throw new NotFoundException('Unable to find a collective from its share token');
		}

		if (null === $collective = $this->collectiveMapper->findByIdAndUser($share->getCollectiveId())) {
			throw new NotFoundException('Unable to find a collective from its share token');
		}

		$circle = $this->circleHelper->getCircle($collective->getCircleId(), null, true);
		$collective->setName($circle->getSanitizedName());
		$collective->setShareToken($share->getToken());
		$collective->setIsPageShare($share->getPageId() !== 0);
		$collective->setSharePageId($share->getPageId());
		return $collective;
	}

	/**
	 * @param ?string $teamId Existing team to attach the collective to
	 * @throws CircleExistsException
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws UnprocessableEntityException
	 */
	public function createCollective(string $userId,
		string $userLang,
		string $name,
		?string $emoji = null,
		?string $teamId = null): array {
		$message = '';
		if ($teamId !== null) {
			if (!$this->circleHelper->isAdmin($teamId, $userId)) {
				throw new NotPermittedException('Team administration required');
			}
			$circle = $this->circleHelper->getCircle($teamId, $userId);
			$name = $circle->getSanitizedName();
		} else {
			$safeName = $this->nodeHelper->sanitiseFilename($name);

			if ($safeName === '') {
				throw new UnprocessableEntityException('Empty collective name is not allowed');
			}

			// Create a new team
			try {
				$circle = $this->circleHelper->createCircle($safeName, $userId);
			} catch (CircleExistsException $e) {
				$circle = $this->circleHelper->findCircle($safeName, $userId, Member::LEVEL_ADMIN);
				if ($circle === null) {
					// We don't have admin access to the team
					throw $e;
				}
				$this->circleHelper->flagCircleAsAppManaged($circle->getSingleId());
				$message = $this->l10n->t(
					'Created collective "%s" for existing team.',
					[$safeName]
				);
			}
		}

		$circleId = $teamId ?? $circle->getSingleId();
		if ($this->collectiveMapper->findByCircleId($circleId, true) !== null) {
			// There's already a collective with that name.
			throw new UnprocessableEntityException('Collective already exists.');
		}

		if ($teamId !== null) {
			$this->circleHelper->flagCircleAsAppManaged($teamId);
		}

		return [$this->initializeCollective($circle, $userId, $userLang, $name, $emoji), $message];
	}

	private function initializeCollective(Circle $circle, string $userId, string $userLang, string $name, ?string $emoji): Collective {
		// Invalidate mountpoint cache as we changed list of collectives
		if (class_exists(InvalidateMountCacheEvent::class)) {
			$this->eventDispatcher->dispatchTyped(new InvalidateMountCacheEvent(null));
		}

		// Create a collective object
		$collective = new Collective();
		$collective->setCircleId($circle->getSingleId());
		$collective->setPermissions(Collective::defaultPermissions);
		if ($emoji) {
			EmojiHelper::assertValid($emoji);
			$collective->setEmoji($emoji);
		}
		$collective = $this->collectiveMapper->insert($collective);

		$slug = $this->slugger->slug($name)->toString();
		$collective->setSlug($slug);
		$this->collectiveMapper->update($collective);

		// Decorate a collective object
		$collective->setName($circle->getSanitizedName());
		$collective->setLevel($this->circleHelper->getLevel($circle->getSingleId(), $userId));

		// Create folder for collective and optionally copy default landing page
		try {
			$name = CollectiveHelper::getCollectiveNameWithEmoji($collective);
			$collectiveFolder = $this->collectiveFolderManager->initializeFolder($collective->getId(), $userLang, $name);
		} catch (InvalidPathException|FilesNotPermittedException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}

		// Register landing page
		try {
			$file = $collectiveFolder->get(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
			if (!$file instanceof File) {
				throw new NotFoundException('Unable to get landing page for collective');
			}

			$page = new Page();
			$page->setFileId($file->getId());
			$page->setLastUserId($userId);
			$this->pageMapper->updateOrInsert($page);
		} catch (FilesNotFoundException|InvalidPathException $e) {
			throw new NotFoundException($e->getMessage(), 0, $e);
		}

		$this->eventDispatcher->dispatchTyped(Operation::CollectiveCreated->event(
			'Collective %s was created for team %s',
			['collectiveId' => $collective->getId(), 'circleId' => $circle->getSingleId()],
		));

		return $collective;
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function updateCollective(int $id,
		string $userId,
		?string $emoji = null): Collective {
		$collective = $this->getCollective($id, $userId);

		if (!$this->circleHelper->isAdmin($collective->getCircleId(), $userId)) {
			throw new NotPermittedException('Member ' . $userId . ' not allowed to update collective: ' . $id);
		}

		if ($emoji === '') {
			$collective->setEmoji(null);
		} elseif ($emoji) {
			EmojiHelper::assertValid($emoji);
			$collective->setEmoji($emoji);
		}

		return $this->collectiveMapper->update($collective);
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function setPermissionLevel(int $id,
		string $userId,
		int $permissionLevel,
		int $permission): Collective {
		$collective = $this->getCollective($id, $userId);

		if (!$this->circleHelper->isAdmin($collective->getCircleId(), $userId)) {
			throw new NotPermittedException('Member ' . $userId . ' not allowed to update collective: ' . $id);
		}

		$collective->updatePermissionLevel($permissionLevel, $permission);
		$collective = $this->collectiveMapper->update($collective);

		$this->eventDispatcher->dispatchTyped(Operation::CollectivePermissionUpdated->event(
			'Collective %s permission %s was set to level %s',
			['collectiveId' => $collective->getId(), 'permission' => $permission, 'level' => $permissionLevel],
		));

		return $collective;
	}

	/**
	 * @throws MissingDependencyException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function setPageMode(int $id,
		string $userId,
		int $mode): Collective {
		$collective = $this->getCollective($id, $userId);

		if (!$this->circleHelper->isAdmin($collective->getCircleId(), $userId)) {
			throw new NotPermittedException('Member ' . $userId . ' not allowed to update collective: ' . $id);
		}

		$collective->setPageMode($mode);

		return $this->collectiveMapper->update($collective);
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function trashCollective(int $id, string $userId): Collective {
		$collective = $this->getCollective($id, $userId);

		if (!$this->circleHelper->isAdmin($collective->getCircleId(), $userId)) {
			throw new NotPermittedException('Member ' . $userId . ' not allowed to delete collective: ' . $id);
		}

		// Invalidate mountpoint cache as we changed list of collectives
		if (class_exists(InvalidateMountCacheEvent::class)) {
			$this->eventDispatcher->dispatchTyped(new InvalidateMountCacheEvent(null));
		}

		$collective = $this->collectiveMapper->trash($collective);

		$this->eventDispatcher->dispatchTyped(Operation::CollectiveTrashed->event(
			'Collective %s of team %s was moved to trash',
			['collectiveId' => $collective->getId(), 'circleId' => $collective->getCircleId()],
		));

		return $collective;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function deleteCollective(int $id, string $userId, bool $deleteCircle): Collective {
		$collective = $this->getCollectiveFromTrash($id, $userId);
		$circleId = $collective->getCircleId();

		// Check permission up front to not purge the collective and then fail to destroy the team
		if ($deleteCircle && !$this->circleHelper->isOwner($circleId, $userId)) {
			throw new NotPermittedException('Not allowed to destroy team ' . $circleId);
		}

		// Purge before touching the team: the collective can only be found in trash while its team exists.
		$collective = $this->purgeCollective($collective);

		if ($deleteCircle) {
			$this->circleHelper->destroyCircle($circleId, $userId);
		} else {
			$this->circleHelper->unflagCircleAsAppManaged($circleId);
		}

		$this->eventDispatcher->dispatchTyped(Operation::CollectiveDeleted->event(
			'Collective %s of team %s was deleted permanently, team deleted: %s',
			['collectiveId' => $id, 'circleId' => $circleId, 'teamDeleted' => $deleteCircle ? 'true' : 'false'],
		));

		return $collective;
	}

	/**
	 * @throws NotFoundException
	 */
	public function purgeCollective(Collective $collective): Collective {
		// Delete collective folder and its contents
		try {
			$collectiveFolder = $this->collectiveFolderManager->getFolder($collective->getId());
			$collectiveFolder->delete();
		} catch (FilesNotFoundException) {
			// Collective folder is already gone, continue with cleanup
		} catch (InvalidPathException|FilesNotPermittedException $e) {
			throw new NotFoundException('Failed to delete collective folder', 0, $e);
		} finally {
			// Delete leftovers in any case (also if collective folder is already gone)

			// Delete shares and user settings
			$this->shareService->deleteShareByCollectiveId($collective->getId());
			$this->collectiveUserSettingsMapper->deleteByCollectiveId($collective->getId());

			// Delete tags
			$this->tagMapper->deleteByCollectiveId($collective->getId());

			// Delete page trash for the collective
			$this->initPageTrashBackend();
			if ($this->pageTrashBackend) {
				$this->pageTrashBackend->deleteTrashFolder($collective->getId());
			}

			// Delete page versions for the collective
			$this->initPageVersionsBackend();
			if ($this->pageVersionsBackend) {
				$this->pageVersionsBackend->deleteVersionsFolder($collective->getId());
			}
		}

		return $this->collectiveMapper->delete($collective);
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws MissingDependencyException
	 */
	public function restoreCollective(int $id, string $userId): Collective {
		$collective = $this->getCollectiveFromTrash($id, $userId);

		// Invalidate mountpoint cache as we changed list of collectives
		if (class_exists(InvalidateMountCacheEvent::class)) {
			$this->eventDispatcher->dispatchTyped(new InvalidateMountCacheEvent(null));
		}

		$collective = $this->collectiveMapper->restore($collective);

		$this->eventDispatcher->dispatchTyped(Operation::CollectiveRestored->event(
			'Collective %s of team %s was restored from trash',
			['collectiveId' => $collective->getId(), 'circleId' => $collective->getCircleId()],
		));

		return $collective;
	}
}
