<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ResearchJob;
use OCA\Assistant\Db\ResearchJobMapper;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\NotificationService;
use OCA\Assistant\Service\ResearchRunner;
use OCA\Assistant\Service\TaskProcessingService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ResearchRunnerTest extends TestCase {
	private const USER_ID = 'alice';
	private const SESSION_ID = 7;
	private const JOB_ID = 3;
	private const REPORT_FOLDER_PATH = '/alice/files/Assistant/Research';

	private ResearchRunner $runner;
	private ResearchJobMapper&MockObject $mapper;
	private ChatService&MockObject $chatService;
	private NotificationService&MockObject $notificationService;
	private Folder&MockObject $reportFolder;
	private ResearchJob $job;
	/** @var array<string, int> app config values */
	private array $config = [];
	private int $now = 1000;
	// seconds each chat task takes
	private int $taskDuration = 0;
	/** @var list<string> the statuses the job was stored with, in order */
	private array $storedStatuses = [];
	private bool $deletedWhilePlanning = false;
	private bool $stoppedWhilePlanning = false;
	/** @var list<array{system: string, input: string}> */
	private array $chatTasks = [];
	private string $planOutput = '';
	/** @var list<array{File, string}> the files found in the user's folder with their text */
	private array $userFiles = [];
	/** @var list<string> */
	private array $chatMessages = [];
	private ?string $savedReport = null;
	private bool $writingFails = false;

	protected function setUp(): void {
		parent::setUp();

		$this->job = new ResearchJob();
		$this->job->setId(self::JOB_ID);
		$this->job->setUserId(self::USER_ID);
		$this->job->setSessionId(self::SESSION_ID);
		$this->job->setPrompt('Compare the CRM vendors');
		$this->job->setStatus(ResearchJob::STATUS_SCHEDULED);
		$this->job->setSourceCount(0);
		$this->planOutput = "```json\n{\"title\": \"CRM options\", \"queries\": [\"CRM vendors\", \"CRM budget\"]}\n```";

		$this->mapper = $this->createMock(ResearchJobMapper::class);
		$this->mapper->method('findById')->willReturnCallback(function (int $id): ResearchJob {
			if ($id !== self::JOB_ID || ($this->deletedWhilePlanning && $this->chatTasks !== [])) {
				throw new DoesNotExistException('');
			}
			if ($this->storedStatuses === []) {
				return $this->job;
			}
			$stored = new ResearchJob();
			$stored->setStatus($this->stoppedWhilePlanning && $this->chatTasks !== [] ? ResearchJob::STATUS_STOPPED : end($this->storedStatuses));
			return $stored;
		});
		$this->mapper->method('update')->willReturnCallback(function (ResearchJob $job): ResearchJob {
			$this->storedStatuses[] = $job->getStatus();
			return $job;
		});

		$this->chatService = $this->createMock(ChatService::class);
		$this->chatService->method('truncateTitle')->willReturnCallback(static fn (string $title) => mb_substr($title, 0, 20));
		$this->chatService->method('createMessage')->willReturnCallback(function (string $userId, int $sessionId, string $role, string $content): Message {
			$this->assertSame(self::USER_ID, $userId);
			$this->assertSame(self::SESSION_ID, $sessionId);
			$this->chatMessages[] = $content;
			$message = new Message();
			$message->setRole($role);
			$message->setContent($content);
			return $message;
		});
		$this->notificationService = $this->createMock(NotificationService::class);

		$this->reportFolder = $this->createMock(Folder::class);
		$this->reportFolder->method('getPath')->willReturn(self::REPORT_FOLDER_PATH);
		$this->reportFolder->method('getNonExistingName')->willReturnArgument(0);
		$this->reportFolder->method('newFile')->willReturnCallback(function (string $name, string $content): File {
			$this->savedReport = $content;
			return $this->createFile(99, $name, self::REPORT_FOLDER_PATH . '/' . $name);
		});
		$assistantService = $this->createMock(AssistantService::class);
		$assistantService->method('getAssistantDataSubfolder')->willReturn($this->reportFolder);
		$assistantService->method('parseTextFromFile')->willReturnCallback(function (string $userId, ?string $filePath, ?int $fileId): string {
			foreach ($this->userFiles as [$file, $text]) {
				if ($file->getId() === $fileId) {
					return $text;
				}
			}
			throw new \Exception('File not found.');
		});

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('search')->willReturnCallback(function (string $keyword): array {
			return array_values(array_filter(
				array_map(static fn (array $userFile) => $userFile[0], $this->userFiles),
				static fn (File $file) => str_contains(mb_strtolower($file->getName()), $keyword),
			));
		});
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);

		$taskProcessingService = $this->createMock(TaskProcessingService::class);
		$taskProcessingService->method('runTaskProcessingTask')->willReturnCallback(function (Task $task): array {
			$this->assertSame(TextToTextChat::ID, $task->getTaskTypeId());
			$this->assertSame(self::USER_ID, $task->getUserId());
			$input = $task->getInput();
			$this->chatTasks[] = ['system' => $input['system_prompt'], 'input' => $input['input']];
			$this->now += $this->taskDuration;
			if ($this->writingFails && count($this->chatTasks) === 2) {
				throw new \RuntimeException('The provider is down');
			}
			return ['output' => count($this->chatTasks) === 1 ? $this->planOutput : "# CRM options\n\nNorthwind fits best [1]."];
		});

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default) => $this->config[$key] ?? $default);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $args) => 'https://cloud.example/f/' . $args['fileid']);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l10n);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturnCallback(fn () => new \DateTimeImmutable('@' . $this->now));

		$this->runner = new ResearchRunner(
			$this->mapper,
			$this->chatService,
			$assistantService,
			$taskProcessingService,
			$this->notificationService,
			$rootFolder,
			$appConfig,
			$urlGenerator,
			$this->createMock(IUserManager::class),
			$l10nFactory,
			$timeFactory,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function createFile(int $id, string $name, string $path, string $mimeType = 'text/markdown'): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn($path);
		$file->method('getMimetype')->willReturn($mimeType);
		return $file;
	}

	private function addUserFile(int $id, string $name, string $text, string $mimeType = 'text/markdown', string $folder = '/alice/files/Documents'): void {
		$this->userFiles[] = [$this->createFile($id, $name, $folder . '/' . $name, $mimeType), $text];
	}

	public function testRunPlansSearchesAndWritesTheReport(): void {
		$this->addUserFile(11, 'CRM vendor notes.md', 'Northwind costs 95 EUR per user.');
		$this->addUserFile(12, 'CRM budget 2027.txt', 'The budget is 24,000 EUR.', 'text/plain');
		$this->addUserFile(13, 'CRM vendors logo.png', '', 'image/png');
		$this->addUserFile(14, 'CRM options.md', 'An earlier report.', folder: self::REPORT_FOLDER_PATH);
		$this->notificationService->expects($this->once())->method('sendResearchNotification')->with($this->job);

		$this->runner->run(self::JOB_ID);

		$this->assertSame([
			ResearchJob::STATUS_PLANNING,
			ResearchJob::STATUS_SEARCHING,
			ResearchJob::STATUS_WRITING,
			ResearchJob::STATUS_SUCCEEDED,
		], $this->storedStatuses);
		$this->assertSame('CRM options', $this->job->getTitle());
		$this->assertSame(['CRM vendors', 'CRM budget'], $this->job->getQueryList());
		$this->assertSame(2, $this->job->getSourceCount());
		$this->assertSame(99, $this->job->getReportFileId());
		// the writer gets the request and the numbered excerpts, not the image or the earlier report
		$this->assertStringContainsString('Request: Compare the CRM vendors', $this->chatTasks[1]['input']);
		$this->assertStringContainsString("[1] CRM vendor notes.md\nNorthwind costs 95 EUR per user.", $this->chatTasks[1]['input']);
		$this->assertStringContainsString("[2] CRM budget 2027.txt\nThe budget is 24,000 EUR.", $this->chatTasks[1]['input']);
		$this->assertStringNotContainsString('earlier report', $this->chatTasks[1]['input']);
		$this->assertStringEndsWith(
			"## Sources\n\n1. [CRM vendor notes.md](https://cloud.example/f/11)\n2. [CRM budget 2027.txt](https://cloud.example/f/12)\n",
			(string)$this->savedReport,
		);
		$this->assertSame(['The report is ready: [CRM options.md](https://cloud.example/f/99)'], $this->chatMessages);
	}

	public function testRunKeepsToTheLimits(): void {
		$this->config = ['research_max_steps' => 1, 'research_max_files' => 2];
		for ($id = 1; $id <= 4; $id++) {
			$this->addUserFile($id, 'CRM vendors ' . $id . '.md', 'Notes ' . $id);
		}

		$this->runner->run(self::JOB_ID);

		$this->assertSame(['CRM vendors'], $this->job->getQueryList());
		$this->assertSame(2, $this->job->getSourceCount());
		$this->assertStringContainsString('between 1 and 1 short search queries', $this->chatTasks[0]['system']);
	}

	public function testRunFallsBackToTheRequestForAnUnreadablePlan(): void {
		$this->planOutput = 'I would search for vendors.';
		$this->addUserFile(11, 'CRM vendor notes.md', 'Northwind costs 95 EUR per user.');

		$this->runner->run(self::JOB_ID);

		$this->assertSame(['Compare the CRM vendors'], $this->job->getQueryList());
		$this->assertSame('Compare the CRM vend', $this->job->getTitle());
		$this->assertSame(ResearchJob::STATUS_SUCCEEDED, $this->job->getStatus());
	}

	public function testRunFailsWithoutMatchingFiles(): void {
		$this->addUserFile(11, 'Holiday photos.md', 'Beach');
		$this->notificationService->expects($this->once())->method('sendResearchNotification');

		$this->runner->run(self::JOB_ID);

		$this->assertSame(ResearchJob::STATUS_FAILED, $this->job->getStatus());
		$this->assertSame(ResearchJob::ERROR_NO_SOURCES, $this->job->getErrorCode());
		$this->assertCount(1, $this->chatTasks, 'no report is written without sources');
		$this->assertNull($this->savedReport);
	}

	public function testRunEndsWhenTheResearchIsDeletedWithItsSession(): void {
		$this->addUserFile(11, 'CRM vendor notes.md', 'Northwind costs 95 EUR per user.');
		// the user deletes the chat session while the plan is written
		$this->deletedWhilePlanning = true;
		$this->notificationService->expects($this->never())->method('sendResearchNotification');

		$this->runner->run(self::JOB_ID);

		$this->assertSame([ResearchJob::STATUS_PLANNING], $this->storedStatuses);
		$this->assertCount(1, $this->chatTasks);
		$this->assertNull($this->savedReport);
		$this->assertSame([], $this->chatMessages);
	}

	public function testRunEndsWhenTheUserStopsIt(): void {
		$this->addUserFile(11, 'CRM vendor notes.md', 'Northwind costs 95 EUR per user.');
		// the user stops the research while the plan is written
		$this->stoppedWhilePlanning = true;
		$this->notificationService->expects($this->never())->method('sendResearchNotification');

		$this->runner->run(self::JOB_ID);

		$this->assertSame([ResearchJob::STATUS_PLANNING], $this->storedStatuses);
		$this->assertNull($this->savedReport);
		$this->assertSame([], $this->chatMessages, 'the stop request answers in the chat');
	}

	public function testRunFailsAfterTheTimeLimit(): void {
		$this->config = ['research_max_duration' => 60];
		$this->addUserFile(11, 'CRM vendor notes.md', 'Northwind costs 95 EUR per user.');
		$this->taskDuration = 61;

		$this->runner->run(self::JOB_ID);

		$this->assertSame(ResearchJob::STATUS_FAILED, $this->job->getStatus());
		$this->assertSame(ResearchJob::ERROR_TIME_LIMIT, $this->job->getErrorCode());
		$this->assertCount(1, $this->chatTasks, 'the research ends after the plan');
		$this->assertNull($this->savedReport);
	}

	public function testRunFailsWhenAStepFails(): void {
		$this->addUserFile(11, 'CRM vendor notes.md', 'Northwind costs 95 EUR per user.');
		$this->writingFails = true;
		$this->notificationService->expects($this->once())->method('sendResearchNotification');

		$this->runner->run(self::JOB_ID);

		$this->assertSame(ResearchJob::STATUS_FAILED, $this->job->getStatus());
		$this->assertNull($this->job->getErrorCode());
		$this->assertNull($this->savedReport);
		$this->assertSame(['The research failed. Reach out to your system administrator if this issue persists.'], $this->chatMessages);
	}

	public function testRunIgnoresAResearchThatIsNotScheduled(): void {
		$this->job->setStatus(ResearchJob::STATUS_STOPPED);
		$this->mapper->expects($this->never())->method('update');

		$this->runner->run(self::JOB_ID);

		$this->assertSame([], $this->chatTasks);
	}
}
