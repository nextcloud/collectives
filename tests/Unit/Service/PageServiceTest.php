<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Service;

use OC\App\AppManager;
use OCA\Circles\Model\Member;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\PageLinkMapper;
use OCA\Collectives\Db\PageMapper;
use OCA\Collectives\Db\TagMapper;
use OCA\Collectives\Fs\NodeHelper;
use OCA\Collectives\Fs\UserFolderHelper;
use OCA\Collectives\Model\CollectiveFileInfo;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Service\CollectiveServiceBase;
use OCA\Collectives\Service\NotFoundException;
use OCA\Collectives\Service\NotificationService;
use OCA\Collectives\Service\NotPermittedException;
use OCA\Collectives\Service\PageInfoTreeBuilderFactory;
use OCA\Collectives\Service\PageService;
use OCA\Collectives\Service\SessionService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\Files\NotPermittedException as FilesNotPermittedException;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\String\UnicodeString;
use Test\TestCase;

class PageServiceTest extends TestCase {
	private PageMapper $pageMapper;
	private NodeHelper $nodeHelper;
	private CollectiveServiceBase $collectiveService;
	private Folder $collectiveFolder;
	private CollectiveFolderManager $collectiveFolderManager;
	private PageService $service;
	private string $userId = 'jane';
	private int $collectiveId = 1;

	protected function setUp(): void {
		parent::setUp();
		$appManager = $this->getMockBuilder(AppManager::class)
			->disableOriginalConstructor()
			->getMock();

		$this->pageMapper = $this->getMockBuilder(PageMapper::class)
			->disableOriginalConstructor()
			->getMock();
		$this->pageMapper->method('findByFileId')
			->willReturn(null);

		$this->nodeHelper = $this->getMockBuilder(NodeHelper::class)
			->disableOriginalConstructor()
			->getMock();

		$this->collectiveService = $this->getMockBuilder(CollectiveServiceBase::class)
			->disableOriginalConstructor()
			->getMock();

		$this->collectiveFolder = $this->getMockBuilder(Folder::class)
			->disableOriginalConstructor()
			->getMock();

		$userFolder = $this->getMockBuilder(Folder::class)
			->disableOriginalConstructor()
			->getMock();
		$userFolder->method('get')
			->willReturn($this->collectiveFolder);
		$userFolderHelper = $this->getMockBuilder(UserFolderHelper::class)
			->disableOriginalConstructor()
			->getMock();
		$userFolderHelper->method('get')
			->willReturn($userFolder);

		$userManager = $this->getMockBuilder(IUserManager::class)
			->disableOriginalConstructor()
			->getMock();

		$container = $this->getMockBuilder(ContainerInterface::class)
			->disableOriginalConstructor()
			->getMock();

		$sessionService = $this->getMockBuilder(SessionService::class)
			->disableOriginalConstructor()
			->getMock();

		$slug = new UnicodeString('free-123');
		$slugger = $this->createMock(SluggerInterface::class);
		$slugger->method('slug')->willReturn($slug);

		$tagMapper = $this->createMock(TagMapper::class);

		$pageLinkMapper = $this->createMock(PageLinkMapper::class);

		$this->collectiveFolderManager = $this->createMock(CollectiveFolderManager::class);

		$pageInfoTreeBuilderFactory = new PageInfoTreeBuilderFactory(
			$this->pageMapper,
			$pageLinkMapper,
			$userManager,
			$slugger,
			$this->collectiveFolderManager,
			$this->collectiveService,
		);

		$notificationService = $this->createMock(NotificationService::class);

		$this->service = new PageService(
			$appManager,
			$this->pageMapper,
			$this->nodeHelper,
			$this->collectiveService,
			$userFolderHelper,
			$userManager,
			$container,
			$sessionService,
			$slugger,
			$tagMapper,
			$pageLinkMapper,
			$pageInfoTreeBuilderFactory,
			$notificationService,
			$this->createMock(IEventDispatcher::class),
		);
	}

