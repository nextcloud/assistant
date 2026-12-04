<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\McpServersApiController;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\McpServersService;
use OCA\Assistant\Service\NotFoundException;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class McpServersApiControllerTest extends TestCase {

	private McpServersService&MockObject $service;
	/** @var list<CriticalActionPerformedEvent> */
	private array $auditEvents = [];
	private McpServersApiController $controller;

	private const PRESET = [
		'id' => 'abc',
		'name' => 'Tracker',
		'url' => 'https://tracker.example/mcp',
		'header' => 'Authorization',
		'prefix' => 'Bearer ',
	];

	protected function setUp(): void {
		parent::setUp();

		$this->service = $this->createMock(McpServersService::class);
		$this->auditEvents = [];
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$this->auditEvents[] = $event;
				}
			});

		$this->controller = new McpServersApiController(
			'assistant',
			$this->createMock(IRequest::class),
			$this->createMock(IL10N::class),
			$this->service,
			$eventDispatcher,
			'admin',
		);
	}

	public function testCreatingAPresetIsAudited(): void {
		$this->service->method('createPreset')->willReturn(self::PRESET);

		$response = $this->controller->createPreset('Tracker', 'https://tracker.example/mcp', 'Authorization', 'Bearer ');

		self::assertSame(Http::STATUS_CREATED, $response->getStatus());
		self::assertCount(1, $this->auditEvents);
		self::assertSame(
			['name' => 'Tracker', 'url' => 'https://tracker.example/mcp', 'user' => 'admin'],
			$this->auditEvents[0]->getParameters(),
		);
	}

	public function testDeletingAPresetIsAudited(): void {
		$this->service->method('deletePreset')->with('abc')->willReturn(self::PRESET);

		self::assertSame(Http::STATUS_OK, $this->controller->deletePreset('abc')->getStatus());
		self::assertCount(1, $this->auditEvents);
		self::assertSame(
			['name' => 'Tracker', 'url' => 'https://tracker.example/mcp', 'user' => 'admin'],
			$this->auditEvents[0]->getParameters(),
		);
	}

	public function testFailedPresetChangesAreNotAudited(): void {
		$this->service->method('createPreset')->willThrowException(new BadRequestException('invalid'));
		$this->service->method('deletePreset')->willThrowException(new NotFoundException('not found'));

		self::assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createPreset('', '')->getStatus());
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->deletePreset('nope')->getStatus());
		self::assertCount(0, $this->auditEvents);
	}

	public function testOwnServersAreRefusedWhenOnlyPresetsAreAllowed(): void {
		$this->service->method('isEnabled')->willReturn(true);
		$this->service->method('onlyPresets')->willReturn(true);
		$this->service->expects(self::never())->method('createServer');

		self::assertSame(Http::STATUS_FORBIDDEN, $this->controller->createServer('Own', 'https://own.example/mcp')->getStatus());
	}
}
