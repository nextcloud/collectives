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
use OCA\Circles\Model\Member;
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

	private function createMember(string $singleId, int $userType = Member::TYPE_USER): Member {
		$member = new Member();
		$member->setSingleId($singleId);
		$member->setUserType($userType);
		return $member;
	}

	public static function canLeaveProvider(): array {
		return [
			'only member' => [['jane'], Member::TYPE_USER, false],
			'second member' => [['jane', 'bob'], Member::TYPE_USER, true],
			'initiator listed last' => [['bob', 'jane'], Member::TYPE_USER, true],
			'no members loaded' => [[], Member::TYPE_USER, false],
			'member through a group' => [['bob', 'group'], Member::TYPE_GROUP, false],
		];
	}

	/**
	 * @dataProvider canLeaveProvider
	 */
	public function testCanLeave(array $memberIds, int $initiatorType, bool $expected): void {
		$circle = $this->createMock(Circle::class);
		$circle->method('getInitiator')
			->willReturn($this->createMember('jane', $initiatorType));
		$circle->method('getMembers')
			->willReturn(array_map(fn (string $id) => $this->createMember($id), $memberIds));

		// The circle is already loaded
		$this->circlesManager->expects($this->never())
			->method('startSession');
		$this->circlesManager->expects($this->never())
			->method('getCircle');

		self::assertSame($expected, $this->helper->canLeave($circle));
	}
}
