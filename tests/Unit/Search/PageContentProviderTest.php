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
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Lock\LockedException;
use OCP\Search\IFilter;
use OCP\Search\IFilterCollection;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PageContentProviderTest extends TestCase {
	private PageContentProvider $provider;
	private CollectiveHelper&MockObject $collectiveHelper;
	private PageService&MockObject $pageService;
	private SearchService&MockObject $indexedSearchService;

	protected function setUp(): void {
		parent::setUp();
		/** @var IL10N&MockObject $l10n */
		$l10n = $this->createMock(IL10N::class);
		/** @var IURLGenerator&MockObject $urlGenerator */
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$this->collectiveHelper = $this->createMock(CollectiveHelper::class);
		$this->pageService = $this->createMock(PageService::class);
		$this->pageService->method('findByFile')
			->willReturnCallback(static function (int $collectiveId, File $file): PageInfo {
				$pageInfo = new PageInfo();
				$pageInfo->setId($file->getId());
				$pageInfo->setFilePath('');
				return $pageInfo;
			});
		$this->pageService->method('getPageLink')
			->willReturnCallback(static fn (string $collectivePath, PageInfo $pageInfo): string => (string)$pageInfo->getId());
		$this->indexedSearchService = $this->createMock(SearchService::class);
		/** @var LoggerInterface&MockObject $logger */
		$logger = $this->createMock(LoggerInterface::class);
		/** @var IAppManager&MockObject $appManager */
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')
			->willReturn(true);
		$this->provider = new PageContentProvider(
			$l10n,
			$urlGenerator,
			$this->collectiveHelper,
			$this->pageService,
			$this->indexedSearchService,
			$logger,
			$appManager,
			new WordTokenizer(),
		);
	}

	public function testId(): void {
		$this->assertEquals('collectives-page-content', $this->provider->getId());
	}

	/**
	 * @param array<int, array<int, float>> $hits Scores by file ID by collective ID
	 * @param array<int, File> $files Existing files by ID
	 */
	private function mockHits(array $hits, array $files): void {
		$collectives = [];
		foreach (array_keys($hits) as $id) {
			$collective = new Collective();
			$collective->setId($id);
			$collective->setName('Collective ' . $id);
			$collectives[] = $collective;
		}
		$this->collectiveHelper->method('getCollectivesForUser')
			->willReturn($collectives);
		$this->indexedSearchService->method('searchCollective')
			->willReturnCallback(static fn (Collective $collective): array => array_map(
				static fn (int $fileId, float $score): array => ['file_id' => $fileId, 'total_hits' => 1, 'score' => $score],
				array_keys($hits[$collective->getId()]),
				array_values($hits[$collective->getId()]),
			));
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')
			->willReturnCallback(static fn (int $id): ?File => $files[$id] ?? null);
		$this->pageService->method('getCollectiveFolder')
			->willReturn($folder);
	}

	private function createFile(int $id, ?int $reads = null): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->expects($reads === null ? $this->any() : $this->exactly($reads))
			->method('getContent')
			->willReturn('Content of ' . $id);
		return $file;
	}

	/**
	 * @return array{list<string>, bool, int|string|null} File IDs, whether there are more results and the cursor
	 */
	private function search(string $term, int $limit = 5, ?int $cursor = null): array {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('jane');
		$filters = $this->createMock(IFilterCollection::class);
		$filters->method('has')
			->willReturnCallback(static fn (string $name): bool => $name === 'term');
		$filters->method('get')
			->willReturnCallback(fn (string $name): ?IFilter => $name === 'term' ? $this->createFilter($term) : null);
		$query = new SearchQuery($filters, ISearchQuery::SORT_DATE_DESC, $limit, $cursor, 'collectives.');

		$result = json_decode(json_encode($this->provider->search($user, $query)), true);
		return [array_column($result['entries'], 'resourceUrl'), $result['isPaginated'], $result['cursor']];
	}

	private function createFilter(string $value): IFilter {
		$filter = $this->createMock(IFilter::class);
		$filter->method('get')->willReturn($value);
		return $filter;
	}

	public function testSearchWithMissingFile(): void {
		$this->mockHits([123 => [404 => 1.0]], []);

		self::assertSame([[], false, null], $this->search('term'));
	}

	public function testSearchReadsOnlyShownPages(): void {
		$this->mockHits(
			[1 => [11 => 5.0, 12 => 1.0], 2 => [21 => 3.0, 22 => 3.0]],
			[11 => $this->createFile(11, 1), 12 => $this->createFile(12, 0), 21 => $this->createFile(21, 1), 22 => $this->createFile(22, 0)],
		);

		// Best matches of all collectives first
		self::assertSame([['11', '21'], true, 2], $this->search('term', 2));
	}

	public function testSearchNextPage(): void {
		$this->mockHits(
			[1 => [11 => 5.0, 12 => 1.0], 2 => [21 => 3.0, 22 => 3.0]],
			[11 => $this->createFile(11, 0), 12 => $this->createFile(12), 21 => $this->createFile(21, 0), 22 => $this->createFile(22)],
		);

		self::assertSame([['22', '12'], false, null], $this->search('term', 2, 2));
		self::assertSame([[], false, null], $this->search('term', 2, 4));
	}

	public function testSearchFillsPageIfFilesAreMissing(): void {
		$this->mockHits(
			[1 => [404 => 5.0, 11 => 4.0, 405 => 3.0, 12 => 2.0, 13 => 1.0]],
			[11 => $this->createFile(11), 12 => $this->createFile(12), 13 => $this->createFile(13)],
		);

		self::assertSame([['11', '12'], true, 4], $this->search('term', 2));
	}

	public function testSearchSkipsPagesThatCannotBeRead(): void {
		$locked = $this->createMock(File::class);
		$locked->method('getId')->willReturn(11);
		$locked->method('getContent')->willThrowException(new LockedException('files/11'));
		$this->mockHits(
			[1 => [11 => 5.0, 12 => 4.0, 13 => 3.0]],
			[11 => $locked, 12 => $this->createFile(12), 13 => $this->createFile(13)],
		);

		self::assertSame([['12', '13'], false, null], $this->search('term', 2));
	}

	public function testSearchForSeveralWordsRanksPhrases(): void {
		$this->mockHits(
			[1 => [11 => 5.0, 404 => 4.0, 12 => 3.0]],
			[11 => $this->createFile(11), 12 => $this->createFile(12)],
		);
		$this->indexedSearchService->expects($this->once())
			->method('rankByBigrams')
			->with('two words', $this->callback(static fn (array $files): bool => array_keys($files) === [11, 12]))
			->willReturnCallback(static fn (string $query, array $files): array => array_reverse($files, true));

		self::assertSame([['12', '11'], false, null], $this->search('two words'));
	}
}
