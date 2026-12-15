<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\FileActionTaskSuccessfulListener;
use OCA\Assistant\Service\NotificationService;
use OCA\Assistant\Service\SystemTagService;
use OCA\Assistant\Service\TaskProcessingService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\SystemTag\TagCreationForbiddenException;
use OCP\SystemTag\TagNotFoundException;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Writing the AI tag is best-effort decoration of the result file: when the
 * tag cannot be written, the task output was still produced, so the user must
 * get the success notification and no error must be logged.
 */
class FileActionTaskSuccessfulListenerTest extends TestCase {

	private const SOURCE_FILE_ID = 42;
	private const TARGET_FILE_ID = 43;
	private const TASK_ID = 91;

	private TaskProcessingService&MockObject $taskProcessingService;
	private NotificationService&MockObject $notificationService;
	private SystemTagService&MockObject $systemTagService;
	private LoggerInterface&MockObject $logger;
	private FileActionTaskSuccessfulListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->taskProcessingService = $this->createMock(TaskProcessingService::class);
		$this->notificationService = $this->createMock(NotificationService::class);
		$this->systemTagService = $this->createMock(SystemTagService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$targetFile = $this->createMock(File::class);
		$targetFile->method('getId')->willReturn(self::TARGET_FILE_ID);
		$targetFile->method('getName')->willReturn('meeting.mp3 - summarized.md');
		$targetFile->method('getPath')->willReturn('/admin/files/meeting.mp3 - summarized.md');

		$sourceFileParent = $this->createMock(Folder::class);
		$sourceFileParent->method('getId')->willReturn(10);
		$sourceFileParent->method('newFile')->willReturn($targetFile);

		$sourceFile = $this->createMock(File::class);
		$sourceFile->method('getName')->willReturn('meeting.mp3');
		$sourceFile->method('getPath')->willReturn('/admin/files/meeting.mp3');
		$sourceFile->method('getParent')->willReturn($sourceFileParent);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(self::SOURCE_FILE_ID)->willReturn($sourceFile);
		$userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path): string => preg_replace('#^/admin/files#', '', $path)
		);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('admin')->willReturn($userFolder);

		$this->listener = new FileActionTaskSuccessfulListener(
			$this->taskProcessingService,
			$this->notificationService,
			$rootFolder,
			$this->logger,
			$this->systemTagService,
		);
	}

	private function handleTask(): void {
		$task = new Task(
			TextToTextSummary::ID,
			['input' => 'input'],
			'assistant',
			'admin',
			'file-action:' . self::SOURCE_FILE_ID,
		);
		$task->setId(self::TASK_ID);
		$task->setOutput(['output' => 'A concise summary.']);
		$this->listener->handle(new TaskSuccessfulEvent($task));
	}

	private function expectSuccessNotification(): void {
		$this->notificationService->expects($this->once())
			->method('sendFileActionNotification')
			->with(
				'admin', TextToTextSummary::ID, self::TASK_ID,
				self::SOURCE_FILE_ID, 'meeting.mp3', '/meeting.mp3',
				self::TARGET_FILE_ID, 'meeting.mp3 - summarized.md', '/meeting.mp3 - summarized.md',
			);
		$this->logger->expects($this->never())->method('error');
	}

	public function testSuccessNotificationWhenTaggingWorks(): void {
		$this->taskProcessingService->method('isFileActionTaskTypeSupported')->willReturn(true);
		$this->systemTagService->expects($this->once())->method('assignAiTagToFile')->with((string)self::TARGET_FILE_ID);
		$this->expectSuccessNotification();

		$this->handleTask();
	}

	public function testSuccessNotificationWhenTagIsMissing(): void {
		$this->taskProcessingService->method('isFileActionTaskTypeSupported')->willReturn(true);
		$this->systemTagService->method('assignAiTagToFile')
			->willThrowException(new TagNotFoundException());
		$this->expectSuccessNotification();

		$this->handleTask();
	}

	public function testSuccessNotificationWhenTagCreationIsForbidden(): void {
		$this->taskProcessingService->method('isFileActionTaskTypeSupported')->willReturn(true);
		$this->systemTagService->method('assignAiTagToFile')
			->willThrowException(new TagCreationForbiddenException());
		$this->expectSuccessNotification();

		$this->handleTask();
	}
}
