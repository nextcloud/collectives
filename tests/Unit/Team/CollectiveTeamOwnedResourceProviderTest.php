<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Team;

use OCA\Collectives\AppInfo\Application;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Service\CircleHelper;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\NotFoundException as CollectiveNotFoundException;
use OCA\Collectives\Service\NotPermittedException as CollectiveNotPermittedException;
use OCA\Collectives\Service\UnprocessableEntityException;
use OCA\Collectives\Team\CollectiveTeamOwnedResourceProvider;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Teams\ITeamOwnedResourceProvider;
use Test\TestCase;

class CollectiveTeamOwnedResourceProviderTest extends TestCase {
	private CollectiveMapper $mapper;
	private CollectiveService $service;
	private CircleHelper $circleHelper;
	private IUserManager $userManager;
	private IFactory $l10nFactory;
	private CollectiveTeamOwnedResourceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		if (!interface_exists(ITeamOwnedResourceProvider::class)) {
			self::markTestSkipped('ITeamOwnedResourceProvider requires Nextcloud 36 or later');
		}
		$this->mapper = $this->createMock(CollectiveMapper::class);
		$this->service = $this->createMock(CollectiveService::class);
		$this->circleHelper = $this->createMock(CircleHelper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->with('collectives.start.index')->willReturn('https://nextcloud.example.com/apps/collectives/');
		$this->provider = new CollectiveTeamOwnedResourceProvider($this->mapper, $this->service, $urlGenerator, 'session-user', $this->circleHelper, $this->userManager, $this->l10nFactory);
	}

	public function testOwnedByTeamResolvesOnlyRequestedResourcesForTeam(): void {
		$collective = new Collective();
		$collective->setId(42);
		$collective->setName('Team');
		$collective->setCircleId('team-id');
		$this->service->expects(self::once())->method('getCollective')->with(42, 'session-user')->willReturn($collective);

		$resources = $this->provider->getOwnedByTeam('team-id', ['42', 'invalid']);

		self::assertCount(1, $resources);
		self::assertSame('42', $resources[0]->getId());
		self::assertSame('https://nextcloud.example.com/apps/collectives/Team', $resources[0]->getUrl());
	}

	public function testOwnedByTeamWithoutCollective(): void {
		$this->service->method('getCollective')->willThrowException(new CollectiveNotFoundException());

		self::assertSame([], $this->provider->getOwnedByTeam('team-id', ['42']));
	}

	public function testOwnedByTeamOmitsCollectiveFromAnotherTeam(): void {
		$collective = new Collective();
		$collective->setId(42);
		$collective->setCircleId('another-team');
		$this->service->method('getCollective')->willReturn($collective);

		self::assertSame([], $this->provider->getOwnedByTeam('team-id', ['42']));
	}

	public function testGetOwningTeamIdForCollective(): void {
		$collective = new Collective();
		$collective->setCircleId('team-id');
		$this->mapper->expects(self::once())->method('findByIdAndUser')->with(42)->willReturn($collective);

		self::assertSame('team-id', $this->provider->getOwningTeamId('collective', '42'));
	}

	public function testGetOwningTeamIdForMissingCollective(): void {
		$this->mapper->expects(self::once())->method('findByIdAndUser')->with(42)->willReturn(null);

		self::assertNull($this->provider->getOwningTeamId('collective', '42'));
	}

	/**
	 * @dataProvider unsupportedActivityObjectProvider
	 */
	public function testGetOwningTeamIdIgnoresUnsupportedActivityObjects(string $objectType, string $objectId): void {
		$this->mapper->expects(self::never())->method('findByIdAndUser');

		self::assertNull($this->provider->getOwningTeamId($objectType, $objectId));
	}

	public static function unsupportedActivityObjectProvider(): array {
		return [
			'other type' => ['room', '42'],
			'invalid ID' => ['collective', '42invalid'],
			'zero ID' => ['collective', '0'],
			'out of range ID' => ['collective', PHP_INT_MAX . '0'],
		];
	}

