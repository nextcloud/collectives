<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Controller;

use OCA\Collectives\Controller\PageController;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Service\AttachmentService;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\PageService;
use OCA\Collectives\Service\SearchService;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PageControllerTest extends TestCase {
	private PageService&MockObject $pageService;
	private SearchService&MockObject $searchService;
	private PageController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->pageService = $this->createMock(PageService::class);
		$this->searchService = $this->createMock(SearchService::class);
		$this->controller = new PageController(
			'collectives',
			$this->createMock(IRequest::class),
			$this->pageService,
			$this->createMock(IRootFolder::class),
			$this->createMock(AttachmentService::class),
			$this->searchService,
			$this->createMock(CollectiveService::class),
			$this->createMock(LoggerInterface::class),
			'jane',
		);
	}

	private function createPageInfo(int $id): PageInfo {
		$pageInfo = new PageInfo();
		$pageInfo->setId($id);
		return $pageInfo;
	}

	public function testContentSearchKeepsRankingAndSkipsRemovedPages(): void {
		$page1 = $this->createPageInfo(1);
		$page3 = $this->createPageInfo(3);
		$this->searchService->method('searchCollective')
			->willReturn([['file_id' => 3], ['file_id' => 404], ['file_id' => 1]]);
		$this->pageService->expects($this->once())
			->method('findAll')
			->with(123, 'jane')
			->willReturn([$page1, $this->createPageInfo(2), $page3]);

		self::assertSame(['pages' => [$page3, $page1]], $this->controller->contentSearch(123, 'term')->getData());
	}

	public function testContentSearchWithoutHits(): void {
		$this->searchService->method('searchCollective')
			->willReturn([]);
		$this->pageService->expects($this->never())
			->method('findAll');

		self::assertSame(['pages' => []], $this->controller->contentSearch(123, 'term')->getData());
	}
}
