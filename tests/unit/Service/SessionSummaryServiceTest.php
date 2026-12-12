<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\SessionSummaryService;
use OCP\IUserManager;
use OCP\Server;
use Test\TestCase;

/**
 * Runs against a real Nextcloud test server with a real database.
 *
 * @group DB
 */
class SessionSummaryServiceTest extends TestCase {

	private const TEST_USER = 'session_summary_test_user';

	private SessionSummaryService $service;
	private SessionMapper $sessionMapper;
	private bool $createdUser = false;

	protected function setUp(): void {
		parent::setUp();

		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::TEST_USER)) {
			$userManager->createUser(self::TEST_USER, self::TEST_USER . '_password123');
			$this->createdUser = true;
		}

		$this->service = Server::get(SessionSummaryService::class);
		$this->sessionMapper = Server::get(SessionMapper::class);
	}

	protected function tearDown(): void {
		Server::get(ChatService::class)->deleteAllUserChatData(self::TEST_USER);
		if ($this->createdUser) {
			Server::get(IUserManager::class)->get(self::TEST_USER)?->delete();
		}
		parent::tearDown();
	}

	private function createRememberedSession(string $summary): Session {
		$session = new Session();
		$session->setUserId(self::TEST_USER);
		$session->setTimestamp(time());
		$session->setIsRemembered(true);
		$session->setSummary($summary);
		$session->setIsSummaryUpToDate(true);
		return $this->sessionMapper->insert($session);
	}

	public function testGetMemoriesReturnsAllRememberedSessions(): void {
		$this->createRememberedSession('first chat');
		$this->createRememberedSession('second chat');

		$memories = $this->service->getMemories(self::TEST_USER);

		sort($memories);
		$this->assertSame(['first chat', 'second chat'], $memories);
	}

	public function testGetMemoriesLeavesOutTheExcludedSession(): void {
		$this->createRememberedSession('other chat');
		$current = $this->createRememberedSession('current chat');

		$memories = $this->service->getMemories(self::TEST_USER, $current->getId());

		$this->assertSame(['other chat'], $memories);
	}

	public function testExcludedSessionDoesNotTakeAMemorySlot(): void {
		for ($i = 0; $i < SessionSummaryService::MAX_INJECTED_SUMMARIES; $i++) {
			$this->createRememberedSession('older chat ' . $i);
		}
		$current = $this->createRememberedSession('current chat');

		$memories = $this->service->getMemories(self::TEST_USER, $current->getId());

		$this->assertCount(SessionSummaryService::MAX_INJECTED_SUMMARIES, $memories);
		$this->assertNotContains('current chat', $memories);
	}
}
