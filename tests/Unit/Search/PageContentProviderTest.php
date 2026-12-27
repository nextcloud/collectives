<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Service;

use OC\Search\SearchQuery;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Search\FileSearch\Tokenizer\WordTokenizer;
use OCA\Collectives\Search\PageContentProvider;
use OCA\Collectives\Service\CollectiveHelper;
use OCA\Collectives\Service\PageService;
use OCA\Collectives\Service\SearchService;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IFilterCollection;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PageContentProviderTest extends TestCase {
	private PageContentProvider $provider;
	private Folder&MockObject $folder;
	private PageService&MockObject $pageService;
	private SearchService&MockObject $indexedSearchService;

	protected function setUp(): void {
		parent::setUp();
		$collective = new Collective();
		$collective->setId(123);

		/** @var IL10N&MockObject $l10n */
		$l10n = $this->createMock(IL10N::class);
		/** @var IURLGenerator&MockObject $urlGenerator */
		$urlGenerator = $this->createMock(IURLGenerator::class);
		/** @var CollectiveHelper&MockObject $collectiveHelper */
		$collectiveHelper = $this->createMock(CollectiveHelper::class);
		$collectiveHelper->method('getCollectivesForUser')
			->willReturn([$collective]);
		$this->folder = $this->createMock(Folder::class);
		$this->pageService = $this->createMock(PageService::class);
		$this->pageService->method('getCollectiveFolder')
			->willReturn($this->folder);
		$this->indexedSearchService = $this->createMock(SearchService::class);
		/** @var LoggerInterface&MockObject $logger */
		$logger = $this->createMock(LoggerInterface::class);
		/** @var IAppManager&MockObject $appManager */
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')
			->willReturn(true);
		/** @var WordTokenizer&MockObject $tokenizer */
		$tokenizer = $this->createMock(WordTokenizer::class);

		$this->provider = new PageContentProvider(
			$l10n,
			$urlGenerator,
			$collectiveHelper,
			$this->pageService,
			$this->indexedSearchService,
			$logger,
			$appManager,
			$tokenizer
		);
	}

	public function testId(): void {
		$this->assertEquals('collectives-page-content', $this->provider->getId());
	}

	private function search(): array {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('jane');
		$query = new SearchQuery(
			$this->createMock(IFilterCollection::class),
			ISearchQuery::SORT_DATE_DESC,
			SearchQuery::LIMIT_DEFAULT,
			null,
			'collectives.'
		);

		return json_decode(json_encode($this->provider->search($user, $query)), true)['entries'];
	}

	public function testSearchWithMissingFile(): void {
		$this->indexedSearchService->method('searchCollective')
			->willReturn([['file_id' => 404]]);
		$this->folder->method('getFirstNodeById')
			->willReturn(null);

		self::assertSame([], $this->search());
	}

	public function testSearchSkipsPageDeletedDuringSearch(): void {
		$deletedPage = $this->createMock(File::class);
		$deletedPage->method('getId')->willReturn(1);
		$deletedPage->method('getContent')->willThrowException(new GenericFileException());
		$page = $this->createMock(File::class);
		$page->method('getId')->willReturn(2);
		$page->method('getContent')->willReturn('some content');
		$pageInfo = new PageInfo();
		$pageInfo->setFilePath('');

		$this->indexedSearchService->method('searchCollective')
			->willReturn([['file_id' => 1], ['file_id' => 2]]);
		$this->indexedSearchService->method('rankByBigrams')
			->willReturnArgument(1);
		$this->folder->method('getFirstNodeById')
			->willReturnMap([[1, $deletedPage], [2, $page]]);
		$this->pageService->method('findByFile')
			->willReturn($pageInfo);

		self::assertSame(['some content'], array_column($this->search(), 'title'));
	}
}
