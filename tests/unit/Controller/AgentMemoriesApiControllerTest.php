<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use InvalidArgumentException;
use OCA\Assistant\Controller\AgentMemoriesApiController;
use OCA\Assistant\Service\AgentMemoriesService;
use OCP\AppFramework\Http;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AgentMemoriesApiControllerTest extends TestCase {

	private AgentMemoriesService&MockObject $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(AgentMemoriesService::class);
	}

	private function controller(?string $userId = 'alice'): AgentMemoriesApiController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new AgentMemoriesApiController(
			'assistant',
			$this->createMock(IRequest::class),
			$l10n,
			$this->service,
			$this->createMock(LoggerInterface::class),
			$userId,
		);
	}

	public function testListsTheRequestedPage(): void {
		$page = ['entries' => [['name' => 'notes.md', 'path' => 'journal/notes.md', 'type' => 'file', 'fileId' => 7]], 'total' => 21];
		$this->service->expects($this->once())->method('listMemoryFolder')
			->with('alice', 'journal', 20, 20)
			->willReturn($page);

		$response = $this->controller()->listMemoryFolder('journal', 20);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($page, $response->getData());
	}

	/**
	 * @return list<array{int, int}>
	 */
	public static function invalidPaging(): array {
		return [[-1, 20], [0, 0], [0, 101]];
	}

	/**
	 * @dataProvider invalidPaging
	 */
	public function testRejectsInvalidPaging(int $offset, int $limit): void {
		$this->service->expects($this->never())->method('listMemoryFolder');

		$response = $this->controller()->listMemoryFolder('', $offset, $limit);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testRejectsInvalidPath(): void {
		$this->service->method('listMemoryFolder')->willThrowException(new InvalidArgumentException('too deep'));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller()->listMemoryFolder('a/b/c')->getStatus());
	}

	public function testReportsMissingFolder(): void {
		$this->service->method('listMemoryFolder')->willThrowException(new NotFoundException());

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->listMemoryFolder('gone')->getStatus());
	}

	public function testRequiresUser(): void {
		$this->service->expects($this->never())->method('listMemoryFolder');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller(null)->listMemoryFolder()->getStatus());
	}
}
