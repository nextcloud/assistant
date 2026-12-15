<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\TaskNotificationMapper;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\NotificationService;
use OCA\Assistant\Service\PreviewService;
use OCA\Assistant\Service\SystemTagService;
use OCP\DB\Exception as DBException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\NotFoundException as TaskProcessingNotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for reading user files in AssistantService: task files and parsed text
 */
class AssistantServiceTest extends TestCase {

	private const TASK_ID = 42;
	private const FILE_ID = 4242;
	private const USER_ID = 'assistant_service_test_user';

	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private IRootFolder&MockObject $rootFolder;
	private AssistantService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);

		$this->taskProcessingManager->method('getAvailableTaskTypes')
			->willReturn([
				'test:tasktype' => [
					'name' => 'Test task type',
					'description' => 'A test task type',
					'inputShape' => [
						'input' => new ShapeDescriptor('Input', 'The input file', EShapeType::File),
					],
					'optionalInputShape' => [],
					'outputShape' => [
						'result' => new ShapeDescriptor('Result', 'The result file', EShapeType::File),
					],
					'optionalOutputShape' => [],
				],
			]);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->service = new AssistantService(
			$this->taskProcessingManager,
			$this->createMock(TaskNotificationMapper::class),
			$this->createMock(NotificationService::class),
			$this->createMock(PreviewService::class),
			$this->createMock(LoggerInterface::class),
			$this->rootFolder,
			$l10n,
			$this->createMock(ITempManager::class),
			$this->createMock(IConfig::class),
			$this->createMock(IShareManager::class),
			$this->createMock(SystemTagService::class),
		);
	}

	private function mockTask(string $userId, int $fileId): void {
		$task = new Task('test:tasktype', ['input' => $fileId], 'assistant', $userId);
		$task->setId(self::TASK_ID);
		$task->setOutput(['result' => $fileId]);
		$this->taskProcessingManager->method('getTask')->with(self::TASK_ID)->willReturn($task);
	}

	private function mockFile(IStorage $storage): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getMimeType')->willReturn('text/plain');
		$file->method('getContent')->willReturn('The minutes');
		return $file;
	}

	private function mockOwnStorage(): IStorage&MockObject {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(false);
		return $storage;
	}

	private function mockSharedStorage(bool $canSeeContent): ISharedStorage&MockObject {
		$share = $this->createMock(IShare::class);
		$share->method('canSeeContent')->willReturn($canSeeContent);
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(true);
		$storage->method('getShare')->willReturn($share);
		return $storage;
	}

	private function mockUserFolderNode(?Node $node): void {
		$this->mockUserFolderNodes($node === null ? [] : [$node]);
	}

	/**
	 * @param Node[] $nodes the user's nodes of the file, one per mount
	 */
	private function mockUserFolderNodes(array $nodes): void {
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->with(self::FILE_ID)->willReturn($nodes);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');
	}

	public function testGetTaskOutputFileFromTheUserFolder(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);
		$file = $this->mockFile($this->mockOwnStorage());
		$this->mockUserFolderNode($file);

		$this->assertSame($file, $this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID));
	}

	public function testGetTaskOutputFileFromAppdata(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);
		$this->mockUserFolderNode(null);
		$file = $this->mockFile($this->mockOwnStorage());
		$this->rootFolder->method('getAppDataDirectoryName')->willReturn('assistant');
		$this->rootFolder->method('getFirstNodeByIdInPath')
			->with(self::FILE_ID, '/assistant/')
			->willReturn($file);

		$this->assertSame($file, $this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID));
	}

	public function testGetTaskOutputFileOfASharedFileWhoseContentCanBeSeen(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);
		$file = $this->mockFile($this->mockSharedStorage(true));
		$this->mockUserFolderNode($file);

		$this->assertSame($file, $this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID));
	}

	/**
	 * A file from a share without download permission is not served, like a WebDAV GET of it.
	 */
	public function testGetTaskOutputFileRefusesASharedFileWhoseContentCannotBeSeen(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);
		$this->mockUserFolderNode($this->mockFile($this->mockSharedStorage(false)));

		$this->expectException(DBException::class);
		$this->expectExceptionMessage('Not found');
		$this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	/**
	 * A file shared twice, once without download permission, is served through the share that allows it.
	 */
	public function testGetTaskOutputFileOfAFileSharedTwice(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);
		$shown = $this->mockFile($this->mockSharedStorage(true));
		$this->mockUserFolderNodes([$this->mockFile($this->mockSharedStorage(false)), $shown]);

		$this->assertSame($shown, $this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID));
	}

	/**
	 * A file shared twice, both times without download permission, is refused and not looked up in appdata.
	 */
	public function testGetTaskOutputFileRefusesAFileSharedTwiceWithoutDownload(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);
		$this->mockUserFolderNodes([
			$this->mockFile($this->mockSharedStorage(false)),
			$this->mockFile($this->mockSharedStorage(false)),
		]);
		$this->rootFolder->expects($this->never())->method('getFirstNodeByIdInPath');

		$this->expectException(DBException::class);
		$this->expectExceptionMessage('Not found');
		$this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	public function testGetTaskOutputFileRefusesAFolder(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);
		$this->mockUserFolderNode($this->createMock(Folder::class));

		$this->expectException(TaskProcessingNotFoundException::class);
		$this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	public function testGetTaskOutputFileRefusesAnotherUsersTask(): void {
		$this->mockTask('another_user', self::FILE_ID);

		$this->expectException(DBException::class);
		$this->expectExceptionMessage('Unauthorized');
		$this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	public function testGetTaskOutputFileRefusesAFileOutsideTheTask(): void {
		$this->mockTask(self::USER_ID, self::FILE_ID);

		$this->expectException(DBException::class);
		$this->expectExceptionMessage('Not found');
		$this->service->getTaskOutputFile(self::USER_ID, self::TASK_ID, 999999999);
	}

	private function mockTextFile(IStorage $storage): File&MockObject {
		$file = $this->mockFile($storage);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('/minutes.txt')->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);
		return $file;
	}

	public function testParseTextFromFileReadsAnOwnFile(): void {
		$this->mockTextFile($this->mockOwnStorage());

		$this->assertSame('The minutes', $this->service->parseTextFromFile(self::USER_ID, '/minutes.txt'));
	}

	public function testParseTextFromFileReadsASharedFileWhoseContentCanBeSeen(): void {
		$this->mockTextFile($this->mockSharedStorage(true));

		$this->assertSame('The minutes', $this->service->parseTextFromFile(self::USER_ID, '/minutes.txt'));
	}

	/**
	 * A share without download permission is refused, like a WebDAV GET of it.
	 */
	public function testParseTextFromFileRefusesASharedFileWhoseContentCannotBeSeen(): void {
		$file = $this->mockTextFile($this->mockSharedStorage(false));
		$file->expects($this->never())->method('getContent');

		$this->expectExceptionMessage('File could not be accessed.');
		$this->service->parseTextFromFile(self::USER_ID, '/minutes.txt');
	}

	/**
	 * A file shared twice, once without download permission, is read through the share that allows it.
	 */
	public function testParseTextFromFileByIdReadsAFileSharedTwiceThroughTheShareThatShowsTheContent(): void {
		$hidden = $this->mockFile($this->mockSharedStorage(false));
		$hidden->expects($this->never())->method('getContent');
		$this->mockUserFolderNodes([$hidden, $this->mockFile($this->mockSharedStorage(true))]);

		$this->assertSame('The minutes', $this->service->parseTextFromFile(self::USER_ID, null, self::FILE_ID));
	}

	/**
	 * A file shared twice, both times without download permission, is refused.
	 */
	public function testParseTextFromFileByIdRefusesAFileSharedTwiceWithoutDownload(): void {
		$files = [];
		foreach ([1, 2] as $i) {
			$file = $this->mockFile($this->mockSharedStorage(false));
			$file->expects($this->never())->method('getContent');
			$files[] = $file;
		}
		$this->mockUserFolderNodes($files);

		$this->expectExceptionMessage('File could not be accessed.');
		$this->service->parseTextFromFile(self::USER_ID, null, self::FILE_ID);
	}
}
