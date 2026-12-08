<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Db;

use OCA\Collectives\Db\PageLinkMapper;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class PageLinkMapperTest extends TestCase {
	private IQueryBuilder&MockObject $qb;
	private PageLinkMapper $mapper;

	public function setUp(): void {
		parent::setUp();
		$expr = $this->getMockBuilder(IExpressionBuilder::class)
			->disableOriginalConstructor()
			->getMock();
		$expr->method('in')->willReturn('inExpr');
		$expr->method('eq')->willReturn('eqExpr');
		$this->qb = $this->getMockBuilder(IQueryBuilder::class)
			->disableOriginalConstructor()
			->getMock();
		$this->qb->method('expr')
			->willReturn($expr);
		$this->qb->method('delete')->willReturn($this->qb);
		$this->qb->method('where')->willReturn($this->qb);
		$this->qb->method('andWhere')->willReturn($this->qb);
		$connection = $this->getMockBuilder(IDBConnection::class)
			->disableOriginalConstructor()
			->getMock();
		$connection->method('getQueryBuilder')
			->willReturn($this->qb);
		$this->mapper = new PageLinkMapper($connection);
	}

	public function testDeletePageLinksBindsIdsAsIntArray(): void {
		$parameters = [];
		$this->qb->method('createNamedParameter')
			->willReturnCallback(function ($value, $type = null) use (&$parameters) {
				$parameters[] = [$value, $type];
				return 'placeholder';
			});

		// Non-sequential keys as produced by array_diff() in updateByPageId()
		$this->mapper->deletePageLinks(1, [2 => 2, 6 => 4]);

		$intArrays = array_values(array_filter(
			$parameters,
			fn (array $p) => $p[1] === IQueryBuilder::PARAM_INT_ARRAY
		));
		self::assertNotEmpty($intArrays, 'linked page ids must be bound as PARAM_INT_ARRAY');
		self::assertSame([2, 4], $intArrays[0][0], 'ids must be bound as a sequentially indexed list');
	}
}
