<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\PreviewService;
use OCP\Files\File;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IPreview;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PreviewServiceTest extends TestCase {

	private const FILE_ID = 4242;
	private const USER_ID = 'preview_service_test_user';

	private IRootFolder&MockObject $rootFolder;
	private IPreview&MockObject $previewManager;
	private PreviewService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->previewManager = $this->createMock(IPreview::class);
		$this->previewManager->method('isMimeSupported')->willReturn(true);
		$mimeTypeDetector = $this->createMock(IMimeTypeDetector::class);
		$mimeTypeDetector->method('mimeTypeIcon')->willReturn('/core/img/filetypes/text.svg');

		$this->service = new PreviewService(
			$this->rootFolder,
			$this->createMock(LoggerInterface::class),
			$this->previewManager,
			$mimeTypeDetector,
		);
	}

	/**
	 * @return list<File&MockObject> the user's nodes of the file, one per storage
	 */
	private function mockFile(IStorage&MockObject ...$storages): array {
		$files = array_map(function (IStorage $storage) {
			$file = $this->createMock(File::class);
			$file->method('getStorage')->willReturn($storage);
			$file->method('getMimeType')->willReturn('text/plain');
			return $file;
		}, $storages);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->with(self::FILE_ID)->willReturn($files);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);
		return $files;
	}

	private function mockSharedStorage(bool $canSeeContent): ISharedStorage&MockObject {
		$share = $this->createMock(IShare::class);
		$share->method('canSeeContent')->willReturn($canSeeContent);
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(true);
		$storage->method('getShare')->willReturn($share);
		return $storage;
	}

	public function testPreviewOfAnOwnFile(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(false);
		$this->mockFile($storage);
		$preview = $this->createMock(ISimpleFile::class);
		$this->previewManager->method('getPreview')->willReturn($preview);

		$this->assertSame(['type' => 'file', 'file' => $preview], $this->service->getUserFilePreviewFile(self::FILE_ID, self::USER_ID));
	}

	public function testPreviewOfASharedFileWhoseContentCanBeSeen(): void {
		$this->mockFile($this->mockSharedStorage(true));
		$preview = $this->createMock(ISimpleFile::class);
		$this->previewManager->method('getPreview')->willReturn($preview);

		$this->assertSame(['type' => 'file', 'file' => $preview], $this->service->getUserFilePreviewFile(self::FILE_ID, self::USER_ID));
	}

	/**
	 * A share without download permission gets the file type icon, like in the core preview controller.
	 */
	public function testIconForASharedFileWhoseContentCannotBeSeen(): void {
		$this->mockFile($this->mockSharedStorage(false));
		$this->previewManager->expects($this->never())->method('getPreview');

		$this->assertSame(
			['type' => 'icon', 'icon' => '/core/img/filetypes/text.svg'],
			$this->service->getUserFilePreviewFile(self::FILE_ID, self::USER_ID),
		);
	}

	/**
	 * A file shared twice, once without download permission, gets the preview of the share that allows it.
	 */
	public function testPreviewOfAFileSharedTwice(): void {
		[, $shown] = $this->mockFile($this->mockSharedStorage(false), $this->mockSharedStorage(true));
		$preview = $this->createMock(ISimpleFile::class);
		$this->previewManager->expects($this->once())->method('getPreview')
			->with($shown)
			->willReturn($preview);

		$this->assertSame(['type' => 'file', 'file' => $preview], $this->service->getUserFilePreviewFile(self::FILE_ID, self::USER_ID));
	}
}
