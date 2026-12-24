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
use OCA\Assistant\Db\TeamAgent;
use OCA\Assistant\Db\TeamAgentMapper;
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
use OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction;
use PHPUnit\Framework\Attributes\DataProvider;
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
	private IManager&MockObject $taskProcessingManager;
	private SessionSummaryService&MockObject $sessionSummaryService;
	private IUserManager&MockObject $userManager;
	private IAppConfig&MockObject $appConfig;
	private IConfig&MockObject $config;
	private IL10N&MockObject $l10n;
	private IDBConnection&MockObject $db;
	private LoggerInterface&MockObject $logger;
	private ITimeFactory&MockObject $timeFactory;
	private TeamAgentMapper&MockObject $teamAgentMapper;
	private ?Task $scheduledTask = null;
	/** @var list<Task> the session's tasks that are still scheduled or running */
	private array $runningTasks = [];
	/** @var list<int> */
	private array $cancelledTaskIds = [];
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

		$this->sessionSummaryService = $this->createMock(SessionSummaryService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => ($parameters !== [] ? vsprintf(str_replace('%n', "\n", $text), $parameters) : $text));

		$this->l10n = $l10n;
		$this->userManager = $this->createMock(IUserManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->config = $this->createMock(IConfig::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->teamAgentMapper = $this->createMock(TeamAgentMapper::class);
		$this->teamAgentMapper->method('getByUserId')->willThrowException(new DoesNotExistException('team agent not found'));

		$this->timeFactory->method('now')->willReturn(new \DateTimeImmutable('@1700000000'));

		$this->rebuildService();
	}

	/**
	 * The service must be rebuilt when the mocked SessionMapper changes:
	 * re-stubbing an already configured mock method would not override
	 * the previously configured return value.
	 */
	private function rebuildService(): void {
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('getUserLanguage')->willReturnCallback(fn (): string => $this->userLanguage);

		$this->service = new ChatService(
			$this->userManager,
			$this->appConfig,
			$this->config,
			$this->l10n,
			$this->sessionMapper,
			$this->messageMapper,
			$this->createMock(AssignmentMapper::class),
			$this->db,
			$this->sessionSummaryService,
			$this->taskProcessingManager,
			$this->logger,
			$this->timeFactory,
			$l10nFactory,
			$this->createMock(IRootFolder::class),
			$this->createMock(IFilenameValidator::class),
			$this->createMock(IDateTimeFormatter::class),
			$this->createMock(IDateTimeZone::class),
			$this->teamAgentMapper,
		);
	}

	private function setTeamAgent(?TeamAgent $teamAgent): void {
		$this->teamAgentMapper = $this->createMock(TeamAgentMapper::class);
		if ($teamAgent === null) {
			$this->teamAgentMapper->method('getByUserId')->willThrowException(new DoesNotExistException('team agent not found'));
		} else {
			$this->teamAgentMapper->method('getByUserId')->willReturn($teamAgent);
		}
		$this->rebuildService();
	}

	private function setUserSession(Session $session): void {
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->sessionMapper->method('exists')->willReturn(true);
		$this->sessionMapper->method('getUserSession')->willReturn($session);
		$this->rebuildService();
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

	private function setTeamAgentOptionalInputs(array $optionalInputShape): void {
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

	public function testUserInstructionsArePassedToTheTeamAgent(): void {
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')
			->with(self::SESSION_ID, 1, Message::ROLE_SYSTEM)
			->willReturn($this->systemMessage(self::USER_INSTRUCTIONS));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(ContextAgentInteraction::ID, $this->scheduledTask->getTaskTypeId());
		$this->assertSame(self::USER_INSTRUCTIONS, $this->scheduledTask->getInput()['user_instructions'] ?? null);
	}

	public function testUserInstructionsAreNotSentWhenTheTeamAgentDoesNotSupportThem(): void {
		// e.g. an older Context Agent version that does not declare the optional input
		$this->setTeamAgentOptionalInputs([]);
		$this->messageMapper->expects($this->never())->method('getFirstNMessages');

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	public function testUserInstructionsAreNotSentWhenTheSessionHasNoSystemMessage(): void {
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')->willThrowException(new DoesNotExistException('no system message'));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	public function testTheTeamAgentRunsWithoutUserInstructionsWhenTheyCannotBeRead(): void {
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')->willThrowException(new Exception('database error'));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	/**
	 * TeamAgent sessions are scheduled with the team agent's current personality: a
	 * personality change also applies to the sessions that were created with
	 * the previous one, instead of only to the new conversations.
	 */
	public function testTeamAgentSessionsAreScheduledWithTheCurrentPersonality(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$teamAgent = new TeamAgent();
		$teamAgent->setUserId('team_agent_id');
		$teamAgent->setPersonality('Always answer like a {user}.');
		$this->setTeamAgent($teamAgent);
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		// the current personality replaces the instructions stored in the session
		$this->messageMapper->expects($this->never())->method('getFirstNMessages');

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$userInstructions = $this->scheduledTask->getInput()['user_instructions'] ?? '';
		// {user} addresses the human requester
		$this->assertStringContainsString('Always answer like a ' . self::USER_ID . '.', $userInstructions);
		// the identity line is still prepended
		$this->assertStringContainsString('You, the assistant', $userInstructions);
		// a mid-conversation personality change must win over the style of the earlier messages
		$this->assertStringContainsString('take precedence', $userInstructions);
	}

	/**
	 * When the admin clears the personality of a team agent, the sessions created
	 * with the previous personality must not keep running with it: they get
	 * the default chat instructions like the sessions created after the same
	 * edit, instead of the stored system message with the old personality.
	 */
	public function testTeamAgentSessionsGetTheDefaultInstructionsWhenThePersonalityIsCleared(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$teamAgent = new TeamAgent();
		$teamAgent->setUserId('team_agent_id');
		$teamAgent->setPersonality('  ');
		$this->setTeamAgent($teamAgent);
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		// the stored system message must not be used, it still has the old personality
		$this->messageMapper->method('getFirstNMessages')
			->with(self::SESSION_ID, 1, Message::ROLE_SYSTEM)
			->willReturn($this->systemMessage('The previous personality.'));

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$userInstructions = $this->scheduledTask->getInput()['user_instructions'] ?? '';
		$this->assertStringContainsString('You, the assistant', $userInstructions);
		$this->assertStringNotContainsString('The previous personality.', $userInstructions);
	}

	public function testTeamAgentSessionsFallBackToTheStoredInstructionsWhenTheTeamAgentIsGone(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgent(null);
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')
			->with(self::SESSION_ID, 1, Message::ROLE_SYSTEM)
			->willReturn($this->systemMessage(self::USER_INSTRUCTIONS));

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$userInstructions = $this->scheduledTask->getInput()['user_instructions'] ?? null;
		$this->assertNotNull($userInstructions);
		$this->assertStringContainsString(self::USER_INSTRUCTIONS, $userInstructions);
	}

	public function testRegularSessionsDoNotReadTheTeamAgentPersonality(): void {
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->teamAgentMapper->expects($this->never())->method('getByUserId');
		$this->messageMapper->method('getFirstNMessages')
			->with(self::SESSION_ID, 1, Message::ROLE_SYSTEM)
			->willReturn($this->systemMessage(self::USER_INSTRUCTIONS));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(self::USER_INSTRUCTIONS, $this->scheduledTask->getInput()['user_instructions'] ?? null);
	}

	public function testChatUserInstructionsAreNotSentForAssignmentRuns(): void {
		// assignments run unattended, instructions like "ask for clarification" do not apply
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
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

	public function testAssignmentInstructionsArePassedToTheTeamAgent(): void {
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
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
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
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

	public function testAssignmentInstructionsAreNotSentWhenTheTeamAgentDoesNotSupportThem(): void {
		$this->setTeamAgentOptionalInputs([]);
		$this->setInstructionSettings(['assignment_user_instructions' => 'Admin assignment.'], []);

		$this->service->scheduleAssignmentMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertArrayNotHasKey('user_instructions', $this->scheduledTask->getInput());
	}

	/**
	 * An assignment run ordered through a team agent in Talk is still performed
	 * by the team agent: the task carries the identity line so the model knows
	 * who it is and who ordered the task, and the memories come from the
	 * human requester, but the session's own user instructions are not sent,
	 * they are meant for interactive chats.
	 */
	public function testAssignmentRunsCarryTheTeamAgentIdentityAndTheRequesterMemories(): void {
		$teamAgentUserId = 'team_agent_id';
		$session = new Session();
		$session->setUserId($teamAgentUserId);
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape', 'memories' => 'shape']);
		// the session's own instructions are not read for unattended runs
		$this->messageMapper->expects($this->never())->method('getFirstNMessages');
		$this->sessionSummaryService->expects($this->once())
			->method('getMemories')
			->with(self::USER_ID)
			->willReturn(['remember me']);

		$this->service->scheduleAssignmentMessageGeneration($teamAgentUserId, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$input = $this->scheduledTask->getInput();
		$this->assertSame(ContextAgentInteraction::ID, $this->scheduledTask->getTaskTypeId());
		$this->assertStringContainsString('You, the assistant', $input['user_instructions'] ?? '');
		$this->assertSame(['remember me'], $input['memories'] ?? null);
	}

	public function testTaskIsScheduledAsTheSessionOwner(): void {
		$this->setTeamAgentOptionalInputs([]);

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(self::USER_ID, $this->scheduledTask->getUserId());
	}

	public function testTeamAgentSessionsScheduleAsTheTeamAgentOwnerWithTheRequesterMemories(): void {
		$teamAgentUserId = 'team_agent_id';
		$session = new Session();
		$session->setUserId($teamAgentUserId);
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgentOptionalInputs(['memories' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')->willThrowException(new DoesNotExistException('no system message'));
		$this->sessionSummaryService->expects($this->once())
			->method('getMemories')
			->with(self::USER_ID)
			->willReturn([]);

		$this->service->scheduleMessageGeneration($teamAgentUserId, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame($teamAgentUserId, $this->scheduledTask->getUserId());
		$this->assertArrayHasKey('memories', $this->scheduledTask->getInput());
	}

	/**
	 * The generation tasks of team agent sessions must describe the human requester
	 * and the team agent: without it, the model would not know either identity.
	 *
	 * The agency tools run under the team agent user account: the line must tell
	 * the model that "my" refers to the requester, and that the tool results
	 * are the team agent's data, not the requester's.
	 */
	public function testTeamAgentSessionsGetTheIdentityLine(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')
			->with(self::SESSION_ID, 1, Message::ROLE_SYSTEM)
			->willReturn($this->systemMessage(self::USER_INSTRUCTIONS));

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID, 0, 'My Group Room');

		$this->assertNotNull($this->scheduledTask);
		$userInstructions = $this->scheduledTask->getInput()['user_instructions'] ?? null;
		$this->assertNotNull($userInstructions);
		// the team agent identity and the requester identity are both in the line
		$this->assertStringContainsString('team_agent_id', $userInstructions);
		$this->assertStringContainsString(self::USER_ID, $userInstructions);
		$this->assertStringContainsString('My Group Room', $userInstructions);
		// the tools run as the team agent: "my" means the requester, the tool
		// results are the team agent's data and must not be passed off as theirs
		$this->assertStringContainsString('my", "mine" or "me", they mean themselves', $userInstructions);
		$this->assertStringContainsString('Your tools run under your own account', $userInstructions);
		$this->assertStringContainsString('not the data of the user you are assisting', $userInstructions);
		// the session instructions must still be part of the team agent context
		$this->assertStringContainsString(self::USER_INSTRUCTIONS, $userInstructions);
	}

	/**
	 * When the stored system message of a team agent session cannot be read, the
	 * session's own instructions are dropped but the identity line must still
	 * be sent: the model must keep knowing which team agent it is and which human
	 * user it is talking with.
	 */
	public function testTeamAgentSessionKeepsTheIdentityLineWhenTheStoredPromptCannotBeRead(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')
			->willThrowException(new \OCP\DB\Exception('database down'));

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$userInstructions = $this->scheduledTask->getInput()['user_instructions'] ?? null;
		$this->assertNotNull($userInstructions);
		$this->assertStringContainsString('team_agent_id', $userInstructions);
		$this->assertStringContainsString(self::USER_ID, $userInstructions);
		$this->assertStringNotContainsString(self::USER_INSTRUCTIONS, $userInstructions);
	}

	public function testHumanSessionsGetNoIdentityLine(): void {
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
		$this->messageMapper->method('getFirstNMessages')
			->with(self::SESSION_ID, 1, Message::ROLE_SYSTEM)
			->willReturn($this->systemMessage(self::USER_INSTRUCTIONS));

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(self::USER_INSTRUCTIONS, $this->scheduledTask->getInput()['user_instructions'] ?? null);
	}

	/**
	 * A fresh team agent session starts its first agency turn with the empty
	 * conversation token like any other fresh session: the conversation token
	 * column only ever holds tokens signed by the Context Agent, anything
	 * else fails its signature verification. The session of a voice
	 * interaction that creates a scheduled task is only attributable once a
	 * token was stored, i.e. from the second turn on.
	 */
	public function testFreshTeamAgentSessionsStartWithTheEmptyConversationToken(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgentOptionalInputs([]);
		$this->sessionMapper->expects($this->never())->method('update');

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(ChatService::EMPTY_CONVERSATION_TOKEN, $this->scheduledTask->getInput()['conversation_token'] ?? null);
	}

	private function humanMessage(string $content, int $timestamp): Message {
		$message = new Message();
		$message->setSessionId(self::SESSION_ID);
		$message->setRole(Message::ROLE_HUMAN);
		$message->setContent($content);
		$message->setTimestamp($timestamp);
		$message->setAttachments('[]');
		return $message;
	}

	private function assistantMessage(string $content, int $timestamp): Message {
		$message = new Message();
		$message->setSessionId(self::SESSION_ID);
		$message->setRole(Message::ROLE_ASSISTANT);
		$message->setContent($content);
		$message->setTimestamp($timestamp);
		$message->setAttachments('[]');
		return $message;
	}

	private function pendingGenerationTask(int $id, ?string $customId = null): Task {
		$task = new Task(ContextAgentInteraction::ID, [], 'assistant:chatty-llm', self::USER_ID, $customId ?? 'chatty-llm:' . self::SESSION_ID);
		$task->setId($id);
		$task->setStatus(Task::STATUS_SCHEDULED);
		return $task;
	}

	/**
	 * A fresh IManager mock tracking the cancelled task ids and the pending
	 * tasks: cancelTask marks the task cancelled and removes it from the ones
	 * returned by getUserTasksByApp, getTask still returns it (as cancelled),
	 * like the task processing manager does.
	 */
	private function setPendingGenerationTasks(array $tasks): void {
		$pending = $tasks;
		$allTasks = [];
		foreach ($tasks as $task) {
			$allTasks[$task->getId()] = $task;
		}
		$taskProcessingManager = $this->createMock(IManager::class);
		$taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn([ContextAgentInteraction::ID]);
		$taskProcessingManager->method('getAvailableTaskTypes')->willReturn([
			ContextAgentInteraction::ID => ['optionalInputShape' => []],
		]);
		$taskProcessingManager->method('getUserTasksByApp')->willReturnCallback(static function (?string $userId, string $appId, ?string $customId) use (&$pending): array {
			return array_values(array_filter($pending, static fn (Task $task) => $task->getCustomId() === $customId));
		});
		$taskProcessingManager->method('cancelTask')->willReturnCallback(function (int $taskId) use (&$pending, &$allTasks): void {
			$this->cancelledTaskIds[] = $taskId;
			$allTasks[$taskId]?->setStatus(Task::STATUS_CANCELLED);
			$pending = array_values(array_filter($pending, static fn (Task $task) => $task->getId() !== $taskId));
		});
		$taskProcessingManager->method('getTask')->willReturnCallback(static function (int $taskId) use (&$allTasks): Task {
			return $allTasks[$taskId];
		});
		$taskProcessingManager->method('scheduleTask')->willReturnCallback(function (Task $task): void {
			$this->scheduledTask = $task;
		});
		$this->taskProcessingManager = $taskProcessingManager;
		$this->rebuildService();
	}

	/**
	 * A message generation task must not be scheduled while another one is
	 * scheduled or running for the session, unless cancellation is requested.
	 */
	public function testSchedulingFailsWhileTheSessionIsThinking(): void {
		$this->setPendingGenerationTasks([$this->pendingGenerationTask(7)]);

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('session_already_thinking');
		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);
	}

	/**
	 * In the Talk integration a new human message supersedes the one being
	 * answered: the pending generation is cancelled and a new one is scheduled
	 * for the latest message.
	 */
	public function testSchedulingCancelsThePendingGenerationWhenRequested(): void {
		$this->setPendingGenerationTasks([$this->pendingGenerationTask(7)]);

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID, 0, null, cancelRunningTask: true);

		$this->assertSame([7], $this->cancelledTaskIds);
		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(ContextAgentInteraction::ID, $this->scheduledTask->getTaskTypeId());
	}

	public function testNoGenerationIsCancelledWhenTheSessionIsNotThinking(): void {
		$this->setPendingGenerationTasks([]);

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID, 0, null, cancelRunningTask: true);

		$this->assertSame([], $this->cancelledTaskIds);
		$this->assertNotNull($this->scheduledTask);
	}

	/**
	 * The Talk stop feature needs to know whether a generation was actually
	 * cancelled to decide between the ⏹️ (ignored) and 🛑 (stopped) outcomes.
	 */
	public function testCancelPendingGenerationTasksReturnsTheCancelledCount(): void {
		$this->setPendingGenerationTasks([$this->pendingGenerationTask(7), $this->pendingGenerationTask(8)]);

		$this->assertSame(2, $this->service->cancelPendingGenerationTasks(self::USER_ID, self::SESSION_ID));
		$this->assertSame([7, 8], $this->cancelledTaskIds);
	}

	/**
	 * Audio generation tasks are scheduled with the id of the human message
	 * they answer appended to the session custom id: they are cancelled too,
	 * otherwise the stop reaction of a voice interaction would cancel nothing
	 * and a superseding message would not stop the audio generation.
	 */
	public function testCancelPendingGenerationTasksCancelsPendingAudioTasks(): void {
		$humanMessage = $this->humanMessage('a voice message', 100);
		$humanMessage->setId(55);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($humanMessage);
		$this->messageMapper->method('getMessages')->willReturn([$humanMessage]);
		$this->rebuildService();
		$this->setPendingGenerationTasks([$this->pendingGenerationTask(9, 'chatty-llm:' . self::SESSION_ID . ':55')]);

		$this->assertSame(1, $this->service->cancelPendingGenerationTasks(self::USER_ID, self::SESSION_ID));
		$this->assertSame([9], $this->cancelledTaskIds);
	}

	/**
	 * A pending audio generation task also blocks the scheduling of a
	 * following message generation: two generations must not post answers
	 * in the same session.
	 */
	public function testSchedulingFailsWhileAnAudioTaskIsPending(): void {
		$humanMessage = $this->humanMessage('a voice message', 100);
		$humanMessage->setId(55);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($humanMessage);
		$this->messageMapper->method('getMessages')->willReturn([$humanMessage]);
		$this->rebuildService();
		$this->setPendingGenerationTasks([$this->pendingGenerationTask(9, 'chatty-llm:' . self::SESSION_ID . ':55')]);

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('session_already_thinking');
		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);
	}

	/**
	 * Human messages that are pending without an answer in between belong to
	 * the same agency turn: the team agent gets all of them as its input.
	 */
	public function testPendingHumanMessagesAreMergedIntoTheAgencyInput(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgentOptionalInputs([]);
		$first = $this->humanMessage('What is your name?', 100);
		$second = $this->humanMessage('And how old are you?', 200);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($second);
		$this->messageMapper->method('getMessages')->willReturn([$first, $second]);
		$this->rebuildService();

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame("What is your name?\n\nAnd how old are you?", $this->scheduledTask->getInput()['input'] ?? null);
	}

	public function testOnlyTrailingHumanMessagesAreMergedIntoTheAgencyInput(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);
		$this->setTeamAgentOptionalInputs([]);
		$first = $this->humanMessage('What is your name?', 100);
		$answer = $this->assistantMessage('I am the assistant.', 150);
		$second = $this->humanMessage('And how old are you?', 200);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($second);
		$this->messageMapper->method('getMessages')->willReturn([$first, $answer, $second]);
		$this->rebuildService();

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame('And how old are you?', $this->scheduledTask->getInput()['input'] ?? null);
	}

	/**
	 * Regular Assistant sessions are not conversational: a human message that
	 * was left unanswered by a failed generation must not be joined with the
	 * next one.
	 */
	public function testRegularSessionsDoNotMergePendingHumanMessages(): void {
		$this->setTeamAgentOptionalInputs([]);
		$first = $this->humanMessage('What is your name?', 100);
		$second = $this->humanMessage('And how old are you?', 200);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($second);
		$this->messageMapper->method('getMessages')->willReturn([$first, $second]);
		$this->rebuildService();

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame('And how old are you?', $this->scheduledTask->getInput()['input'] ?? null);
	}

	public function testTheAgencyInputIsTheLastHumanMessageWithoutPendingOnes(): void {
		$this->setTeamAgentOptionalInputs([]);
		$this->messageMapper->method('getMessages')->willReturn([$this->humanMessage('What is your name?', 100)]);

		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame('What is your name?', $this->scheduledTask->getInput()['input'] ?? null);
	}

	/**
	 * The attachments of the messages merged into the agency turn are kept:
	 * a file sent while a generation ran and superseded it is still passed
	 * to the team agent with the merged turn input, not only the latest
	 * message's attachments.
	 */
	public function testPendingMessageAttachmentsAreKeptInTheAgencyTurn(): void {
		$session = new Session();
		$session->setUserId('team_agent_id');
		$session->setId(self::SESSION_ID);
		$session->setRequesterUserId(self::USER_ID);
		$this->setUserSession($session);

		// only the multimodal Context Agent is available
		$taskProcessingManager = $this->createMock(IManager::class);
		$taskProcessingManager->method('getAvailableTaskTypeIds')->willReturn([ContextAgentInteraction::ID, MultimodalContextAgentInteraction::ID]);
		$taskProcessingManager->method('getUserTasksByApp')->willReturn([]);
		$taskProcessingManager->method('scheduleTask')->willReturnCallback(function (Task $task): void {
			$this->scheduledTask = $task;
		});
		$this->taskProcessingManager = $taskProcessingManager;

		$first = $this->humanMessage('Here is a file.', 100);
		$first->setAttachments(json_encode([['type' => 'file', 'file_id' => 11]]));
		$second = $this->humanMessage('And this one.', 200);
		$second->setAttachments(json_encode([['type' => 'file', 'file_id' => 22]]));
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$this->messageMapper->method('getLastHumanMessage')->willReturn($second);
		$this->messageMapper->method('getMessages')->willReturn([$first, $second]);
		$this->rebuildService();

		$this->service->scheduleMessageGeneration('team_agent_id', self::SESSION_ID);

		$this->assertNotNull($this->scheduledTask);
		$this->assertSame(MultimodalContextAgentInteraction::ID, $this->scheduledTask->getTaskTypeId());
		$this->assertSame([11, 22], $this->scheduledTask->getInput()['input_attachments'] ?? null);
		$this->assertSame("Here is a file.\n\nAnd this one.", $this->scheduledTask->getInput()['input'] ?? null);
	}

	public function testLanguageInstructionsDoNotOverrideALanguageRequestedByTheUser(): void {
		// the UI language is only a fallback, so it comes after the user's instructions
		// instead of being one of the admin instructions that take precedence over them
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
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
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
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
		$this->setTeamAgentOptionalInputs(['user_instructions' => 'shape']);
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

	public static function agencyAnswerProvider(): array {
		return ['confirm' => [1], 'reject' => [0]];
	}

	#[DataProvider('agencyAnswerProvider')]
	public function testAnsweringAnEarlierRequestIsRefused(int $answer): void {
		$this->session->setAgencyPendingActions('[{"name": "upload_file"}]');
		$earlierRequestId = $this->session->getAgencyRequestId();
		$this->session->setAgencyPendingActions('[{"name": "delete_file"}]');
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('outdated_request');
		$this->service->scheduleMessageGeneration(self::USER_ID, self::SESSION_ID, $answer, agencyRequestId: $earlierRequestId);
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

	public function testCancellingAnAssignmentRunEndsItWithoutAskingTheTeamAgent(): void {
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
		// the confirmation was already answered and the team agent is working on it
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
