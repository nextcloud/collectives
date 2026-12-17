<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Mount;

use Exception;
use OC\Files\Cache\Cache;
use OC\Files\Filesystem;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Fs\UserFolderHelper;
use OCA\Collectives\Service\CircleException;
use OCA\Collectives\Service\CollectiveHelper;
use OCA\Collectives\Service\MissingDependencyException;
use OCA\Collectives\Service\NotFoundException;
use OCA\Collectives\Service\NotPermittedException;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IMountProvider;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Config\IPartialMountProvider;
use OCP\Files\Config\MountProviderArgs;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IStorageFactory;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Container\ContainerExceptionInterface;
use Psr\Log\LoggerInterface;

class MountProvider implements IMountProvider, IPartialMountProvider {
	public function __construct(
		private readonly CollectiveHelper $collectiveHelper,
		private readonly CollectiveFolderManager $collectiveFolderManager,
		private readonly IDBConnection $connection,
		private readonly IMountProviderCollection $mountProviderCollection,
		private readonly IMimeTypeLoader $mimeTypeLoader,
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly UserFolderHelper $userFolderHelper,
		private readonly IUserSession $userSession,
	) {
	}

	public function getFoldersForUser(IUser $user): array {
		$folders = [];

		try {
			$collectives = $this->collectiveHelper->getCollectivesForUser($user->getUID(), true, false);
		} catch (ContainerExceptionInterface|MissingDependencyException|NotFoundException|NotPermittedException|CircleException $e) {
			$this->log($e);
			return $folders;
		}

		// Stop here if no collectives were found
		if ($collectives === []) {
			return $folders;
		}

		$userFolderSetting = $this->userFolderHelper->getUserFolderSetting($user->getUID());
		$mountPointPath = ($userFolderSetting === DIRECTORY_SEPARATOR)
			? ''
			: $userFolderSetting . DIRECTORY_SEPARATOR;

		$isShare = $this->userSession->getUser() === null;
		$collectiveIds = array_map(fn (Collective $collective): int => $collective->getId(), $collectives);
		$cacheEntriesPerCollectiveId = $this->collectiveFolderManager->getFolderFileCachePerCollectiveId($collectiveIds);
		foreach ($collectives as $collective) {
			/** @var array|null $cacheEntry */
			$cacheEntry = $cacheEntriesPerCollectiveId[$collective->getId()] ?? null;
			if ($cacheEntry === null) {
				$this->logger->warning('Could not find cache entry for collective ' . $collective->getId());
				continue;
			}
			$cacheEntry['mount_point'] = $collective->getName();
			$folders[] = [
				'folder_id' => $collective->getId(),
				'mount_point' => $mountPointPath . $collective->getName(),
				'permissions' => $collective->getUserPermissions($isShare),
				'rootCacheEntry' => (isset($cacheEntry['fileid'])) ? Cache::cacheEntryFromData($cacheEntry, $this->mimeTypeLoader) : null
			];
		}

		return $folders;
	}

	public function getMountsForUser(IUser $user, IStorageFactory $loader): array {
		if (!$this->isEnabledForUser($user)) {
			return [];
		}

		$folders = $this->getFoldersForUser($user);

		// If there are no collectives, don't create any mounts
		if (empty($folders)) {
			return [];
		}

		$mounts = [];

		// Get user folder setting to determine user mount point path
		$userFolderSetting = $this->userFolderHelper->getUserFolderSetting($user->getUID());

		try {
			// Delete or rename existing node to avoid conflicts
			$this->resolveNameConflict($user, trim($userFolderSetting, '/'));
		} catch (Exception $e) {
			$this->log($e);
		}

		try {
			// Create the collectives root mount point with empty storage
			// The empty storage ensures only mount points exist here, no actual files
			$userMountPoint = '/' . $user->getUID() . '/files' . $userFolderSetting;

			$mounts[] = new CollectivesUserMountPoint(
				$userMountPoint,
				null,
				$loader
			);

			// Create mount points for individual collectives
			$collectiveMounts = array_filter(array_map(fn ($folder): ?IMountPoint => $this->collectiveFolderManager->getMount(
				$folder['folder_id'],
				'/' . $user->getUID() . '/files/' . $folder['mount_point'],
				$folder['permissions'],
				$folder['rootCacheEntry'],
				$loader,
				$user
			), $folders));

			return array_values(array_merge($mounts, $collectiveMounts));
		} catch (FilesNotFoundException|Exception $e) {
			$this->log($e);
			return [];
		}
	}

