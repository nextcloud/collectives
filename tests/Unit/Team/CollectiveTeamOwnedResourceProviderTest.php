<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Team;

use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\NotPermittedException;
use OCA\Collectives\Service\UnprocessableEntityException;
use OCA\Collectives\Team\CollectiveTeamOwnedResourceProvider;
use OCP\Files\NotPermittedException as FilesNotPermittedException;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Teams\ITeamOwnedResourceProvider;
use Test\TestCase;

class CollectiveTeamOwnedResourceProviderTest extends TestCase {
	private CollectiveMapper $mapper;
	private CollectiveService $service;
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
		$this->userManager = $this->createMock(IUserManager::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->with('collectives.start.index')->willReturn('https://nextcloud.example.com/apps/collectives/');
		$this->provider = new CollectiveTeamOwnedResourceProvider($this->mapper, $this->service, $urlGenerator, 'session-user', $this->userManager, $this->l10nFactory);
	}

	public function testOwnedByTeamUsesRequestedUser(): void {
		$collective = new Collective();
		$collective->setId(42);
		$collective->setName('Team');
		$this->mapper->method('findByCircleId')->with('team-id')->willReturn($collective);
		$this->service->expects(self::once())->method('getCollective')->with(42, 'member')->willReturn($collective);

		$resources = $this->provider->getOwnedByTeam('team-id', 'member', false, null);

		self::assertCount(1, $resources);
		self::assertSame('42', $resources[0]->getId());
		self::assertSame('https://nextcloud.example.com/apps/collectives/Team', $resources[0]->getUrl());
	}

	public function testOwnedByTeamWithoutCollective(): void {
		$this->mapper->method('findByCircleId')->willReturn(null);
		$this->service->expects(self::never())->method('getCollective');

		self::assertSame([], $this->provider->getOwnedByTeam('team-id', 'member', false, null));
	}

	public function testOnlyAdminCanCreate(): void {
		$this->mapper->method('findByCircleId')->with('team-id', true)->willReturn(null);

		self::assertFalse($this->provider->canCreateResource('team-id', 'member', false, null));
		self::assertTrue($this->provider->canCreateResource('team-id', 'admin', true, null));
	}

	public function testTrashedCollectiveBlocksCreation(): void {
		$this->mapper->expects(self::once())->method('findByCircleId')->with('team-id', true)->willReturn(new Collective());

		self::assertFalse($this->provider->canCreateResource('team-id', 'admin', true, null));
	}

	public function testCreateReturnsCollectiveId(): void {
		$this->expectCreateAllowed();
		$collective = new Collective();
		$collective->setId(42);
		$this->service->expects(self::once())->method('createCollective')->with('admin', 'de', 'Team name', null, 'team-id')->willReturn([$collective, '']);

		self::assertSame('42', $this->provider->createResource('team-id', 'Team name', 'admin', true, null));
	}

	public function testCreateRejectsNonAdmin(): void {
		$this->service->expects(self::never())->method('createCollective');
		$this->expectException(FilesNotPermittedException::class);

		$this->provider->createResource('team-id', 'Team name', 'member', false, null);
	}

	public function testCreateTranslatesExistingCollective(): void {
		$this->expectCreateAllowed();
		$this->service->method('createCollective')->willThrowException(new UnprocessableEntityException('Collective already exists.'));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Collective already exists.');

		$this->provider->createResource('team-id', 'Team name', 'admin', true, null);
	}

	public function testCreateTranslatesServiceErrors(): void {
		$this->expectCreateAllowed();
		$this->service->method('createCollective')->willThrowException(new NotPermittedException('Team administration required'));
		$this->expectException(FilesNotPermittedException::class);
		$this->expectExceptionMessage('Team administration required');

		$this->provider->createResource('team-id', 'Team name', 'admin', true, null);
	}

	private function expectCreateAllowed(): void {
		$this->mapper->method('findByCircleId')->willReturn(null);
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->with('admin')->willReturn($user);
		$this->l10nFactory->method('getUserLanguage')->with($user)->willReturn('de');
	}
}
