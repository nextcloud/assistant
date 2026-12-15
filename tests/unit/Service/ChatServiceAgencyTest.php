<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\SessionSummaryService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\ContextAgentInteraction;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Passing the Chat User Instructions to the Context Agent (nextcloud/assistant#338)
 */
class ChatServiceAgencyTest extends TestCase {

	private const USER_ID = 'agency_test_user';
	private const SESSION_ID = 42;
	private const USER_INSTRUCTIONS = 'Always answer like a pirate.';

	private ChatService $service;
	private Session $session;
	private SessionMapper&MockObject $sessionMapper;
	private MessageMapper&MockObject $messageMapper;
	private IDBConnection&MockObject $db;
	private IManager&MockObject $taskProcessingManager;
	private IAppConfig&MockObject $appConfig;
	private IConfig&MockObject $config;
	private ?Task $scheduledTask = null;
	/** @var list<Task> the session's tasks that are still scheduled or running */
	private array $runningTasks = [];
	// the user's UI language
	private string $userLanguage = 'de';

	protected function setUp(): void {
		parent::setUp();

		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->sessionMapper->method('exists')->willReturn(true);
		$this->session = new Session();
		$this->session->setId(self::SESSION_ID);
		$this->session->setUserId(self::USER_ID);
		$this->sessionMapper->method('getUserSession')->willReturn($this->session);

		$humanMessage = new Message();
		$humanMessage->setSessionId(self::SESSION_ID);
		$humanMessage->setRole(Message::ROLE_HUMAN);
		$humanMessage->setContent('What is your name?');
		$humanMessage->setAttachments('[]');
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($humanMessage);

		// only the classic Context Agent is available, no multimodal or audio agency
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn([ContextAgentInteraction::ID]);
		$this->taskProcessingManager->method('getUserTasksByApp')->willReturnCallback(fn (): array => $this->runningTasks);
		$this->taskProcessingManager->method('scheduleTask')->willReturnCallback(function (Task $task): void {
			$this->scheduledTask = $task;
		});

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->config = $this->createMock(IConfig::class);

		$this->db = $this->createMock(IDBConnection::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('@1700000000'));

		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('getUserLanguage')->willReturnCallback(fn (): string => $this->userLanguage);

		$this->service = new ChatService(
			$this->createMock(IUserManager::class),
			$this->appConfig,
			$this->config,
			$l10n,
			$this->sessionMapper,
			$this->messageMapper,
			$this->createMock(AssignmentMapper::class),
			$this->db,
			$this->createMock(SessionSummaryService::class),
			$this->taskProcessingManager,
			$this->createMock(LoggerInterface::class),
			$timeFactory,
			$l10nFactory,
			$this->createMock(IRootFolder::class),
			$this->createMock(IFilenameValidator::class),
			$this->createMock(IDateTimeFormatter::class),
			$this->createMock(IDateTimeZone::class),
		);
	}

	/**
	 * The expected language instruction, e.g. "German (de)" with the intl extension or just "de" without it
	 */
	private static function languageInstructions(string $languageCode): string {
		$languageName = class_exists(\Locale::class) ? \Locale::getDisplayLanguage($languageCode, 'en') : '';
		$language = $languageName !== '' && $languageName !== $languageCode
			? $languageName . ' (' . $languageCode . ')'
			: $languageCode;
		return 'If no output language has been requested in the task or in the instructions above, write your output in ' . $language . ', which is the language the user has set for their user interface.';
	}

	private function setAgentOptionalInputs(array $optionalInputShape): void {
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn([
			ContextAgentInteraction::ID => ['optionalInputShape' => $optionalInputShape],
		]);
	}

	private function systemMessage(string $content): Message {
		$message = new Message();
		$message->setSessionId(self::SESSION_ID);
		$message->setRole(Message::ROLE_SYSTEM);
		$message->setContent($content);
		return $message;
	}

	public function testUserInstructionsArePassedToTheAgent(): void {
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')
			->with(self::SESSION_ID, 1, Message::ROLE_SYSTEM)
			->willReturn($this->systemMessage(self::USER_INSTRUCTIONS));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(ContextAgentInteraction::ID, $this->scheduledTask->getTaskTypeId());
		$this->assertSame(self::USER_INSTRUCTIONS, $this->scheduledTask->getInput()['user_instructions'] ?? null);
	}

	public function testUserInstructionsAreNotSentWhenTheAgentDoesNotSupportThem(): void {
		// e.g. an older Context Agent version that does not declare the optional input
		$this->setAgentOptionalInputs([]);
		$this->messageMapper->expects($this->never())->method('getFirstNMessages');

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	public function testUserInstructionsAreNotSentWhenTheSessionHasNoSystemMessage(): void {
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')->willThrowException(new DoesNotExistException('no system message'));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	public function testTheAgentRunsWithoutUserInstructionsWhenTheyCannotBeRead(): void {
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')->willThrowException(new Exception('database error'));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	public function testChatUserInstructionsAreNotSentForAssignmentRuns(): void {
		// assignments run unattended, instructions like "ask for clarification" do not apply
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->expects($this->never())->method('getFirstNMessages');

		$this->service->scheduleAssignmentMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(ContextAgentInteraction::ID, $this->scheduledTask->getTaskTypeId());
		// only the default scheduled task instructions and the language instruction
		$this->assertSame(
			[Application::ASSIGNMENT_USER_INSTRUCTIONS, self::languageInstructions('de')],
			explode("\n\n", $this->scheduledTask->getInput()['user_instructions'] ?? ''),
		);
	}

	/**
	 * @param array<string, string> $appValues
	 * @param array<string, string> $userValues
	 */
	private function setInstructionSettings(array $appValues, array $userValues): void {
		$this->appConfig->method('getValueString')
			->willReturnCallback(static fn (string $app, string $key, string $default = '') => $appValues[$key] ?? $default);
		$this->config->method('getUserValue')
			->willReturnCallback(static fn (string $userId, string $app, string $key, $default = '') => $userValues[$key] ?? $default);
	}

	public function testAssignmentInstructionsArePassedToTheAgent(): void {
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->expects($this->never())->method('getFirstNMessages');
		$this->setInstructionSettings([
			'common_user_instructions' => 'Admin common.',
			'chat_user_instructions' => 'Admin chat.',
			'assignment_user_instructions' => 'Admin assignment.',
			'chat_personal_instructions_enabled' => '1',
		], [
			'common_personal_instructions' => 'User common.',
			'chat_personal_instructions' => 'User chat.',
			'assignment_personal_instructions' => 'User assignment.',
		]);

		$this->service->scheduleAssignmentMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(
			"Admin common.\n\nAdmin assignment.\n\n" . Application::PERSONAL_INSTRUCTIONS_PREAMBLE . "\n\nUser common.\n\nUser assignment.\n\n" . self::languageInstructions('de'),
			$this->scheduledTask->getInput()['user_instructions'] ?? null,
		);
	}

	public function testPersonalAssignmentInstructionsAreIgnoredWhenDisabledByTheAdmin(): void {
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->setInstructionSettings([
			'assignment_user_instructions' => 'Admin assignment.',
			'chat_personal_instructions_enabled' => '0',
		], [
			'common_personal_instructions' => 'User common.',
			'assignment_personal_instructions' => 'User assignment.',
		]);

		$this->service->scheduleAssignmentMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame("Admin assignment.\n\n" . self::languageInstructions('de'), $this->scheduledTask->getInput()['user_instructions'] ?? null);
	}

	public function testAssignmentInstructionsAreNotSentWhenTheAgentDoesNotSupportThem(): void {
		$this->setAgentOptionalInputs([]);
		$this->setInstructionSettings(['assignment_user_instructions' => 'Admin assignment.'], []);

		$this->service->scheduleAssignmentMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	public function testLanguageInstructionsDoNotOverrideALanguageRequestedByTheUser(): void {
		// the UI language is only a fallback, so it comes after the user's instructions
		// instead of being one of the admin instructions that take precedence over them
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->setInstructionSettings([
			'assignment_user_instructions' => 'Admin assignment.',
			'chat_personal_instructions_enabled' => '1',
		], [
			'assignment_personal_instructions' => 'Always answer in French.',
		]);

		$this->service->scheduleAssignmentMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(
			"Admin assignment.\n\n" . Application::PERSONAL_INSTRUCTIONS_PREAMBLE . "\n\nAlways answer in French.\n\n" . self::languageInstructions('de'),
			$this->scheduledTask->getInput()['user_instructions'] ?? null,
		);
	}

	public function testLanguageInstructionsFallBackToTheLanguageCode(): void {
		// a code that intl does not know, so there is no language name to show
		$this->userLanguage = 'xx';
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->setInstructionSettings(['assignment_user_instructions' => 'Admin assignment.'], []);

		$this->service->scheduleAssignmentMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(
			"Admin assignment.\n\n" . 'If no output language has been requested in the task or in the instructions above, write your output in xx, which is the language the user has set for their user interface.',
			$this->scheduledTask->getInput()['user_instructions'] ?? null,
		);
	}

	public function testConfirmingAnAssignmentRunContinuesItWithTheAssignmentInstructions(): void {
		// a confirmation is answered from the chat endpoint, the run must go on the way it started
		$this->setAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->expects($this->never())->method('getFirstNMessages');
		$this->session->setAssignmentId(7);
		$this->session->setAgencyConversationToken('run-token');
		$this->session->setAgencyPendingActions('[{"name": "upload_file"}]');

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID, 1);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(ContextAgentInteraction::ID, $this->scheduledTask->getTaskTypeId());
		$input = $this->scheduledTask->getInput();
		$this->assertSame(1, $input['confirmation']);
		$this->assertSame('run-token', $input['conversation_token']);
		$this->assertSame(
			[Application::ASSIGNMENT_USER_INSTRUCTIONS, self::languageInstructions('de')],
			explode("\n\n", $input['user_instructions'] ?? ''),
		);
	}

	public function testRejectingTheActionsOfAnAssignmentRunContinuesIt(): void {
		// a plain generate call answering a waiting card with confirmation 0: the run must not start over
		$this->session->setAssignmentId(7);
		$this->session->setAgencyConversationToken('run-token');
		$this->session->setAgencyPendingActions('[{"name": "upload_file"}]');

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID, 0);

		$this->assertNotNull($this->scheduledTask);
		$input = $this->scheduledTask->getInput();
		$this->assertSame(0, $input['confirmation']);
		$this->assertSame('run-token', $input['conversation_token']);
	}

	public function testRetryingAnAssignmentRunStartsWithoutThePreviousRunsConversation(): void {
		// e.g. "Retry response generation" after the start of a run failed: the stored token is the previous run's
		$this->session->setAssignmentId(7);
		$this->session->setAgencyConversationToken('previous-run-token');

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID, 0);

		$this->assertNotNull($this->scheduledTask);
		$input = $this->scheduledTask->getInput();
		$this->assertSame(0, $input['confirmation']);
		$this->assertSame(ChatService::EMPTY_CONVERSATION_TOKEN, $input['conversation_token']);
	}

	public function testConfirmingIsRefusedWithoutPendingActions(): void {
		// e.g. the run was cancelled from another tab in the meantime
		$this->session->setAssignmentId(7);
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('no_pending_actions');
		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID, 1);
	}

	public function testCancellingKeepsTheRunWhenTheUserCannotBeTold(): void {
		$this->session->setAssignmentId(7);
		$this->session->setAgencyPendingActions('[{"name": "upload_file"}]');
		$this->messageMapper->method('insert')->willThrowException(new Exception('insert failed'));
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(InternalException::class);
		$this->service->cancelAssignmentRun(self::USER_ID, self::SESSION_ID);
	}

	public function testCancellingAnAssignmentRunEndsItWithoutAskingTheAgent(): void {
		$this->session->setAssignmentId(7);
		$this->session->setAgencyConversationToken('run-token');
		$this->session->setAgencyPendingActions('[{"name": "upload_file"}]');
		$this->sessionMapper->expects($this->once())->method('update')->willReturnCallback(function (Session $session): Session {
			$this->assertNull($session->getAgencyPendingActions());
			$this->assertNull($session->getAgencyConversationToken());
			return $session;
		});
		$this->messageMapper->expects($this->once())->method('insert')->willReturnArgument(0);
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$message = $this->service->cancelAssignmentRun(self::USER_ID, self::SESSION_ID);

		$this->assertSame(Message::ROLE_ASSISTANT, $message->getRole());
		$this->assertSame('This run was cancelled. The next run starts as scheduled.', $message->getContent());
		$this->assertSame(self::SESSION_ID, $message->getSessionId());
	}

	public function testCancellingIsRefusedForAChatSession(): void {
		$this->session->setAgencyPendingActions('[{"name": "upload_file"}]');
		$this->sessionMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('not_an_assignment');
		$this->service->cancelAssignmentRun(self::USER_ID, self::SESSION_ID);
	}

	public function testCancellingIsRefusedWithoutPendingActions(): void {
		$this->session->setAssignmentId(7);
		$this->sessionMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('no_pending_actions');
		$this->service->cancelAssignmentRun(self::USER_ID, self::SESSION_ID);
	}

	public function testCancellingIsRefusedWhileTheRunGoesOn(): void {
		// the confirmation was already answered and the agent is working on it
		$this->session->setAssignmentId(7);
		$this->session->setAgencyPendingActions('[{"name": "upload_file"}]');
		$runningTask = new Task(ContextAgentInteraction::ID, [], Application::APP_ID . ':chatty-llm', self::USER_ID, 'chatty-llm:' . self::SESSION_ID);
		$runningTask->setStatus(Task::STATUS_RUNNING);
		$this->runningTasks = [$runningTask];
		$this->sessionMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('session_already_thinking');
		$this->service->cancelAssignmentRun(self::USER_ID, self::SESSION_ID);
	}
}
