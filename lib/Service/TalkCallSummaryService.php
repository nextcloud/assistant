<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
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
use Psr\Log\LoggerInterface;

/**
 * Posts a summary with decisions and action items into a Talk conversation when Talk has transcribed and summarized a call recording
 *
 * Talk transcribes a recording with a task of the recording owner, then summarizes the transcript with a second task.
 * When the summary (or the transcript, if Talk's summaries are off) is ready, one more task of the owner extracts
 * the outcome of the call as JSON, and the Assistant bot posts it into the conversation.
 */
class TalkCallSummaryService {
	public const CONFIG_ENABLED = 'talk_call_summary_enabled';
	public const TASK_APP_ID = Application::APP_ID . ':talk-call-summary';
	private const TALK_APP_ID = 'spreed';
	// Talk's admin setting whether recordings are summarized, "yes" by default
	private const TALK_CONFIG_SUMMARY = 'call_recording_summary';
	// custom IDs of the tasks of Talk's RecordingService, Talk appends "/retry" when it retries a failed task
	private const TALK_TRANSCRIPT_PATTERN = '/^call\/transcription\/([a-z0-9]+)(?:\/retry)?$/';
	private const TALK_SUMMARY_PATTERN = '/^call\/summary\/([a-z0-9]+)\/(\d+)(?:\/retry)?$/';
	private const CUSTOM_ID_PATTERN = '/^talk-call-summary:([a-z0-9]+)$/';
	private const MAX_SUMMARY_POINTS = 6;
	private const MAX_DECISIONS = 10;
	private const MAX_ACTION_ITEMS = 15;
	private const MAX_ITEM_LENGTH = 500;
	private const PROMPT = 'Extract the outcome of the call from the text below. '
		. 'Reply only with a JSON object in this format, without any other text:' . "\n"
		. '{"summary": ["3 to 6 short bullet points about what was discussed"], "decisions": ["each decision that was made"], '
		. '"action_items": [{"who": "the person responsible, or null", "what": "the task", "when": "the due date as said in the call, or null"}]}' . "\n"
		. 'Only use what was said in the call. Use empty lists if there were no decisions or action items. Write in the language of the call.';

	public function __construct(
		private TalkBotService $talkBotService,
		private IManager $taskProcessingManager,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private IAppManager $appManager,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether the admin allows posting call summaries into conversations with the bot
	 */
	public function isEnabled(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::CONFIG_ENABLED, '0', lazy: true) === '1';
	}

	public function handleTaskSuccessful(Task $task): void {
		if ($task->getAppId() === self::TASK_APP_ID) {
			$this->postSummary($task);
		} elseif ($task->getAppId() === self::TALK_APP_ID) {
			$this->handleTalkTask($task);
		}
	}

	/**
	 * Get the outcome of the call from the output of the extraction task
	 *
	 * @return array{summary: list<string>, decisions: list<string>, action_items: list<array{who: string, what: string, when: string}>}|null null if the output is not usable
	 */
	public static function parseOutcome(string $output): ?array {
		// models often wrap JSON in a code block or add a sentence around it
		$start = strpos($output, '{');
		$end = strrpos($output, '}');
		if ($start === false || $end === false) {
			return null;
		}
		$data = json_decode(substr($output, $start, $end - $start + 1), true);
		if (!is_array($data)) {
			return null;
		}
		$actionItems = [];
		foreach (array_slice(is_array($data['action_items'] ?? null) ? $data['action_items'] : [], 0, self::MAX_ACTION_ITEMS) as $item) {
			$what = is_array($item) ? self::cleanText($item['what'] ?? null) : '';
			if ($what !== '') {
				$actionItems[] = ['who' => self::cleanText($item['who'] ?? null), 'what' => $what, 'when' => self::cleanText($item['when'] ?? null)];
			}
		}
		$outcome = [
			'summary' => self::cleanList($data['summary'] ?? null, self::MAX_SUMMARY_POINTS),
			'decisions' => self::cleanList($data['decisions'] ?? null, self::MAX_DECISIONS),
			'action_items' => $actionItems,
		];
		return $outcome['summary'] === [] && $outcome['decisions'] === [] && $actionItems === [] ? null : $outcome;
	}

	/**
	 * @param array{summary: list<string>, decisions: list<string>, action_items: list<array{who: string, what: string, when: string}>} $outcome
	 */
	public static function formatMessage(array $outcome, IL10N $l10n): string {
		$sections = ['**' . $l10n->t('Summary of the call') . '**' . ($outcome['summary'] !== [] ? "\n" . self::formatList($outcome['summary']) : '')];
		if ($outcome['decisions'] !== []) {
			$sections[] = '**' . $l10n->t('Decisions') . "**\n" . self::formatList($outcome['decisions']);
		}
		if ($outcome['action_items'] !== []) {
			$items = array_map(static function (array $item) use ($l10n): string {
				return '- [ ] ' . ($item['who'] !== '' ? '**' . $item['who'] . ':** ' : '') . $item['what']
					. ($item['when'] !== '' ? ', _' . $l10n->t('due %s', [$item['when']]) . '_' : '');
			}, $outcome['action_items']);
			$sections[] = '**' . $l10n->t('Action items') . "**\n" . implode("\n", $items);
		}
		$sections[] = '_' . $l10n->t('AI generated from the call recording, may contain mistakes.') . "_\n"
			. $l10n->t('Ask about this call: reply to this message and mention @assistant.');
		return implode("\n\n", $sections);
	}

