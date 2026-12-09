<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Command;

use OCA\Collectives\Command\PageTrashRestore;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Trash\PageTrashBackend;
use OCA\Collectives\Trash\PageTrashManager;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class PageTrashRestoreTest extends TestCase {
	/** @var list<array{int, string}> file ID and location of each restoreItemWithoutUser() call */
	private array $restoreCalls = [];
	/** @var array<string, true> locations of folders in the collective */
	private array $existing = [];

	public static function mapLocationProvider(): array {
		return [
			'nothing restored' => ['Parent/Child.md', [], 'Parent/Child.md'],
			'parent renamed' => ['Parent/Child.md', ['Parent' => 'Parent (1)'], 'Parent (1)/Child.md'],
			'sibling with common prefix' => ['Parent2/Child.md', ['Parent' => 'Parent (1)'], 'Parent2/Child.md'],
			'numeric folder name' => ['2024/Jan.md', ['2024' => '2024 (1)'], '2024 (1)/Jan.md'],
		];
	}

	/**
	 * @dataProvider mapLocationProvider
	 */
	public function testMapLocation(string $location, array $restoredLocations, string $expected): void {
		self::assertEquals($expected, PageTrashRestore::mapLocation($location, $restoredLocations));
	}

	public function testParseTime(): void {
		self::assertNull(PageTrashRestore::parseTime(null));
		self::assertSame(1700000000, PageTrashRestore::parseTime('1700000000'));
		self::assertSame(1700000000, PageTrashRestore::parseTime('2023-11-14 22:13:20 +00:00'));
	}

	private function createTrashFile(int|false $diskSize = 10, int $size = 10): File {
		$storage = $this->createMock(IStorage::class);
		$storage->method('file_exists')->willReturn(true);
		$storage->method('filesize')->willReturn($diskSize);
		$storage->method('filemtime')->willReturn(100);
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('trash/1/Page.md.d1');
		$file->method('getSize')->willReturn($size);
		$file->method('getMTime')->willReturn(100);
		return $file;
	}

	public static function trashWarningProvider(): array {
		return [
			'matches' => [10, 10, null],
			'missing on disk' => [false, 10, 'missing on disk'],
			'does not match' => [12, 10, 'does not match'],
		];
	}

	/**
	 * @dataProvider trashWarningProvider
	 */
	public function testTrashWarning(int|false $diskSize, int $size, ?string $expected): void {
		$warning = PageTrashRestore::trashWarning($this->createTrashFile($diskSize, $size), []);
		if ($expected === null) {
			self::assertNull($warning);
		} else {
			self::assertStringContainsString($expected, (string)$warning);
		}
	}

	/**
	 * Run the command for the trash item with file ID 1 in collective 1, named `Wiki`
	 *
	 * @param list<array> $rows trash table rows of the collective
	 * @param array<int, string> $restoredAs locations restoreItemWithoutUser() returns by file ID, defaults to the passed location
	 * @param array<int, Node> $trashNodes trash nodes by file ID, defaults to a file
	 */
	private function runCommand(array $rows, array $options = [], array $restoredAs = [], array $trashNodes = []): CommandTester {
		$this->restoreCalls = [];
		$this->existing = [];

		$backend = $this->createMock(PageTrashBackend::class);
		$backend->method('getTrashItemFileIdForPage')->with(1, 1)->willReturn(1);
		$backend->method('getTrashNodeWithoutUser')->willReturnCallback(
			fn (int $collectiveId, int $fileId): Node => $trashNodes[$fileId] ?? $this->createTrashFile());
		$backend->method('restoreItemWithoutUser')->willReturnCallback(function (int $collectiveId, int $fileId, string $location) use ($restoredAs): string {
			$this->restoreCalls[] = [$fileId, $location];
			$restoredLocation = $restoredAs[$fileId] ?? $location;
			$this->existing[$restoredLocation] = true;
			return $restoredLocation;
		});

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->with('files_trashbin')->willReturn(true);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(PageTrashBackend::class)->willReturn($backend);
		$collective = new Collective();
		$collective->setId(1);
		$collectiveMapper = $this->createMock(CollectiveMapper::class);
		$collectiveMapper->method('findByIdAndUser')->willReturnCallback(static fn (int $id): ?Collective => $id === 1 ? $collective : null);
		$collectiveMapper->method('getAll')->willReturn([$collective]);
		$collectiveMapper->method('idToName')->with(1)->willReturn('Wiki');
		$collectiveFolder = $this->createMock(Folder::class);
		$collectiveFolder->method('nodeExists')->willReturnCallback(fn (string $path): bool => isset($this->existing[$path]));
		$collectiveFolderManager = $this->createMock(CollectiveFolderManager::class);
		$collectiveFolderManager->method('getFolder')->with(1)->willReturn($collectiveFolder);
		$trashManager = $this->createMock(PageTrashManager::class);
		$trashManager->method('listTrashForCollectives')->with([1])->willReturn($rows);

		$tester = new CommandTester(new PageTrashRestore($appManager, $container, $collectiveMapper, $collectiveFolderManager, $trashManager));
		$tester->execute($options + ['collective' => '1', 'page_id' => '1']);
		return $tester;
	}

	private static function row(int $fileId, string $location, int $deletedTime = 1000): array {
		return ['file_id' => $fileId, 'original_location' => $location, 'name' => basename($location), 'deleted_time' => $deletedTime, 'deleted_by' => 'alice'];
	}

	public function testFindsCollectiveByName(): void {
		$tester = $this->runCommand([self::row(1, 'A.md')], ['collective' => 'Wiki']);
		self::assertSame(0, $tester->getStatusCode());
		self::assertSame([[1, 'A.md']], $this->restoreCalls);
	}

	public function testListsTrashWithoutPageId(): void {
		$tester = $this->runCommand([self::row(7, 'A'), self::row(8, '.attachments.5')], ['page_id' => null]);
		self::assertSame(0, $tester->getStatusCode());
		self::assertSame([], $this->restoreCalls);
		self::assertMatchesRegularExpression('/\\| 7 +\\| [0-9-]+ [0-9:]+ [+-][0-9]{2}:[0-9]{2} \\| alice +\\| A +\\|/', $tester->getDisplay());
		self::assertStringNotContainsString('.attachments.5', $tester->getDisplay());
	}

	public function testRestoresParentsFirstIntoRenamedParents(): void {
		$tester = $this->runCommand(
			[self::row(3, 'A/C/D.md'), self::row(1, 'A'), self::row(2, 'A/C')],
			['--recursive' => true],
			restoredAs: [1 => 'A (1)'],
		);
		self::assertSame(0, $tester->getStatusCode());
		self::assertSame([[1, 'A'], [2, 'A (1)/C'], [3, 'A (1)/C/D.md']], $this->restoreCalls);
	}

	public function testTimeRangeOnlyAppliesToPagesBelow(): void {
		$tester = $this->runCommand(
			[self::row(1, 'A', 50), self::row(2, 'A/B.md', 150), self::row(3, 'A/C.md', 250)],
			['--recursive' => true, '--deleted-after' => '100', '--deleted-before' => '200'],
		);
		self::assertSame(0, $tester->getStatusCode());
		self::assertSame([[1, 'A'], [2, 'A/B.md']], $this->restoreCalls);
	}

	public function testSkipsPagesBelowMissingParentFolder(): void {
		$tester = $this->runCommand([self::row(1, 'A'), self::row(2, 'A/C/D.md')], ['--recursive' => true]);
		self::assertSame(0, $tester->getStatusCode());
		self::assertSame([[1, 'A']], $this->restoreCalls);
		self::assertStringContainsString('Skipped A/C/D.md: its parent folder A/C is missing', $tester->getDisplay());
	}

	public function testRestoresRequestedPageWithMissingParentToRoot(): void {
		$tester = $this->runCommand([self::row(1, 'X/A'), self::row(2, 'X/A/B.md')], ['--recursive' => true]);
		self::assertSame(0, $tester->getStatusCode());
		self::assertSame([[1, 'A'], [2, 'A/B.md']], $this->restoreCalls);
		self::assertStringContainsString('parent folder X is missing', $tester->getDisplay());
	}

	public function testDryRun(): void {
		$tester = $this->runCommand([self::row(1, 'X/A'), self::row(2, 'X/A/B.md')], ['--recursive' => true, '--dry-run' => true]);
		self::assertSame(0, $tester->getStatusCode());
		self::assertSame([], $this->restoreCalls);
		self::assertStringContainsString('Would restore X/A to A (parent folder X is missing)', $tester->getDisplay());
		self::assertStringContainsString('Would restore X/A/B.md to A/B.md', $tester->getDisplay());
	}

	public function testWarnsAboutFolderWithoutReadme(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('file_exists')->willReturn(true);
		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($storage);
		$folder->method('getInternalPath')->willReturn('trash/1/A.d1');
		$folder->method('get')->willThrowException(new NotFoundException());

		$tester = $this->runCommand([self::row(1, 'A')], trashNodes: [1 => $folder]);
		self::assertSame(0, $tester->getStatusCode());
		self::assertStringContainsString('Warning: it has no Readme.md', $tester->getDisplay());
	}
}
