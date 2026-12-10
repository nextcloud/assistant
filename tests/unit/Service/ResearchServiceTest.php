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
use OCA\Assistant\Service\ResearchService;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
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

		$this->service = new ResearchService(
			$this->mapper,
			$this->sessionMapper,
			$this->chatService,
			$taskProcessingManager,
			$this->jobList,
			$l10n,
			$timeFactory,
			$this->createMock(IDBConnection::class),
		);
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

	public function testStartNeedsAUser(): void {
		$this->expectException(UnauthorizedException::class);
		$this->service->start(null, self::SESSION_ID, 'Compare the CRM vendors');
	}
}
