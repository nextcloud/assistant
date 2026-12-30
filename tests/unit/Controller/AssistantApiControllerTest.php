<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\AssistantApiController;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\TaskProcessingService;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\DB\Exception as DBException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\TaskProcessing\Exception\NotFoundException as TaskProcessingNotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AssistantApiControllerTest extends TestCase {

	private AssistantService&MockObject $assistantService;
	private AssistantApiController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->assistantService = $this->createMock(AssistantService::class);
		$this->controller = new AssistantApiController(
			'assistant',
			$this->createMock(IRequest::class),
			$this->createMock(IL10N::class),
			$this->assistantService,
			$this->createMock(TaskProcessingService::class),
			$this->createMock(LoggerInterface::class),
			'user1',
		);
	}

	public static function dataOutputFileInfoErrors(): array {
		return [
			'another user\'s task' => [new UnauthorizedException('Unauthorized'), Http::STATUS_NOT_FOUND],
			'file not in the task' => [new NotFoundException('Not found'), Http::STATUS_NOT_FOUND],
			'task does not exist' => [new TaskProcessingNotFoundException('gone'), Http::STATUS_NOT_FOUND],
			'database error' => [new DBException('database is gone'), Http::STATUS_INTERNAL_SERVER_ERROR],
		];
	}

	/**
	 * @dataProvider dataOutputFileInfoErrors
	 */
	public function testGetOutputFileInfoMapsErrors(\Exception $exception, int $expectedStatus): void {
		$this->assistantService->method('getTaskOutputFileInfo')->willThrowException($exception);

		$response = $this->controller->getOutputFileInfo(42, 4242);

		self::assertSame($expectedStatus, $response->getStatus());
	}

	public static function dataNotifyErrors(): array {
		return [
			'unauthorized' => [new UnauthorizedException('Unauthorized')],
			'internal' => [new InternalException('Internal server error.')],
			'database error' => [new DBException('database is gone')],
		];
	}

	/**
	 * @dataProvider dataNotifyErrors
	 */
	public function testGetNotifyWhenReadyReturnsAnError(\Exception $exception): void {
		$this->assistantService->method('getNotifyWhenReady')->willThrowException($exception);

		$response = $this->controller->getNotifyWhenReady(42);

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		self::assertArrayHasKey('error', $response->getData());
	}

	public function testGetNotifyWhenReadyReturnsAnErrorForDuplicateRequests(): void {
		$this->assistantService->method('getNotifyWhenReady')
			->willThrowException(new MultipleObjectsReturnedException('two requests'));

		$response = $this->controller->getNotifyWhenReady(42);

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	/**
	 * @dataProvider dataNotifyErrors
	 */
	public function testNotifyWhenReadyIgnoresErrors(\Exception $exception): void {
		$this->assistantService->method('notifyWhenReady')->willThrowException($exception);

		self::assertSame(Http::STATUS_OK, $this->controller->notifyWhenReady(42)->getStatus());
	}

	public function testNotifyWhenReadyIgnoresAMissingTask(): void {
		$this->assistantService->method('notifyWhenReady')->willThrowException(new NotFoundException('Task not found'));

		self::assertSame(Http::STATUS_OK, $this->controller->notifyWhenReady(42)->getStatus());
	}

	/**
	 * @dataProvider dataNotifyErrors
	 */
	public function testCancelNotifyWhenReadyIgnoresErrors(\Exception $exception): void {
		$this->assistantService->method('cancelNotifyWhenReady')->willThrowException($exception);

		self::assertSame(Http::STATUS_OK, $this->controller->cancelNotifyWhenReady(42)->getStatus());
	}
}
