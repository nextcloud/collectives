<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Db;

use OCA\Collectives\Db\CollectiveShare;
use OCA\Collectives\Db\CollectiveShareMapper;
use OCA\Collectives\Db\CollectiveUserSettings;
use OCA\Collectives\Db\CollectiveUserSettingsMapper;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
class FindByCollectivesTest extends TestCase {
	private const COLLECTIVE_IDS = [990001, 990002, 990003];

	private CollectiveUserSettingsMapper $settingsMapper;
	private CollectiveShareMapper $shareMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->settingsMapper = Server::get(CollectiveUserSettingsMapper::class);
		$this->shareMapper = Server::get(CollectiveShareMapper::class);
	}

	protected function tearDown(): void {
		foreach (self::COLLECTIVE_IDS as $id) {
			$this->settingsMapper->deleteByCollectiveId($id);
			foreach ($this->shareMapper->findByCollectiveId($id) as $share) {
				$this->shareMapper->delete($share);
			}
		}
		parent::tearDown();
	}

	private function insertSettings(int $collectiveId, string $userId, int $pageOrder): void {
		$settings = new CollectiveUserSettings();
		$settings->setCollectiveId($collectiveId);
		$settings->setUserId($userId);
		$settings->setPageOrder($pageOrder);
		$this->settingsMapper->insertOrUpdate($settings);
	}

	public function testUserSettings(): void {
		$this->insertSettings(990001, 'jane', 1);
		$this->insertSettings(990001, 'bob', 2);
		$this->insertSettings(990003, 'jane', 2);

		// More IDs than allowed in a single query
		$settings = $this->settingsMapper->findByCollectivesAndUser([...range(1, 1500), 990001, 990002], 'jane');

		self::assertSame([990001], array_keys($settings));
		self::assertSame('jane', $settings[990001]->getUserId());
		self::assertSame(1, $settings[990001]->getSetting('page_order'));
		self::assertSame([], $this->settingsMapper->findByCollectivesAndUser([], 'jane'));
	}

	public function testShares(): void {
		$this->shareMapper->create(990001, 0, 'collective-share', 'jane');
		$this->shareMapper->create(990001, 42, 'page-share', 'jane');
		$this->shareMapper->create(990002, 0, 'share-of-bob', 'bob');
		$this->shareMapper->create(990003, 0, 'not-requested', 'jane');

		$shares = $this->shareMapper->findByCollectiveIdsAndUser([...range(1, 1500), 990001, 990002], 'jane');

		self::assertSame(['collective-share'], array_map(static fn (CollectiveShare $share) => $share->getToken(), $shares));
		self::assertSame([], $this->shareMapper->findByCollectiveIdsAndUser([], 'jane'));
	}
}
