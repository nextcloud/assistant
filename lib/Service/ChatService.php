<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\Exception\ValidationException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use Psr\Log\LoggerInterface;

class ChatService {
	use TTransactional;
	public const EMPTY_CONVERSATION_TOKEN = '{}';
	/** Maximum length of a session title, without the ellipsis, the title column is limited to 256 characters */
	public const MAX_TITLE_LENGTH = 140;
	/** Maximum length of a scheduled task prompt quoted in the instructions of a conversation about one of its runs */
	private const MAX_RUN_PROMPT_LENGTH = 2000;
	/** Maximum length of a copied message quoted in the instructions of a conversation the agent cannot continue */
	private const MAX_COPIED_MESSAGE_LENGTH = 4000;
	/** Minimum length of a message search query, shorter queries match most messages */
	public const MIN_SEARCH_QUERY_LENGTH = 3;

	public const EXPORT_BASENAME_MAX_BYTES = 200;

	public function __construct(
		private readonly IUserManager $userManager,
		private readonly IAppConfig $appConfig,
		private readonly IConfig $config,
		private readonly IL10N $l10n,
		private readonly SessionMapper $sessionMapper,
		private readonly MessageMapper $messageMapper,
		private readonly AssignmentMapper $assignmentMapper,
		private readonly IDBConnection $db,
		private readonly SessionSummaryService $sessionSummaryService,
		private readonly IManager $taskProcessingManager,
		private readonly LoggerInterface $logger,
		private readonly ITimeFactory $timeFactory,
		private readonly IFactory $l10nFactory,
		private readonly IRootFolder $rootFolder,
		private readonly IFilenameValidator $filenameValidator,
		private readonly IDateTimeFormatter $dateTimeFormatter,
		private readonly IDateTimeZone $dateTimeZone,
	) {
	}

	/**
	 * @param string $context Instructions about this conversation, added after the admin's instructions
	 * @throws InternalException
	 * @throws UnauthorizedException
	 */
	public function createChatSession(?string $userId, ?int $timestamp = null, ?string $title = null, string $context = ''): Session {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new UnauthorizedException($this->l10n->t('User not found'));
		}

		$timestamp ??= $this->timeFactory->now()->getTimestamp();

		if ($timestamp > 10_000_000_000) {
			$timestamp = intdiv($timestamp, 1000);
		}

		$userInstructions = $this->getInstructions($userId, $user, 'chat', $context);

		$session = new Session();
		$session->setUserId($userId);
		$session->setTitle($title);
		$session->setTimestamp($timestamp);
		$session->setAgencyConversationToken(null);
		$session->setAgencyPendingActions(null);
		try {
			$this->sessionMapper->insert($session);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}

		$systemMsg = new Message();
		$systemMsg->setSessionId($session->getId());
		$systemMsg->setRole(Message::ROLE_SYSTEM);
		$systemMsg->setAttachments('[]');
		$systemMsg->setContent($userInstructions);
		$systemMsg->setTimestamp($session->getTimestamp());
		$systemMsg->setSources('[]');
		try {
			$this->messageMapper->insert($systemMsg);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}

