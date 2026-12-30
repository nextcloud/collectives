<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Mount;

use OCA\Collectives\Db\Collective;
use OCA\Collectives\Fs\UserFolderHelper;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Mount\CollectivesUserMountPoint;
use OCA\Collectives\Mount\MountProvider;
use OCA\Collectives\Service\CollectiveHelper;
use OCP\App\IAppManager;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Config\MountProviderArgs;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorageFactory;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class MountProviderTest extends TestCase {
	private CollectiveHelper&MockObject $collectiveHelper;
	private CollectiveFolderManager&MockObject $collectiveFolderManager;
	private UserFolderHelper&MockObject $userFolderHelper;
	private IStorageFactory&MockObject $loader;
	private IUser&MockObject $user;
	private MountProvider $mountProvider;

	protected function setUp(): void {
		parent::setUp();

		$this->collectiveHelper = $this->createMock(CollectiveHelper::class);
		$this->collectiveFolderManager = $this->createMock(CollectiveFolderManager::class);
		$this->loader = $this->createMock(IStorageFactory::class);
		$this->loader->method('wrap')->willReturnArgument(1);

		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('bob');

		$this->userFolderHelper = $this->createMock(UserFolderHelper::class);
		$this->userFolderHelper->method('getUserFolderSetting')->with('bob')->willReturn('/.Collectives');

		$this->collectiveFolderManager->method('getCollectiveIdFromRootCacheEntry')
			->willReturnCallback(fn (ICacheEntry $entry): ?int => ctype_digit($entry->getName()) ? (int)$entry->getName() : null);

		$this->mountProvider = $this->createMountProvider(true);
	}

	private function createMountProvider(bool $enabled): MountProvider {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn($enabled);

		return new MountProvider(
			$this->collectiveHelper,
			$this->collectiveFolderManager,
			$this->createMock(IDBConnection::class),
			$this->createMock(IMountProviderCollection::class),
			$this->createMock(IMimeTypeLoader::class),
			$appManager,
			$this->createMock(LoggerInterface::class),
			$this->userFolderHelper,
			$this->createMock(IUserSession::class),
		);
	}

	private function getArgs(string $mountPoint, string $rootName): MountProviderArgs {
		$mountInfo = $this->createMock(ICachedMountInfo::class);
		$mountInfo->method('getUser')->willReturn($this->user);
		$mountInfo->method('getMountPoint')->willReturn($mountPoint);
		$cacheEntry = $this->createMock(ICacheEntry::class);
		$cacheEntry->method('getName')->willReturn($rootName);
		return new MountProviderArgs($mountInfo, $cacheEntry);
	}

	private function getCollective(int $id, string $name): Collective {
		$collective = new Collective();
		$collective->setId($id);
		$collective->setName($name);
		return $collective;
	}

	public function testReturnsNothingIfDisabledForUser(): void {
		$mountProvider = $this->createMountProvider(false);

		$this->collectiveHelper->expects(self::never())->method('getCollectivesForUser');
		self::assertSame([], $mountProvider->getMountsForPath(
			'/bob/files/.Collectives/A',
			false,
			[$this->getArgs('/bob/files/.Collectives/A/', '1')],
			$this->loader,
		));
	}

	public function testUserMountPointWithoutCollectiveLookup(): void {
		$this->collectiveHelper->expects(self::never())->method('getCollectivesForUser');
		$this->collectiveFolderManager->expects(self::never())->method('getMount');

		$mounts = $this->mountProvider->getMountsForPath(
			'/bob/files/.Collectives',
			false,
			[$this->getArgs('/bob/files/.Collectives/', '')],
			$this->loader,
		);

		self::assertSame(['/bob/files/.Collectives/'], array_keys($mounts));
		self::assertInstanceOf(CollectivesUserMountPoint::class, $mounts['/bob/files/.Collectives/']);
		self::assertSame('/bob/files/.Collectives/', $mounts['/bob/files/.Collectives/']->getMountPoint());
	}

	public function testReturnsOnlyRequestedCollectivesWithMatchingMountPoint(): void {
		$this->collectiveHelper->expects(self::once())
			->method('getCollectivesForUser')
			->with('bob', true, false)
			->willReturn([
				$this->getCollective(1, 'A'),
				$this->getCollective(2, 'Renamed'),
				$this->getCollective(3, 'Not requested'),
			]);

		$argsA = $this->getArgs('/bob/files/.Collectives/A/', '1');
		$mountA = $this->createMock(IMountPoint::class);
		$this->collectiveFolderManager->expects(self::once())
			->method('getMount')
			->with(1, '/bob/files/.Collectives/A/', self::anything(), $argsA->cacheEntry, $this->loader, $this->user)
			->willReturn($mountA);

		$mounts = $this->mountProvider->getMountsForPath(
			'/bob/files/.Collectives',
			true,
			[
				$argsA,
				$this->getArgs('/bob/files/.Collectives/B/', '2'),
				$this->getArgs('/bob/files/.Collectives/Left/', '4'),
				$this->getArgs('/bob/files/.Collectives/Other/', 'not-a-collective'),
			],
			$this->loader,
		);

		self::assertSame(['/bob/files/.Collectives/A/' => $mountA], $mounts);
	}

	public function testSkipsCollectiveLookupWithoutCollectiveRoots(): void {
		$this->collectiveHelper->expects(self::never())->method('getCollectivesForUser');

		self::assertSame([], $this->mountProvider->getMountsForPath(
			'/bob/files/.Collectives/Other',
			false,
			[$this->getArgs('/bob/files/.Collectives/Other/', 'not-a-collective')],
			$this->loader,
		));
	}
}
