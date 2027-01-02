<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\BackgroundJob\GenerateNewChatSummaries;
use OCA\Assistant\BackgroundJob\RegenerateOutdatedChatSummariesJob;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Psr\Log\LoggerInterface;

/**
 * We summarize chat sessions that are toggled to be remembered to inject the summaries as memories into LLM calls
 */
class SessionSummaryService {
	public const BATCH_SIZE = 10;
	public const SUMMARY_MESSAGE_LIMIT = 150;
	public const SUMMARY_MAX_MESSAGE_CHARS = 2000;
	public const SUMMARY_DEFAULT_MAX_INPUT_CHARS = 12000;

	public const MAX_INJECTED_SUMMARIES = 10;

	public const MAX_SUMMARY_ATTEMPTS = 3;
	/** Wait after the first failed attempt, multiplied by 4 for each further one */
	public const SUMMARY_RETRY_DELAY = 60 * 60;

	public function __construct(
		private SessionMapper $sessionMapper,
		private MessageMapper $messageMapper,
		private TaskProcessingService $taskProcessingService,
		private LoggerInterface $logger,
		private IAppConfig $appConfig,
		private IJobList $jobList,
		private ITimeFactory $timeFactory,
	) {
	}

	public function deleteSummaryJobsForUser(string $userId): void {
		if ($this->jobList->has(GenerateNewChatSummaries::class, ['userId' => $userId])) {
			$this->jobList->remove(GenerateNewChatSummaries::class, ['userId' => $userId]);
		}
		if ($this->jobList->has(RegenerateOutdatedChatSummariesJob::class, ['userId' => $userId])) {
			$this->jobList->remove(RegenerateOutdatedChatSummariesJob::class, ['userId' => $userId]);
		}
	}

	private function generateSummaries(array $sessions): void {
		foreach ($sessions as $session) {
			try {
				$messages = $this->messageMapper->getMessages($session->getId(), 0, self::SUMMARY_MESSAGE_LIMIT);
				$newestMessageId = $this->getNewestMessageId($messages);
				if ($messages[0]->getRole() === Message::ROLE_SYSTEM) {
					array_shift($messages);
				}

				$prompt = "Summarize insights about the user's circumstances, preferences and choices from the following conversation. Be as concise as possible. Especially mention any facts or numbers stated by the user. Do not add an introductory sentence or any other remarks.\n\n";
				$prompt .= $this->formatConversation($messages);

				$task = new Task(TextToText::ID, [
					'input' => $prompt,
				], 'assistant:summary-service', $session->getUserId());
				$output = $this->taskProcessingService->runTaskProcessingTask($task);
				$session->setSummary($output['output']);
				// a message that arrived while the summary was generated is not in it
				$newMessages = $this->messageMapper->getMessages($session->getId(), 0, 1);
				$session->setIsSummaryUpToDate($this->getNewestMessageId($newMessages) === $newestMessageId);
				$session->resetSummaryAttempts();
				$this->sessionMapper->update($session);
			} catch (\Throwable $e) {
				$this->logger->warning('Failed to generate summary for chat session ' . $session->getId(), ['exception' => $e]);
				$this->recordFailedAttempt($session);
			}
		}
	}

	/**
	 * @param list<Message> $messages oldest first
	 */
	private function getNewestMessageId(array $messages): ?int {
		return $messages === [] ? null : $messages[count($messages) - 1]->getId();
	}

	/**
	 * Formats the newest messages that fit into the configured input size, each one shortened to a maximum length
	 *
	 * @param list<Message> $messages oldest first
	 */
	private function formatConversation(array $messages): string {
		$maxInputChars = intval($this->appConfig->getValueString(Application::APP_ID, 'summary_max_input_chars', (string)self::SUMMARY_DEFAULT_MAX_INPUT_CHARS, lazy: true));
		$entries = [];
		$length = 0;
		foreach (array_reverse($messages) as $message) {
			$content = $message->getContent();
			if (mb_strlen($content) > self::SUMMARY_MAX_MESSAGE_CHARS) {
				$content = mb_substr($content, 0, self::SUMMARY_MAX_MESSAGE_CHARS) . ' […]';
			}
			$entry = $message->getRole() . ': ' . $content . "\n\n";
			$length += mb_strlen($entry);
			if ($length > $maxInputChars && $entries !== []) {
				break;
			}
			$entries[] = $entry;
		}
		return implode('', array_reverse($entries));
	}

