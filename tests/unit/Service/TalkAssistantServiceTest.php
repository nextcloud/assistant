<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\TalkAssistantService;
use OCA\Assistant\Service\TalkBotService;
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TalkAssistantServiceTest extends TestCase {

	private ICommentsManager&MockObject $commentsManager;
	private TalkBotService&MockObject $talkBotService;
	private IManager&MockObject $taskProcessingManager;
	private IAppManager&MockObject $appManager;
	private TalkAssistantService $service;
	private bool $botEnabled = true;

	protected function setUp(): void {
		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->talkBotService = $this->createMock(TalkBotService::class);
		$this->talkBotService->method('isEnabled')->willReturnCallback(fn (): bool => $this->botEnabled);
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$alice->method('getDisplayName')->willReturn('Alice Martin');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnMap([['alice', $alice]]);
		$userManager->method('getDisplayName')->willReturnMap([
			['alice', 'Alice Martin'],
			['bob', 'Bob Jensen'],
		]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l10n);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example/apps/assistant/');

		$this->service = new TalkAssistantService(
			$this->talkBotService,
			$this->createMock(ChatService::class),
			$this->taskProcessingManager,
			$this->commentsManager,
			$userManager,
			$this->appManager,
			$l10nFactory,
			$urlGenerator,
			$this->createMock(LoggerInterface::class),
		);
	}

	public static function messageProvider(): array {
		return [
			'mention at the start' => ['@assistant summarize what we decided today', 'summarize what we decided today'],
			'mention in the middle' => ['Can you @Assistant draft a reply to Bob?', 'Can you draft a reply to Bob?'],
			'punctuation after the mention' => ['@assistant, translate this', 'translate this'],
			'mention only' => ['@assistant', ''],
			'no mention' => ['What did we decide?', null],
			'email address' => ['Write to support@assistant.example', null],
			'longer name' => ['@assistant-bot hello', null],
			'mention in inline code' => ['Type `@assistant` to ask', null],
			'mention in a code block' => ["```\n@assistant\n```", null],
		];
	}

	/**
	 * @dataProvider messageProvider
	 */
	public function testExtractRequest(string $message, ?string $expected): void {
		$this->assertSame($expected, TalkAssistantService::extractRequest($message));
	}

	public function testRenderMessageReplacesPlaceholders(): void {
		$content = json_encode([
			'message' => '{mention-user1} please check {file}',
			'parameters' => [
				'mention-user1' => ['type' => 'user', 'id' => 'bob', 'name' => 'Bob Jensen'],
				'file' => ['type' => 'file', 'id' => '42', 'name' => 'plan.md'],
			],
		]);
		$this->assertSame('@Bob Jensen please check plan.md', TalkAssistantService::renderMessage($content));
		$this->assertSame('', TalkAssistantService::renderMessage('not json'));
	}

	public function testGetConversationContext(): void {
		$trigger = $this->createMock(IComment::class);
		$trigger->method('getObjectType')->willReturn('chat');
		$trigger->method('getObjectId')->willReturn('7');
		$this->commentsManager->method('get')->with('100')->willReturn($trigger);
		// newest first, like the comments manager returns them
		$this->commentsManager->expects($this->once())
			->method('getCommentsWithVerbForObjectSinceComment')
			->with('chat', '7', ['comment'], 100, 'desc', 30)
			->willReturn([
				$this->comment('bots', TalkBotService::getBotActorId(), 'Here is a summary.'),
				$this->comment('users', 'bob', 'Expired', new \DateTime('-1 minute')),
				$this->comment('guests', 'abc', 'Hello from a guest'),
				$this->comment('users', 'bob', "Two lines\nsecond line"),
				$this->comment('users', 'alice', 'Thanks @bob and @"bob"', null, [['type' => 'user', 'id' => 'bob']]),
			]);

		$this->assertSame([
			'Alice Martin: Thanks @Bob Jensen and @Bob Jensen',
			"Bob Jensen: Two lines\n  second line",
			'Guest: Hello from a guest',
			'Nextcloud Assistant: Here is a summary.',
		], $this->service->getConversationContext(100));
	}

	public function testGetConversationContextIgnoresOtherObjects(): void {
		$comment = $this->createMock(IComment::class);
		$comment->method('getObjectType')->willReturn('files');
		$this->commentsManager->method('get')->willReturn($comment);
		$this->commentsManager->expects($this->never())->method('getCommentsWithVerbForObjectSinceComment');

		$this->assertSame([], $this->service->getConversationContext(100));
	}

	public function testHandleMessageSchedulesATaskAsTheAuthor(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->mockConversation([$this->comment('users', 'bob', 'Launch is on Tuesday')]);
		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->with($this->callback(function (Task $task): bool {
				$this->assertSame('alice', $task->getUserId());
				$this->assertSame(TalkAssistantService::TASK_APP_ID, $task->getAppId());
				$this->assertSame('talk-bot:abc123:100', $task->getCustomId());
				$this->assertSame("Recent messages:\nBob Jensen: Launch is on Tuesday\n\nRequest from Alice Martin: summarize this", $task->getInput()['input']);
				$this->assertStringContainsString('"Product launch"', $task->getInput()['system_prompt']);
				return true;
			}));

		$this->assertSame(
			['reaction' => TalkAssistantService::WORKING_REACTION],
			$this->service->handleMessage($this->message('users/alice', '@assistant summarize this')),
		);
	}

	public function testHandleMessageAddsTheQuotedMessage(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->mockConversation([]);
		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->with($this->callback(function (Task $task): bool {
				$this->assertSame("Request from Alice Martin: translate this\n\n(This is a reply to the message of Bob Jensen: Bonjour)", $task->getInput()['input']);
				return true;
			}));

		$message = $this->message('users/alice', '@assistant translate this');
		$message['object']['inReplyTo'] = [
			'type' => 'Note',
			'actor' => ['type' => 'Person', 'id' => 'users/bob', 'name' => 'Bob Jensen'],
			'object' => ['type' => 'Note', 'id' => '99', 'name' => 'message', 'content' => '{"message":"Bonjour","parameters":[]}', 'mediaType' => 'text/markdown'],
		];
		$this->service->handleMessage($message);
	}

	public function testHandleMessageAnswersWithoutSchedulingATask(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->taskProcessingManager->method('getTasks')->willReturnCallback(
			static fn (?string $userId, ?string $type, ?string $appId, ?string $customId, ?int $status): array => $status === Task::STATUS_RUNNING
				? [new Task('core:text2text:chat', [], TalkAssistantService::TASK_APP_ID, 'alice', 'talk-bot:abc123:90')]
				: [],
		);
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->assertSame(
			['answer' => 'Sorry, I can only help people who have an account on this server and can use the Assistant.'],
			$this->service->handleMessage($this->message('guests/abc', '@assistant summarize this')),
		);
		$this->assertSame(
			['answer' => 'Hi! Mention me with a request, for example: @assistant summarize what we decided today'],
			$this->service->handleMessage($this->message('users/alice', '@assistant')),
		);
		$this->assertSame(
			['answer' => 'I am still working on your previous request in this conversation. Please wait for my answer.'],
			$this->service->handleMessage($this->message('users/alice', '@assistant summarize this')),
		);
		$this->assertSame([], $this->service->handleMessage($this->message('users/alice', 'summarize this')));
		$this->botEnabled = false;
		$this->assertSame([], $this->service->handleMessage($this->message('users/alice', '@assistant summarize this')));
	}

	public function testHandleTaskFinishedPostsTheAnswerAsReply(): void {
		$task = $this->task(Task::STATUS_SUCCESSFUL, ['output' => '  **Launch** on Tuesday ', 'actions' => '']);
		$this->talkBotService->expects($this->once())->method('sendMessage')->with('abc123', '**Launch** on Tuesday', 42);
		$this->talkBotService->expects($this->once())->method('removeReaction')->with('abc123', 42, TalkAssistantService::WORKING_REACTION);

		$this->service->handleTaskFinished($task);
	}

	public function testHandleTaskFinishedPostsAnErrorForFailedTasks(): void {
		$this->talkBotService->expects($this->once())->method('sendMessage')
			->with('abc123', 'Sorry, I could not answer this request. Please try again later.', 42);

		$this->service->handleTaskFinished($this->task(Task::STATUS_FAILED, null));
	}

	public function testHandleTaskFinishedRefusesActionsThatNeedConfirmation(): void {
		$task = $this->task(Task::STATUS_SUCCESSFUL, ['output' => 'I prepared the email.', 'actions' => '[{"name":"send_email"}]']);
		$this->talkBotService->expects($this->once())->method('sendMessage')->with(
			'abc123',
			"I prepared the email.\n\nThis needs your confirmation, which is not possible in Talk. Please ask me again in the [Assistant](https://cloud.example/apps/assistant/).",
			42,
		);

		$this->service->handleTaskFinished($task);
	}

	public function testHandleTaskFinishedIgnoresOtherTasks(): void {
		$this->talkBotService->expects($this->never())->method('sendMessage');

		$this->service->handleTaskFinished(new Task('core:text2text:chat', [], 'assistant:chatty-llm', 'alice', 'chatty-llm:1'));
	}

	/**
	 * @param list<IComment> $comments The recent messages, newest first
	 */
	private function mockConversation(array $comments): void {
		$trigger = $this->createMock(IComment::class);
		$trigger->method('getObjectType')->willReturn('chat');
		$trigger->method('getObjectId')->willReturn('7');
		$this->commentsManager->method('get')->willReturn($trigger);
		$this->commentsManager->method('getCommentsWithVerbForObjectSinceComment')->willReturn($comments);
	}

	private function message(string $actorId, string $text): array {
		return [
			'type' => 'Create',
			'actor' => ['type' => 'Person', 'id' => $actorId, 'name' => 'Someone'],
			'object' => ['type' => 'Note', 'id' => '100', 'name' => 'message', 'content' => json_encode(['message' => $text, 'parameters' => []]), 'mediaType' => 'text/markdown'],
			'target' => ['type' => 'Collection', 'id' => 'abc123', 'name' => 'Product launch'],
		];
	}

	private function task(int $status, ?array $output): Task {
		$task = new Task('core:contextagent:interaction', [], TalkAssistantService::TASK_APP_ID, 'alice', TalkAssistantService::getCustomId('abc123', 42));
		$task->setStatus($status);
		$task->setOutput($output);
		return $task;
	}

	private function comment(string $actorType, string $actorId, string $message, ?\DateTime $expireDate = null, array $mentions = []): IComment {
		$comment = $this->createMock(IComment::class);
		$comment->method('getActorType')->willReturn($actorType);
		$comment->method('getActorId')->willReturn($actorId);
		$comment->method('getMessage')->willReturn($message);
		$comment->method('getExpireDate')->willReturn($expireDate);
		$comment->method('getMentions')->willReturn($mentions);
		return $comment;
	}
}