	/**
	 * Schedule the extraction when Talk's summary of a recording is ready, or its transcript if Talk does not summarize
	 */
	private function handleTalkTask(Task $task): void {
		$customId = $task->getCustomId() ?? '';
		if (preg_match(self::TALK_SUMMARY_PATTERN, $customId, $matches)) {
			[, $token, $recordingFileId] = $matches;
		} elseif (preg_match(self::TALK_TRANSCRIPT_PATTERN, $customId, $matches)
			&& $this->appConfig->getValueString(self::TALK_APP_ID, self::TALK_CONFIG_SUMMARY, 'yes') !== 'yes') {
			[, $token] = $matches;
			$recordingFileId = null;
		} else {
			return;
		}
		$output = trim((string)($task->getOutput()['output'] ?? ''));
		$user = $this->userManager->get($task->getUserId() ?? '');
		if ($output === '' || $user === null || !$this->canPost($token, $user)) {
			return;
		}
		if (!isset($this->taskProcessingManager->getAvailableTaskTypes()[TextToText::ID])) {
			$this->logger->info('Cannot summarize a Talk call for the conversation: no text processing provider is available');
			return;
		}

		if ($recordingFileId === null) {
			$text = "Transcript:\n" . $output;
		} else {
			$transcript = $this->findTranscript($user->getUID(), $token, (int)$recordingFileId);
			$text = ($transcript !== null ? "Transcript:\n" . $transcript . "\n\n" : '') . "Summary:\n" . $output;
		}
		try {
			$this->taskProcessingManager->scheduleTask(new Task(
				TextToText::ID, ['input' => self::PROMPT . "\n\n" . $text], self::TASK_APP_ID, $user->getUID(), 'talk-call-summary:' . $token,
			));
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->error('Could not schedule the summary of a Talk call', ['exception' => $e]);
		}
	}

	private function postSummary(Task $task): void {
		$user = $this->userManager->get($task->getUserId() ?? '');
		if ($user === null || !preg_match(self::CUSTOM_ID_PATTERN, $task->getCustomId() ?? '', $matches)) {
			return;
		}
		$token = $matches[1];
		// the admin or the moderators may have changed their mind while the task was running
		if (!$this->canPost($token, $user)) {
			return;
		}
		$outcome = self::parseOutcome((string)($task->getOutput()['output'] ?? ''));
		if ($outcome === null) {
			$this->logger->warning('The summary of a Talk call is not valid JSON, nothing is posted', ['taskId' => $task->getId()]);
			return;
		}
		$l10n = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($user));
		$this->talkBotService->sendMessage($token, self::formatMessage($outcome, $l10n));
	}

	private function canPost(string $token, IUser $owner): bool {
		return $this->isEnabled()
			&& $this->talkBotService->isEnabled()
			&& $this->appManager->isEnabledForUser(Application::APP_ID, $owner)
			&& $this->talkBotService->isInConversation($token);
	}

	/**
	 * The transcript Talk's summary was made from: the output of Talk's transcription task of the recording
	 */
	private function findTranscript(string $userId, string $token, int $recordingFileId): ?string {
		try {
			$tasks = $this->taskProcessingManager->getTasks($userId, AudioToText::ID, self::TALK_APP_ID, null, Task::STATUS_SUCCESSFUL);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->warning('Could not get the transcript of a Talk call', ['exception' => $e]);
			return null;
		}
		// the latest one, in case the recording was transcribed again
		$transcript = null;
		$latestId = 0;
		foreach ($tasks as $task) {
			if (preg_match(self::TALK_TRANSCRIPT_PATTERN, $task->getCustomId() ?? '', $matches)
				&& $matches[1] === $token
				&& (int)($task->getInput()['input'] ?? 0) === $recordingFileId
				&& $task->getId() > $latestId) {
				$latestId = (int)$task->getId();
				$transcript = trim((string)($task->getOutput()['output'] ?? ''));
			}
		}
		return $transcript !== '' ? $transcript : null;
	}

	/**
	 * @return list<string>
	 */
	private static function cleanList(mixed $list, int $max): array {
		if (!is_array($list)) {
			return [];
		}
		return array_slice(array_values(array_filter(array_map(self::cleanText(...), $list), static fn (string $text): bool => $text !== '')), 0, $max);
	}

	/**
	 * One line of plain text, so that model output cannot break the structure of the message
	 */
	private static function cleanText(mixed $text): string {
		if (!is_string($text)) {
			return '';
		}
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
		return mb_strlen($text) > self::MAX_ITEM_LENGTH ? mb_substr($text, 0, self::MAX_ITEM_LENGTH) . '…' : $text;
	}

	/**
	 * @param list<string> $items
	 */
	private static function formatList(array $items): string {
		return implode("\n", array_map(static fn (string $item): string => '- ' . $item, $items));
	}
}
