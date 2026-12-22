<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Trash;

use Exception;
use LogicException;
use OC\Files\Storage\Wrapper\Jail;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Db\PageLinkMapper;
use OCA\Collectives\Db\PageMapper;
use OCA\Collectives\Fs\NodeHelper;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Mount\CollectiveStorage;
use OCA\Collectives\Mount\MountProvider;
use OCA\Collectives\Versions\VersionsBackend;
use OCA\Files_Trashbin\Expiration;
use OCA\Files_Trashbin\Trash\ITrashBackend;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\TrashItem;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Util;
use Psr\Log\LoggerInterface;

class PageTrashBackend implements ITrashBackend {
	private ?Folder $appFolder = null;
	private ?VersionsBackend $versionsBackend = null;

	public function __construct(
		private readonly CollectiveFolderManager $collectiveFolderManager,
		private readonly PageTrashManager $trashManager,
		private readonly MountProvider $mountProvider,
		private readonly CollectiveMapper $collectiveMapper,
		private readonly PageMapper $pageMapper,
		private readonly PageLinkMapper $pageLinkMapper,
		private readonly LoggerInterface $logger,
		private readonly IUserManager $userManager,
		private readonly IUserSession $userSession,
	) {
	}

	private function getAppFolder(): Folder {
		if (!$this->appFolder) {
			$this->appFolder = $this->collectiveFolderManager->getRootFolder();
		}
		return $this->appFolder;
	}

