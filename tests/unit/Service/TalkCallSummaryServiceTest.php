<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\TalkBotService;
use OCA\Assistant\Service\TalkCallSummaryService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TalkCallSummaryServiceTest extends TestCase {

	private const OUTCOME = [
		'summary' => ['The new build ships on Thursday.', 'The blog post is ready.'],
		'decisions' => ['The launch stays on Tuesday.'],
		'action_items' => [
			['who' => 'Bob', 'what' => 'Update the release notes', 'when' => 'Friday'],
			['who' => '', 'what' => 'Book a room', 'when' => ''],
		],
	];

	private TalkBotService&MockObject $talkBotService;
	private IManager&MockObject $taskProcessingManager;
	private IL10N $l10n;
	private TalkCallSummaryService $service;
	private bool $enabled = true;
	private bool $inConversation = true;
	private string $talkSummary = 'yes';

	protected function setUp(): void {
		$this->talkBotService = $this->createMock(TalkBotService::class);
		$this->talkBotService->method('isEnabled')->willReturn(true);
		$this->talkBotService->method('isInConversation')->willReturnCallback(fn (string $token): bool => $token === 'abc123' && $this->inConversation);
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key): string => match ($key) {
			TalkCallSummaryService::CONFIG_ENABLED => $this->enabled ? '1' : '0',
			'call_recording_summary' => $this->talkSummary,
		});
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnMap([['alice', $alice]]);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->l10n = $l10n;
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l10n);

		$this->service = new TalkCallSummaryService(
			$this->talkBotService,
			$this->taskProcessingManager,
			$appConfig,
			$userManager,
			$appManager,
			$l10nFactory,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testParseOutcomeFromACodeBlock(): void {
		$output = "Here is the result:\n```json\n" . json_encode(self::OUTCOME) . "\n```";
		$this->assertSame(self::OUTCOME, TalkCallSummaryService::parseOutcome($output));
	}

	public function testParseOutcomeCleansTheItems(): void {
		$outcome = TalkCallSummaryService::parseOutcome(json_encode([
			'summary' => ["First\n\n- point", '', 42, 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth', 'Seventh'],
			'action_items' => [['who' => null, 'what' => ' Send the slides ', 'when' => null], ['who' => 'Bob'], 'not an item'],
		]));
		$this->assertSame([
			'summary' => ['First - point', 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth'],
			'decisions' => [],
			'action_items' => [['who' => '', 'what' => 'Send the slides', 'when' => '']],
		], $outcome);
	}

	public static function invalidOutputProvider(): array {
		return [
			'no JSON' => ['Sorry, I cannot help with that.'],
			'broken JSON' => ['{"summary": ["The build ships"'],
			'nothing usable' => ['{"summary": [], "decisions": "none", "action_items": [{"who": "Bob"}]}'],
		];
	}

	/**
	 * @dataProvider invalidOutputProvider
	 */
	public function testParseOutcomeRejectsInvalidOutput(string $output): void {
		$this->assertNull(TalkCallSummaryService::parseOutcome($output));
	}

	public function testFormatMessage(): void {
		$this->assertSame(
			"**Summary of the call**\n- The new build ships on Thursday.\n- The blog post is ready.\n\n"
			. "**Decisions**\n- The launch stays on Tuesday.\n\n"
			. "**Action items**\n- [ ] **Bob:** Update the release notes, _due Friday_\n- [ ] Book a room\n\n"
			. "_AI generated from the call recording, may contain mistakes._\nAsk about this call: reply to this message and mention @assistant.",
			TalkCallSummaryService::formatMessage(self::OUTCOME, $this->l10n),
		);
	}

	public function testFormatMessageSkipsEmptySections(): void {
		$message = TalkCallSummaryService::formatMessage(['summary' => ['A short call.'], 'decisions' => [], 'action_items' => []], $this->l10n);
		$this->assertStringStartsWith("**Summary of the call**\n- A short call.\n\n_AI generated", $message);
		$message = TalkCallSummaryService::formatMessage(['summary' => [], 'decisions' => ['Ship it.'], 'action_items' => []], $this->l10n);
		$this->assertStringStartsWith("**Summary of the call**\n\n**Decisions**\n- Ship it.\n\n_AI generated", $message);
	}

	public static function talkSummaryTaskProvider(): array {
		return [
			'summary' => ['call/summary/abc123/42'],
			'retried summary' => ['call/summary/abc123/42/retry'],
		];
	}

	/**
	 * @dataProvider talkSummaryTaskProvider
	 */
	public function testTalkSummarySchedulesTheExtractionAsTheOwner(string $customId): void {
		$this->taskProcessingManager->method('getTasks')
			->with('alice', AudioToText::ID, 'spreed', null, Task::STATUS_SUCCESSFUL)
			->willReturn([
				$this->talkTask(AudioToText::ID, 'call/transcription/abc123', 'Transcript of the call', ['input' => 42], 7),
				$this->talkTask(AudioToText::ID, 'call/transcription/other1', 'Transcript of another call', ['input' => 43], 8),
				$this->talkTask(AudioToText::ID, 'call/transcription/abc123', 'Older transcript', ['input' => 42], 5),
			]);
		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->with($this->callback(function (Task $task): bool {
				$this->assertSame(TextToText::ID, $task->getTaskTypeId());
				$this->assertSame(TalkCallSummaryService::TASK_APP_ID, $task->getAppId());
				$this->assertSame('alice', $task->getUserId());
				$this->assertSame('talk-call-summary:abc123', $task->getCustomId());
				$this->assertStringEndsWith("\n\nTranscript:\nTranscript of the call\n\nSummary:\nSummary of the call", $task->getInput()['input']);
				return true;
			}));

		$this->service->handleTaskSuccessful($this->talkTask(TextToText::ID, $customId, 'Summary of the call'));
	}

	public function testTalkTranscriptSchedulesTheExtractionWhenTalkDoesNotSummarize(): void {
		$this->talkSummary = 'no';
		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->with($this->callback(fn (Task $task): bool => str_ends_with($task->getInput()['input'], "\n\nTranscript:\nTranscript of the call")));

		$this->service->handleTaskSuccessful($this->talkTask(AudioToText::ID, 'call/transcription/abc123', 'Transcript of the call', ['input' => 42]));
	}

	public static function ignoredTaskProvider(): array {
		return [
			'setting off' => ['call/summary/abc123/42', 'spreed', false, true],
			'bot not in the conversation' => ['call/summary/abc123/42', 'spreed', true, false],
			'transcript, Talk summarizes it later' => ['call/transcription/abc123', 'spreed', true, true],
			'other Talk task' => ['call/translation/abc123', 'spreed', true, true],
			'other app' => ['call/summary/abc123/42', 'otherapp', true, true],
		];
	}

	/**
	 * @dataProvider ignoredTaskProvider
	 */
	public function testIgnoredTasks(string $customId, string $appId, bool $enabled, bool $inConversation): void {
		$this->enabled = $enabled;
		$this->inConversation = $inConversation;
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->service->handleTaskSuccessful($this->talkTask(TextToText::ID, $customId, 'Summary of the call', [], 1, $appId));
	}

	public function testExtractionPostsTheMessage(): void {
		$this->talkBotService->expects($this->once())
			->method('sendMessage')
			->with('abc123', TalkCallSummaryService::formatMessage(self::OUTCOME, $this->l10n));

		$this->service->handleTaskSuccessful($this->extractionTask(json_encode(self::OUTCOME)));
	}

	public function testExtractionWithInvalidOutputPostsNothing(): void {
		$this->talkBotService->expects($this->never())->method('sendMessage');

		$this->service->handleTaskSuccessful($this->extractionTask('Sorry, I cannot help with that.'));
	}

	public function testExtractionPostsNothingWhenTheBotWasRemoved(): void {
		$this->inConversation = false;
		$this->talkBotService->expects($this->never())->method('sendMessage');

		$this->service->handleTaskSuccessful($this->extractionTask(json_encode(self::OUTCOME)));
	}

	private function talkTask(string $type, string $customId, string $output, array $input = [], int $id = 1, string $appId = 'spreed'): Task {
		$task = new Task($type, $input, $appId, 'alice', $customId);
		$task->setId($id);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput(['output' => $output]);
		return $task;
	}

	private function extractionTask(string $output): Task {
		return $this->talkTask(TextToText::ID, 'talk-call-summary:abc123', $output, [], 99, TalkCallSummaryService::TASK_APP_ID);
	}
}
