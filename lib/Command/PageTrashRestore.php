<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Command;

use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Fs\NodeHelper;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Service\MissingDependencyException;
use OCA\Collectives\Service\NotFoundException as CollectiveNotFoundException;
use OCA\Collectives\Service\NotPermittedException as CollectiveNotPermittedException;
use OCA\Collectives\Trash\PageTrashBackend;
use OCA\Collectives\Trash\PageTrashManager;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Lock\LockedException;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PageTrashRestore extends Command {
	private const INDEX_FILE = PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX;

	private ?PageTrashBackend $trashBackend = null;

	public function __construct(
		IAppManager $appManager,
		ContainerInterface $container,
		private readonly CollectiveMapper $collectiveMapper,
		private readonly CollectiveFolderManager $collectiveFolderManager,
		private readonly PageTrashManager $trashManager,
	) {
		parent::__construct();
		if ($appManager->isEnabledForUser('files_trashbin')) {
			$this->trashBackend = $container->get(PageTrashBackend::class);
		}
	}

	protected function configure(): void {
		$this
			->setName('collectives:pages:trashbin:restore')
			->setDescription('Restore a page from the collectives page trashbin.')
			->addArgument('collective', InputArgument::REQUIRED, 'name or ID of the collective')
			->addArgument('page_id', InputArgument::OPTIONAL, 'ID of the page, as listed when leaving it out')
			->addOption('recursive', 'r', InputOption::VALUE_NONE, 'also restore all trashed pages below the page')
			->addOption('deleted-after', null, InputOption::VALUE_REQUIRED, 'with --recursive, only restore pages below that were deleted at or after this time (e.g. "2026-11-11 08:00 +01:00" or a Unix timestamp). Without an offset, the time is in the server time zone, as shown when listing the trash')
			->addOption('deleted-before', null, InputOption::VALUE_REQUIRED, 'with --recursive, only restore pages below that were deleted at or before this time')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'only show what would be restored');
		parent::configure();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!$this->trashBackend) {
			$output->writeln('<error>files_trashbin is disabled: collectives page trashbin is not available</error>');
			return 1;
		}

		$recursive = (bool)$input->getOption('recursive');
		$dryRun = (bool)$input->getOption('dry-run');
		try {
			$deletedAfter = self::parseTime($input->getOption('deleted-after'));
			$deletedBefore = self::parseTime($input->getOption('deleted-before'));
		} catch (\InvalidArgumentException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
		if (!$recursive && ($deletedAfter !== null || $deletedBefore !== null)) {
			$output->writeln('<error>--deleted-after and --deleted-before require --recursive</error>');
			return 1;
		}

		$collectiveId = $this->findCollectiveId($output, (string)$input->getArgument('collective'));
		if ($collectiveId === null) {
			return 1;
		}

		$rows = $this->trashManager->listTrashForCollectives([$collectiveId]);
		if ($input->getArgument('page_id') === null) {
			self::listTrash($output, $rows);
			return 0;
		}
		$pageId = (int)$input->getArgument('page_id');
		$rowsByFileId = [];
		$readmeTrashIds = [];
		foreach ($rows as $row) {
			$rowsByFileId[(int)$row['file_id']] = $row;
			if (basename((string)$row['original_location']) === self::INDEX_FILE) {
				$readmeTrashIds[(string)$row['original_location']][] = (int)$row['file_id'];
			}
		}

		$toRestore = [];
		$trashFileId = $this->trashBackend->getTrashItemFileIdForPage($collectiveId, $pageId);
		if ($trashFileId !== null && isset($rowsByFileId[$trashFileId])) {
			$toRestore[] = $rowsByFileId[$trashFileId];
			$prefix = $rowsByFileId[$trashFileId]['original_location'] . '/';
		} else {
			// The page is not in trash: with --recursive, restore the trashed pages below it.
			// For the landing page, this is the whole trash of the collective.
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

		if ($recursive) {
			foreach ($rows as $row) {
				// Attachment folders get restored together with their page
				if (str_starts_with((string)$row['original_location'], $prefix)
					&& !str_starts_with((string)$row['name'], '.attachments.')
					&& self::isInTimeRange((int)$row['deleted_time'], $deletedAfter, $deletedBefore)) {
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

		$restoringLocations = array_flip(array_column($toRestore, 'original_location'));
		$collectiveFolder = $this->collectiveFolderManager->getFolder($collectiveId);
		/** @var array<array-key, string> $restoredLocations original location => location the page was restored to */
		$restoredLocations = [];
		/** @var array<array-key, Node> $dryRunNodes location a page would be restored to => its trash node */
		$dryRunNodes = [];
		$failed = 0;
		foreach ($toRestore as $row) {
			$fileId = (int)$row['file_id'];
			$originalLocation = (string)$row['original_location'];
			$location = self::mapLocation($originalLocation, $restoredLocations);
			$note = '';

			// Without its parent folder, a page lands in the collective root. This is fine for
			// the requested page, as when restoring it in the web interface, but not for pages below it.
			$parentLocation = dirname($location);
			if ($parentLocation !== '.' && !self::folderExists($collectiveFolder, $parentLocation, $dryRunNodes)) {
				if ($fileId !== $trashFileId) {
					$output->writeln('<comment>Skipped ' . $originalLocation . ': its parent folder ' . $parentLocation . ' is missing in the collective. Restore it first.</comment>');
					continue;
				}
				$location = basename($location);
				$note = ' (parent folder ' . $parentLocation . ' is missing)';
			}

			try {
				$trashNode = $this->trashBackend->getTrashNodeWithoutUser($collectiveId, $fileId);
				if (!$trashNode->getStorage()->file_exists($trashNode->getInternalPath())) {
					throw new NotFoundException('it is missing on disk. Take it from the file backup.');
				}
				// No warning about a missing `Readme.md` if it gets restored separately in this run
				$readmeLocation = $originalLocation . '/' . self::INDEX_FILE;
				$warning = self::trashWarning($trashNode, isset($restoringLocations[$readmeLocation]) ? null : ($readmeTrashIds[$readmeLocation] ?? []));

				if ($dryRun) {
					$restoredLocations[$originalLocation] = $location;
					$dryRunNodes[$location] = $trashNode;
					$output->writeln('Would restore ' . $originalLocation . ' to ' . $location . $note);
				} else {
					$restoredLocations[$originalLocation] = $this->trashBackend->restoreItemWithoutUser($collectiveId, $fileId, $location);
					$output->writeln('Restored ' . $originalLocation . ' to ' . $restoredLocations[$originalLocation] . $note);
				}
			} catch (NotFoundException|NotPermittedException|InvalidPathException|LockedException $e) {
				$failed++;
				$output->writeln('<error>Failed to restore ' . $originalLocation . ': ' . $e->getMessage() . '</error>');
				continue;
			}
			if ($warning !== null) {
				$output->writeln('<comment>  Warning: ' . $warning . '</comment>');
			}
		}

		return $failed === 0 ? 0 : 1;
	}

	/**
	 * ID of a collective given by ID or name, null if there is none or several have the name
	 */
	private function findCollectiveId(OutputInterface $output, string $collective): ?int {
		if (ctype_digit($collective) && $this->collectiveMapper->findByIdAndUser((int)$collective) !== null) {
			return (int)$collective;
		}

		$names = [];
		foreach ($this->collectiveMapper->getAll() as $candidate) {
			try {
				$names[$candidate->getId()] = $this->collectiveMapper->idToName($candidate->getId(), null, true);
			} catch (MissingDependencyException|CollectiveNotFoundException|CollectiveNotPermittedException) {
			}
		}
		$ids = array_keys($names, $collective, true);
		if (count($ids) === 1) {
			return $ids[0];
		}
		$output->writeln('<error>' . ($ids === []
			? 'Collective not found: ' . $collective . '. Collectives: ' . implode(', ', array_map(static fn (int $id, string $name): string => $name . ' (' . $id . ')', array_keys($names), $names))
			: 'Several collectives are named ' . $collective . '. Use one of their IDs instead: ' . implode(', ', $ids)) . '</error>');
		return null;
	}

	/**
	 * Print the trashed pages of a collective with the IDs to restore them by
	 *
	 * @param list<array> $rows trash table rows, ordered by deleted time
	 */
	private static function listTrash(OutputInterface $output, array $rows): void {
		// Attachment folders get restored together with their page
		$rows = array_filter($rows, static fn (array $row): bool => !str_starts_with((string)$row['name'], '.attachments.'));
		if ($rows === []) {
			$output->writeln('The page trash of this collective is empty');
			return;
		}
		$table = new Table($output);
		$table->setHeaders(['ID', 'Deleted', 'Deleted by', 'Location']);
		foreach ($rows as $row) {
			$table->addRow([$row['file_id'], date('Y-m-d H:i:s P', (int)$row['deleted_time']), $row['deleted_by'], $row['original_location']]);
		}
		$table->render();
	}

	/**
	 * Prefix of locations below a page that is not in trash, relative to the collective folder
	 *
	 * For leaf pages, no location starts with the prefix, as they can't have subpages.
	 */
	private function getLivePagePrefix(int $collectiveId, int $pageId): ?string {
		try {
			$collectiveFolder = $this->collectiveFolderManager->getFolder($collectiveId);
			$file = $collectiveFolder->getFirstNodeById($pageId);
			if (!$file instanceof File) {
				return null;
			}
			$path = NodeHelper::isIndexPage($file) ? $file->getParent()->getPath() : $file->getPath();
			$relativePath = ltrim((string)$collectiveFolder->getRelativePath($path), '/');
			return $relativePath === '' ? '' : $relativePath . '/';
		} catch (NotFoundException|InvalidPathException) {
			return null;
		}
	}

	/**
	 * Whether a folder exists in the collective
	 *
	 * In a dry run, pages restored earlier in the run are still in trash, so this also looks
	 * inside their trash nodes.
	 *
	 * @param array<array-key, Node> $dryRunNodes location a page would be restored to => its trash node
	 */
	private static function folderExists(Folder $collectiveFolder, string $location, array $dryRunNodes): bool {
		if ($collectiveFolder->nodeExists($location)) {
			return true;
		}
		foreach ([$location, ...self::ancestors($location)] as $ancestor) {
			if (isset($dryRunNodes[$ancestor])) {
				$node = $dryRunNodes[$ancestor];
				return $ancestor === $location
					|| ($node instanceof Folder && $node->nodeExists(substr($location, strlen($ancestor) + 1)));
			}
		}
		return false;
	}

	/**
	 * Warning for a trashed page that can't be restored completely, null if there is none
	 *
	 * Checks that the page file (for folders their `Readme.md`) exists and is on disk as in the
	 * file cache. When two pages with the same name were deleted in the same second, the second
	 * one could overwrite the trash file of the first one (a historical bug fixed in #3006).
	 *
	 * @param list<int>|null $readmeTrashIds IDs of trash entries for the `Readme.md` of a folder, null if it gets restored as well
	 */
	public static function trashWarning(Node $trashNode, ?array $readmeTrashIds): ?string {
		$file = $trashNode;
		if ($trashNode instanceof Folder) {
			try {
				$file = $trashNode->get(self::INDEX_FILE);
			} catch (NotFoundException) {
				return match (true) {
					$readmeTrashIds === null => null,
					$readmeTrashIds !== [] => 'its Readme.md is in the trash separately. Restore it afterwards by its ID: ' . implode(', ', $readmeTrashIds),
					default => 'it has no Readme.md, so Collectives will create an empty one. Take its Readme.md from the file backup.',
				};
			}
		}
		if (!$file instanceof File) {
			return null;
		}

		$storage = $file->getStorage();
		$internalPath = $file->getInternalPath();
		$size = $storage->filesize($internalPath);
		if ($size === false) {
			return 'its page file is missing on disk, so the page can\'t be opened. Copy it from the file backup to the same path, then run occ files:scan-app-data collectives.';
		}
		if ($size !== $file->getSize() || $storage->filemtime($internalPath) !== $file->getMTime()) {
			return 'its page file does not match the database. It may hold the content of another page that was deleted in the same second. Compare it with the file backup.';
		}
		return null;
	}

	/**
	 * Unix timestamp of a time given as text or Unix timestamp, null if none is given
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function parseTime(mixed $time): ?int {
		if ($time === null || $time === '') {
			return null;
		}
		if (is_numeric($time)) {
			return (int)$time;
		}
		$timestamp = strtotime((string)$time);
		if ($timestamp === false) {
			throw new \InvalidArgumentException('Invalid time: ' . $time);
		}
		return $timestamp;
	}

	public static function isInTimeRange(int $time, ?int $after, ?int $before): bool {
		return ($after === null || $time >= $after) && ($before === null || $time <= $before);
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
