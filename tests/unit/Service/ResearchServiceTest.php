<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\BackgroundJob\RunResearchJob;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\ResearchJob;
use OCA\Assistant\Db\ResearchJobMapper;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\ResearchRunner;
use OCA\Assistant\Service\ResearchService;
use OCA\Assistant\Service\TaskRuntimeEstimator;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ResearchServiceTest extends TestCase {
	private const USER_ID = 'alice';
	private const SESSION_ID = 7;
	private const JOB_ID = 3;

	private ResearchService $service;
	private ResearchJobMapper&MockObject $mapper;
	private SessionMapper&MockObject $sessionMapper;
	private ChatService&MockObject $chatService;
	private IJobList&MockObject $jobList;
	private IAppConfig&MockObject $appConfig;
	private TaskRuntimeEstimator&MockObject $taskRuntimeEstimator;
	/** @var list<string> the available task types */
	private array $taskTypes = [TextToTextChat::ID];

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = $this->createMock(ResearchJobMapper::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->chatService = $this->createMock(ChatService::class);
		$this->chatService->method('createMessage')->willReturnCallback(function (string $userId, int $sessionId, string $role, string $content): Message {
			$this->assertSame(self::USER_ID, $userId);
			$this->assertSame(self::SESSION_ID, $sessionId);
			$message = new Message();
			$message->setRole($role);
			$message->setContent($content);
			return $message;
		});

		$this->jobList = $this->createMock(IJobList::class);
		$taskProcessingManager = $this->createMock(IManager::class);
		$taskProcessingManager->method('getAvailableTaskTypeIds')->willReturnCallback(fn () => $this->taskTypes);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('@1000'));

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->taskRuntimeEstimator = $this->createMock(TaskRuntimeEstimator::class);

		$this->service = new ResearchService(
			$this->mapper,
			$this->sessionMapper,
			$this->chatService,
			$taskProcessingManager,
			$this->jobList,
			$l10n,
			$timeFactory,
			$this->createMock(IDBConnection::class),
			$this->appConfig,
			$this->taskRuntimeEstimator,
		);
	}

	private function createJob(string $status): ResearchJob {
		$job = new ResearchJob();
		$job->setId(self::JOB_ID);
		$job->setUserId(self::USER_ID);
		$job->setSessionId(self::SESSION_ID);
		$job->setStatus($status);
		return $job;
	}

	public function testStartAddsTheRequestToTheChatAndQueuesTheResearch(): void {
		$this->sessionMapper->method('exists')->with(self::USER_ID, self::SESSION_ID)->willReturn(true);
		$this->chatService->method('getSessionMessages')->willReturn([]);
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(static function (ResearchJob $job): ResearchJob {
			$job->setId(self::JOB_ID);
			return $job;
		});
		$this->jobList->expects($this->once())->method('add')->with(RunResearchJob::class, ['jobId' => self::JOB_ID]);

		['job' => $job, 'messages' => $messages] = $this->service->start(self::USER_ID, self::SESSION_ID, '  Compare the CRM vendors ');

		$this->assertSame(ResearchJob::STATUS_SCHEDULED, $job->getStatus());
		$this->assertSame('Compare the CRM vendors', $job->getPrompt());
		$this->assertSame(self::USER_ID, $job->getUserId());
		$this->assertSame(self::SESSION_ID, $job->getSessionId());
		$this->assertSame(1000, $job->getCreatedAt());
		$this->assertSame([Message::ROLE_HUMAN, Message::ROLE_ASSISTANT], array_map(static fn (Message $message) => $message->getRole(), $messages));
		$this->assertSame('Compare the CRM vendors', $messages[0]->getContent());
	}

	public function testStartRefusesAnotherUsersSession(): void {
		$this->sessionMapper->method('exists')->with(self::USER_ID, self::SESSION_ID)->willReturn(false);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(NotFoundException::class);
		$this->service->start(self::USER_ID, self::SESSION_ID, 'Compare the CRM vendors');
	}

	public function testStartRefusesAnEmptyRequest(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->start(self::USER_ID, self::SESSION_ID, '   ');
	}

	public function testStartNeedsAChatProvider(): void {
		$this->taskTypes = [];
		$this->sessionMapper->method('exists')->willReturn(true);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->start(self::USER_ID, self::SESSION_ID, 'Compare the CRM vendors');
	}

	public function testStartRefusesTooManyActiveResearches(): void {
		$this->sessionMapper->method('exists')->willReturn(true);
		$this->mapper->method('countActive')->with(self::USER_ID)->willReturn(ResearchService::MAX_ACTIVE_JOBS);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->start(self::USER_ID, self::SESSION_ID, 'Compare the CRM vendors');
	}

	public function testStopOnlyFindsTheUsersOwnResearch(): void {
		$this->mapper->method('find')->with('bob', self::JOB_ID)->willThrowException(new DoesNotExistException(''));
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(NotFoundException::class);
		$this->service->stop('bob', self::JOB_ID);
	}

	public function testStopEndsAnActiveResearch(): void {
		$job = $this->createJob(ResearchJob::STATUS_SEARCHING);
		$this->mapper->method('find')->with(self::USER_ID, self::JOB_ID)->willReturn($job);
		$this->mapper->expects($this->once())->method('update')->with($job);

		['job' => $job, 'message' => $message] = $this->service->stop(self::USER_ID, self::JOB_ID);

		$this->assertSame(ResearchJob::STATUS_STOPPED, $job->getStatus());
		$this->assertSame('Research stopped.', $message?->getContent());
	}

	public function testStopLeavesAFinishedResearchAsItIs(): void {
		$this->mapper->method('find')->willReturn($this->createJob(ResearchJob::STATUS_SUCCEEDED));
		$this->mapper->expects($this->never())->method('update');

		['job' => $job, 'message' => $message] = $this->service->stop(self::USER_ID, self::JOB_ID);

		$this->assertSame(ResearchJob::STATUS_SUCCEEDED, $job->getStatus());
		$this->assertNull($message);
	}

	public function testEstimateCountsBothModelCalls(): void {
		$this->appConfig->method('getValueInt')
			->with('assistant', 'research_max_files', ResearchRunner::DEFAULT_MAX_FILES, true)
			->willReturn(12);
		$this->taskRuntimeEstimator->method('estimate')->with(TextToTextChat::ID, ResearchRunner::TASK_APP_ID)->willReturn(50);

		$this->assertSame(['max_files' => 12, 'duration' => 100], $this->service->estimate());
	}

	public function testEstimateWithoutKnownDuration(): void {
		$this->appConfig->method('getValueInt')->willReturnArgument(2);
		$this->taskRuntimeEstimator->method('estimate')->willReturn(null);

		$this->assertSame(['max_files' => ResearchRunner::DEFAULT_MAX_FILES, 'duration' => null], $this->service->estimate());
	}

	public function testStartNeedsAUser(): void {
		$this->expectException(UnauthorizedException::class);
		$this->service->start(null, self::SESSION_ID, 'Compare the CRM vendors');
	}
}
