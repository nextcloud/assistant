<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\ChattyLLMController;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AgentMemoriesService;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\QuotaExceededException;
use OCA\Assistant\Service\UsageLimitService;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ChattyLLMControllerTest extends TestCase {

	private ChatService&MockObject $chatService;
	private UsageLimitService&MockObject $usageLimitService;
	private ChattyLLMController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->chatService = $this->createMock(ChatService::class);
		$this->usageLimitService = $this->createMock(UsageLimitService::class);
		$this->controller = new ChattyLLMController(
			'assistant',
			$this->createMock(IRequest::class),
			$this->createMock(SessionMapper::class),
			$this->createMock(MessageMapper::class),
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(ITaskProcessingManager::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IUserManager::class),
			'alice',
			$this->chatService,
			$this->createMock(AgentSkillsService::class),
			$this->createMock(AgentMemoriesService::class),
			$this->usageLimitService,
		);
	}

	public function testGenerateIsRefusedAtTheLimit(): void {
		$this->usageLimitService->method('checkLimit')
			->with('alice')
			->willThrowException(new QuotaExceededException('Limit reached', 1798758000));
		$this->chatService->expects(self::never())->method('scheduleMessageGeneration');

		$response = $this->controller->generateForSession(1);

		self::assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
		self::assertSame(['error' => 'Limit reached', 'code' => 'quota_exceeded', 'resetsAt' => 1798758000], $response->getData());
	}

	public function testGenerateIsScheduledBelowTheLimit(): void {
		$this->chatService->expects(self::once())
			->method('scheduleMessageGeneration')
			->with('alice', 1, 0)
			->willReturn(42);

		$response = $this->controller->generateForSession(1);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['taskId' => 42], $response->getData());
	}

	public function testRegenerateKeepsTheMessageAtTheLimit(): void {
		$this->usageLimitService->method('checkLimit')
			->willThrowException(new QuotaExceededException('Limit reached', 1798758000));
		$this->chatService->expects(self::never())->method('deleteSessionMessage');
		$this->chatService->expects(self::never())->method('scheduleMessageGeneration');

		$response = $this->controller->regenerateForSession(1, 7);

		self::assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
	}
}
