<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Search;

use Exception;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Search\FileSearch\FileSearchException;
use OCA\Collectives\Search\FileSearch\Tokenizer\WordTokenizer;
use OCA\Collectives\Service\CollectiveHelper;
use OCA\Collectives\Service\PageService;
use OCA\Collectives\Service\SearchService;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;
use Psr\Log\LoggerInterface;

class PageContentProvider implements IProvider {
	private const PHRASE_RANKING_LIMIT = 50;

	public function __construct(
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
		private readonly CollectiveHelper $collectiveHelper,
		private readonly PageService $pageService,
		private readonly SearchService $indexedSearchService,
		private readonly LoggerInterface $logger,
		private readonly IAppManager $appManager,
		private readonly WordTokenizer $tokenizer,
	) {
	}

	public function getId(): string {
		return 'collectives-page-content';
	}

	public function getName(): string {
		return $this->l10n->t('Collectives - Page content');
	}

	public function getOrder(string $route, array $routeParameters): int {
		if ($route === 'collectives.start.index') {
			return -1;
		}
		return 4;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult {
		if ($this->appManager->isEnabledForUser('circles', $user)) {
			$collectives = $this->collectiveHelper->getCollectivesForUser($user->getUID(), false, false);
		} else {
			$collectives = [];
		}

		$hits = $this->findHits($collectives, $query->getTerm());
		$offset = max(0, (int)$query->getCursor());
		if (count($this->tokenizer->tokenize($query->getTerm())) > 1) {
			$hits = $this->rankByPhrases($hits, $query->getTerm(), $user->getUID());
		}

		$pageSearchResults = [];
		while (isset($hits[$offset]) && count($pageSearchResults) < $query->getLimit()) {
			$entry = $this->createEntry($hits[$offset], $query->getTerm(), $user->getUID());
			if ($entry !== null) {
				$pageSearchResults[] = $entry;
			}
			$offset++;
		}

		if (!isset($hits[$offset])) {
			return SearchResult::complete($this->getName(), $pageSearchResults);
		}
		return SearchResult::paginated($this->getName(), $pageSearchResults, $offset);
	}

	/**
	 * Search the index of all collectives, without accessing any file
	 *
	 * @param Collective[] $collectives
	 * @return list<array{collective: Collective, fileId: int, score: float}> Best matches first
	 */
	private function findHits(array $collectives, string $term): array {
		$hits = [];
		foreach ($collectives as $collective) {
			try {
				$results = $this->indexedSearchService->searchCollective($collective, $term);
			} catch (FileSearchException $e) {
				$this->logFailure($e);
				continue;
			}
			foreach ($results as $result) {
				$hits[] = ['collective' => $collective, 'fileId' => $result['file_id'], 'score' => $result['score']];
			}
		}

		// The order has to be the same for every page of results
		usort($hits, static fn (array $a, array $b) => [$b['score'], $a['fileId']] <=> [$a['score'], $b['fileId']]);
		return $hits;
	}

	/**
	 * Move pages that contain the words next to each other to the top
	 *
	 * This has to read the pages, so it's limited to the best matches.
	 *
	 * @param list<array{collective: Collective, fileId: int, score: float}> $hits
	 * @return list<array{collective: Collective, fileId: int, score: float}>
	 */
	private function rankByPhrases(array $hits, string $term, string $userId): array {
		$candidates = [];
		$files = [];
		foreach (array_slice($hits, 0, self::PHRASE_RANKING_LIMIT) as $hit) {
			$file = $this->getFile($hit['collective'], $hit['fileId'], $userId);
			if ($file !== null) {
				$candidates[$hit['fileId']] = $hit;
				$files[$hit['fileId']] = $file;
			}
		}

		$ranked = array_map(
			static fn (File $file): array => $candidates[$file->getId()],
			array_values($this->indexedSearchService->rankByBigrams($term, $files)),
		);
		return [...$ranked, ...array_slice($hits, self::PHRASE_RANKING_LIMIT)];
	}

	private function getFile(Collective $collective, int $fileId, string $userId): ?File {
		try {
			$file = $this->pageService->getCollectiveFolder($collective->getId(), $userId)->getFirstNodeById($fileId);
		} catch (NotFoundException $e) {
			$this->logFailure($e);
			return null;
		}
		return $file instanceof File ? $file : null;
	}

	/**
	 * @param array{collective: Collective, fileId: int, score: float} $hit
	 */
	private function createEntry(array $hit, string $term, string $userId): ?SearchResultEntry {
		$collective = $hit['collective'];
		$page = $this->getFile($collective, $hit['fileId'], $userId);
		$pageInfo = $page ? $this->getPageInfo($collective, $page, $userId) : null;
		if (!$page || !$pageInfo) {
			return null;
		}

		$descriptionSuffix = $pageInfo->getFilePathString()
			? ' - ' . $pageInfo->getFilePathString()
			: '';
		$description = $this->l10n->t('In collective %1$s', [CollectiveHelper::getCollectiveNameWithEmoji($collective)])
			. $descriptionSuffix;

		try {
			$content = $page->getContent();
		} catch (Exception) {
			return null;
		}
		$normalizedContent = WordTokenizer::normalize($content);
		$pos = $this->findSnippetPosition($normalizedContent, $term);

		return new SearchResultEntry(
			'',
			mb_substr($normalizedContent, $pos, 200),
			$description,
			$this->urlGenerator->linkToRouteAbsolute('collectives.start.index') . $this->pageService->getPageLink($collective->getUrlPath(), $pageInfo),
			'icon-collectives-page'
		);
	}

	private function logFailure(Exception $e): void {
		$this->logger->warning('Collectives file content search failed.', [
			'error' => $e->getMessage(),
			'trace' => $e->getTraceAsString()
		]);
	}

	private function getPageInfo(Collective $collective, File $file, string $userId): ?PageInfo {
		try {
			return $this->pageService->findByFile($collective->getId(), $file, $userId);
		} catch (Exception) {
			return null;
		}
	}

	private function findSnippetPosition(string $content, string $query): int {
		// try exact phrase first
		$pos = mb_stripos($content, $query);
		if ($pos !== false) {
			return $pos;
		}

		// fall back to finding section with most tokens
		$tokens = $this->tokenizer->tokenize($query);
		$positions = [];
		foreach ($tokens as $token) {
			$offset = 0;
			while (($pos = mb_stripos($content, $token, $offset)) !== false) {
				$positions[] = $pos;
				$offset = $pos + 1;
			}
		}

		if (empty($positions)) {
			return 0;
		}

		sort($positions);
		$bestStart = $positions[0];
		$bestScore = 0;

		foreach ($positions as $startPos) {
			$score = count(array_filter($tokens, function ($token) use ($content, $startPos) {
				$pos = mb_stripos($content, $token, $startPos);
				return $pos !== false && $pos <= $startPos + 200;
			}));

			if ($score > $bestScore || ($score === $bestScore && $startPos < $bestStart)) {
				$bestScore = $score;
				$bestStart = $startPos;
			}
		}

		return $bestStart;
	}
}
