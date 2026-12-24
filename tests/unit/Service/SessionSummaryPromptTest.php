<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\AppInfo\Application;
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
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Runs against a real Nextcloud test server with a real database; only the LLM is mocked.
 */
#[Group('DB')]
class SessionSummaryPromptTest extends TestCase {

	private const TEST_USER = 'session_summary_prompt_test_user';

	private SessionSummaryService $service;
	private SessionMapper $sessionMapper;
	private MessageMapper $messageMapper;
	private IAppConfig $appConfig;
	private ?string $prompt = null;

	protected function setUp(): void {
		parent::setUp();

		$this->sessionMapper = Server::get(SessionMapper::class);
		$this->messageMapper = Server::get(MessageMapper::class);
		$this->appConfig = Server::get(IAppConfig::class);
		$taskProcessingService = $this->createMock(TaskProcessingService::class);
		$taskProcessingService->method('runTaskProcessingTask')
			->willReturnCallback(function (Task $task): array {
				$this->prompt = $task->getInput()['input'];
				return ['output' => 'summary'];
			});

		$this->service = new SessionSummaryService(
			$this->sessionMapper,
			$this->messageMapper,
			$taskProcessingService,
			$this->createMock(LoggerInterface::class),
			$this->appConfig,
			Server::get(IJobList::class),
			Server::get(ITimeFactory::class),
		);
	}

	protected function tearDown(): void {
		Server::get(ChatService::class)->deleteAllUserChatData(self::TEST_USER);
		$this->appConfig->deleteKey(Application::APP_ID, 'summary_max_input_chars');
		parent::tearDown();
	}

	/**
	 * @param list<string> $contents oldest first
	 */
	private function summarizeChat(array $contents): string {
		$session = new Session();
		$session->setUserId(self::TEST_USER);
		$session->setTimestamp(time());
		$session->setIsRemembered(true);
		$session = $this->sessionMapper->insert($session);
		foreach ($contents as $content) {
			$message = new Message();
			$message->setSessionId($session->getId());
			$message->setRole(Message::ROLE_HUMAN);
			$message->setContent($content);
			$message->setAttachments('[]');
			$message->setSources('[]');
			$message->setTimestamp(time());
			$this->messageMapper->insert($message);
		}

		$this->service->generateSummariesForNewSessions(self::TEST_USER);
		$this->assertNotNull($this->prompt);
		return $this->prompt;
	}

	public function testShortChatIsSentInFull(): void {
		$prompt = $this->summarizeChat(['first', 'second']);

		$this->assertStringContainsString("human: first\n\nhuman: second\n\n", $prompt);
	}

	public function testLongMessagesAreShortened(): void {
		$prompt = $this->summarizeChat([str_repeat('a', SessionSummaryService::SUMMARY_MAX_MESSAGE_CHARS + 500)]);

		$this->assertStringContainsString(str_repeat('a', SessionSummaryService::SUMMARY_MAX_MESSAGE_CHARS) . ' […]', $prompt);
		$this->assertStringNotContainsString(str_repeat('a', SessionSummaryService::SUMMARY_MAX_MESSAGE_CHARS + 1), $prompt);
	}

	public function testOldestMessagesAreDroppedFirst(): void {
		$this->appConfig->setValueString(Application::APP_ID, 'summary_max_input_chars', '100', lazy: true);
		$contents = [];
		for ($i = 0; $i < 20; $i++) {
			$contents[] = sprintf('message %02d', $i);
		}

		$prompt = $this->summarizeChat($contents);

		$this->assertStringContainsString('message 19', $prompt);
		$this->assertStringNotContainsString('message 00', $prompt);
		$this->assertLessThan(strpos($prompt, 'message 19'), strpos($prompt, 'message 18'));
		$conversation = substr($prompt, strpos($prompt, 'human: '));
		$this->assertLessThanOrEqual(100, mb_strlen($conversation));
	}
}
