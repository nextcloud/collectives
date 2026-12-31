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

	/**
	 * @throws FileSearchException
	 */
	public function search(IUser $user, ISearchQuery $query): SearchResult {
		if ($this->appManager->isEnabledForUser('circles', $user)) {
			$collectives = $this->collectiveHelper->getCollectivesForUser($user->getUID(), false, false);
		} else {
			$collectives = [];
		}

		$collectiveMap = [];
		$pages = [];
		foreach ($collectives as $collective) {
			try {
				$collectiveRoot = $this->pageService->getCollectiveFolder($collective->getId(), $user->getUID());
				$results = $this->indexedSearchService->searchCollective($collective, $query->getTerm());
			} catch (FileSearchException|NotFoundException $e) {
				$this->logger->warning('Collectives file content search failed.', [
					'error' => $e->getMessage(),
					'trace' => $e->getTraceAsString()
				]);
				continue;
			}

			foreach ($results as $fileData) {
				$fileId = $fileData['file_id'];
				$fileEntry = $collectiveRoot->getFirstNodeById($fileId);
				if (empty($fileEntry)) {
					continue;
				}

				$pages[$fileId] = $fileEntry;
				$collectiveMap[$fileId] = $collective;
			}
		}

		$pages = $this->indexedSearchService->rankByBigrams($query->getTerm(), $pages);

		$pageSearchResults = [];
		foreach ($pages as $page) {
			$collective = $collectiveMap[$page->getId()];
			$pageInfo = $this->getPageInfo($collective, $page, $user->getUID());
			if (!$pageInfo) {
				continue;
			}

			$descriptionSuffix = $pageInfo->getFilePathString()
				? ' - ' . $pageInfo->getFilePathString()
				: '';
			$description = $this->l10n->t('In collective %1$s', [CollectiveHelper::getCollectiveNameWithEmoji($collective)])
				. $descriptionSuffix;

			try {
				$content = $page->getContent();
			} catch (Exception) {
				continue;
			}
			$normalizedContent = WordTokenizer::normalize($content);
			$pos = $this->findSnippetPosition($normalizedContent, $query->getTerm());

			$pageSearchResults[] = new SearchResultEntry(
				'',
				mb_substr($normalizedContent, $pos, 200),
				$description,
				$this->urlGenerator->linkToRouteAbsolute('collectives.start.index') . $this->pageService->getPageLink($collective->getUrlPath(), $pageInfo),
				'icon-collectives-page'
			);
		}

		return SearchResult::complete(
			$this->getName(),
			$pageSearchResults
		);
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
