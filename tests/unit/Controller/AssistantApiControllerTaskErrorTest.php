<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\AssistantApiController;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\ErrorCode;
use OCA\Assistant\Service\TaskProcessingService;
use OCP\AppFramework\Http;
use OCP\Files\NotPermittedException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\TaskProcessing\Exception\Exception as TaskProcessingException;
use OCP\TaskProcessing\Exception\NotFoundException;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AssistantApiControllerTaskErrorTest extends TestCase {

	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private IGroupManager&MockObject $groupManager;
	private TaskProcessingService&MockObject $taskProcessingService;
	private AssistantApiController $controller;

	protected function setUp(): void {
		parent::setUp();
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->taskProcessingService = $this->createMock(TaskProcessingService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->controller = new AssistantApiController(
			'assistant',
			$this->createMock(IRequest::class),
			$l10n,
			$this->createMock(AssistantService::class),
			$this->taskProcessingService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->taskProcessingManager,
			$this->groupManager,
		);
	}

	private function failedTask(string $errorMessage, ?string $userFacingErrorMessage = null): Task {
		$task = new Task('core:text2text', ['input' => 'hello'], 'assistant', 'alice');
		$task->setStatus(Task::STATUS_FAILED);
		$task->setErrorMessage($errorMessage);
		$task->setUserFacingErrorMessage($userFacingErrorMessage);
		return $task;
	}

	public function testUnknownOrForeignTaskIsNotFound(): void {
		// getUserTask only returns tasks of the given user
		$this->taskProcessingManager->expects($this->once())
			->method('getUserTask')
			->with(42, 'alice')
			->willThrowException(new NotFoundException());

		$response = $this->controller->getTaskError(42);

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testTaskThatDidNotFailIsRejected(): void {
		$task = new Task('core:text2text', ['input' => 'hello'], 'assistant', 'alice');
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$this->taskProcessingManager->method('getUserTask')->willReturn($task);

		$response = $this->controller->getTaskError(42);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testUserGetsTheCodeWithoutTheProviderMessage(): void {
		$this->taskProcessingManager->method('getUserTask')
			->willReturn($this->failedTask('429 Too Many Requests at https://llm.internal', 'Please wait a minute'));
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(false);

		$response = $this->controller->getTaskError(42);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame([
			'error_code' => ErrorCode::RATE_LIMITED,
			'userFacingErrorMessage' => 'Please wait a minute',
		], $response->getData());
	}

	public function testAdminAlsoGetsTheProviderMessage(): void {
		$this->taskProcessingManager->method('getUserTask')
			->willReturn($this->failedTask('cURL error 28: Operation timed out'));
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(true);

		$response = $this->controller->getTaskError(42);

		self::assertSame([
			'error_code' => ErrorCode::TIMEOUT,
			'userFacingErrorMessage' => null,
			'error_details' => 'cURL error 28: Operation timed out',
		], $response->getData());
	}

	/**
	 * @dataProvider fileActionErrorDataProvider
	 */
	public function testFileActionErrorCode(?\Throwable $previous, string $expected): void {
		$this->taskProcessingService->method('runFileAction')
			->willThrowException(new TaskProcessingException('Impossible to schedule the task', previous: $previous));

		$response = $this->controller->runFileAction(42, 'core:text2text:summary');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame($expected, $response->getData()['error_code']);
	}

	public function fileActionErrorDataProvider(): array {
		return [
			[new PreConditionNotMetException(), ErrorCode::NO_PROVIDER],
			[new NotPermittedException(), ErrorCode::UNSUPPORTED_FILE],
			[null, ErrorCode::UNKNOWN],
		];
	}
}