	public function testGetPageFile(): void {
		$file = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$this->nodeHelper->method('getFileById')
			->willReturn($file);

		self::assertEquals($file, $this->service->getPageFile($this->collectiveId, 1, $this->userId));
	}

	public function testGetFolder(): void {
		$folder = $this->getMockBuilder(Folder::class)
			->disableOriginalConstructor()
			->getMock();
		$file = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$file->method('getParent')
			->willReturn($folder);
		$this->nodeHelper->method('getFileById')
			->willReturn($file);
		self::assertEquals($this->collectiveFolder, $this->service->getFolder($this->collectiveId, 0, $this->userId));
		self::assertEquals($folder, $this->service->getFolder($this->collectiveId, 1, $this->userId));
	}

	public function testInitSubFolder(): void {
		$subFolder = $this->getMockBuilder(Folder::class)
			->disableOriginalConstructor()
			->getMock();
		$folder = $this->getMockBuilder(Folder::class)
			->disableOriginalConstructor()
			->getMock();
		$folder->method('newFolder')
			->willReturn($subFolder);
		$indexFile = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$indexFile->method('getParent')
			->willReturn($folder);
		$indexFile->method('getName')
			->willReturn(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
		$otherFile = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$otherFile->method('getParent')
			->willReturn($folder);
		$otherFile->method('getName')
			->willReturn('something.md');

		self::assertEquals($folder, $this->service->initSubFolder($indexFile));
		self::assertEquals($subFolder, $this->service->initSubFolder($otherFile));
	}

	public function testGetIndexPageFile(): void {
		$indexFile = $this->createMock(File::class);

		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willReturn($indexFile);

		self::assertEquals($indexFile, PageService::getIndexPageFile($folder));
	}

	public function testGetIndexPageFileNoIndex(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willThrowException(new FilesNotFoundException());

		$this->expectException(NotFoundException::class);
		PageService::getIndexPageFile($folder);
	}

	public function testGetIndexPageFileBrokenIndex(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willReturn($folder);

		$this->expectException(NotFoundException::class);
		PageService::getIndexPageFile($folder);
	}

	private function fileInfo(int $fileId, int $parent, string $name, string $path): CollectiveFileInfo {
		return new CollectiveFileInfo(
			$fileId,
			1,
			$path,
			$parent,
			$name,
			0,
			0,
			0,
			0,
			0,
			0,
			'',
			31,
		);
	}

	private function buildExpectedPageInfo(CollectiveFileInfo $fileInfo, int $parentId, string $collectivePath): PageInfo {
		$pageInfo = new PageInfo();
		$pageInfo->fromFileInfo($fileInfo, $parentId, $collectivePath);
		return $pageInfo;
	}

	public function testGetPagesFromFolderWithSubfolderWithoutRecurse(): void {
		$collectivePath = '.Collectives/collective';

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountPoint')->willReturn('/files/user/.Collectives/collective/');

		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(100);
		$folder->method('getInternalPath')->willReturn('');
		$folder->method('getMountPoint')->willReturn($mountPoint);

		$index = $this->fileInfo(101, 100, 'Readme.md', 'Readme.md');
		$page1 = $this->fileInfo(1, 100, 'page1.md', 'page1.md');
		$page2 = $this->fileInfo(2, 100, 'page2.md', 'page2.md');
		$subfolder = $this->fileInfo(102, 100, 'subfolder', 'subfolder');
		$subfolderIndex = $this->fileInfo(103, 102, 'Readme.md', 'subfolder/Readme.md');

		$this->collectiveFolderManager->method('getFileCacheForCollective')
			->willReturn([$index, $page1, $page2, $subfolder, $subfolderIndex]);

		// Without recursion only the subfolder's index page is added
		$expected = [
			$this->buildExpectedPageInfo($index, 0, $collectivePath),
			$this->buildExpectedPageInfo($page1, 101, $collectivePath),
			$this->buildExpectedPageInfo($page2, 101, $collectivePath),
			$this->buildExpectedPageInfo($subfolderIndex, 101, $collectivePath),
		];

		self::assertEquals($expected, $this->service->getPagesFromFolder($this->collectiveId, $folder, $this->userId));
	}

	public function testGetPagesFromFolderRecursive(): void {
		$collectivePath = '.Collectives/collective';

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountPoint')->willReturn('/files/user/.Collectives/collective/');

		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(100);
		$folder->method('getInternalPath')->willReturn('');
		$folder->method('getMountPoint')->willReturn($mountPoint);

		$index = $this->fileInfo(101, 100, 'Readme.md', 'Readme.md');
		$page1 = $this->fileInfo(1, 100, 'page1.md', 'page1.md');
		$subfolder = $this->fileInfo(102, 100, 'subfolder', 'subfolder');
		$subfolderIndex = $this->fileInfo(103, 102, 'Readme.md', 'subfolder/Readme.md');
		$subPage = $this->fileInfo(3, 102, 'page3.md', 'subfolder/page3.md');

		$this->collectiveFolderManager->method('getFileCacheForCollective')
			->willReturn([$index, $page1, $subfolder, $subfolderIndex, $subPage]);

		// With recursion the subfolder's pages are added below its index page
		$expected = [
			$this->buildExpectedPageInfo($index, 0, $collectivePath),
			$this->buildExpectedPageInfo($page1, 101, $collectivePath),
			$this->buildExpectedPageInfo($subfolderIndex, 101, $collectivePath),
			$this->buildExpectedPageInfo($subPage, 103, $collectivePath),
		];

		self::assertEquals($expected, $this->service->getPagesFromFolder($this->collectiveId, $folder, $this->userId, true));
	}

	public function testGetPagesFromFolderWithParentPageId(): void {
		$collectivePath = '.Collectives/collective';

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountPoint')->willReturn('/files/user/.Collectives/collective/');

		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(102);
		$folder->method('getInternalPath')->willReturn('subfolder');
		$folder->method('getMountPoint')->willReturn($mountPoint);

		$subfolderIndex = $this->fileInfo(103, 102, 'Readme.md', 'subfolder/Readme.md');
		$subPage = $this->fileInfo(3, 102, 'page3.md', 'subfolder/page3.md');

		$this->collectiveFolderManager->method('getFileCacheForCollective')
			->willReturn([$subfolderIndex, $subPage]);

		$pageInfos = $this->service->getPagesFromFolder($this->collectiveId, $folder, $this->userId, true, parentPageId: 101);
		self::assertEquals([
			$this->buildExpectedPageInfo($subfolderIndex, 101, $collectivePath),
			$this->buildExpectedPageInfo($subPage, 103, $collectivePath),
		], $pageInfos);
		// A subfolder's index page is titled after its folder, not as landing page
		self::assertSame('subfolder', $pageInfos[0]->getTitle());
	}

	public function testGetPagesFromFolderWithMissingIndex(): void {
		$collectivePath = '.Collectives/collective';

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountPoint')->willReturn('/files/user/.Collectives/collective/');

		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(100);
		$folder->method('getInternalPath')->willReturn('');
		$folder->method('getMountPoint')->willReturn($mountPoint);

		$page1 = $this->fileInfo(1, 100, 'page1.md', 'page1.md');
		$this->collectiveFolderManager->method('getFileCacheForCollective')
			->willReturn([$page1]);

		// No index page present, so a new one gets created for the entry folder
		$folder->method('getFirstNodeById')->willReturn($folder);

		$indexFile = $this->createMock(File::class);
		$indexFile->method('getId')->willReturn(101);
		$indexFile->method('getName')->willReturn('Readme.md');
		$indexFile->method('getInternalPath')->willReturn('Readme.md');
		$indexFile->method('getMountPoint')->willReturn($mountPoint);
		$indexFile->method('getMTime')->willReturn(0);
		$indexFile->method('getSize')->willReturn(0);
		$folder->method('newFile')->willReturn($indexFile);

		$indexPageInfo = new PageInfo();
		$indexPageInfo->fromFile($indexFile, 0, $this->userId);
		$indexPageInfo->setSlug('free-123');
		$indexPageInfo->setParentId(0);

		$expected = [
			$indexPageInfo,
			$this->buildExpectedPageInfo($page1, 101, $collectivePath),
		];

		self::assertEquals($expected, $this->service->getPagesFromFolder($this->collectiveId, $folder, $this->userId, true));
	}

	public function testGetPagesFromFolderReadOnlyWithMissingSubfolderIndex(): void {
		$collectivePath = '.Collectives/collective';

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountPoint')->willReturn('/files/user/.Collectives/collective/');

		$subfolder = $this->createMock(Folder::class);
		$subfolder->method('newFile')->willThrowException(new FilesNotPermittedException());
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(100);
		$folder->method('getMountPoint')->willReturn($mountPoint);
		$folder->method('getFirstNodeById')->with(102)->willReturn($subfolder);

		$index = $this->fileInfo(101, 100, 'Readme.md', 'Readme.md');
		$page1 = $this->fileInfo(1, 100, 'page1.md', 'page1.md');
		$subfolderInfo = $this->fileInfo(102, 100, 'subfolder', 'subfolder');
		$subPage = $this->fileInfo(3, 102, 'page3.md', 'subfolder/page3.md');
		$this->collectiveFolderManager->method('getFileCacheForCollective')
			->willReturn([$index, $page1, $subfolderInfo, $subPage]);

		self::assertEquals([
			$this->buildExpectedPageInfo($index, 0, $collectivePath),
			$this->buildExpectedPageInfo($page1, 101, $collectivePath),
		], $this->service->getPagesFromFolder($this->collectiveId, $folder, $this->userId, true, true));
	}

	public function testGetPagesFromFolderReadOnlyWithMissingLandingPage(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(100);
		$folder->method('getFirstNodeById')->willReturn($folder);
		$folder->method('newFile')->willThrowException(new FilesNotPermittedException());
		$this->collectiveFolderManager->method('getFileCacheForCollective')
			->willReturn([$this->fileInfo(1, 100, 'page1.md', 'page1.md')]);

		$this->expectException(NotPermittedException::class);
		$this->service->getPagesFromFolder($this->collectiveId, $folder, $this->userId, true, true);
	}

	public function testGetPageLink(): void {
		$collectiveUrlPath = 'My-Collective-2';

		$pageInfo1 = new PageInfo();
		$pageInfo1->setId(123);
		$pageInfo1->setParentId(456);
		$pageInfo1->setFilePath('page one');
		$pageInfo1->setFileName('subpage2.md');
		$pageInfo1->setTitle('subpage2');
		$pageInfo1->setSlug('subpage2');

		self::assertEquals('My-Collective-2/subpage2-123',
			$this->service->getPageLink($collectiveUrlPath, $pageInfo1));

		$pageInfo2 = new PageInfo();
		$pageInfo2->setId(124);
		$pageInfo2->setParentId(0);
		$pageInfo2->setFilePath('');
		$pageInfo2->setFileName('Readme.md');
		$pageInfo2->setTitle('Landing page');
		$pageInfo2->setSlug('');

		self::assertEquals('My-Collective-2',
			$this->service->getPageLink($collectiveUrlPath, $pageInfo2));
	}

	public function testGetPageLinkNoSlug(): void {
		$collectiveUrlPath = 'My Collective';

		$pageInfo1 = new PageInfo();
		$pageInfo1->setId(123);
		$pageInfo1->setParentId(456);
		$pageInfo1->setFilePath('page one');
		$pageInfo1->setFileName('subpage2.md');
		$pageInfo1->setTitle('subpage2');

		self::assertEquals('My%20Collective/page%20one/subpage2?fileId=123',
			$this->service->getPageLink($collectiveUrlPath, $pageInfo1));

		$pageInfo2 = new PageInfo();
		$pageInfo2->setId(124);
		$pageInfo2->setParentId(456);
		$pageInfo2->setFilePath('page two/with another layer/and#spec!al_ch@rs?;/page');
		$pageInfo2->setFileName('Readme.md');
		$pageInfo2->setTitle('page');

		self::assertEquals('My%20Collective/page%20two/with%20another%20layer/and%23spec%21al_ch%40rs%3F%3B/page?fileId=124',
			$this->service->getPageLink($collectiveUrlPath, $pageInfo2));

		$pageInfo3 = new PageInfo();
		$pageInfo3->setId(125);
		$pageInfo3->setParentId(0);
		$pageInfo3->setFilePath('');
		$pageInfo3->setFileName('Readme.md');
		$pageInfo3->setTitle('Landing page');

		self::assertEquals('My%20Collective',
			$this->service->getPageLink($collectiveUrlPath, $pageInfo3));
	}

	public function testIsAncestorOf(): void {
		// Allow testing the private function
		$reflection = new ReflectionClass($this->service);
		$method = $reflection->getMethod('isAncestorOf');

		$pageId = 1;
		$targetId = 2;
		$targetParentId = 1;

		$pageParentFile = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$pageParentFolder = $this->getMockBuilder(Folder::class)
			->disableOriginalConstructor()
			->getMock();
		$pageParentFolder->method('get')
			->with(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX)
			->willReturn($pageParentFile);
		$pageParentFile->method('getParent')
			->willReturn($pageParentFolder);
		$pageFile = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$pageFile->method('getInternalPath')
			->willReturn('Page' . PageInfo::SUFFIX);
		$pageFile->method('getParent')
			->willReturn($pageParentFile);

		$this->nodeHelper->method('getFileById')
			->with($this->collectiveFolder, $targetId)
			->willReturn($pageParentFile);

		// $pageId is ancestor of $targetId
		$pageParentFile->method('getId')
			->willReturn($targetParentId);
		self::assertTrue($method->invokeArgs($this->service, [$this->collectiveFolder, $pageId, $targetId]));

		// $targetId is landing page
		$pageParentFile->method('getInternalPath')
			->willReturn(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
		self::assertFalse($method->invokeArgs($this->service, [$this->collectiveFolder, $pageId, $targetId]));
	}

	public function testMoveLandingPageFails(): void {
		$collective = new Collective();
		$collective->setName('Collective');
		$collective->setLevel(Member::LEVEL_ADMIN);
		$this->collectiveService->method('getCollective')
			->willReturn($collective);

		$file = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$file->method('getInternalPath')
			->willReturn(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
		$this->nodeHelper->method('getFileById')
			->willReturn($file);

		$this->expectException(NotPermittedException::class);
		$this->expectExceptionMessage('Not allowed to move or copy landing page');
		$this->service->move($this->collectiveId, 2, 1, 'New title', 0, $this->userId);
	}

	public function testMovePageToItselfFails(): void {
		$collective = new Collective();
		$collective->setName('Collective');
		$collective->setLevel(Member::LEVEL_ADMIN);
		$this->collectiveService->method('getCollective')
			->willReturn($collective);

		$file = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$file->method('getId')
			->willReturn(1);
		$parentFolder = $this->getMockBuilder(Folder::class)
			->disableOriginalConstructor()
			->getMock();
		$parentFolderIndexFile = $this->getMockBuilder(File::class)
			->disableOriginalConstructor()
			->getMock();
		$parentFolderIndexFile->method('getId')
			->willReturn(2);
		$parentFolder->method('get')
			->willReturn($parentFolderIndexFile);
		$file->method('getParent')
			->willReturn($parentFolder);
		$this->nodeHelper->method('getFileById')
			->willReturn($file);

		$this->expectException(NotPermittedException::class);
		$this->expectExceptionMessage('Not allowed to move or copy a page to itself');
		$this->service->move($this->collectiveId, 1, 1, 'New title', 0, $this->userId);
	}
}
