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
use OCA\Assistant\Service\AgentScopeService;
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
use OCP\ISession;
use OCP\IUserManager;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ChattyLLMControllerTest extends TestCase {
	private ChatService&MockObject $chatService;
	private SessionMapper&MockObject $sessionMapper;
	private AgentScopeService&MockObject $agentScopeService;
	private ISession&MockObject $session;
	private ChattyLLMController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->chatService = $this->createMock(ChatService::class);
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->agentScopeService = $this->createMock(AgentScopeService::class);
		$this->session = $this->createMock(ISession::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new ChattyLLMController(
			'assistant',
			$this->createMock(IRequest::class),
			$this->sessionMapper,
			$this->createMock(MessageMapper::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
			$this->createMock(ITaskProcessingManager::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IUserManager::class),
			'alice',
			$this->chatService,
			$this->createMock(AgentSkillsService::class),
			$this->createMock(AgentMemoriesService::class),
			$this->createMock(AgencyActionService::class),
			$this->agentScopeService,
			$this->session,
		);
	}

	private function givenPendingActions(array $actions): void {
		$session = Session::fromRow(['id' => 42, 'user_id' => 'alice', 'agency_pending_actions' => json_encode($actions)]);
		$this->sessionMapper->method('getUserSession')->with('alice', 42)->willReturn($session);
		$this->chatService->method('scheduleMessageGeneration')->willReturn(7);
	}

	public function testConfirmingGrantsTheAccessTheAgentAskedFor(): void {
		$actions = [['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r']]];
		$this->givenPendingActions($actions);
		$this->agentScopeService->expects(self::once())->method('grantRequestedAccess')->with('alice', $actions);

		$response = $this->controller->generateForSession(42, 1);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testConfirmingTheShownRequestGrantsIt(): void {
		$actions = [['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1']]];
		$this->givenPendingActions($actions);
		$this->sessionMapper->method('exists')->willReturn(true);
		$requestId = $this->controller->checkSession(42)->getData()['sessionAgencyRequestId'];
		$this->agentScopeService->expects(self::once())->method('grantRequestedAccess')->with('alice', $actions);

		$response = $this->controller->generateForSession(42, 1, $requestId);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testConfirmingAnEarlierRequestGrantsNothing(): void {
		$earlier = Session::fromRow(['id' => 42, 'user_id' => 'alice', 'agency_pending_actions' => json_encode([['name' => 'request_access', 'args' => ['app' => 'files', 'item' => 'file:1']]])]);
		$this->givenPendingActions([['name' => 'request_access', 'args' => ['app' => 'files', 'item' => 'folder:2']]]);
		$this->agentScopeService->expects(self::never())->method('grantRequestedAccess');
		$this->chatService->expects(self::never())->method('scheduleMessageGeneration');

		$response = $this->controller->generateForSession(42, 1, $earlier->getAgencyRequestId());

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'outdated_request'], $response->getData());
	}

	public function testAFailedGrantDoesNotScheduleTheGeneration(): void {
		$session = Session::fromRow(['id' => 42, 'user_id' => 'alice', 'agency_pending_actions' => json_encode([['name' => 'request_access', 'args' => ['app' => 'deck']]])]);
		$this->sessionMapper->method('getUserSession')->willReturn($session);
		$this->agentScopeService->method('grantRequestedAccess')->willThrowException(new InternalException());
		$this->chatService->expects(self::never())->method('scheduleMessageGeneration');

		$response = $this->controller->generateForSession(42, 1);

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testPendingActionsThatCannotBeReadDoNotScheduleTheGeneration(): void {
		$this->sessionMapper->method('getUserSession')->willThrowException(new \OCP\DB\Exception('database gone'));
		$this->chatService->expects(self::never())->method('scheduleMessageGeneration');

		$response = $this->controller->generateForSession(42, 1);

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testRejectingGrantsNothing(): void {
		$this->givenPendingActions([['name' => 'request_access', 'args' => ['app' => 'deck']]]);
		$this->agentScopeService->expects(self::never())->method('grantRequestedAccess');

		$this->controller->generateForSession(42, 0);
	}

	public function testAnExternalAppConfirmingGrantsNothing(): void {
		$this->givenPendingActions([['name' => 'request_access', 'args' => ['app' => 'deck']]]);
		$this->session->method('get')->with('app_api')->willReturn(true);
		$this->agentScopeService->expects(self::never())->method('grantRequestedAccess');

		$this->controller->generateForSession(42, 1);
	}

	public function testARequestIsShownAsTheItemItGrants(): void {
		$this->givenPendingActions([
			['name' => 'request_access', 'args' => ['app' => 'files', 'item' => 'path:/Projects'], 'scopeItem' => 'folder:10'],
			['name' => 'request_access', 'args' => ['app' => 'files', 'item' => 'path:/gone.md']],
		]);
		$this->sessionMapper->method('exists')->willReturn(true);
		$description = ['app' => 'files', 'appName' => 'Files', 'itemId' => 'folder:10', 'file' => null, 'folder' => '/Projects'];
		$this->agentScopeService->expects(self::once())->method('describeRequest')->with('alice', 'files', 'folder:10')->willReturn($description);

		$actions = $this->controller->checkSession(42)->getData()['sessionAgencyPendingActions'];

		self::assertSame($description, $actions[0]->scopeRequest);
		self::assertNull($actions[1]->scopeRequest);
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
}
