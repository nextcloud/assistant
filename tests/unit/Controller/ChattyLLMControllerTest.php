<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\ChattyLLMController;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AgencyActionService;
use OCA\Assistant\Service\AgentMemoriesService;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\RegenerationRefusedException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ChattyLLMControllerTest extends TestCase {
	private ChatService&MockObject $chatService;
	private SessionMapper&MockObject $sessionMapper;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private AgencyActionService&MockObject $agencyActionService;
	private ChattyLLMController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->chatService = $this->createMock(ChatService::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->agencyActionService = $this->createMock(AgencyActionService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new ChattyLLMController(
			'assistant',
			$this->createMock(IRequest::class),
			$this->sessionMapper,
			$this->createMock(MessageMapper::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
			$this->taskProcessingManager,
			$this->createMock(IAppConfig::class),
			$this->createMock(IUserManager::class),
			'alice',
			$this->chatService,
			$this->createMock(AgentSkillsService::class),
			$this->createMock(AgentMemoriesService::class),
			$this->agencyActionService,
		);
	}

	public function testNewSessionFromMessage(): void {
		$session = Session::fromRow(['id' => 42, 'user_id' => 'alice', 'title' => 'Daily news', 'timestamp' => 1767225600]);
		$this->chatService->expects(self::once())->method('createSessionFromMessage')
			->with('alice', 7, 70)
			->willReturn($session);

		$response = $this->controller->newSessionFromMessage(7, 70);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($session->jsonSerialize(), $response->getData()['session']);
	}

	public static function serviceErrorProvider(): array {
		return [
			'not an assistant message' => [new BadRequestException('Only an assistant message can start a conversation'), Http::STATUS_BAD_REQUEST, 'Only an assistant message can start a conversation'],
			'not logged in' => [new UnauthorizedException(), Http::STATUS_UNAUTHORIZED, 'Unauthorized'],
			'not found' => [new NotFoundException('Message not found'), Http::STATUS_NOT_FOUND, 'Message not found'],
			'internal error' => [new InternalException('database is gone'), Http::STATUS_INTERNAL_SERVER_ERROR, 'Failed to create a chat session'],
		];
	}

	#[DataProvider('serviceErrorProvider')]
	public function testNewSessionFromMessageErrors(\Exception $exception, int $status, string $error): void {
		$this->chatService->method('createSessionFromMessage')->willThrowException($exception);

		$response = $this->controller->newSessionFromMessage(7, 70);

		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['error' => $error], $response->getData());
	}

	public function testRegenerateForSession(): void {
		$this->chatService->expects(self::once())->method('regenerateMessage')
			->with('alice', 7, 70)
			->willReturn(123);

		$response = $this->controller->regenerateForSession(7, 70);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['taskId' => 123], $response->getData());
	}

	public function testRegenerateForSessionRefusesAMessageWithoutUserMessage(): void {
		$this->chatService->method('regenerateMessage')
			->willThrowException(new RegenerationRefusedException('This message cannot be regenerated'));

		$response = $this->controller->regenerateForSession(7, 70);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'This message cannot be regenerated', 'userFacingErrorMessage' => 'This message cannot be regenerated'], $response->getData());
	}

	public function testRegenerateForSessionWhenSchedulingFails(): void {
		$this->chatService->method('regenerateMessage')
			->willThrowException(new BadRequestException('session_already_thinking'));

		$response = $this->controller->regenerateForSession(7, 70);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'session_already_thinking'], $response->getData());
	}

	public function testCheckSessionKeepsTheToolNameNextToTheTitle(): void {
		$pendingActions = [
			['name' => 'upload_file', 'args' => ['path' => '/notes.md', 'content' => 'new']],
			['name' => 'update_page_content', 'args' => ['collective_id' => 3, 'page_id' => 8, 'content' => 'new']],
		];
		$session = Session::fromRow([
			'id' => 7,
			'user_id' => 'alice',
			'title' => 's',
			'timestamp' => 1,
			'agency_pending_actions' => json_encode($pendingActions),
		]);
		$this->sessionMapper->method('exists')->with('alice', 7)->willReturn(true);
		$this->sessionMapper->method('getUserSession')->with('alice', 7)->willReturn($session);
		$this->taskProcessingManager->method('getUserTasksByApp')->willReturn([]);
		$this->agencyActionService->method('getActionDisplayName')
			->willReturnCallback(static fn (string $toolName) => $toolName === 'upload_file' ? 'Upload file' : $toolName);
		$this->agencyActionService->method('getActionIcon')->willReturn(null);

		$response = $this->controller->checkSession(7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$actions = $response->getData()['sessionAgencyPendingActions'];
		// the localized title replaces the name while the tool name identifies it
		$this->assertSame('Upload file', $actions[0]->name);
		$this->assertSame('upload_file', $actions[0]->tool_name);
		$this->assertSame('update_page_content', $actions[1]->tool_name);
	}
}
