<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Service;

use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Db\CollectiveUserSettingsMapper;
use OCA\Collectives\Service\CircleHelper;
use OCA\Collectives\Service\CollectiveHelper;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CollectiveHelperTest extends TestCase {
	private CollectiveMapper&MockObject $collectiveMapper;
	private CollectiveUserSettingsMapper&MockObject $userSettingsMapper;
	private CircleHelper&MockObject $circleHelper;
	private CollectiveHelper $helper;

	protected function setUp(): void {
		parent::setUp();

		$this->collectiveMapper = $this->createMock(CollectiveMapper::class);
		$this->userSettingsMapper = $this->createMock(CollectiveUserSettingsMapper::class);
		$this->circleHelper = $this->createMock(CircleHelper::class);
		$this->helper = new CollectiveHelper($this->collectiveMapper, $this->userSettingsMapper, $this->circleHelper);
	}

	private function mockCollective(int $id, string $circleId): Circle&MockObject {
		$initiator = new Member();
		$initiator->setLevel(Member::LEVEL_MODERATOR);
		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')->willReturn($circleId);
		$circle->method('getSanitizedName')->willReturn('Name of ' . $circleId);
		$circle->method('getInitiator')->willReturn($initiator);

		$collective = new Collective();
		$collective->setId($id);
		$collective->setCircleId($circleId);
		$this->collectiveMapper->method('findByCircleIds')->willReturn([$collective]);
		$this->circleHelper->method('getCircles')->with('jane')->willReturn([$circle]);

		return $circle;
	}

	public function testCanLeaveUsesTheLoadedCircle(): void {
		$circle = $this->mockCollective(1, 'circle1');
		$this->circleHelper->expects($this->once())
			->method('canLeave')
			->with($this->identicalTo($circle))
			->willReturn(true);

		$collectives = $this->helper->getCollectivesForUser('jane', getCanLeave: true);

		self::assertTrue($collectives[0]->getCanLeave());
		self::assertSame('Name of circle1', $collectives[0]->getName());
		self::assertSame(Member::LEVEL_MODERATOR, $collectives[0]->getLevel());
	}

	public function testCanLeaveIsOnlyLookedUpOnRequest(): void {
		$this->mockCollective(1, 'circle1');
		$this->circleHelper->expects($this->never())->method('canLeave');

		self::assertFalse($this->helper->getCollectivesForUser('jane')[0]->getCanLeave());
	}
}