	public function setVersionsBackend(VersionsBackend $versionsBackend): void {
		$this->versionsBackend = $versionsBackend;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function listTrashRoot(IUser $user): array {
		$folders = $this->mountProvider->getFoldersForUser($user);
		return $this->getTrashForFolders($user, $folders);
	}

	public function getTrashRootItem(IUser $user, string $name): ?ITrashItem {
		$folders = $this->mountProvider->getFoldersForUser($user);

		return $this->getTrashItemForFolders($user, $folders, $name);
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function listTrashFolder(ITrashItem $folder): array {
		if (!$folder instanceof CollectivePageTrashItem) {
			return [];
		}

		$user = $folder->getUser();
		$folderNode = $this->getNodeForTrashItem($user, $folder);
		if (!$folderNode instanceof Folder) {
			return [];
		}

		$content = $folderNode->getDirectoryListing();
		return array_map(fn (Node $node) => new CollectivePageTrashItem(
			$this,
			$folder->getOriginalLocation() . '/' . $node->getName(),
			$folder->getDeletedTime(),
			$folder->getTrashPath() . '/' . $node->getName(),
			$node,
			$user,
			$folder->getDeletedBy(),
			$folder->getCollectiveMountPoint()
		), $content);
	}

	/**
	 * @throws NotFoundException
	 * @throws InvalidPathException
	 * @throws NotPermittedException
	 */
	public function restoreItem(ITrashItem $item): void {
		if (!($item instanceof CollectivePageTrashItem)) {
			throw new LogicException('Trying to restore normal trash item in collective trash backend');
		}
		$user = $item->getUser();
		[, $collectiveId] = explode('/', $item->getTrashPath());
		$collectiveId = (int)$collectiveId;
		$node = $this->getNodeForTrashItem($user, $item);
		if ($node === null) {
			throw new NotFoundException();
		}

		$location = $this->restoreNode($collectiveId, $node, $item->getOriginalLocation(), $item->getName(), $item->getDeletedTime());

		// Also restore attachments folder if it exists
		if (null !== $attachmentsFolderItem = $this->findAttachmentFolderItem($user, $collectiveId, $item)) {
			$this->restoreItem($attachmentsFolderItem);
		}

		Util::emitHook(
			'\OCA\Files_Trashbin\Trashbin',
			'post_restore',
			[
				'filePath' => '/' . $item->getCollectiveMountPoint() . '/' . $location,
				'trashPath' => $item->getPath(),
			],
		);
	}

	/**
	 * Restore a trash item without user context, e.g. from occ
	 *
	 * Also restores the attachments folder of the page next to it. Does not check permissions.
	 * Never call it on behalf of a user.
	 *
	 * @param int $fileId File ID of the trash item (folder ID for trashed folders)
	 * @param string $location Target location relative to the collective folder
	 * @return string Location relative to the collective folder the item was restored to
	 * @throws NotFoundException
	 * @throws InvalidPathException
	 * @throws NotPermittedException
	 */
	public function restoreItemWithoutUser(int $collectiveId, int $fileId, string $location): string {
		[$row, $node] = $this->getTrashItemWithoutUser($collectiveId, $fileId);
		$name = (string)$row['name'];
		$deletedTime = (int)$row['deleted_time'];
		$originalLocation = (string)$row['original_location'];
		$restoredLocation = $this->restoreNode($collectiveId, $node, $location, $name, $deletedTime);

		$attachmentsNode = $this->findAttachmentFolderNode($collectiveId, $name, $fileId, $originalLocation);
		if ($attachmentsNode !== null && null !== $attachmentsRow = $this->trashManager->getTrashItemByFileId($attachmentsNode->getId())) {
			$parent = dirname($restoredLocation);
			$attachmentsName = (string)$attachmentsRow['name'];
			$this->restoreNode(
				$collectiveId,
				$attachmentsNode,
				($parent === '.' ? '' : $parent . '/') . $attachmentsName,
				$attachmentsName,
				(int)$attachmentsRow['deleted_time'],
			);
		}

		return $restoredLocation;
	}

	/**
	 * Node of a trash item in the trash folder, without user context
	 *
	 * @param int $fileId File ID of the trash item (folder ID for trashed folders)
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function getTrashNodeWithoutUser(int $collectiveId, int $fileId): Node {
		return $this->getTrashItemWithoutUser($collectiveId, $fileId)[1];
	}

	/**
	 * Trash table row and node of a trash item, without creating the trash folder if it is missing
	 *
	 * @return array{0: array, 1: Node}
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	private function getTrashItemWithoutUser(int $collectiveId, int $fileId): array {
		$row = $this->trashManager->getTrashItemByFileId($fileId);
		if ($row === null || (int)$row['collective_id'] !== $collectiveId) {
			throw new NotFoundException('Trash item ' . $fileId . ' not found in collective ' . $collectiveId);
		}
		$trashFilename = self::getTrashFilename((string)$row['name'], (int)$row['deleted_time']);
		return [$row, $this->getAppFolder()->get('trash/' . $collectiveId . '/' . $trashFilename)];
	}

	/**
	 * File ID of the trash item that contains a page, without user context
	 *
	 * For index pages, this is the ID of the trashed folder. Returns null if the page is not
	 * in trash or only contained in a trashed parent folder.
	 *
	 * @throws NotPermittedException
	 */
	public function getTrashItemFileIdForPage(int $collectiveId, int $pageId): ?int {
		$trashNode = $this->findTrashNode($pageId);
		if ($trashNode === null || $trashNode['collectiveId'] !== $collectiveId) {
			return null;
		}

		$node = $trashNode['node'];
		try {
			if ($node instanceof File && NodeHelper::isIndexPage($node)) {
				// The extra `get()` is required to resolve the lazy folder from getParent()
				$node = $node->getParent()->get('');
			}
			$fileId = $node->getId();
		} catch (NotFoundException|InvalidPathException) {
			return null;
		}

		return $this->trashManager->getTrashItemByFileId($fileId) !== null ? $fileId : null;
	}

	/**
	 * @return string Location relative to the collective folder the node was restored to
	 * @throws NotFoundException
	 * @throws InvalidPathException
	 * @throws NotPermittedException
	 */
	private function restoreNode(int $collectiveId, Node $node, string $originalLocation, string $name, int $deletedTime): string {
		$trashStorage = $node->getStorage();
		$targetFolder = $this->collectiveFolderManager->getFolder($collectiveId);
		$parent = dirname($originalLocation);
		if ($parent === '.') {
			$parent = '';
		}

		if ($parent !== '' && !$targetFolder->nodeExists($parent)) {
			$originalLocation = basename($originalLocation);
		}

		if ($targetFolder->nodeExists($originalLocation)) {
			$location = $originalLocation;
			$i = 1;

			do {
				$originalLocation = self::numberedLocation($location, $i);
				$i++;
			} while ($targetFolder->nodeExists($originalLocation));
		}

		// Get pageId for restoring page in collective page database
		$restorePageId = $node->getId();
		if ($node instanceof Folder) {
			// Try to use index page if folder is deleted
			try {
				$indexNode = $node->get(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
				$restorePageId = $indexNode->getId();
			} catch (NotFoundException) {
			}
		}

		// Without this check, a trash item that is in the file cache but not on disk would be
		// moved in the file cache and dropped from trash, leaving a page that can't be opened
		if (!$trashStorage->file_exists($node->getInternalPath())) {
			throw new NotFoundException('Trash item ' . $name . ' is missing on disk');
		}

		$targetLocation = $targetFolder->getInternalPath() . '/' . $originalLocation;
		if (!$targetFolder->getStorage()->moveFromStorage($trashStorage, $node->getInternalPath(), $targetLocation)) {
			throw new NotPermittedException('Failed to move trash item ' . $name . ' to ' . $originalLocation);
		}
		$targetFolder->getStorage()->getUpdater()->renameFromStorage($trashStorage, $node->getInternalPath(), $targetLocation);
		$this->trashManager->removeItem($collectiveId, $name, $deletedTime);

		// Restore page in collective page database
		if ($restorePageId) {
			$this->pageMapper->restoreByFileId($restorePageId);
		}

		return $originalLocation;
	}

	/**
	 * Location with a number appended to the filename, e.g. `Page/a (1).png` for `Page/a.png`
	 */
	private static function numberedLocation(string $location, int $i): string {
		$info = pathinfo($location);
		$target = $info['dirname'] === '.' ? '' : $info['dirname'] . '/';
		$target .= $info['filename'] . ' (' . $i . ')';
		if (isset($info['extension'])) {
			$target .= '.' . $info['extension'];
		}
		return $target;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function removeItem(ITrashItem $item): void {
		if (!($item instanceof CollectivePageTrashItem)) {
			throw new LogicException('Trying to remove normal trash item in collective trash backend');
		}
		$user = $item->getUser();
		[, $collectiveId] = explode('/', $item->getTrashPath());
		$collectiveId = (int)$collectiveId;
		$node = $this->getNodeForTrashItem($user, $item);
		if ($node === null) {
			throw new NotFoundException();
		}

		// Get pageId for deleting page from collective page database
		$deletePageId = $node->getId();
		if ($node instanceof Folder) {
			// Try to use index page if folder is deleted
			try {
				$indexNode = $node->get(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
				$deletePageId = $indexNode->getId();
			} catch (NotFoundException) {
			}
		}

		if ($node->getStorage()->unlink($node->getInternalPath()) === false) {
			throw new Exception('Failed to remove item from trashbin');
		}

		$node->getStorage()->getCache()->remove($node->getInternalPath());
		if ($item->isRootItem()) {
			$this->trashManager->removeItem($collectiveId, $item->getName(), $item->getDeletedTime());
		}

		if (!is_null($this->versionsBackend)) {
			$this->versionsBackend->deleteAllVersionsForFile($collectiveId, $item->getId());
		}

		// Delete page from collective page database
		if ($deletePageId) {
			$this->pageLinkMapper->deleteByPageId($deletePageId);
			$this->pageMapper->deleteByFileId($deletePageId);
		}

		// Also remove attachments folder if it exists
		if (null !== $attachmentsFolderItem = $this->findAttachmentFolderItem($user, $collectiveId, $item)) {
			$this->removeItem($attachmentsFolderItem);
		}
	}

	/**
	 * @throws NotPermittedException
	 */
	private function findAttachmentFolderItem(IUser $user, int $collectiveId, CollectivePageTrashItem $item): ?TrashItem {
		$attachmentsNode = $this->findAttachmentFolderNode($collectiveId, $item->getName(), $item->getId(), $item->getOriginalLocation());
		if ($attachmentsNode === null) {
			return null;
		}
		return $this->getTrashItemByCollectiveAndId($user, $collectiveId, $attachmentsNode->getId());
	}

	/**
	 * @throws NotPermittedException
	 */
	private function findAttachmentFolderNode(int $collectiveId, string $name, int $fileId, string $originalLocation): ?Node {
		$attachmentsPrefix = '.attachments.';
		if (str_starts_with($name, $attachmentsPrefix)) {
			// Passed item is already an attachment folder
			return null;
		}

		$attachmentLocation = dirname($originalLocation) . DIRECTORY_SEPARATOR . $attachmentsPrefix . $fileId;
		$trashItemRow = $this->trashManager->getTrashItemByOriginalLocation($attachmentLocation);
		$deletedTime = $trashItemRow['deleted_time'];

		$trashFolder = $this->getTrashFolder($collectiveId);
		try {
			return $trashFolder->get(self::getTrashFilename($attachmentsPrefix . $fileId, $deletedTime));
		} catch (NotFoundException|InvalidPathException) {
			return null;
		}
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function moveToTrash(IStorage $storage, string $internalPath): bool {
		if ($storage->instanceOfStorage(CollectiveStorage::class) && $storage->isDeletable($internalPath)) {
			/** @var CollectiveStorage $storage */
			$name = basename($internalPath);
			$fileEntry = $storage->getCache()->get($internalPath);
			$collectiveId = $storage->getFolderId();

			$trashFolder = $this->getTrashFolder($collectiveId);
			$trashStorage = $trashFolder->getStorage();
			$time = time();
			[$unJailedStorage, $unJailedInternalPath] = $this->unwrapJails($storage, $internalPath);
			$deletedBy = $this->userSession->getUser()?->getUID() ?? '';

			// Insert the trash record before moving the file so that the
			// on-disk name already matches the confirmed deleted_time.
			// The unique constraint on (folder_id, name, deleted_time) uses
			// second granularity, so concurrent deletes of same-named files
			// can collide.  Retry with an incremented timestamp on conflict.
			$time = time();
			for ($retry = 0; $retry < 1000; $retry++) {
				try {
					$this->trashManager->addTrashItem($collectiveId, $name, $time, $internalPath, $fileEntry->getId(), $deletedBy);
					break;
				} catch (\OCP\DB\Exception $e) {
					if (
						$e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION
						&& $retry < 999
					) {
						$time++;
					} else {
						throw $e;
					}
				}
			}

			$trashName = self::getTrashFilename($name, $time);
			$targetInternalPath = $trashFolder->getInternalPath() . '/' . $trashName;
			// Get pageId for trashing page in collectives page database
			$trashPageId = null;
			if ($fileEntry->getMimeType() === 'httpd/unix-directory') {
				// Try to use index page if folder is deleted
				if ($indexPageEntry = $storage->getCache()->get(rtrim($internalPath, '/') . '/' . PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX)) {
					$trashPageId = $indexPageEntry->getId();
				}
			} else {
				$trashPageId = $fileEntry->getId();
			}

			if ($trashStorage->moveFromStorage($unJailedStorage, $unJailedInternalPath, $targetInternalPath)) {
				if ($trashStorage->getCache()->getId($targetInternalPath) !== $fileEntry->getId()) {
					$trashStorage->getCache()->moveFromCache($unJailedStorage->getCache(), $unJailedInternalPath, $targetInternalPath);
				}
			} else {
				// Move failed — clean up the DB record to avoid an orphaned trash entry
				$this->trashManager->removeItem($collectiveId, $name, $time);
				throw new Exception('Failed to move collective item to trash');
			}

			// Trash page in collectives page database
			if ($trashPageId) {
				$this->pageMapper->trashByFileId($trashPageId);
			}

			return true;
		}
		return false;
	}

	private function unwrapJails(IStorage $storage, string $internalPath): array {
		$unJailedInternalPath = $internalPath;
		$unJailedStorage = $storage;
		while ($unJailedStorage->instanceOfStorage(Jail::class)) {
			$unJailedStorage = $unJailedStorage->getWrapperStorage();
			if ($unJailedStorage instanceof Jail) {
				$unJailedInternalPath = $unJailedStorage->getUnjailedPath($unJailedInternalPath);
			}
		}
		return [$unJailedStorage, $unJailedInternalPath];
	}

	private function userHasAccessToFolder(IUser $user, int $collectiveId): bool {
		$folders = $this->mountProvider->getFoldersForUser($user);
		$writePermissions = Constants::PERMISSION_READ + Constants::PERMISSION_UPDATE + Constants::PERMISSION_CREATE + Constants::PERMISSION_DELETE;
		$writeFolders = array_filter($folders, static fn (array $folder) => ($folder['permissions'] & $writePermissions) === $writePermissions);
		$collectiveIds = array_map(static fn (array $folder): int => $folder['folder_id'], $writeFolders);
		return in_array($collectiveId, $collectiveIds);
	}

	/**
	 * @throws NotPermittedException
	 */
	private function getNodeForTrashItem(IUser $user, TrashItem $trashItem): ?Node {
		[, $collectiveId, $path] = explode('/', $trashItem->getTrashPath(), 3);
		if (!$this->userHasAccessToFolder($user, (int)$collectiveId)) {
			throw new NotPermittedException('No permission to trash for collective');
		}
		$folders = $this->mountProvider->getFoldersForUser($user);
		foreach ($folders as $collectiveFolder) {
			if ($collectiveFolder['folder_id'] === (int)$collectiveId) {
				$trashRoot = $this->getTrashFolder((int)$collectiveId);
				try {
					return $trashRoot->get($path);
				} catch (NotFoundException) {
					return null;
				}
			}
		}
		return null;
	}

	/**
	 * @throws NotPermittedException
	 */
	private function getTrashRoot(): Folder {
		try {
			$folder = $this->getAppFolder()->get('trash');
			if (!$folder instanceof Folder) {
				throw new NotPermittedException('Trash root is not a folder');
			}
			return $folder;
		} catch (NotFoundException) {
			return $this->getAppFolder()->newFolder('trash');
		}
	}

	/**
	 * @throws NotPermittedException
	 */
	private function getTrashFolder(int $collectiveId): Folder {
		try {
			$folder = $this->getTrashRoot()->get((string)$collectiveId);
			if (!$folder instanceof Folder) {
				throw new NotPermittedException('Trash root is not a folder');
			}
			return $folder;
		} catch (NotFoundException) {
			return $this->getTrashRoot()->newFolder((string)$collectiveId);
		}
	}

	/**
	 * @throws NotPermittedException
	 * @throws NotFoundException
	 * @return list<CollectivePageTrashItem>
	 */
	private function getTrashForFolders(IUser $user, array $folders): array {
		$collectiveIds = array_map(static fn (array $folder): int => $folder['folder_id'], $folders);
		$rows = $this->trashManager->listTrashForCollectives($collectiveIds);
		$indexedRows = [];
		foreach ($rows as $row) {
			$key = $row['collective_id'] . '/' . $row['name'] . '/' . $row['deleted_time'];
			$indexedRows[$key] = $row;
		}

		$items = [];
		foreach ($folders as $folder) {
			$collectiveId = $folder['folder_id'];
			if (!$this->userHasAccessToFolder($user, (int)$collectiveId)) {
				continue;
			}

			$mountPoint = $folder['mount_point'];
			$trashFolder = $this->getTrashFolder($collectiveId);
			$content = $trashFolder->getDirectoryListing();
			foreach ($content as $item) {
				$pathParts = pathinfo($item->getName());
				$timestamp = (int)substr($pathParts['extension'], 1);
				$name = $pathParts['filename'];
				$key = $collectiveId . '/' . $name . '/' . $timestamp;
				$originalLocation = isset($indexedRows[$key]) ? $indexedRows[$key]['original_location'] : '';
				$deletedBy = isset($indexedRows[$key]) ? $indexedRows[$key]['deleted_by'] : '';

				if (method_exists($item, 'getFileInfo') && null !== $info = $item->getFileInfo()) {
					$info['name'] = $name;
					$items[] = new CollectivePageTrashItem(
						$this,
						$originalLocation,
						$timestamp,
						'/' . $collectiveId . '/' . $item->getName(),
						$info,
						$user,
						$this->userManager->get($deletedBy),
						$mountPoint,
					);
				}
			}
		}
		return $items;
	}

	/**
	 * @throws NotPermittedException
	 * @throws NotFoundException
	 */
	private function getTrashItemForFolders(IUser $user, array $folders, $name): ?ITrashItem {
		$collectiveIds = array_map(static fn (array $folder): int => $folder['folder_id'], $folders);
		$rows = $this->trashManager->listTrashForCollectives($collectiveIds);
		$indexedRows = [];
		foreach ($rows as $row) {
			$key = $row['collective_id'] . '/' . $row['name'] . '/' . $row['deleted_time'];
			$indexedRows[$key] = $row;
		}

		$items = [];
		foreach ($folders as $folder) {
			$collectiveId = $folder['folder_id'];
			if (!$this->userHasAccessToFolder($user, (int)$collectiveId)) {
				continue;
			}

			$mountPoint = $folder['mount_point'];
			$trashFolder = $this->getTrashFolder($collectiveId);
			try {
				$item = $trashFolder->get($name);
			} catch (NotFoundException) {
				continue;
			}

			$pathParts = pathinfo($item->getName());
			$timestamp = (int)substr($pathParts['extension'], 1);
			$name = $pathParts['filename'];
			$key = $collectiveId . '/' . $name . '/' . $timestamp;
			$originalLocation = isset($indexedRows[$key]) ? $indexedRows[$key]['original_location'] : '';
			$deletedBy = isset($indexedRows[$key]) ? $indexedRows[$key]['deleted_by'] : '';

			if (method_exists($item, 'getFileInfo') && null !== $info = $item->getFileInfo()) {
				$info['name'] = $name;
				return new CollectivePageTrashItem(
					$this,
					$originalLocation,
					$timestamp,
					'/' . $collectiveId . '/' . $item->getName(),
					$info,
					$user,
					$this->userManager->get($deletedBy),
					$mountPoint,
				);
			}
		}
		return null;
	}

	public function getTrashNodeById(IUser $user, int $fileId): ?Node {
		$trashNode = $this->findTrashNode($fileId);
		if ($trashNode !== null && $this->userHasAccessToFolder($user, $trashNode['collectiveId'])) {
			return $trashNode['node'];
		}

		return null;
	}

	/**
	 * @return array{collectiveId: int, node: Node}|null
	 */
	private function findTrashNode(int $fileId): ?array {
		try {
			/** @var Folder $trashFolder */
			$trashFolder = $this->getAppFolder()->get('trash');
			$storage = $this->getAppFolder()->getStorage();
			$path = $storage->getCache()->getPathById($fileId);
			if (!$path) {
				return null;
			}
			$absolutePath = $this->getAppFolder()->getMountPoint()->getMountPoint() . $path;
			$relativePath = $trashFolder->getRelativePath($absolutePath);
			if (!$relativePath) {
				return null;
			}
			[, $collectiveId] = explode('/', $relativePath);

			return [
				'collectiveId' => (int)$collectiveId,
				'node' => $trashFolder->get($relativePath),
			];
		} catch (NotFoundException) {
		}

		return null;
	}

	/**
	 * @throws NotPermittedException
	 */
	public function getTrashItemByCollectiveAndId(IUser $user, int $collectiveId, int $fileId): ?TrashItem {
		try {
			if (!$this->userHasAccessToFolder($user, $collectiveId)) {
				return null;
			}

			// Build the TrashItem object
			$trashFolder = $this->getTrashFolder($collectiveId);
			$trashNode = $this->getTrashNodeById($user, $fileId);

			// Ensure the resolved node belongs to the requested trash
			if ($trashNode === null || !str_starts_with($trashNode->getPath(), $trashFolder->getPath() . '/')) {
				return null;
			}

			// Get parent folder for index pages
			if ($trashNode instanceof File && NodeHelper::isIndexPage($trashNode)) {
				// The extra `get()` is required to resolve the lazy folder from getParent()
				$trashNode = $trashNode->getParent()->get('');
			}
			$trashItem = $this->trashManager->getTrashItemByFileId($trashNode->getId());
			if ($trashItem && method_exists($trashNode, 'getFileInfo')) {
				$pathParts = pathinfo($trashNode->getName());
				$name = $pathParts['filename'];

				if (null === $info = $trashNode->getFileInfo()) {
					throw new NotFoundException();
				}
				$info['name'] = $name;
				return new CollectivePageTrashItem(
					$this,
					$trashItem['original_location'],
					(int)$trashItem['deleted_time'],
					'/' . $collectiveId . '/' . $trashNode->getName(),
					$info,
					$user,
					null,
					$trashFolder->getMountPoint()->getMountPoint(),
				);
			}
		} catch (NotFoundException) {
		}

		return null;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function listTrashForCollective(IUser $user, int $collectiveId): array {
		if (!$this->userHasAccessToFolder($user, $collectiveId)) {
			return [];
		}

		return $this->getTrashFolder($collectiveId)->getDirectoryListing();
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws InvalidPathException
	 */
	public function cleanTrashFolder(int $collectiveId): void {
		$trashFolder = $this->getTrashFolder($collectiveId);

		foreach ($trashFolder->getDirectoryListing() as $node) {
			$node->delete();
		}

		$this->trashManager->emptyTrash($collectiveId);
	}

	/**
	 * @throws InvalidPathException
	 * @throws NotPermittedException
	 */
	public function deleteTrashFolder(int $collectiveId): void {
		$trashRoot = $this->getTrashRoot();
		try {
			$trashFolder = $trashRoot->get((string)$collectiveId);
			$this->cleanTrashFolder($collectiveId);
			$trashFolder->delete();
		} catch (NotFoundException) {
			// Folder doesn't exist
		}
	}

	/**
	 * @throws InvalidPathException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	public function expire(Expiration $expiration): int {
		$count = 0;
		$collectiveIds = array_map(static fn ($collective) => $collective->getId(), $this->collectiveMapper->getAll());
		foreach ($collectiveIds as $collectiveId) {
			$trashItems = $this->trashManager->listTrashForCollectives([$collectiveId]);

			$trashFolder = $this->getTrashFolder($collectiveId);
			$nodes = []; // cache
			foreach ($trashItems as $collectiveTrashItem) {
				$nodeName = self::getTrashFilename($collectiveTrashItem['name'], (int)$collectiveTrashItem['deleted_time']);
				try {
					$nodes[$nodeName] = $trashFolder->get($nodeName);
				} catch (NotFoundException) {
					$this->trashManager->removeItem($collectiveId, $collectiveTrashItem['name'], (int)$collectiveTrashItem['deleted_time']);
					continue;
				}
			}
			foreach ($trashItems as $collectiveTrashItem) {
				if ($expiration->isExpired($collectiveTrashItem['deleted_time'])) {
					$nodeName = self::getTrashFilename($collectiveTrashItem['name'], (int)$collectiveTrashItem['deleted_time']);
					if (!isset($nodes[$nodeName])) {
						continue;
					}

					$node = $nodes[$nodeName];
					if ($node->getStorage()->unlink($node->getInternalPath()) === false) {
						$this->logger->error('Failed to remove item from trashbin: ' . $node->getPath());
						continue;
					}
					// only count up after checking if removal is possible
					$count++;
					$node->getStorage()->getCache()->remove($node->getInternalPath());
					$this->trashManager->removeItem($collectiveId, $collectiveTrashItem['name'], (int)$collectiveTrashItem['deleted_time']);
					if (!is_null($collectiveTrashItem['file_id']) && !is_null($this->versionsBackend)) {
						$this->versionsBackend->deleteAllVersionsForFile($collectiveId, $collectiveTrashItem['file_id']);
					}
				} else {
					break;
				}
			}
		}

		$this->cleanupDeletedFoldersTrash($collectiveIds);

		return $count;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws InvalidPathException
	 */
	private function cleanupDeletedFoldersTrash(array $collectiveIds): void {
		$trashRoot = $this->getTrashRoot();
		foreach ($trashRoot->getDirectoryListing() as $trashFolder) {
			$collectiveId = $trashFolder->getName();
			if (is_numeric($collectiveId)) {
				$collectiveId = (int)$collectiveId;
				if (!in_array($collectiveId, $collectiveIds, true)) {
					$this->cleanTrashFolder($collectiveId);
					$this->getTrashFolder($collectiveId)->delete();
				}
			}
		}
	}

	/**
	 * Copied from OCA\Files_Trashbin\Trashbin::getTrashFilename
	 */
	private static function getTrashFilename(string $filename, int $timestamp): string {
		$trashFilename = $filename . '.d' . $timestamp;
		$length = strlen($trashFilename);
		// oc_filecache `name` column has a limit of 250 chars
		$maxLength = 250;
		if ($length > $maxLength) {
			$trashFilename = substr_replace(
				$trashFilename,
				'',
				$maxLength / 2,
				$length - $maxLength
			);
		}
		return $trashFilename;
	}
}