		return $session;
	}

	/**
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function updateSession(?string $userId, int $sessionId, ?string $title = null, ?bool $isRemembered = null): Session {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		try {
			$session = $this->sessionMapper->getUserSession($userId, $sessionId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Session not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		if ($title === null && $isRemembered === null) {
			return $session;
		}
		if ($title !== null) {
			// a pending title generation must not overwrite the title the user just set.
			// cancel before saving: a task that finishes in between has its title overwritten by ours,
			// a task cancelled while running has its result dropped
			$this->cancelTitleGenerationTasks($userId, $sessionId);
			$session->setTitle($title);
		}
		if ($isRemembered !== null) {
			$session->setIsRemembered($isRemembered);
			// schedule summarizer jobs for this chat user
			if ($isRemembered) {
				$this->sessionSummaryService->scheduleJobsForUser($userId);
			}
		}
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		return $session;
	}

	/**
	 * Cancel the scheduled and running title generation tasks of a session.
	 * The task processing manager drops the result of a task that was cancelled while running,
	 * so the task listener will not set its title.
	 */
	private function cancelTitleGenerationTasks(string $userId, int $sessionId): void {
		try {
			$tasks = $this->taskProcessingManager->getUserTasksByApp($userId, Application::APP_ID . ':chatty-llm', 'chatty-title:' . $sessionId);
		} catch (\OCP\TaskProcessing\Exception\Exception|\JsonException $e) {
			$this->logger->warning('Failed to get the title generation tasks of a chat session', ['exception' => $e, 'sessionId' => $sessionId]);
			return;
		}
		foreach ($tasks as $task) {
			if ($task->getStatus() !== Task::STATUS_SCHEDULED && $task->getStatus() !== Task::STATUS_RUNNING) {
				continue;
			}
			try {
				$this->taskProcessingManager->cancelTask((int)$task->getId());
			} catch (\OCP\TaskProcessing\Exception\Exception|\OCP\TaskProcessing\Exception\NotFoundException $e) {
				$this->logger->warning('Failed to cancel a title generation task', ['exception' => $e, 'taskId' => $task->getId()]);
			}
		}
	}

	/**
	 * Delete a session of the user and its messages, a session of another user is left alone
	 *
	 * @throws InternalException
	 * @throws UnauthorizedException
	 */
	public function deleteSession(?string $userId, int $sessionId): void {
		$this->deleteSessions($userId, [$sessionId]);
	}

	/**
	 * @param string|null $userId
	 * @param list<int> $sessionIds
	 * @throws InternalException
	 * @throws UnauthorizedException
	 */
	public function deleteSessions(?string $userId, array $sessionIds): void {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}

		$sessionIds = array_values(array_unique(array_map(static function ($sessionId) {
			return (int)$sessionId;
		}, $sessionIds)));

		if ($sessionIds === []) {
			return;
		}

		try {
			$ownedSessions = $this->sessionMapper->getUserSessionsByIds($userId, $sessionIds);
			$ownedSessionIds = array_map(static function (Session $session) {
				return $session->getId();
			}, $ownedSessions);

			if ($ownedSessionIds === []) {
				return;
			}

			$this->db->beginTransaction();
			$this->deleteAssignmentsOfSessions($userId, $ownedSessions);
			$this->sessionMapper->deleteSessionsByUser($userId, $ownedSessionIds);
			$this->messageMapper->deleteMessagesBySessions($ownedSessionIds);
			$this->db->commit();
		} catch (Exception|\RuntimeException $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * A scheduled task without its session has nowhere to post its runs
	 *
	 * @param list<Session> $sessions
	 * @throws Exception
	 */
	private function deleteAssignmentsOfSessions(string $userId, array $sessions): void {
		$assignmentIds = array_values(array_filter(array_map(static fn (Session $session) => $session->getAssignmentId(), $sessions)));
		$this->assignmentMapper->deleteByIds($userId, $assignmentIds);
	}

	/**
	 * @throws InternalException
	 */
	public function deleteAllUserChatData(string $userId): void {
		try {
			$sessions = $this->sessionMapper->getAllUserSessions($userId);
			foreach ($sessions as $session) {
				$this->messageMapper->deleteMessagesBySession($session->getId());
			}
			$this->sessionMapper->deleteAllSessionsForUser($userId);
		} catch (Exception|\RuntimeException $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @return list<Session>
	 * @throws InternalException
	 * @throws UnauthorizedException
	 */
	public function getSessionsForUser(?string $userId, bool $isAssignment): array {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		try {
			return $this->sessionMapper->getUserSessions($userId, $isAssignment);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Count the user's messages matching the query in each session
	 *
	 * @return array<int, array{count: int, last_match_id: int}> Session ID => number of matching messages and ID of the newest one, only sessions with matches
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws UnauthorizedException
	 */
	public function searchMessages(?string $userId, string $query, bool $isAssignment): array {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		$query = trim($query);
		if (mb_strlen($query) < self::MIN_SEARCH_QUERY_LENGTH) {
			throw new BadRequestException($this->l10n->n(
				'The search query must be at least %n character long',
				'The search query must be at least %n characters long',
				self::MIN_SEARCH_QUERY_LENGTH,
			));
		}
		try {
			return $this->messageMapper->countUserMessageMatches($userId, $query, $isAssignment);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function createMessage(?string $userId, int $sessionId, string $role, string $content, ?int $timestamp = null, ?array $attachments = null, bool $firstHumanMessage = false): Message {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}

		if (strlen($content) > Application::MAX_TEXT_INPUT_LENGTH) {
			throw new BadRequestException($this->l10n->t('The new message is too long'));
		}

		if ($timestamp === null) {
			$timestamp = $this->timeFactory->now()->getTimestamp();
		}

		if ($timestamp > 10_000_000_000) {
			$timestamp = intdiv($timestamp, 1000);
		}

		// refuse empty text content if context agent is not available (we do classic chat) AND there is no attachment
		// in other words: accept empty content if we are using agency OR there are attachments
		$content = trim($content);
		if (empty($content)
			&& !$this->isContextAgentAvailable()
			&& $attachments === null
		) {
			throw new BadRequestException($this->l10n->t('Message content is empty'));
		}

		try {
			$sessionExists = $this->sessionMapper->exists($userId, $sessionId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!$sessionExists) {
			throw new NotFoundException($this->l10n->t('Session not found'));
		}

		$message = new Message();
		$message->setSessionId($sessionId);
		$message->setRole($role);
		$message->setContent($content);
		$message->setTimestamp($timestamp);
		$message->setSources('[]');
		$message->setAttachments('[]');
		if ($attachments !== null) {
			try {
				$encodedAttachments = json_encode($attachments, JSON_THROW_ON_ERROR);
			} catch (\JsonException $e) {
				throw new BadRequestException($this->l10n->t('Failed to encode attachments'));
			}
			if ($encodedAttachments !== false) {
				$message->setAttachments($encodedAttachments);
			}
		}
		try {
			$this->messageMapper->insert($message);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if ($firstHumanMessage) {
			// set the title of the session based on first human message
			try {
				$this->sessionMapper->updateSessionTitle(
					$userId,
					$sessionId,
					$this->truncateTitle($content),
				);
			} catch (Exception $e) {
				$this->logger->error('Failed to update session title', ['exception' => $e]);
				// pass as the main operation succeeded
			}
		}
		return $message;
	}

	/**
	 * @param string $filterByRole Only include messages with this role (empty to include all)
	 * @return list<Message>
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function getSessionMessages(?string $userId, int $sessionId, int $limit = 20, int $cursor = 0, string $filterByRole = ''): array {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}

		$Limit = max(1, $limit);

		try {
			$sessionExists = $this->sessionMapper->exists($userId, $sessionId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!$sessionExists) {
			throw new NotFoundException($this->l10n->t('Session not found'));
		}

		/** @var list<Message> $messages */
		try {
			$messages = $this->messageMapper->getMessages($sessionId, $cursor, $limit, $filterByRole);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!empty($messages) && $messages[0]->getRole() === Message::ROLE_SYSTEM) {
			array_shift($messages);
		}

		return $messages;
	}

	/**
	 * Save a chat session as a Markdown file in a folder of the user's files.
	 * Existing files are not overwritten.
	 *
	 * @return string The path of the new file, relative to the user's files
	 * @throws BadRequestException
	 * @throws ForbiddenException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function exportSession(?string $userId, int $sessionId, int $folderId): string {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}

		try {
			$session = $this->sessionMapper->getUserSession($userId, $sessionId);
			$messages = $this->messageMapper->getMessages($sessionId, 0, 0);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Session not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}

		$title = $this->getExportTitle($session);
		$content = $this->buildExportMarkdown($title, $session, $messages);

		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
			$folder = $this->getExportFolder($userFolder, $folderId);
			$baseName = $this->getExportBaseName($title);

			$fileName = $baseName . '.md';
			for ($i = 2; $folder->nodeExists($fileName); $i++) {
				$fileName = $baseName . ' (' . $i . ').md';
			}
			$file = $folder->newFile($fileName, $content);

			return $userFolder->getRelativePath($file->getPath()) ?? throw new InternalException('The exported file is outside of the user folder');
		} catch (BadRequestException|ForbiddenException|InternalException|NotFoundException $e) {
			throw $e;
		} catch (\OCP\Files\NotFoundException $e) {
			throw new NotFoundException($this->l10n->t('The selected folder was not found'), previous: $e);
		} catch (\OCP\Files\NotPermittedException $e) {
			throw new ForbiddenException($this->l10n->t('You do not have permission to write to this folder'), previous: $e);
		} catch (\Throwable $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws BadRequestException
	 * @throws ForbiddenException
	 * @throws NotFoundException
	 */
	private function getExportFolder(Folder $userFolder, int $folderId): Folder {
		// The same folder can be available several times with different permissions
		$nodes = $userFolder->getById($folderId);
		if ($nodes === []) {
			throw new NotFoundException($this->l10n->t('The selected folder was not found'));
		}
		$folders = array_filter($nodes, static fn (Node $node): bool => $node instanceof Folder);
		if ($folders === []) {
			throw new BadRequestException($this->l10n->t('The selected file is not a folder'));
		}
		foreach ($folders as $folder) {
			if ($folder->isCreatable()) {
				return $folder;
			}
		}
		throw new ForbiddenException($this->l10n->t('You do not have permission to write to this folder'));
	}

	/**
	 * @return string The file name for an export, without the extension
	 */
	private function getExportBaseName(string $title): string {
		// Keep room for the " (N).md" suffix, file names are limited to 250 bytes
		$baseName = mb_strcut($title, 0, self::EXPORT_BASENAME_MAX_BYTES, 'UTF-8');
		$baseName = trim($baseName, ' .');
		return $this->filenameValidator->sanitizeFilename($baseName === '' ? 'chat' : $baseName);
	}

	private function getExportTitle(Session $session): string {
		// The title can be a multiline message, but the heading and the file name need a single line without control characters
		$title = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $session->getTitle() ?? '') ?? '');
		if ($title !== '') {
			return $title;
		}
		$timestamp = $session->getTimestamp();
		return $timestamp
			? $this->dateTimeFormatter->formatDateTime($timestamp, 'long', 'short')
			: $this->l10n->t('Untitled conversation');
	}

	/**
	 * Only the messages shown in the UI are exported: no system messages, and only the assistant messages of assignments
	 *
	 * @param list<Message> $messages Messages of the session, oldest first
	 */
	private function buildExportMarkdown(string $title, Session $session, array $messages): string {
		$isAssignment = $session->getAssignmentId() !== null;
		$lines = ['# ' . $title, ''];
		foreach ($messages as $message) {
			$role = $message->getRole();
			if ($role === Message::ROLE_SYSTEM || ($isAssignment && $role !== Message::ROLE_ASSISTANT)) {
				continue;
			}
			$author = $role === Message::ROLE_HUMAN ? $this->l10n->t('User') : $this->l10n->t('Assistant');
			$date = $this->dateTimeFormatter->formatDateTime($message->getTimestamp(), 'long', 'short');
			array_push($lines, '## ' . $author . ' (' . $date . ')', '', $message->getContent(), '');
		}
		return implode("\n", $lines);
	}

	/**
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function getSessionMessage(?string $userId, int $sessionId, int $messageId): Message {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}

		try {
			$sessionExists = $this->sessionMapper->exists($userId, $sessionId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!$sessionExists) {
			throw new NotFoundException($this->l10n->t('Session not found'));
		}
		try {
			return $this->messageMapper->getMessageById($sessionId, $messageId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Message not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Create a chat session that starts with a copy of an assistant message of another session,
	 * e.g. to talk about the output of a scheduled task run.
	 * The Context Agent continues the conversation of the task that generated the message.
	 * If there is none to continue, the message is quoted in the instructions so that the agent knows it.
	 *
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function createSessionFromMessage(?string $userId, int $sessionId, int $messageId): Session {
		$sourceMessage = $this->getSessionMessage($userId, $sessionId, $messageId);
		if ($sourceMessage->getRole() !== Message::ROLE_ASSISTANT) {
			throw new BadRequestException($this->l10n->t('Only an assistant message can start a conversation'));
		}
		if (trim($sourceMessage->getContent()) === '') {
			throw new BadRequestException($this->l10n->t('Only a message with text can start a conversation'));
		}
		try {
			$sourceSession = $this->sessionMapper->getUserSession($userId, $sessionId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Session not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		$conversationToken = $this->getTaskConversationToken($userId, $sourceMessage->getOcpTaskId());
		$context = self::joinInstructions([
			$sourceSession->getAssignmentId() !== null ? $this->getRunContext($userId, $sourceSession, $sourceMessage) : '',
			$conversationToken === null ? self::getCopiedMessageContext($sourceMessage) : '',
		]);

		try {
			$this->db->beginTransaction();
			$session = $this->createChatSession($userId, null, $sourceSession->getTitle(), $context);
			$session->setAgencyConversationToken($conversationToken);
			$this->sessionMapper->update($session);

			$message = new Message();
			$message->setSessionId($session->getId());
			$message->setRole(Message::ROLE_ASSISTANT);
			$message->setContent($sourceMessage->getContent());
			$message->setTimestamp($session->getTimestamp());
			$message->setOcpTaskId($sourceMessage->getOcpTaskId());
			$message->setSources($sourceMessage->getSources() ?? '[]');
			$message->setAttachments($sourceMessage->getAttachments() ?? '[]');
			$message->setReasoning($sourceMessage->getReasoning());
			$this->messageMapper->insert($message);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e instanceof Exception ? new InternalException(previous: $e) : $e;
		}
		return $session;
	}

	/**
	 * Describe the scheduled task run a conversation is about, for the model
	 *
	 * @throws InternalException
	 */
	private function getRunContext(?string $userId, Session $runSession, Message $runOutput): string {
		try {
			$prompt = trim($this->messageMapper->getLastHumanMessageBefore($runSession->getId(), $runOutput->getId())->getContent());
		} catch (DoesNotExistException) {
			$prompt = '';
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		$prompt = self::truncate($prompt, self::MAX_RUN_PROMPT_LENGTH);
		$runTimestamp = (int)$runOutput->getTimestamp();
		$runTime = (new \DateTimeImmutable('@' . $runTimestamp))
			->setTimezone($this->dateTimeZone->getTimeZone($runTimestamp, $userId))
			->format('l, Y-m-d H:i T');
		$title = trim($runSession->getTitle() ?? '');

		return self::joinInstructions([
			($title !== '' ? 'This conversation is about a run of the scheduled task "' . $title . '"' : 'This conversation is about a run of a scheduled task')
				. ' on ' . $runTime . '. The first message of the conversation is the output of that run.'
				. ' The user wants to talk about this output, for example ask questions about it or have it changed.',
			$prompt !== '' ? "The prompt of the scheduled task was:\n\n" . $prompt : '',
		]);
	}

	/**
	 * Quote the message a conversation starts with, for an agent that does not get it from a previous conversation
	 */
	private static function getCopiedMessageContext(Message $message): string {
		return "The conversation starts with this message of yours:\n\n"
			. self::truncate(trim($message->getContent()), self::MAX_COPIED_MESSAGE_LENGTH);
	}

	private static function truncate(string $text, int $maxLength): string {
		return mb_strlen($text) > $maxLength ? mb_substr($text, 0, $maxLength) . '…' : $text;
	}

	/**
	 * Get the Context Agent conversation a task ended with, null if there is none or the task is gone.
	 * A conversation that waits for the user to confirm actions is left out:
	 * the confirmation belongs to the session of the task.
	 */
	private function getTaskConversationToken(?string $userId, ?int $taskId): ?string {
		if ($taskId === null) {
			return null;
		}
		try {
			$task = $this->taskProcessingManager->getUserTask($taskId, $userId);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->info('Could not get the task of a chat message, the new conversation starts without its context', ['exception' => $e, 'taskId' => $taskId]);
			return null;
		}
		$output = $task->getOutput() ?? [];
		if (!empty($output['actions'])) {
			return null;
		}
		$conversationToken = $output['conversation_token'] ?? null;
		return is_string($conversationToken) && $conversationToken !== '' ? $conversationToken : null;
	}

	/**
	 * Schedule the generation of a new answer to the user message before an assistant message, then delete it.
	 * The message is only deleted once the generation is scheduled.
	 *
	 * Not for scheduled tasks: their runs act unattended, so generating an answer again would run the task
	 * once more, or reject the actions a run waits to have confirmed.
	 *
	 * @return int The ID of the generation task
	 * @throws RegenerationRefusedException If the message cannot be regenerated
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function regenerateMessage(?string $userId, int $sessionId, int $messageId): int {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		$message = $this->getSessionMessage($userId, $sessionId, $messageId);
		try {
			$session = $this->sessionMapper->getUserSession($userId, $sessionId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Session not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		if ($session->getAssignmentId() !== null) {
			throw new RegenerationRefusedException($this->l10n->t('The runs of a scheduled task cannot be regenerated'));
		}
		try {
			$hasUserMessage = $this->messageMapper->hasHumanMessagesBefore($sessionId, $message->getId());
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if ($message->getRole() !== Message::ROLE_ASSISTANT || !$hasUserMessage) {
			throw new RegenerationRefusedException($this->l10n->t('This message cannot be regenerated'));
		}
		$taskId = $this->scheduleMessageGeneration($userId, $sessionId);
		$this->deleteSessionMessage($userId, $sessionId, $messageId);
		return $taskId;
	}

	/**
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function deleteSessionMessage(?string $userId, int $sessionId, int $messageId): void {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		try {
			$sessionExists = $this->sessionMapper->exists($userId, $sessionId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!$sessionExists) {
			throw new NotFoundException($this->l10n->t('Session not found'));
		}

		try {
			$this->messageMapper->deleteMessageById($sessionId, $messageId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws InternalException
	 * @throws BadRequestException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function scheduleMessageGeneration(?string $userId, int $sessionId, int $agencyConfirm = 0): int {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		try {
			$sessionExists = $this->sessionMapper->exists($userId, $sessionId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!$sessionExists) {
			throw new NotFoundException($this->l10n->t('Session not found'));
		}

		if ($this->isContextAgentAvailable()) {
			try {
				$lastUserMessage = $this->messageMapper->getLastHumanMessage($sessionId);
			} catch (DoesNotExistException $e) {
				throw new NotFoundException($this->l10n->t('No user message found in this session'), previous: $e);
			} catch (MultipleObjectsReturnedException|Exception $e) {
				throw new InternalException(previous: $e);
			}

			try {
				$session = $this->sessionMapper->getUserSession($userId, $sessionId);
			} catch (DoesNotExistException $e) {
				throw new NotFoundException($this->l10n->t('Session not found'), previous: $e);
			} catch (MultipleObjectsReturnedException|Exception $e) {
				throw new InternalException(previous: $e);
			}
			$lastConversationToken = $session->getAgencyConversationToken() ?? self::EMPTY_CONVERSATION_TOKEN;

			// e.g. a confirmation sent from another tab after the run was cancelled
			if ($agencyConfirm !== 0 && $session->getAgencyPendingActions() === null) {
				throw new BadRequestException('no_pending_actions');
			}

			if ($session->getAssignmentId() !== null) {
				// a scheduled task run that waits for its actions to be answered goes on the way it started,
				// anything else (e.g. a retry) starts fresh like a run does, not in the previous run's conversation
				$assignmentToken = $session->getAgencyPendingActions() !== null ? $lastConversationToken : self::EMPTY_CONVERSATION_TOKEN;
				return $this->scheduleAssignmentAgencyTask($userId, $lastUserMessage->getContent(), $agencyConfirm, $assignmentToken, $sessionId);
			}

			$lastAttachments = $lastUserMessage->jsonSerialize()['attachments'];
			$audioAttachment = $lastAttachments[0] ?? null;
			$isContextAgentAudioAvailable = $this->isContextAgentAudioAvailable();
			if ($audioAttachment !== null
				&& isset($audioAttachment['type'])
				&& $audioAttachment['type'] === 'Audio'
				&& $isContextAgentAudioAvailable
			) {
				// audio agency
				$fileId = $audioAttachment['file_id'];
				$taskId = $this->scheduleAgencyAudioTask($userId, $fileId, $agencyConfirm, $lastConversationToken, $sessionId, $lastUserMessage->getId());
			} elseif ($this->isMultimodalContextAgentAvailable()) {
				// multimodal agency
				$prompt = $lastUserMessage->getContent();
				$inputAttachments = array_map(static function (array $attachment) {
					return $attachment['file_id'];
				}, $lastAttachments);
				$taskId = $this->scheduleAgencyMultimodalTask($userId, $prompt, $agencyConfirm, $lastConversationToken, $sessionId, $inputAttachments);
			} else {
				// classic agency
				$prompt = $lastUserMessage->getContent();
				$taskId = $this->scheduleAgencyTask($userId, $prompt, $agencyConfirm, $lastConversationToken, $sessionId);
			}
		} else {
			// classic chat
			$systemPrompt = $this->getSessionSystemPrompt($sessionId);
			try {
				$history = $this->getRawLastMessages($sessionId);
			} catch (Exception|AppConfigTypeConflictException $e) {
				throw new InternalException(previous: $e);
			}
			$lastUserMessage = null;
			while ($history !== []) {
				$lastUserMessage = array_pop($history);
				if ($lastUserMessage !== null && $lastUserMessage->getRole() === Message::ROLE_HUMAN) {
					break;
				}
			}
			if (!$lastUserMessage instanceof Message || $lastUserMessage->getRole() !== Message::ROLE_HUMAN) {
				throw new NotFoundException($this->l10n->t('No human message found in this session'));
			}

			$lastAttachments = $lastUserMessage->jsonSerialize()['attachments'];
			$audioAttachment = $lastAttachments[0] ?? null;
			$isAudioToAudioAvailable = $this->isContextAgentAudioAvailable();
			if ($audioAttachment !== null
				&& isset($audioAttachment['type'])
				&& $audioAttachment['type'] === 'Audio'
				&& $isAudioToAudioAvailable
			) {
				// for an audio chat task, let's try to get the remote audio IDs for all the previous audio messages
				$history = $this->getAudioHistory($history);
				$fileId = $audioAttachment['file_id'];
				$taskId = $this->scheduleAudioChatTask($userId, $fileId, $systemPrompt, $history, $sessionId, $lastUserMessage->getId());
			} else {
				if ($this->isMultimodalChatAvailable()) {
					// for a multimodal chat also attachments need to be added to the history
					$historyMessages = array_map(static function (Message $message) {
						$attachments = $message->jsonSerialize()['attachments'];
						$content = array_map(static function (array $attachment) {
							$newAttachment = ['type' => 'file', 'file_id' => $attachment['file_id']];
							if (isset($attachment['ocp_task_id'])) {
								$newAttachment['ocp_task_id'] = $attachment['ocp_task_id'];
							}
							return $newAttachment;
						}, $attachments);
						$content[] = [
							'type' => 'text',
							'text' => $message->getContent(),
						];
						return json_encode([
							'role' => $message->getRole(),
							'content' => $content,
						]);
					}, $history);
					$lastAttachments = array_map(static function (array $attachment) {
						return $attachment['file_id'];
					}, $lastAttachments);
					$taskId = $this->scheduleMultimodalChatTask($userId, $lastUserMessage->getContent(), $systemPrompt, $historyMessages, $sessionId, $lastAttachments);
				} else {
					// for a text chat task only use text in the history
					$historyMessages = array_map(static function (Message $message) {
						return json_encode([
							'role' => $message->getRole(),
							'content' => $message->getContent(),
						]);
					}, $history);
					$taskId = $this->scheduleLLMChatTask($userId, $lastUserMessage->getContent(), $systemPrompt, $historyMessages, $sessionId);
				}
			}
		}
		return $taskId;
	}

	/**
	 * @throws InternalException
	 * @throws BadRequestException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function scheduleAssignmentMessageGeneration(?string $userId, int $sessionId): int {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		try {
			$sessionExists = $this->sessionMapper->exists($userId, $sessionId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!$sessionExists) {
			throw new NotFoundException($this->l10n->t('Session not found'));
		}

		if (!$this->isContextAgentAvailable()) {
			throw new BadRequestException('context_agent_not_available');
		}
		try {
			$lastUserMessage = $this->messageMapper->getLastHumanMessage($sessionId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('No user message found in this session'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}

		try {
			$session = $this->sessionMapper->getUserSession($userId, $sessionId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Session not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		// We reset the context for each interaction, because this is an assignment,
		// the assistant does not remember things between assignment runs
		return $this->scheduleAssignmentAgencyTask($userId, $lastUserMessage->getContent(), 0, self::EMPTY_CONVERSATION_TOKEN, $sessionId);
	}

	/**
	 * Schedule a step of an assignment run: its start or its continuation after a confirmation
	 *
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function scheduleAssignmentAgencyTask(string $userId, string $prompt, int $confirmation, string $conversationToken, int $sessionId): int {
		// classic agency
		// The chat user instructions are meant for interactive chats (e.g. asking for clarification),
		// an assignment runs unattended with its own prompt and gets the scheduled task instructions instead.
		// They are built at every run so that changes to the settings apply to existing assignments.
		$user = $this->userManager->get($userId);
		$assignmentInstructions = $this->getInstructions($userId, $user, 'assignment');
		return $this->scheduleAgencyTask($userId, $prompt, $confirmation, $conversationToken, $sessionId, userInstructions: $assignmentInstructions);
	}

	/**
	 * Cancel an assignment run that waits for the user to confirm its actions
	 *
	 * Asking the agent to go on without the actions would leave an unattended run to try them again,
	 * and an assignment run is not continued by the next one anyway, so the run just ends.
	 *
	 * @return Message The message telling the user that the run was cancelled
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function cancelAssignmentRun(?string $userId, int $sessionId): Message {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		try {
			$session = $this->sessionMapper->getUserSession($userId, $sessionId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Session not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		if ($session->getAssignmentId() === null) {
			throw new BadRequestException('not_an_assignment');
		}
		if ($session->getAgencyPendingActions() === null) {
			throw new BadRequestException('no_pending_actions');
		}
		$this->checkIfSessionIsThinking($userId, 'chatty-llm:' . $sessionId);

		$session->setAgencyConversationToken(null);
		$session->setAgencyPendingActions(null);
		try {
			// if the user cannot be told, the run keeps waiting for its confirmation as before
			return $this->atomic(function () use ($userId, $sessionId, $session): Message {
				$this->sessionMapper->update($session);
				return $this->createMessage(
					$userId,
					$sessionId,
					Message::ROLE_ASSISTANT,
					$this->l10n->t('This run was cancelled. The next run starts as scheduled.'),
				);
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException|\JsonException
	 */
	public function scheduleTitleGeneration(?string $userId, int $sessionId): int {
		if ($userId === null) {
			throw new UnauthorizedException($this->l10n->t('Unauthorized'));
		}
		try {
			$sessionExists = $this->sessionMapper->exists($userId, $sessionId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if (!$sessionExists) {
			throw new NotFoundException($this->l10n->t('Session not found'));
		}

		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new InternalException($this->l10n->t('User not found'));
		}

		$userInstructions = $this->getTitleInstructions($user->getDisplayName());

		try {
			$history = $this->getRawLastMessages($sessionId);
		} catch (Exception|AppConfigTypeConflictException $e) {
			throw new InternalException(previous: $e);
		}
		// history is a list of JSON strings
		$history = array_map(static function (Message $message) {
			return json_encode([
				'role' => $message->getRole(),
				'content' => $message->getContent(),
			], JSON_THROW_ON_ERROR);
		}, $history);
		return $this->scheduleLLMChatTask($userId, $userInstructions, $userInstructions, $history, $sessionId, false);
	}

	/**
	 * Extract the title from the output of a title generation task
	 *
	 * @param string|null $userId The owner of the task
	 * @param string $output The raw task output
	 * @return string The title, can be empty
	 */
	public function cleanGeneratedTitle(?string $userId, string $output): string {
		$user = $userId === null ? null : $this->userManager->get($userId);
		if ($user !== null) {
			// some models repeat the instructions
			$output = str_replace($this->getTitleInstructions($user->getDisplayName()), '', $output);
		}
		$output = str_replace('"', '', $output);
		$output = explode(PHP_EOL, trim($output))[0];
		return $this->truncateTitle(trim($output));
	}

	/**
	 * Limit the length of a session title so it fits in the title column
	 */
	public function truncateTitle(string $title): string {
		return mb_strlen($title) > self::MAX_TITLE_LENGTH
			? mb_substr($title, 0, self::MAX_TITLE_LENGTH) . '...'
			: $title;
	}

	/**
	 * Whether a title is generated automatically after the first message of a chat session.
	 * Admins can disable it since it costs an extra LLM call per session.
	 * Manual title generation is always available.
	 */
	public function isAutoTitleGenerationEnabled(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, 'chat_auto_title_enabled', '1', lazy: true) === '1';
	}

	private function getTitleInstructions(string $userDisplayName): string {
		$userInstructions = $this->appConfig->getValueString(
			Application::APP_ID,
			'chat_user_instructions_title',
			Application::CHAT_USER_INSTRUCTIONS_TITLE,
			lazy: true,
		) ?: Application::CHAT_USER_INSTRUCTIONS_TITLE;
		return str_replace('{user}', $userDisplayName, $userInstructions);
	}

	public function isContextAgentAvailable(): bool {
		if (!class_exists('OCP\\TaskProcessing\\TaskTypes\\ContextAgentInteraction')) {
			return false;
		}
		return in_array(\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID, $this->taskProcessingManager->getAvailableTaskTypeIds());
	}

	public function isContextAgentAudioAvailable(): bool {
		if (!class_exists('OCP\\TaskProcessing\\TaskTypes\\ContextAgentAudioInteraction')) {
			return false;
		}
		return in_array(\OCP\TaskProcessing\TaskTypes\ContextAgentAudioInteraction::ID, $this->taskProcessingManager->getAvailableTaskTypeIds());
	}

	public function isMultimodalChatAvailable(): bool {
		if (!class_exists('OCP\\TaskProcessing\\TaskTypes\\MultimodalChatWithTools')) {
			return false;
		}
		return in_array(\OCP\TaskProcessing\TaskTypes\MultimodalChatWithTools::ID, $this->taskProcessingManager->getAvailableTaskTypeIds());
	}

	public function isMultimodalContextAgentAvailable(): bool {
		if (!class_exists('OCP\\TaskProcessing\\TaskTypes\\MultimodalContextAgentInteraction')) {
			return false;
		}
		return in_array(\OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction::ID, $this->taskProcessingManager->getAvailableTaskTypeIds());
	}

	/**
	 * Build the instructions for chat or for scheduled tasks (assignments):
	 * the admin's instructions for both, then the admin's instructions for this scope,
	 * then (if allowed by the admin) the user's own instructions for both and for this scope.
	 * The user's instructions come last and must not override the admin's.
	 *
	 * Scheduled tasks additionally end with a hardcoded instruction to write in the user's UI language,
	 * since there is no user message in the conversation whose language could be detected.
	 * It comes last and only applies if no other language was requested, so that it does not override
	 * a language asked for by the admin's or the user's instructions.
	 *
	 * @param 'chat'|'assignment' $scope
	 */
	private function getInstructions(string $userId, ?IUser $user, string $scope, string $context = ''): string {
		if ($scope === 'chat') {
			$adminScopeInstructions = ($this->appConfig->getValueString(Application::APP_ID, 'chat_user_instructions', Application::CHAT_USER_INSTRUCTIONS, lazy: true) ?: Application::CHAT_USER_INSTRUCTIONS);
		} else {
			$adminScopeInstructions = ($this->appConfig->getValueString(Application::APP_ID, 'assignment_user_instructions', Application::ASSIGNMENT_USER_INSTRUCTIONS, lazy: true) ?: Application::ASSIGNMENT_USER_INSTRUCTIONS);
		}
		$adminInstructions = self::joinInstructions([
			$this->appConfig->getValueString(Application::APP_ID, 'common_user_instructions', '', lazy: true),
			$adminScopeInstructions,
		]);
		$adminInstructions = str_replace('{user}', $user?->getDisplayName() ?? $userId, $adminInstructions);

		$personalInstructions = '';
		$personalInstructionsEnabled = $this->appConfig->getValueString(Application::APP_ID, 'chat_personal_instructions_enabled', '0', lazy: true) === '1';
		if ($personalInstructionsEnabled) {
			$personalInstructions = self::joinInstructions([
				$this->config->getUserValue($userId, Application::APP_ID, 'common_personal_instructions', ''),
				$this->config->getUserValue($userId, Application::APP_ID, $scope . '_personal_instructions', ''),
			]);
		}

		return self::joinInstructions([
			$adminInstructions,
			$context,
			$personalInstructions !== '' ? Application::PERSONAL_INSTRUCTIONS_PREAMBLE . "\n\n" . $personalInstructions : '',
			$scope === 'assignment' ? $this->getUserLanguageInstructions($user) : '',
		]);
	}

	/**
	 * Instruct the model to write in the language the user has configured for the Nextcloud UI
	 */
	private function getUserLanguageInstructions(?IUser $user): string {
		$languageCode = $this->l10nFactory->getUserLanguage($user);
		// e.g. "German (de)", or just the code if the intl extension is missing or does not know it
		$languageName = class_exists(\Locale::class) ? \Locale::getDisplayLanguage($languageCode, 'en') : '';
		$language = $languageName !== '' && $languageName !== $languageCode
			? $languageName . ' (' . $languageCode . ')'
			: $languageCode;
		return 'If no output language has been requested in the task or in the instructions above, write your output in ' . $language . ', which is the language the user has set for their user interface.';
	}

	/**
	 * @param list<string> $parts
	 */
	private static function joinInstructions(array $parts): string {
		return implode("\n\n", array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
	}

	/**
	 * Get the user instructions stored as the system message of the session (empty string if there is none)
	 *
	 * @throws InternalException
	 */
	private function getSessionSystemPrompt(int $sessionId): string {
		try {
			$firstMessage = $this->messageMapper->getFirstNMessages($sessionId, 1, Message::ROLE_SYSTEM);
			return $firstMessage->getContent();
		} catch (DoesNotExistException $e) {
			$this->logger->info('No system message found in the session', ['exception' => $e, 'sessionId' => $sessionId]);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		return '';
	}

	/**
	 * Pass the session's user instructions to an agency task if its provider supports them.
	 * The agent appends them to its own system prompt, they do not replace it.
	 * If they cannot be read, the task is scheduled without them.
	 */
	private function addAgencyUserInstructions(array &$taskInput, array $optionalInputShape, int $sessionId): void {
		if (!isset($optionalInputShape['user_instructions'])) {
			return;
		}
		try {
			$userInstructions = $this->getSessionSystemPrompt($sessionId);
		} catch (InternalException $e) {
			$this->logger->warning('Could not get the user instructions of the session, the agent will run without them', ['exception' => $e, 'sessionId' => $sessionId]);
			return;
		}
		if ($userInstructions !== '') {
			$taskInput['user_instructions'] = $userInstructions;
		}
	}

	private function getAudioHistory(array $history): array {
		// history is a list of JSON strings
		// The content is the remote audio ID (or the transcription as fallback)
		// We only use the audio ID for assistant messages, if we have one and if it's not expired
		// The audio ID is found in integration_openai's AudioToAudioChat response for example
		// It is an optional output of AudioToAudioChat tasks
		return array_map(static function (Message $message) {
			$entry = [
				'role' => $message->getRole(),
			];
			$attachments = $message->jsonSerialize()['attachments'];
			if ($message->getRole() === Message::ROLE_ASSISTANT
				&& count($attachments) > 0
				&& $attachments[0]['type'] === 'Audio'
				&& isset($attachments[0]['remote_audio_id'])
			) {
				if (!isset($attachments[0]['remote_audio_expires_at'])
					|| time() < $attachments[0]['remote_audio_expires_at']
				) {
					$entry['audio'] = ['id' => $attachments[0]['remote_audio_id']];
					return json_encode($entry);
				}
			}

			$entry['content'] = $message->getContent();
			return json_encode($entry);
		}, $history);
	}

	/**
	 * Get the last N messages (assistant and user messages, avoid initial system prompt) as an array
	 *
	 * @param integer $sessionId
	 * @return array<Message>
	 * @throws AppConfigTypeConflictException
	 * @throws \OCP\DB\Exception
	 */
	private function getRawLastMessages(int $sessionId): array {
		$lastNMessages = (int)$this->appConfig->getValueString(Application::APP_ID, 'chat_last_n_messages', '10', lazy: true);
		$messages = $this->messageMapper->getMessages($sessionId, 0, $lastNMessages);

		if (!empty($messages) && $messages[0]->getRole() === Message::ROLE_SYSTEM) {
			array_shift($messages);
		}
		return $messages;
	}

	/**
	 * @param string|null $userId
	 * @param string $customId
	 * @return void
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function checkIfSessionIsThinking(?string $userId, string $customId): void {
		try {
			$tasks = $this->taskProcessingManager->getUserTasksByApp($userId, Application::APP_ID . ':chatty-llm', $customId);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			throw new BadRequestException('task_query_failed', previous: $e);
		} catch (\JsonException $e) {
			throw new InternalException(previous: $e);
		}
		$tasks = array_filter($tasks, static function (Task $task) {
			return $task->getStatus() === Task::STATUS_RUNNING || $task->getStatus() === Task::STATUS_SCHEDULED;
		});
		// prevent scheduling multiple llm tasks simultaneously for one session
		if (!empty($tasks)) {
			throw new BadRequestException('session_already_thinking');
		}
	}

	/**
	 * Schedule a Chat task
	 *
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function scheduleLLMChatTask(
		?string $userId,
		string $newPrompt,
		string $systemPrompt,
		array $history,
		int $sessionId,
		bool $isMessage = true,
	): int {
		$customId = ($isMessage
				? 'chatty-llm:'
				: 'chatty-title:') . $sessionId;
		$this->checkIfSessionIsThinking($userId, $customId);
		$input = [
			'input' => $newPrompt,
			'system_prompt' => $systemPrompt,
			'history' => $history,
		];
		if (isset($this->taskProcessingManager->getAvailableTaskTypes()[TextToTextChat::ID]['optionalInputShape']['memories'])) {
			$input['memories'] = $this->sessionSummaryService->getMemories($userId);
		}
		$task = new Task(TextToTextChat::ID, $input, Application::APP_ID . ':chatty-llm', $userId, $customId);
		/** @psalm-suppress UndefinedMethod */
		$task->setPreferStreaming(true);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (PreConditionNotMetException $e) {
			throw new BadRequestException('pre_condition_not_met', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\UnauthorizedException $e) {
			throw new BadRequestException('unauthorized', previous: $e);
		} catch (ValidationException $e) {
			throw new BadRequestException('validation_failed', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalException(previous: $e);
		}
		return $task->getId() ?? 0;
	}

	/**
	 * Schedule a Multimodal Chat task
	 *
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function scheduleMultimodalChatTask(
		?string $userId,
		string $content,
		string $systemPrompt,
		array $history,
		int $sessionId,
		array $attachmentsHistory,
	): int {
		$customId = 'chatty-llm:' . $sessionId;
		$this->checkIfSessionIsThinking($userId, $customId);
		$input = [
			'input' => $content,
			'system_prompt' => $systemPrompt,
			'history' => $history,
			'input_attachments' => $attachmentsHistory,
			'tools' => '[]', // Empty tools as there is not a non tools version
			'tool_message' => '',
		];
		/** @psalm-suppress UndefinedClass */
		$task = new Task(\OCP\TaskProcessing\TaskTypes\MultimodalChatWithTools::ID, $input, Application::APP_ID . ':chatty-llm', $userId, $customId);
		/** @psalm-suppress UndefinedMethod */
		$task->setPreferStreaming(true);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (PreConditionNotMetException $e) {
			throw new BadRequestException('pre_condition_not_met', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\UnauthorizedException $e) {
			throw new BadRequestException('unauthorized', previous: $e);
		} catch (ValidationException $e) {
			throw new BadRequestException('validation_failed', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalException(previous: $e);
		}
		return $task->getId() ?? 0;
	}

	/**
	 * Schedule an agency chat task
	 *
	 * @param string|null $userInstructions Instructions to pass to the agent, null to use the ones stored in the session
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function scheduleAgencyTask(
		?string $userId,
		string $content,
		int $confirmation,
		string $conversationToken,
		int $sessionId,
		?string $userInstructions = null,
	): int {
		$customId = 'chatty-llm:' . $sessionId;
		$this->checkIfSessionIsThinking($userId, $customId);
		$taskInput = [
			'input' => $content,
			'confirmation' => $confirmation,
			'conversation_token' => $conversationToken,
		];
		/** @psalm-suppress UndefinedClass */
		$optionalInputShape = $this->taskProcessingManager->getAvailableTaskTypes()[\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID]['optionalInputShape'] ?? [];
		if (isset($optionalInputShape['memories'])) {
			$taskInput['memories'] = $this->sessionSummaryService->getMemories($userId);
		}
		if ($userInstructions === null) {
			// use the instructions stored in the session
			$this->addAgencyUserInstructions($taskInput, $optionalInputShape, $sessionId);
		} elseif ($userInstructions !== '' && isset($optionalInputShape['user_instructions'])) {
			$taskInput['user_instructions'] = $userInstructions;
		}
		/** @psalm-suppress UndefinedClass */
		$task = new Task(
			\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID,
			$taskInput,
			Application::APP_ID . ':chatty-llm',
			$userId,
			$customId
		);
		/** @psalm-suppress UndefinedMethod */
		$task->setPreferStreaming(true);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (PreConditionNotMetException $e) {
			throw new BadRequestException('pre_condition_not_met', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\UnauthorizedException $e) {
			throw new BadRequestException('unauthorized', previous: $e);
		} catch (ValidationException $e) {
			throw new BadRequestException('validation_failed', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalException(previous: $e);
		}
		return $task->getId() ?? 0;
	}

	/**
	 * Schedule a multimodal agency chat task
	 *
	 * @param list<int> $inputAttachments
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function scheduleAgencyMultimodalTask(
		?string $userId,
		string $content,
		int $confirmation,
		string $conversationToken,
		int $sessionId,
		array $inputAttachments,
	): int {
		$customId = 'chatty-llm:' . $sessionId;
		$this->checkIfSessionIsThinking($userId, $customId);
		$taskInput = [
			'input' => $content,
			'input_attachments' => $inputAttachments,
			'confirmation' => $confirmation,
			'conversation_token' => $conversationToken,
		];
		$taskInput['memories'] = $this->sessionSummaryService->getMemories($userId);
		/** @psalm-suppress UndefinedClass */
		$optionalInputShape = $this->taskProcessingManager->getAvailableTaskTypes()[\OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction::ID]['optionalInputShape'] ?? [];
		$this->addAgencyUserInstructions($taskInput, $optionalInputShape, $sessionId);
		/** @psalm-suppress UndefinedClass */
		$task = new Task(
			\OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction::ID,
			$taskInput,
			Application::APP_ID . ':chatty-llm',
			$userId,
			$customId
		);
		/** @psalm-suppress UndefinedMethod */
		$task->setPreferStreaming(true);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (PreConditionNotMetException $e) {
			throw new BadRequestException('pre_condition_not_met', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\UnauthorizedException $e) {
			throw new BadRequestException('unauthorized', previous: $e);
		} catch (ValidationException $e) {
			throw new BadRequestException('validation_failed', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalException(previous: $e);
		}
		return $task->getId() ?? 0;
	}

	/**
	 * Schedule an audio chat task
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function scheduleAudioChatTask(
		?string $userId,
		int $audioFileId,
		string $systemPrompt,
		array $history,
		int $sessionId,
		int $queryMessageId,
	): int {
		$customId = 'chatty-llm:' . $sessionId . ':' . $queryMessageId;
		$this->checkIfSessionIsThinking($userId, $customId);
		$input = [
			'input' => $audioFileId,
			'system_prompt' => $systemPrompt,
			'history' => $history,
		];
		/** @psalm-suppress UndefinedClass */
		if (isset($this->taskProcessingManager->getAvailableTaskTypes()[\OCP\TaskProcessing\TaskTypes\AudioToAudioChat::ID]['optionalInputShape']['memories'])) {
			$input['memories'] = $this->sessionSummaryService->getMemories($userId);
		}
		/** @psalm-suppress UndefinedClass */
		$task = new Task(
			\OCP\TaskProcessing\TaskTypes\AudioToAudioChat::ID,
			$input,
			Application::APP_ID . ':chatty-llm',
			$userId,
			$customId,
		);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (PreConditionNotMetException $e) {
			throw new BadRequestException('pre_condition_not_met', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\UnauthorizedException $e) {
			throw new BadRequestException('unauthorized', previous: $e);
		} catch (ValidationException $e) {
			throw new BadRequestException('validation_failed', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalException(previous: $e);
		}
		return $task->getId() ?? 0;
	}

	/**
	 * Schedule an agency audio chat task
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	private function scheduleAgencyAudioTask(
		?string $userId,
		int $audioFileId,
		int $confirmation,
		string $conversationToken,
		int $sessionId,
		int $queryMessageId,
	): int {
		$customId = 'chatty-llm:' . $sessionId . ':' . $queryMessageId;
		$this->checkIfSessionIsThinking($userId, $customId);
		$taskInput = [
			'input' => $audioFileId,
			'confirmation' => $confirmation,
			'conversation_token' => $conversationToken,
		];
		/** @psalm-suppress UndefinedClass */
		$optionalInputShape = $this->taskProcessingManager->getAvailableTaskTypes()[\OCP\TaskProcessing\TaskTypes\ContextAgentAudioInteraction::ID]['optionalInputShape'] ?? [];
		if (isset($optionalInputShape['memories'])) {
			$taskInput['memories'] = $this->sessionSummaryService->getMemories($userId);
		}
		$this->addAgencyUserInstructions($taskInput, $optionalInputShape, $sessionId);
		/** @psalm-suppress UndefinedClass */
		$task = new Task(
			\OCP\TaskProcessing\TaskTypes\ContextAgentAudioInteraction::ID,
			$taskInput,
			Application::APP_ID . ':chatty-llm',
			$userId,
			$customId
		);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (PreConditionNotMetException $e) {
			throw new BadRequestException('pre_condition_not_met', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\UnauthorizedException $e) {
			throw new BadRequestException('unauthorized', previous: $e);
		} catch (ValidationException $e) {
			throw new BadRequestException('validation_failed', previous: $e);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalException(previous: $e);
		}
		return $task->getId() ?? 0;
	}
}
