<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\A2aController;
use OCA\Assistant\Db\A2aTask;
use OCA\Assistant\Service\A2a\A2aException;
use OCA\Assistant\Service\A2a\A2aTaskService;
use OCA\Assistant\Service\A2a\AgentCardService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class A2aControllerTest extends TestCase {

	private IRequest&MockObject $request;
	private AgentCardService&MockObject $agentCardService;
	private A2aTaskService&MockObject $a2aTaskService;
	private ISession&MockObject $session;
	private ILimiter&MockObject $limiter;
	private string $body = '';
	private string $version = '1.0';
	private A2aController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturnCallback(fn (string $name) => $name === A2aController::VERSION_HEADER ? $this->version : '');
		$this->request->method('getParam')->willReturnArgument(1);
		$this->agentCardService = $this->createMock(AgentCardService::class);
		$this->agentCardService->method('isEnabled')->willReturn(true);
		$this->a2aTaskService = $this->createMock(A2aTaskService::class);
		$this->a2aTaskService->method('formatTimestamp')->willReturn('2025-12-01T12:00:00.000Z');
		$this->session = $this->createMock(ISession::class);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->limiter = $this->createMock(ILimiter::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('2025-12-01T12:00:00Z'));

		$test = $this;
		$this->controller = new class('assistant', $this->request, $this->agentCardService, $this->a2aTaskService, $timeFactory, $this->session, $userSession, $this->limiter, $this->createMock(LoggerInterface::class), 'alice', $test, ) extends A2aController {
			public function __construct(
				string $appName,
				IRequest $request,
				AgentCardService $agentCardService,
				A2aTaskService $a2aTaskService,
				ITimeFactory $timeFactory,
				ISession $session,
				IUserSession $userSession,
				ILimiter $limiter,
				LoggerInterface $logger,
				?string $userId,
				private A2aControllerTest $test,
			) {
				parent::__construct($appName, $request, $agentCardService, $a2aTaskService, $timeFactory, $session, $userSession, $limiter, $logger, $userId);
			}

			protected function getRequestBody(): string {
				return $this->test->getBody();
			}
		};
	}

	public function getBody(): string {
		return $this->body;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function call(string $method, array $params = [], int|string|null $id = 1): array {
		$request = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
		if ($params !== []) {
			$request['params'] = $params;
		}
		$this->body = json_encode($request, JSON_THROW_ON_ERROR);
		$response = $this->controller->rpc();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		return $response->getData();
	}

	private function assertError(int $code, array $response): void {
		$this->assertSame('2.0', $response['jsonrpc']);
		$this->assertArrayNotHasKey('result', $response);
		$this->assertSame($code, $response['error']['code']);
		$this->assertSame('a2a-protocol.org', $response['error']['data'][0]['domain']);
	}

	public function testGetTask(): void {
		$task = new A2aTask();
		$this->a2aTaskService->expects($this->once())->method('getTask')->with('alice', 'task-1')->willReturn($task);
		$this->a2aTaskService->expects($this->once())->method('serializeTask')->with($task, 3)->willReturn(['id' => 'task-1']);

		$response = $this->call('GetTask', ['id' => 'task-1', 'historyLength' => 3], 'req-7');

		$this->assertSame(['jsonrpc' => '2.0', 'id' => 'req-7', 'result' => ['id' => 'task-1']], $response);
	}

	public function testSendMessageIsRateLimited(): void {
		$this->limiter->expects($this->once())
			->method('registerUserRequest')
			->with('a2a-send-message', A2aController::SEND_MESSAGE_LIMIT, A2aController::SEND_MESSAGE_LIMIT_PERIOD)
			->willThrowException(new class extends \Exception implements IRateLimitExceededException {
			});
		$this->a2aTaskService->expects($this->never())->method('sendMessage');
		$this->body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => ['message' => ['parts' => [['text' => 'Hi']]]]], JSON_THROW_ON_ERROR);

		$this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $this->controller->rpc()->getStatus());
	}

	public function testOtherMethodsAreNotCountedAsSentMessages(): void {
		$this->limiter->expects($this->never())->method('registerUserRequest');
		$this->a2aTaskService->method('getTask')->willReturn(new A2aTask());
		$this->a2aTaskService->method('serializeTask')->willReturn(['id' => 'task-1']);

		$this->call('GetTask', ['id' => 'task-1']);
	}

	public function testSendMessageWrapsTheTask(): void {
		$task = new A2aTask();
		$params = ['message' => ['parts' => [['text' => 'Hi']]], 'configuration' => ['historyLength' => 0]];
		$this->session->expects($this->once())->method('close');
		$this->a2aTaskService->expects($this->once())->method('sendMessage')->with('alice', $params)->willReturn($task);
		$this->a2aTaskService->method('serializeTask')->with($task, 0)->willReturn(['id' => 'task-2']);

		$this->assertSame(['task' => ['id' => 'task-2']], $this->call('SendMessage', $params)['result']);
	}

	public function testListTasksSerializesThePage(): void {
		$task = new A2aTask();
		$this->a2aTaskService->method('listTasks')->with('alice', ['pageSize' => 1, 'includeArtifacts' => true])
			->willReturn(['tasks' => [$task], 'nextPageToken' => 'Mg==', 'pageSize' => 1, 'totalSize' => 2]);
		$this->a2aTaskService->method('serializeTask')->with($task, null, true)->willReturn(['id' => 'task-3']);

		$result = $this->call('ListTasks', ['pageSize' => 1, 'includeArtifacts' => true])['result'];

		$this->assertSame(['tasks' => [['id' => 'task-3']], 'nextPageToken' => 'Mg==', 'pageSize' => 1, 'totalSize' => 2], $result);
	}

	public function testGetExtendedAgentCard(): void {
		$this->agentCardService->method('getExtendedAgentCard')->with('alice')->willReturn(['name' => 'Nextcloud Assistant']);
		$this->assertSame(['name' => 'Nextcloud Assistant'], $this->call('GetExtendedAgentCard')['result']);
	}

	public function testServiceErrorsBecomeJsonRpcErrors(): void {
		$this->a2aTaskService->method('getTask')->willThrowException(A2aException::taskNotFound('nope'));

		$response = $this->call('GetTask', ['id' => 'nope']);

		$this->assertError(A2aException::TASK_NOT_FOUND, $response);
		$this->assertSame('nope', $response['error']['data'][0]['metadata']['taskId']);
		$this->assertSame(1, $response['id']);
	}

	public function testMissingTaskId(): void {
		$this->assertError(A2aException::INVALID_PARAMS, $this->call('CancelTask', ['id' => '']));
	}

	public function testUnknownMethod(): void {
		$this->assertError(A2aException::METHOD_NOT_FOUND, $this->call('DoSomething'));
	}

	public function testStreamingIsNotSupported(): void {
		$this->assertError(A2aException::UNSUPPORTED_OPERATION, $this->call('SendStreamingMessage', ['message' => []]));
		$this->assertError(A2aException::UNSUPPORTED_OPERATION, $this->call('SubscribeToTask', ['id' => 'task-1']));
	}

	public function testPushNotificationsAreNotSupported(): void {
		$this->assertError(A2aException::PUSH_NOTIFICATION_NOT_SUPPORTED, $this->call('CreateTaskPushNotificationConfig', ['taskId' => 'task-1', 'url' => 'https://example.com']));
	}

	public function testInvalidJson(): void {
		$this->body = '{"jsonrpc": "2.0",';
		$response = $this->controller->rpc()->getData();
		$this->assertError(A2aException::PARSE_ERROR, $response);
		$this->assertNull($response['id']);
	}

	public function testBatchRequestsAreRefused(): void {
		$this->body = '[{"jsonrpc": "2.0", "id": 1, "method": "GetTask", "params": {"id": "task-1"}}]';
		$this->assertError(A2aException::INVALID_REQUEST, $this->controller->rpc()->getData());
	}

	public function testVersionHeaderIsRequired(): void {
		$this->version = '';
		$this->a2aTaskService->expects($this->never())->method('getTask');
		$this->assertError(A2aException::VERSION_NOT_SUPPORTED, $this->call('GetTask', ['id' => 'task-1']));
	}

	public function testOtherMajorVersionIsRefused(): void {
		$this->version = '0.3';
		$this->assertError(A2aException::VERSION_NOT_SUPPORTED, $this->call('GetTask', ['id' => 'task-1']));
	}

	public function testPatchVersionIsIgnored(): void {
		$this->version = '1.0.1';
		$this->a2aTaskService->method('getTask')->willReturn(new A2aTask());
		$this->a2aTaskService->method('serializeTask')->willReturn(['id' => 'task-1']);
		$this->assertArrayHasKey('result', $this->call('GetTask', ['id' => 'task-1']));
	}

	public function testDisabledProtocol(): void {
		$agentCardService = $this->createMock(AgentCardService::class);
		$agentCardService->method('isEnabled')->willReturn(false);
		$controller = new A2aController(
			'assistant',
			$this->request,
			$agentCardService,
			$this->a2aTaskService,
			$this->createMock(ITimeFactory::class),
			$this->session,
			$this->createMock(IUserSession::class),
			$this->limiter,
			$this->createMock(LoggerInterface::class),
			'alice',
		);

		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->getAgentCard()->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->getFile(5)->getStatus());
	}

	public function testPublicAgentCard(): void {
		$this->agentCardService->method('getAgentCard')->willReturn(['name' => 'Nextcloud Assistant']);
		$response = $this->controller->getAgentCard();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['name' => 'Nextcloud Assistant'], $response->getData());
	}
}
