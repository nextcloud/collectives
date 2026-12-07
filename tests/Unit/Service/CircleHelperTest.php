<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Service;

use OCA\Circles\CirclesManager;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Collectives\Service\CircleHelper;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Test\TestCase;

class CircleHelperTest extends TestCase {
	private CirclesManager&MockObject $circlesManager;
	private CircleHelper $helper;

	protected function setUp(): void {
		parent::setUp();

		$this->circlesManager = $this->createMock(CirclesManager::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')
			->with(CirclesManager::class)
			->willReturn($this->circlesManager);

		$this->helper = new CircleHelper($container);
	}

	public function testCreateCircleSkipsTeamFolder(): void {
		$this->circlesManager->method('probeCircles')
			->willReturn([]);
		$this->circlesManager->method('getFederatedUser')
			->willReturn($this->createMock(FederatedUser::class));

		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')
			->willReturn('circleId');

		$this->circlesManager->expects($this->once())
			->method('createCircle')
			->with('name', null, false, false, false)
			->willReturn($circle);
		$this->circlesManager->expects($this->once())
			->method('flagAsAppManaged')
			->with('circleId');

		self::assertSame($circle, $this->helper->createCircle('name', 'jane'));
	}
}
