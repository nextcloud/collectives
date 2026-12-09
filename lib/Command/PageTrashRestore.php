<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Command;

use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Fs\NodeHelper;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Trash\PageTrashBackend;
use OCA\Collectives\Trash\PageTrashManager;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PageTrashRestore extends Command {
	private ?PageTrashBackend $trashBackend = null;

	public function __construct(
		IAppManager $appManager,
		private readonly CollectiveMapper $collectiveMapper,
		private readonly CollectiveFolderManager $collectiveFolderManager,
		private readonly PageTrashManager $trashManager,
	) {
		parent::__construct();
		if ($appManager->isEnabledForUser('files_trashbin')) {
			$this->trashBackend = Server::get(PageTrashBackend::class);
		}
	}

	protected function configure(): void {
		$this
			->setName('collectives:pages:trashbin:restore')
			->setDescription('Restore a page from the collectives page trashbin.')
			->addArgument('collective_id', InputArgument::REQUIRED, 'ID of the collective')
			->addArgument('page_id', InputArgument::REQUIRED, 'ID of the page')
			->addOption('recursive', 'r', InputOption::VALUE_NONE, 'also restore all trashed pages below the page');
		parent::configure();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!$this->trashBackend) {
			$output->writeln('<error>files_trashbin is disabled: collectives page trashbin is not available</error>');
			return 1;
		}

		$collectiveId = (int)$input->getArgument('collective_id');
		$pageId = (int)$input->getArgument('page_id');
		$recursive = (bool)$input->getOption('recursive');

		if ($this->collectiveMapper->findByIdAndUser($collectiveId) === null) {
			$output->writeln('<error>Collective not found: ' . $collectiveId . '</error>');
			return 1;
		}

		$rows = $this->trashManager->listTrashForCollectives([$collectiveId]);
		$rowsByFileId = [];
		foreach ($rows as $row) {
			$rowsByFileId[(int)$row['file_id']] = $row;
		}

		$toRestore = [];
		$trashFileId = $this->trashBackend->getTrashItemFileIdForPage($collectiveId, $pageId);
		if ($trashFileId !== null && isset($rowsByFileId[$trashFileId])) {
			$toRestore[] = $rowsByFileId[$trashFileId];
			$prefix = $rowsByFileId[$trashFileId]['original_location'] . '/';
		} else {
			$prefix = $this->getLivePagePrefix($collectiveId, $pageId);
			if ($prefix === null) {
				$output->writeln('<error>Page ' . $pageId . ' not found in collective ' . $collectiveId . ' or its trash. If it was trashed with its parent page, restore the parent page instead.</error>');
				return 1;
			}
			if (!$recursive) {
				$output->writeln('<error>Page ' . $pageId . ' is not in trash</error>');
				return 1;
			}
		}

		if ($recursive && $prefix !== '/') {
			foreach ($rows as $row) {
				// Attachment folders get restored together with their page
				if (str_starts_with((string)$row['original_location'], $prefix)
					&& !str_starts_with((string)$row['name'], '.attachments.')) {
					$toRestore[] = $row;
				}
			}
		}

		if ($toRestore === []) {
			$output->writeln('No trashed pages found below page ' . $pageId);
			return 0;
		}

		// Restore parents first, so that children end up inside them
		usort($toRestore, static fn (array $a, array $b): int
			=> substr_count((string)$a['original_location'], '/') <=> substr_count((string)$b['original_location'], '/'));

		$restoredLocations = [];
		$failed = 0;
		foreach ($toRestore as $row) {
			$originalLocation = (string)$row['original_location'];
			$location = self::mapLocation($originalLocation, $restoredLocations);
			try {
				$restoredLocations[$originalLocation] = $this->trashBackend->restoreItemWithoutUser($collectiveId, (int)$row['file_id'], $location);
				$output->writeln('Restored ' . $originalLocation . ' to ' . $restoredLocations[$originalLocation]);
			} catch (NotFoundException|NotPermittedException|InvalidPathException $e) {
				$failed++;
				$output->writeln('<error>Failed to restore ' . $originalLocation . ': ' . $e->getMessage() . '</error>');
			}
		}

		return $failed === 0 ? 0 : 1;
	}

	/**
	 * Prefix of locations below a page that is not in trash, relative to the collective folder
	 *
	 * Returns `/` for leaf pages, which can't have subpages.
	 */
	private function getLivePagePrefix(int $collectiveId, int $pageId): ?string {
		try {
			$collectiveFolder = $this->collectiveFolderManager->getFolder($collectiveId);
			$file = $collectiveFolder->getFirstNodeById($pageId);
			if (!$file instanceof File) {
				return null;
			}
			if (!NodeHelper::isIndexPage($file)) {
				return '/';
			}
			$path = (string)$collectiveFolder->getRelativePath($file->getParent()->getPath());
			return ltrim($path, '/') === '' ? '' : ltrim($path, '/') . '/';
		} catch (NotFoundException|InvalidPathException) {
			return null;
		}
	}

	/**
	 * Locations of the folders that contain a location, closest first
	 *
	 * @return \Generator<int, string>
	 */
	private static function ancestors(string $location): \Generator {
		while (!in_array($location = dirname($location), ['.', '/'], true)) {
			yield $location;
		}
	}

	/**
	 * Apply the restore location of the closest restored ancestor to a location
	 *
	 * Restored ancestors may have ended up at a different location (e.g. `Page (1)`
	 * because of a name conflict).
	 *
	 * @param array<array-key, string> $restoredLocations original location => restored location
	 */
	public static function mapLocation(string $location, array $restoredLocations): string {
		foreach (self::ancestors($location) as $ancestor) {
			if (isset($restoredLocations[$ancestor])) {
				return $restoredLocations[$ancestor] . substr($location, strlen($ancestor));
			}
		}
		return $location;
	}
}
