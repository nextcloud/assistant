<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\TaskNotificationMapper;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\NotificationService;
use OCA\Assistant\Service\PreviewService;
use OCA\Assistant\Service\SystemTagService;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IUser;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\Exception as TaskProcessingException;
use OCP\TaskProcessing\Exception\NotFoundException as TaskProcessingNotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for AssistantService::getTaskOutputFileInfo
 *
 * Covers the authorization and resolution logic delegated to getTaskOutputFile
 * and the shape of the returned info array.
 *
 * Also covers AssistantService::getTaskOutputFileDownloadName, which builds
 * the download file name for task output files.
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
					'inputShape' => [],
					'optionalInputShape' => [],
					'outputShape' => [
						'result' => new ShapeDescriptor('Result', 'The result file', EShapeType::File),
					],
					'optionalOutputShape' => [],
				],
				'test:withinput' => [
					'name' => 'Test task type with an input file',
					'description' => 'A test task type with an input file',
					'inputShape' => [
						'input' => new ShapeDescriptor('Input', 'The input file', EShapeType::File),
					],
					'optionalInputShape' => [],
					'outputShape' => [],
					'optionalOutputShape' => [],
				],
			]);

		$this->service = $this->createService();
	}

	private function createService(): AssistantService {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new AssistantService(
			$this->taskProcessingManager,
			$this->createMock(TaskNotificationMapper::class),
			$this->createMock(NotificationService::class),
			$this->createMock(PreviewService::class),
			$this->createMock(LoggerInterface::class),
			$this->rootFolder,
			$l10n,
			$this->createMock(ITempManager::class),
			$this->createMock(IConfig::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IShareManager::class),
			$this->createMock(SystemTagService::class),
		);
	}

	private function createServiceWithDataFolderConfig(): AssistantService {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('');
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('Assistant');
		return new AssistantService(
			$this->taskProcessingManager,
			$this->createMock(TaskNotificationMapper::class),
			$this->createMock(NotificationService::class),
			$this->createMock(PreviewService::class),
			$this->createMock(LoggerInterface::class),
			$this->rootFolder,
			$this->createMock(IL10N::class),
			$this->createMock(ITempManager::class),
			$config,
			$appConfig,
			$this->createMock(IShareManager::class),
			$this->createMock(SystemTagService::class),
		);
	}

	public function testTheExistingAssistantFolderIsFoundWithoutCreatingOne(): void {
		$dataFolder = $this->createMock(Folder::class);
		$dataFolder->method('isCreatable')->willReturn(true);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('nodeExists')->with('Assistant')->willReturn(true);
		$userFolder->method('get')->with('Assistant')->willReturn($dataFolder);
		$userFolder->expects($this->never())->method('newFolder');
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->assertSame($dataFolder, $this->createServiceWithDataFolderConfig()->getExistingAssistantDataFolder(self::USER_ID));
	}

	public function testAMissingAssistantFolderIsNotCreatedByTheLookup(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('nodeExists')->willReturn(false);
		$userFolder->expects($this->never())->method('newFolder');
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->assertNull($this->createServiceWithDataFolderConfig()->getExistingAssistantDataFolder(self::USER_ID));
	}

	private function getTask(string $userId): Task {
		$task = new Task(
			'test:tasktype',
			[],
			'assistant',
			$userId,
		);
		$task->setId(self::TASK_ID);
		$task->setOutput(['result' => self::FILE_ID]);
		return $task;
	}

	private function getOutputFile(?IStorage $storage = null): File&MockObject {
		if ($storage === null) {
			$storage = $this->createMock(IStorage::class);
			$storage->method('instanceOfStorage')->willReturn(false);
		}
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('result.txt');
		$file->method('getSize')->willReturn(1024);
		$file->method('getStorage')->willReturn($storage);
		return $file;
	}

	private function mockUserFolderNode(?Node $node): void {
		$this->mockUserFolderNodes($node === null ? [] : [$node]);
	}

	/**
	 * @param Node[] $nodes the user's nodes of the file, one per mount
	 */
	private function mockUserFolderNodes(array $nodes): IUserFolder&MockObject {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')->with(self::FILE_ID)->willReturn($nodes);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');
		return $userFolder;
	}

	/**
	 * An output file of the user's own task resolves to name and size.
	 */
	public function testGetTaskOutputFileInfo(): void {
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));
		$this->mockUserFolderNode($this->getOutputFile());

		$fileInfo = $this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID);

		$this->assertSame([
			'name' => 'result.txt',
			'size' => 1024,
		], $fileInfo);
	}

	/**
	 * An output file stored in appdata instead of the user folder still
	 * resolves through the appdata path lookup.
	 */
	public function testGetTaskOutputFileInfoForAppdataFile(): void {
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));
		$this->mockUserFolderNode(null);
		$this->rootFolder->method('getAppDataDirectoryName')
			->willReturn('assistant');
		$this->rootFolder->method('getFirstNodeByIdInPath')
			->with(self::FILE_ID, '/assistant/')
			->willReturn($this->getOutputFile());

		$fileInfo = $this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID);

		$this->assertSame([
			'name' => 'result.txt',
			'size' => 1024,
		], $fileInfo);
	}

	/**
	 * A user cannot fetch output file info of another user's task.
	 */
	public function testGetTaskOutputFileInfoWrongUser(): void {
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));

		$this->expectException(UnauthorizedException::class);
		$this->expectExceptionMessage('Unauthorized');

		$this->service->getTaskOutputFileInfo('another_user', self::TASK_ID, self::FILE_ID);
	}

	/**
	 * A file id that does not belong to the task is rejected as not found.
	 */
	public function testGetTaskOutputFileInfoUnknownFileId(): void {
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('Not found');

		$this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, 999999999);
	}

	/**
	 * A node id that resolves to nothing at all is rejected as not a file.
	 */
	public function testGetTaskOutputFileInfoNotAFileNode(): void {
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));
		$this->mockUserFolderNode(null);
		$this->rootFolder->method('getAppDataDirectoryName')
			->willReturn('assistant');
		$this->rootFolder->method('getFirstNodeByIdInPath')
			->with(self::FILE_ID, '/assistant/')
			->willReturn(null);

		$this->expectException(TaskProcessingNotFoundException::class);
		$this->expectExceptionMessage('Node is not a file');

		$this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	/**
	 * A node id that resolves to a non-file node (for example a folder)
	 * through the user folder lookup is rejected exactly like the missing case,
	 * so the instance check cannot be dropped without a failing test.
	 */
	public function testGetTaskOutputFileInfoNotAFolderNode(): void {
		$folder = $this->createMock(Folder::class);
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));
		$this->mockUserFolderNode($folder);

		$this->expectException(TaskProcessingNotFoundException::class);
		$this->expectExceptionMessage('Node is not a file');

		$this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	private function getOutputFileWithName(string $name): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		return $file;
	}

	/**
	 * An original file name with an extension keeps it for the download name,
	 * even when it does not match the detected MIME type.
	 */
	public function testGetTaskOutputFileDownloadNameKeepsOriginalExtension(): void {
		$file = $this->getOutputFileWithName('generated document.docx');

		$this->assertSame(
			self::TASK_ID . '-' . self::FILE_ID . '.docx',
			$this->service->getTaskOutputFileDownloadName($file, self::TASK_ID, self::FILE_ID, 'application/zip'),
		);
	}

	/**
	 * An original file name without an extension falls back to one derived
	 * from the detected MIME type.
	 */
	public function testGetTaskOutputFileDownloadNameDerivesExtensionFromMimeType(): void {
		$file = $this->getOutputFileWithName('42-4242');

		$this->assertSame(
			self::TASK_ID . '-' . self::FILE_ID . '.docx',
			$this->service->getTaskOutputFileDownloadName($file, self::TASK_ID, self::FILE_ID, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
		);
	}

	/**
	 * No extension is invented for an unknown MIME type.
	 */
	public function testGetTaskOutputFileDownloadNameUnknownMimeType(): void {
		$file = $this->getOutputFileWithName('42-4242');

		$this->assertSame(
			self::TASK_ID . '-' . self::FILE_ID,
			$this->service->getTaskOutputFileDownloadName($file, self::TASK_ID, self::FILE_ID, 'application/x-unknown-type'),
		);
	}

	/**
	 * The generic application/octet-stream MIME type, used by the controller
	 * when content detection fails, must not yield an extension even though
	 * Mimey maps it to "bin".
	 */
	public function testGetTaskOutputFileDownloadNameGenericMimeType(): void {
		$file = $this->getOutputFileWithName('42-4242');

		$this->assertSame(
			self::TASK_ID . '-' . self::FILE_ID,
			$this->service->getTaskOutputFileDownloadName($file, self::TASK_ID, self::FILE_ID, 'application/octet-stream'),
		);
	}

	/**
	 * Transcription accepts video files too, so it is listed under media
	 * instead of audio.
	 */
	public function testGetAvailableTaskTypesNamesTranscriptionAsMedia(): void {
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->taskProcessingManager->method('getAvailableTaskTypes')
			->willReturn([
				AudioToText::ID => [
					'name' => 'Transcribe audio',
					'description' => 'Transcribe the things said in an audio',
					'inputShape' => [
						'input' => new ShapeDescriptor('Audio input', 'The audio to transcribe', EShapeType::Audio),
					],
					'optionalInputShape' => [],
					'outputShape' => [],
					'optionalOutputShape' => [],
				],
			]);

		$taskTypes = $this->createService()->getAvailableTaskTypes();

		$this->assertCount(1, $taskTypes);
		$this->assertSame('Transcribe media', $taskTypes[0]['name']);
		$this->assertSame('Transcribe the things said in an audio or video file', $taskTypes[0]['description']);
		$this->assertSame(['id' => 'audio', 'name' => 'Work with media'], $taskTypes[0]['category']);
		$this->assertEquals(
			new ShapeDescriptor('Media input', 'The audio or video file to transcribe', EShapeType::Audio),
			$taskTypes[0]['inputShape']['input'],
		);
	}

	/**
	 * Task type names used outside the task type list, e.g. in link previews,
	 * match the ones in the list.
	 */
	public function testGetTaskTypeNameUsesAssistantName(): void {
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->taskProcessingManager->method('getAvailableTaskTypes')
			->willReturn([
				AudioToText::ID => ['name' => 'Transcribe audio'],
				'test:tasktype' => ['name' => 'Test task type'],
			]);
		$service = $this->createService();

		$this->assertSame('Transcribe media', $service->getTaskTypeName(AudioToText::ID));
		$this->assertSame('Test task type', $service->getTaskTypeName('test:tasktype'));
		$this->assertNull($service->getTaskTypeName('unknown:tasktype'));
	}

	/**
	 * The file info carries the MIME type, so the input preview can be chosen by it.
	 */
	public function testGetUserFileInfo(): void {
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn(self::USER_ID);
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('meeting.mkv');
		$file->method('getPath')->willReturn('/' . self::USER_ID . '/files/meeting.mkv');
		$file->method('getOwner')->willReturn($owner);
		$file->method('getSize')->willReturn(2048);
		$file->method('getMimeType')->willReturn('video/x-matroska');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(self::FILE_ID)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);

		$this->assertSame([
			'name' => 'meeting.mkv',
			'path' => '/' . self::USER_ID . '/files/meeting.mkv',
			'owner' => self::USER_ID,
			'size' => 2048,
			'mimetype' => 'video/x-matroska',
		], $this->service->getUserFileInfo(self::USER_ID, self::FILE_ID));
	}

	private function mockTextFile(IStorage&MockObject $storage): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getMimeType')->willReturn('text/plain');
		$file->method('getContent')->willReturn('The minutes');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('/minutes.txt')->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);
		return $file;
	}

	private function mockSharedStorage(bool $canSeeContent): ISharedStorage&MockObject {
		$share = $this->createMock(IShare::class);
		$share->method('canSeeContent')->willReturn($canSeeContent);
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(true);
		$storage->method('getShare')->willReturn($share);
		return $storage;
	}

	public function testParseTextFromFileReadsAnOwnFile(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(false);
		$this->mockTextFile($storage);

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
		$hidden = $this->createMock(File::class);
		$hidden->method('getStorage')->willReturn($this->mockSharedStorage(false));
		$hidden->expects($this->never())->method('getContent');
		$shown = $this->createMock(File::class);
		$shown->method('getStorage')->willReturn($this->mockSharedStorage(true));
		$shown->method('getMimeType')->willReturn('text/plain');
		$shown->method('getContent')->willReturn('The minutes');
		$this->mockUserFolderNodes([$hidden, $shown]);

		$this->assertSame('The minutes', $this->service->parseTextFromFile(self::USER_ID, null, self::FILE_ID));
	}

	/**
	 * A file shared twice, both times without download permission, is refused.
	 */
	public function testParseTextFromFileByIdRefusesAFileSharedTwiceWithoutDownload(): void {
		$files = [];
		foreach ([1, 2] as $i) {
			$file = $this->createMock(File::class);
			$file->method('getStorage')->willReturn($this->mockSharedStorage(false));
			$file->expects($this->never())->method('getContent');
			$files[] = $file;
		}
		$this->mockUserFolderNodes($files);

		$this->expectExceptionMessage('File could not be accessed.');
		$this->service->parseTextFromFile(self::USER_ID, null, self::FILE_ID);
	}

	private function mockInputFileTask(IStorage&MockObject ...$storages): void {
		$task = new Task('test:withinput', ['input' => self::FILE_ID], 'assistant', self::USER_ID);
		$task->setId(self::TASK_ID);
		$this->taskProcessingManager->method('getTask')->with(self::TASK_ID)->willReturn($task);
		$this->mockUserFolderNodes(array_map(fn (IStorage $storage) => $this->getOutputFile($storage), $storages));
	}

	public function testGetTaskOutputFileInfoForASharedInputFileWhoseContentCanBeSeen(): void {
		$this->mockInputFileTask($this->mockSharedStorage(true));

		$this->assertSame(
			['name' => 'result.txt', 'size' => 1024],
			$this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID),
		);
	}

	/**
	 * An input file from a share without download permission is not served, like a WebDAV GET of it.
	 */
	public function testGetTaskOutputFileInfoRefusesASharedInputFileWhoseContentCannotBeSeen(): void {
		$this->mockInputFileTask($this->mockSharedStorage(false));

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('Not found');
		$this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	/**
	 * An input file shared twice, once without download permission, is served through the share that allows it.
	 */
	public function testGetTaskOutputFileInfoForAnInputFileSharedTwice(): void {
		$this->mockInputFileTask($this->mockSharedStorage(false), $this->mockSharedStorage(true));

		$this->assertSame(
			['name' => 'result.txt', 'size' => 1024],
			$this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID),
		);
	}

	/**
	 * An input file shared twice, both times without download permission, is refused and not looked up in appdata.
	 */
	public function testGetTaskOutputFileInfoRefusesAnInputFileSharedTwiceWithoutDownload(): void {
		$this->mockInputFileTask($this->mockSharedStorage(false), $this->mockSharedStorage(false));
		$this->rootFolder->expects($this->never())->method('getFirstNodeByIdInPath');

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('Not found');
		$this->service->getTaskOutputFileInfo(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

	public static function notifyMethodsProvider(): array {
		return [
			'get' => ['getNotifyWhenReady'],
			'enable' => ['notifyWhenReady'],
			'cancel' => ['cancelNotifyWhenReady'],
		];
	}

	/**
	 * @dataProvider notifyMethodsProvider
	 */
	public function testNotifyMethodsRefuseAnotherUsersTask(string $method): void {
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));

		$this->expectException(UnauthorizedException::class);
		$this->service->$method(self::TASK_ID, 'another_user');
	}

	/**
	 * @dataProvider notifyMethodsProvider
	 */
	public function testNotifyMethodsReportTaskProcessingErrorsAsInternal(string $method): void {
		$cause = new TaskProcessingException('backend unavailable');
		$this->taskProcessingManager->method('getTask')->willThrowException($cause);

		try {
			$this->service->$method(self::TASK_ID, self::USER_ID);
			$this->fail('InternalException expected');
		} catch (InternalException $e) {
			$this->assertSame($cause, $e->getPrevious());
		}
	}

	public function testNotifyWhenReadyReportsAMissingTaskAsNotFound(): void {
		$this->taskProcessingManager->method('getTask')
			->willThrowException(new TaskProcessingNotFoundException('gone'));

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('Task not found');
		$this->service->notifyWhenReady(self::TASK_ID, self::USER_ID);
	}

	/**
	 * Saving an output file fails when a folder already has the target name.
	 */
	public function testSaveOutputFileRefusesToOverwriteAFolder(): void {
		$this->taskProcessingManager->method('getTask')
			->with(self::TASK_ID)
			->willReturn($this->getTask(self::USER_ID));
		$outputFile = $this->getOutputFile();
		$outputFile->method('fopen')->willReturnCallback(static fn () => fopen('php://memory', 'rb'));
		$userFolder = $this->mockUserFolderNodes([$outputFile]);

		$dataFolder = $this->createMock(Folder::class);
		$dataFolder->method('isCreatable')->willReturn(true);
		$dataFolder->method('nodeExists')->with('result.txt')->willReturn(true);
		$dataFolder->method('get')->with('result.txt')->willReturn($this->createMock(Folder::class));
		$dataFolder->expects($this->never())->method('newFile');
		$userFolder->method('nodeExists')->willReturn(true);
		$userFolder->method('get')->willReturn($dataFolder);

		$this->expectException(InternalException::class);
		$this->service->saveOutputFile(self::USER_ID, self::TASK_ID, self::FILE_ID);
	}

}