	private function recordFailedAttempt(Session $session): void {
		$attempts = $session->getSummaryAttempts() + 1;
		$session->setSummaryAttempts($attempts);
		$session->setSummaryRetryAfter($this->timeFactory->getTime() + self::SUMMARY_RETRY_DELAY * 4 ** ($attempts - 1));
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->warning('Failed to record the failed summary attempt for chat session ' . $session->getId(), ['exception' => $e]);
		}
		if ($attempts >= self::MAX_SUMMARY_ATTEMPTS) {
			$this->logger->warning('Giving up on summarizing chat session ' . $session->getId() . ' after ' . $attempts . ' failed attempts');
		}
	}

	public function regenerateSummariesForOutdatedSessions(string $userId): void {
		try {
			$sessions = $this->sessionMapper->getRememberedUserSessionsWithOutdatedSummaries($userId, self::BATCH_SIZE, self::MAX_SUMMARY_ATTEMPTS, $this->timeFactory->getTime());
			$this->generateSummaries($sessions);
		} catch (Exception $e) {
			$this->logger->warning('Failed to generate chat summaries for outdated sessions', ['exception' => $e]);
		}
	}

	public function generateSummariesForNewSessions(string $userId): void {
		try {
			$sessions = $this->sessionMapper->getRememberedUserSessionsWithoutSummaries($userId, self::BATCH_SIZE, self::MAX_SUMMARY_ATTEMPTS, $this->timeFactory->getTime());
			$this->generateSummaries($sessions);
		} catch (Exception $e) {
			$this->logger->warning('Failed to generate chat summaries for new sessions', ['exception' => $e]);
		}
	}

	public function scheduleJobsForUser(string $userId) {
		if (!$this->jobList->has(GenerateNewChatSummaries::class, ['userId' => $userId])) {
			$this->jobList->add(GenerateNewChatSummaries::class, ['userId' => $userId]);
		}
		if (!$this->jobList->has(RegenerateOutdatedChatSummariesJob::class, ['userId' => $userId])) {
			$this->jobList->add(RegenerateOutdatedChatSummariesJob::class, ['userId' => $userId]);
		}
	}

	/**
	 * @return array<string>
	 */
	public function getUserSessionSummaries(?string $userId): array {
		try {
			$sessions = $this->sessionMapper->getRememberedUserSessions($userId, self::MAX_INJECTED_SUMMARIES);
			return array_filter(array_map(fn (Session $session) => $session->getSummary(), $sessions), fn ($summary) => $summary !== null);
		} catch (Exception $e) {
			$this->logger->error('Failed to get remembered user sessions', ['exception' => $e]);
			return [];
		}
	}

	/**
	 * returns all remembered chats as summaries where available and whole chats where not
	 * @param int|null $excludeSessionId the chat being answered, which already reaches the model as its history
	 * @return list<string>
	 */
	public function getMemories(?string $userId, ?int $excludeSessionId = null): array {
		$memories = [];
		try {
			$sessions = $this->sessionMapper->getRememberedUserSessions($userId, self::MAX_INJECTED_SUMMARIES, $excludeSessionId);
			foreach ($sessions as $session) {
				if ($session->getSummary() !== null) {
					$memory = $session->getSummary() ?? '';
					if (!$session->getIsSummaryUpToDate()) {
						$lastNMessages = intval($this->appConfig->getValueString(Application::APP_ID, 'chat_last_n_messages', '10', lazy: true));
						$chatHistory = $this->messageMapper->getMessages($session->getId(), 0, $lastNMessages);
						$memory .= 'The summary is outdated. These are the last messages in the raw chat history: ' . json_encode($chatHistory);
					}

				} else {
					$lastNMessages = intval($this->appConfig->getValueString(Application::APP_ID, 'chat_last_n_messages', '10', lazy: true));
					$chatHistory = $this->messageMapper->getMessages($session->getId(), 0, $lastNMessages);
					$memory = 'This is the raw chat history of a chat between the user and Assistant: ' . json_encode($chatHistory);
				}
				$memories[] = $memory;
			}
			return $memories;
		} catch (Exception $e) {
			$this->logger->error('Failed to get remembered user sessions', ['exception' => $e]);
			return [];
		}
	}

}
