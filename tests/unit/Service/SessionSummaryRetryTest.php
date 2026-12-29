<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\SessionSummaryService;
use OCA\Assistant\Service\TaskProcessingService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\Server;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Runs against a real Nextcloud test server with a real database; only the LLM and the clock are mocked.
 *
 * @group DB
 */
class SessionSummaryRetryTest extends TestCase {

	private const TEST_USER = 'session_summary_retry_test_user';
	private const NOW = 1_800_000_000;

	private SessionSummaryService $service;
	private SessionMapper $sessionMapper;
	private MessageMapper $messageMapper;
	private TaskProcessingService&MockObject $taskProcessingService;
	private int $now = self::NOW;
	/** @var array<int, true> IDs of the sessions whose summary task fails */
	private array $failingSessionIds = [];
	private int $summaryTaskCount = 0;
	/** Runs while the summary task of a session is being processed */
	private ?\Closure $duringSummaryTask = null;

	protected function setUp(): void {
		parent::setUp();

		$this->sessionMapper = Server::get(SessionMapper::class);
		$this->messageMapper = Server::get(MessageMapper::class);
		$this->taskProcessingService = $this->createMock(TaskProcessingService::class);
		$this->taskProcessingService->method('runTaskProcessingTask')
			->willReturnCallback(function (Task $task): array {
				$this->summaryTaskCount++;
				$input = $task->getInput()['input'];
				foreach (array_keys($this->failingSessionIds) as $sessionId) {
					if (str_contains($input, 'session ' . $sessionId . ' ')) {
						throw new \RuntimeException('context window exceeded');
					}
				}
				if ($this->duringSummaryTask !== null) {
					($this->duringSummaryTask)();
				}
				return ['output' => 'summary'];
			});
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->service = new SessionSummaryService(
			$this->sessionMapper,
			$this->messageMapper,
			$this->taskProcessingService,
			$this->createMock(LoggerInterface::class),
			Server::get(IAppConfig::class),
			Server::get(IJobList::class),
			$timeFactory,
		);
	}

	protected function tearDown(): void {
		Server::get(ChatService::class)->deleteAllUserChatData(self::TEST_USER);
		parent::tearDown();
	}

	private function addMessage(Session $session, string $content, int $timestamp): void {
		$message = new Message();
		$message->setSessionId($session->getId());
		$message->setRole(Message::ROLE_HUMAN);
		$message->setContent($content);
		$message->setAttachments('[]');
		$message->setSources('[]');
		$message->setTimestamp($timestamp);
		$this->messageMapper->insert($message);
	}

	private function createRememberedSession(int $timestamp, bool $failing = false): Session {
		$session = new Session();
		$session->setUserId(self::TEST_USER);
		$session->setTimestamp($timestamp);
		$session->setIsRemembered(true);
		$session = $this->sessionMapper->insert($session);
		$this->addMessage($session, 'message of session ' . $session->getId() . ' ', $timestamp);

		if ($failing) {
			$this->failingSessionIds[$session->getId()] = true;
		}
		return $session;
	}

	private function reload(Session $session): Session {
		return $this->sessionMapper->getUserSession(self::TEST_USER, $session->getId());
	}

	public function testFailedAttemptIsRecordedAndBacksOff(): void {
		$session = $this->createRememberedSession(self::NOW, true);

		$this->service->generateSummariesForNewSessions(self::TEST_USER);
		$this->now += SessionSummaryService::SUMMARY_RETRY_DELAY - 1;
		$this->service->generateSummariesForNewSessions(self::TEST_USER);

		$session = $this->reload($session);
		$this->assertSame(1, $this->summaryTaskCount);
		$this->assertNull($session->getSummary());
		$this->assertSame(1, $session->getSummaryAttempts());
		$this->assertSame(self::NOW + SessionSummaryService::SUMMARY_RETRY_DELAY, $session->getSummaryRetryAfter());
	}

	public function testStopsAfterMaxAttempts(): void {
		$session = $this->createRememberedSession(self::NOW, true);

		for ($run = 0; $run < SessionSummaryService::MAX_SUMMARY_ATTEMPTS + 2; $run++) {
			$this->service->generateSummariesForNewSessions(self::TEST_USER);
			$this->now += 365 * 24 * 60 * 60;
		}

		$this->assertSame(SessionSummaryService::MAX_SUMMARY_ATTEMPTS, $this->summaryTaskCount);
		$this->assertSame(SessionSummaryService::MAX_SUMMARY_ATTEMPTS, $this->reload($session)->getSummaryAttempts());
	}

	public function testFailingSessionsDoNotBlockOlderOnes(): void {
		for ($i = 0; $i < SessionSummaryService::BATCH_SIZE; $i++) {
			$this->createRememberedSession(self::NOW - $i, true);
		}
		$older = $this->createRememberedSession(self::NOW - 1000);

		$this->service->generateSummariesForNewSessions(self::TEST_USER);
		$this->assertNull($this->reload($older)->getSummary());

		$this->service->generateSummariesForNewSessions(self::TEST_USER);
		$this->assertSame('summary', $this->reload($older)->getSummary());
	}

	public function testSuccessClearsFailedAttempts(): void {
		$session = $this->createRememberedSession(self::NOW, true);
		$this->service->generateSummariesForNewSessions(self::TEST_USER);

		unset($this->failingSessionIds[$session->getId()]);
		$this->now += SessionSummaryService::SUMMARY_RETRY_DELAY;
		$this->service->generateSummariesForNewSessions(self::TEST_USER);

		$session = $this->reload($session);
		$this->assertSame('summary', $session->getSummary());
		$this->assertSame(0, $session->getSummaryAttempts());
		$this->assertSame(0, $session->getSummaryRetryAfter());
	}

	public function testOutdatedSummariesBackOffToo(): void {
		$session = $this->createRememberedSession(self::NOW, true);
		$session->setSummary('old summary');
		$session->setIsSummaryUpToDate(false);
		$this->sessionMapper->update($session);

		$this->service->regenerateSummariesForOutdatedSessions(self::TEST_USER);
		$this->service->regenerateSummariesForOutdatedSessions(self::TEST_USER);

		$session = $this->reload($session);
		$this->assertSame(1, $this->summaryTaskCount);
		$this->assertSame('old summary', $session->getSummary());
		$this->assertSame(1, $session->getSummaryAttempts());
	}

	public function testSummaryWithoutNewMessagesIsUpToDate(): void {
		$session = $this->createRememberedSession(self::NOW);

		$this->service->generateSummariesForNewSessions(self::TEST_USER);

		$session = $this->reload($session);
		$this->assertSame('summary', $session->getSummary());
		$this->assertTrue((bool)$session->getIsSummaryUpToDate());
	}

	public function testMessageArrivingDuringTheSummaryKeepsItOutdated(): void {
		$session = $this->createRememberedSession(self::NOW);
		$this->duringSummaryTask = function () use ($session): void {
			$this->addMessage($session, 'answer that arrived during the summary', $this->now);
			$this->duringSummaryTask = null;
		};

		$this->service->generateSummariesForNewSessions(self::TEST_USER);

		$session = $this->reload($session);
		$this->assertSame('summary', $session->getSummary());
		$this->assertFalse((bool)$session->getIsSummaryUpToDate());

		$this->service->regenerateSummariesForOutdatedSessions(self::TEST_USER);

		$this->assertSame(2, $this->summaryTaskCount);
		$this->assertTrue((bool)$this->reload($session)->getIsSummaryUpToDate());
	}
}
