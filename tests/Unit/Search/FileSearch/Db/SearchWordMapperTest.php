<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Search\FileSearch\Db;

use OCA\Collectives\Search\FileSearch\Db\SearchWord;
use OCA\Collectives\Search\FileSearch\Db\SearchWordMapper;
use OCP\IDBConnection;
use OCP\Server;
use Test\TestCase;

/**
 * @group DB
 */
class SearchWordMapperTest extends TestCase {
	private const COLLECTIVE_ID = 999999999;

	private SearchWordMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new SearchWordMapper(Server::get(IDBConnection::class));
		$this->mapper->deleteByCollective(self::COLLECTIVE_ID);
	}

	protected function tearDown(): void {
		$this->mapper->deleteByCollective(self::COLLECTIVE_ID);
		parent::tearDown();
	}

	public function testFindByCollectiveAndPrefixSortsEqualHitsById(): void {
		$this->mapper->upsert(self::COLLECTIVE_ID, 'sac', null, 1, 1);
		$this->mapper->upsert(self::COLLECTIVE_ID, 'sab', null, 2, 1);
		$this->mapper->upsert(self::COLLECTIVE_ID, 'saa', null, 2, 1);
		$this->mapper->upsert(self::COLLECTIVE_ID, 'sad', null, 3, 1);
		$this->mapper->upsert(self::COLLECTIVE_ID, 'sac', null, 1, 1);

		$words = $this->mapper->findByCollectiveAndPrefix(self::COLLECTIVE_ID, 'sa', 3);

		self::assertSame(['sad', 'sac', 'sab'], array_map(static fn (SearchWord $word): string => $word->getTerm(), $words));
	}
}
