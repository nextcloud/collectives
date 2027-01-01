<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Team;

use OCA\Collectives\AppInfo\Application;
use OCA\Collectives\CacheListener;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\NotPermittedException;
use OCA\Collectives\Team\CollectiveTeamOwnedResourceProvider;
use OCA\Collectives\Team\CollectiveTeamResourceProvider;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IURLGenerator;
use OCP\Teams\ITeamOwnedResourceProvider;
use Psr\Container\ContainerInterface;
use Test\TestCase;

class CollectiveTeamResourceProviderTest extends TestCase {
	private CollectiveMapper $mapper;
	private CollectiveService $service;
	private CollectiveTeamResourceProvider $provider;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(CollectiveMapper::class);
		$this->service = $this->createMock(CollectiveService::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->with('collectives.start.index')->willReturn('https://nextcloud.example.com/apps/collectives/');
		$this->provider = new CollectiveTeamResourceProvider($this->mapper, $this->service, $urlGenerator, 'user');
	}

	public function testApplicationRegistersProviderMatchingServerVersion(): void {
		$expected = interface_exists(ITeamOwnedResourceProvider::class)
			? CollectiveTeamOwnedResourceProvider::class
			: CollectiveTeamResourceProvider::class;
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects(self::once())->method('registerTeamResourceProvider')->with($expected);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(CacheListener::class)->willReturn($this->createMock(CacheListener::class));
		$app = $this->getMockBuilder(Application::class)->disableOriginalConstructor()->onlyMethods(['getContainer'])->getMock();
		$app->method('getContainer')->willReturn($container);

		$app->register($context);
	}

	public function testSharedWithReturnsCollectiveOfTeam(): void {
		$collective = $this->collective();
		$this->mapper->method('findByCircleId')->with('team-id')->willReturn($collective);
		$this->service->expects(self::once())->method('getCollective')->with(42, 'user')->willReturn($collective);

		$resources = $this->provider->getSharedWith('team-id');

		self::assertCount(1, $resources);
		self::assertSame($this->provider, $resources[0]->getProvider());
		self::assertSame('42', $resources[0]->getId());
		self::assertSame('Team & friends', $resources[0]->getLabel());
		self::assertSame('https://nextcloud.example.com/apps/collectives/team-friends-42', $resources[0]->getUrl());
		self::assertSame('📚', $resources[0]->getIconEmoji());
	}

	public function testSharedWithFallsBackToNameWithoutSlug(): void {
		$collective = $this->collective();
		$collective->setSlug(null);
		$this->mapper->method('findByCircleId')->willReturn($collective);
		$this->service->method('getCollective')->willReturn($collective);

		$resources = $this->provider->getSharedWith('team-id');

		self::assertSame('https://nextcloud.example.com/apps/collectives/Team%20%26%20friends', $resources[0]->getUrl());
	}

	public function testSharedWithIsEmptyWithoutAccess(): void {
		$this->mapper->method('findByCircleId')->willReturn($this->collective());
		$this->service->method('getCollective')->willThrowException(new NotPermittedException());

		self::assertSame([], $this->provider->getSharedWith('team-id'));
	}

	public function testTeamsForResource(): void {
		$collective = $this->collective();
		$this->service->method('getCollective')->with(42, 'user')->willReturn($collective);

		self::assertSame(['team-id'], $this->provider->getTeamsForResource('42'));
		self::assertTrue($this->provider->isSharedWithTeam('team-id', '42'));
		self::assertFalse($this->provider->isSharedWithTeam('other-team', '42'));
	}

	public function testIconFollowsThemeColor(): void {
		$svg = new \DOMDocument();
		self::assertTrue($svg->loadXML($this->provider->getIconSvg()));
		$paths = $svg->getElementsByTagName('path');
		self::assertGreaterThan(0, $paths->length);
		foreach ($paths as $path) {
			self::assertContains($path->getAttribute('fill'), ['', 'currentColor']);
		}
	}

	private function collective(): Collective {
		$collective = new Collective();
		$collective->setId(42);
		$collective->setName('Team & friends');
		$collective->setSlug('team-friends');
		$collective->setEmoji('📚');
		$collective->setCircleId('team-id');
		return $collective;
	}
}