	public function testCreateActionsOnlyAvailableToAdminsWithoutCollective(): void {
		$this->expectCreateAllowed();
		$user = $this->createMock(IUser::class);
		$l10n = $this->createMock(IL10N::class);
		$this->userManager->method('get')->with('admin')->willReturn($user);
		$this->l10nFactory->method('getUserLanguage')->with($user)->willReturn('de');
		$this->l10nFactory->method('get')->with(Application::APP_NAME, 'de')->willReturn($l10n);
		$l10n->method('t')->with('Create a collective')->willReturn('Kollektiv erstellen');

		self::assertSame(
			[['id' => 'create-collective', 'label' => 'Kollektiv erstellen']],
			$this->provider->getCreateActions('team-id', 'admin', null),
		);
	}

	public function testCreateActionsAreUnavailableToNonAdmins(): void {
		$this->circleHelper->method('isAdmin')->with('team-id', 'member')->willReturn(false);
		$this->userManager->expects(self::never())->method('get');

		self::assertSame([], $this->provider->getCreateActions('team-id', 'member', null));
	}

	public function testTrashedCollectiveBlocksCreateAction(): void {
		$this->circleHelper->method('isAdmin')->with('team-id', 'admin')->willReturn(true);
		$this->mapper->expects(self::once())->method('findByCircleId')->with('team-id', true)->willReturn(new Collective());

		self::assertSame([], $this->provider->getCreateActions('team-id', 'admin', null));
	}

	public function testCreateReturnsTeamResource(): void {
		$this->expectCreateAllowed();
		$collective = new Collective();
		$collective->setId(42);
		$collective->setName('Team name');
		$collective->setSlug('team-name');
		$this->expectUserAndLanguage('admin', 'de');
		$this->service->expects(self::once())->method('createCollective')->with('admin', 'de', 'Team name', null, 'team-id')->willReturn([$collective, '']);

		$resource = $this->provider->createResourceForAction('create-collective', 'team-id', 'Team name', 'admin', null);

		self::assertSame('42', $resource->getId());
		self::assertSame('Team name', $resource->getLabel());
		self::assertSame('https://nextcloud.example.com/apps/collectives/team-name', $resource->getUrl());
	}

	public function testCreateRejectsUnknownAction(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->provider->createResourceForAction('unknown', 'team-id', 'Team name', 'admin', null);
	}

	public function testCreateRechecksAdminPermission(): void {
		$this->circleHelper->method('isAdmin')->with('team-id', 'member')->willReturn(false);
		$this->service->expects(self::never())->method('createCollective');
		$this->expectException(NotPermittedException::class);

		$this->provider->createResourceForAction('create-collective', 'team-id', 'Team name', 'member', null);
	}

	public function testCreateTranslatesExistingCollective(): void {
		$this->expectCreateAllowed();
		$this->service->method('createCollective')->willThrowException(new UnprocessableEntityException('Collective already exists.'));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Collective already exists.');

		$this->expectUserAndLanguage('admin', 'de');
		$this->provider->createResourceForAction('create-collective', 'team-id', 'Team name', 'admin', null);
	}

	public function testCreateTranslatesServiceErrors(): void {
		$this->expectCreateAllowed();
		$this->service->method('createCollective')->willThrowException(new CollectiveNotPermittedException('Team administration required'));
		$this->expectException(NotPermittedException::class);
		$this->expectExceptionMessage('Team administration required');

		$this->expectUserAndLanguage('admin', 'de');
		$this->provider->createResourceForAction('create-collective', 'team-id', 'Team name', 'admin', null);
	}

	public function testRenameIsNotSupported(): void {
		$this->expectException(NotPermittedException::class);
		$this->provider->renameResource('team-id', '42', 'admin', 'New name');
	}

	public function testDeleteIsNotSupported(): void {
		$this->expectException(NotPermittedException::class);
		$this->provider->deleteResource('team-id', '42', 'admin');
	}

	private function expectCreateAllowed(): void {
		$this->circleHelper->method('isAdmin')->with('team-id', 'admin')->willReturn(true);
		$this->mapper->method('findByCircleId')->with('team-id', true)->willReturn(null);
	}

	private function expectUserAndLanguage(string $userId, string $language): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->with($userId)->willReturn($user);
		$this->l10nFactory->method('getUserLanguage')->with($user)->willReturn($language);
	}
}