	/**
	 * @param non-empty-list<MountProviderArgs> $mountProviderArgs
	 * @return array<string, IMountPoint>
	 */
	public function getMountsForPath(string $setupPathHint, bool $forChildren, array $mountProviderArgs, IStorageFactory $loader): array {
		$user = $mountProviderArgs[0]->mountInfo->getUser();
		if (!$this->isEnabledForUser($user)) {
			return [];
		}

		$userMountPoint = self::formatMountPoint('/' . $user->getUID() . '/files' . $this->userFolderHelper->getUserFolderSetting($user->getUID()));

		$mounts = [];
		/** @var array<int, MountProviderArgs> $collectiveArgs */
		$collectiveArgs = [];
		try {
			foreach ($mountProviderArgs as $mountProviderArg) {
				$mountPoint = $mountProviderArg->mountInfo->getMountPoint();
				if ($mountPoint === $userMountPoint) {
					$mounts[$mountPoint] = new CollectivesUserMountPoint($mountPoint, null, $loader);
					continue;
				}

				$collectiveId = $this->collectiveFolderManager->getCollectiveIdFromRootCacheEntry($mountProviderArg->cacheEntry);
				if ($collectiveId !== null) {
					$collectiveArgs[$collectiveId] = $mountProviderArg;
				}
			}

			if ($collectiveArgs === []) {
				return $mounts;
			}

			$collectives = $this->collectiveHelper->getCollectivesForUser($user->getUID(), true, false);
		} catch (ContainerExceptionInterface|MissingDependencyException|NotFoundException|NotPermittedException|CircleException|FilesNotFoundException $e) {
			$this->log($e);
			return $mounts;
		}

		$isShare = $this->userSession->getUser() === null;
		foreach ($collectives as $collective) {
			$mountProviderArg = $collectiveArgs[$collective->getId()] ?? null;
			if ($mountProviderArg === null) {
				continue;
			}

			// Skip if the collective got renamed or the user folder setting changed
			$mountPoint = self::formatMountPoint($userMountPoint . $collective->getName());
			if ($mountProviderArg->mountInfo->getMountPoint() !== $mountPoint) {
				continue;
			}

			try {
				$mount = $this->collectiveFolderManager->getMount(
					$collective->getId(),
					$mountPoint,
					$collective->getUserPermissions($isShare),
					$mountProviderArg->cacheEntry,
					$loader,
					$user,
				);
			} catch (Exception $e) {
				$this->log($e);
				continue;
			}

			if ($mount !== null) {
				$mounts[$mountPoint] = $mount;
			}
		}

		return $mounts;
	}

	/**
	 * Same format as {@see \OC\Files\Mount\MountPoint::getMountPoint()}
	 */
	private static function formatMountPoint(string $path): string {
		return rtrim(Filesystem::normalizePath($path), '/') . '/';
	}

	private function isEnabledForUser(IUser $user): bool {
		return $this->appManager->isEnabledForUser('circles', $user)
			&& $this->appManager->isEnabledForUser('collectives', $user);
	}

	private function log(Exception $e): void {
		$this->logger->error('Collectives App Error: ' . $e->getMessage(),
			['exception' => $e]
		);
	}

	private function resolveNameConflict(IUser $user, string $path): void {
		$userHome = $this->mountProviderCollection->getHomeMountForUser($user);
		$filesPath = 'files/' . $path;
		$filesPathHash = md5($filesPath);

		$query = $this->connection->getQueryBuilder();
		$query->select($query->func()->count('path'))
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter($userHome->getNumericStorageId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('path_hash', $query->createNamedParameter($filesPathHash, IQueryBuilder::PARAM_STR)));

		if ($query->executeQuery()->fetchOne() === 0) {
			// No conflicting entry found
			return;
		};

		/** @var IStorage $userHomeStorage */
		$userHomeStorage = $userHome->getStorage();
		$userHomeCache = $userHomeStorage->getCache();
		$userFolderCacheEntry = $userHomeCache->get($filesPath);

		// Check if node is a folder and empty
		$isEmptyDir = false;
		if ($userFolderCacheEntry !== false && $userFolderCacheEntry->getMimeType() === 'httpd/unix-directory') {
			$query = $this->connection->getQueryBuilder();
			$query->select($query->func()->count('path'))
				->from('filecache')
				->where($query->expr()->eq('parent', $query->createNamedParameter($userFolderCacheEntry->getId(), IQueryBuilder::PARAM_INT)));
			if ($query->executeQuery()->fetchOne() === 0) {
				$isEmptyDir = true;
			}
		}

		if ($isEmptyDir) {
			// Delete empty folder
			$userHomeStorage->rmdir($filesPath);
			$userHomeCache->remove($filesPath);
			$userHomeStorage->getPropagator()->propagateChange($filesPath, time());
		} else {
			// Rename node
			$i = 0;
			do {
				$folderName = $path . ' (' . ++$i . ')';
			} while ($userHomeCache->inCache('files/' . $folderName));

			$userHomeStorage->rename($filesPath, 'files/' . $folderName);
			$userHomeCache->move($filesPath, 'files/' . $folderName);
			$userHomeStorage->getPropagator()->propagateChange('files/' . $folderName, time());
		}
	}
}
