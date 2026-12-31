<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Db;

use OCA\Circles\Model\Member;
use OCA\Collectives\Db\Collective;
use OCP\Constants;
use RuntimeException;
use Test\TestCase;

class CollectiveTest extends TestCase {
	public function testsetPageMode(): void {
		$collective = new Collective();

		$collective->setPageMode(0);
		$this->assertEquals($collective->getPageMode(), 0);

		$collective->setPageMode(1);
		$this->assertEquals($collective->getPageMode(), 1);
	}

	public function invalidPageModeProvider(): array {
		return [
			[-1],
			[2],
			[10000]
		];
	}

	/**
	 * @dataProvider invalidPageModeProvider
	 */
	public function testSetPageModeException(int $mode): void {
		$this->expectException(RuntimeException::class);
		$collective = new Collective();
		$collective->setPageMode($mode);
	}

	public function testPublishingIsLimitedToAdminsByDefault(): void {
		$collective = new Collective();
		$this->assertSame(Member::LEVEL_ADMIN, $collective->getPublishPermissionLevel());

		$collective->setLevel(Member::LEVEL_MODERATOR);
		$this->assertFalse($collective->canPublish());

		$collective->setLevel(Member::LEVEL_ADMIN);
		$this->assertTrue($collective->canPublish());
	}

	public static function permissionLevelProvider(): array {
		return [
			'member' => [Member::LEVEL_MEMBER],
			'moderator' => [Member::LEVEL_MODERATOR],
			'admin' => [Member::LEVEL_ADMIN],
		];
	}

	/**
	 * @dataProvider permissionLevelProvider
	 */
	public function testPublishLevelIsIndependentOfOtherPermissions(int $level): void {
		$collective = new Collective();
		$collective->updatePermissionLevel(Member::LEVEL_MODERATOR, Collective::editPermissions);
		$collective->updatePermissionLevel($level, Collective::publishPermission);

		$this->assertSame($level, $collective->getPublishPermissionLevel());
		$this->assertSame(Member::LEVEL_MODERATOR, $collective->getEditPermissionLevel());
		$this->assertSame(Member::LEVEL_MEMBER, $collective->getSharePermissionLevel());

		$collective->updatePermissionLevel(Member::LEVEL_ADMIN, Constants::PERMISSION_SHARE);
		$this->assertSame($level, $collective->getPublishPermissionLevel());
	}

	/**
	 * @dataProvider permissionLevelProvider
	 */
	public function testUserPermissionsOnlyContainFilePermissions(int $level): void {
		$collective = new Collective();
		$collective->updatePermissionLevel(Member::LEVEL_MEMBER, Collective::publishPermission);
		$collective->setLevel($level);

		$this->assertSame(Constants::PERMISSION_ALL, $collective->getUserPermissions());
		$this->assertSame(Constants::PERMISSION_ALL, $collective->getUserPermissions(true));
	}
}
