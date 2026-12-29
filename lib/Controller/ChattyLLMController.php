<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\MessagePersistence;
use OCA\Assistant\Db\ChattyLLM\MessagePersistenceMapper;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\ResponseDefinitions;
use OCA\Assistant\Service\AgencyActionService;
use OCA\Assistant\Service\AgentMemoriesService;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\ForbiddenException;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\RegenerationRefusedException;
use OCA\Assistant\Service\UnauthorizedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\TaskProcessing\Exception\NotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type AssistantChatSession from ResponseDefinitions
 * @psalm-import-type AssistantChatMessage from ResponseDefinitions
 * @psalm-import-type AssistantChatAgencyMessage from ResponseDefinitions
 * @psalm-import-type AssistantChatSessionCheck from ResponseDefinitions
 * @psalm-import-type AssistantChatSearchMatch from ResponseDefinitions
 */
class ChattyLLMController extends OCSController {
	/**
	 * Grace period after a task ended during which check_generation keeps
	 * reporting 417 while the message is not stored yet: covers a listener
	 * that never ran or died before writing its persistence record. While the
	 * record exists its own bound applies.
	 */
	private const int MESSAGE_PERSISTENCE_GRACE_SECONDS = 300;

	public function __construct(
		string $appName,
		IRequest $request,
		private SessionMapper $sessionMapper,
		private MessageMapper $messageMapper,
		private MessagePersistenceMapper $messagePersistenceMapper,
		private IL10N $l10n,
		private LoggerInterface $logger,
		private ITaskProcessingManager $taskProcessingManager,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private ?string $userId,
		private ChatService $chatService,
		private AgentSkillsService $agentSkillsService,
		private AgentMemoriesService $agentMemoriesService,
		private AgencyActionService $agencyActionService,
	) {
		parent::__construct($appName, $request);
	}

	private function improveAgencyActionNames(array $actions): array {
		return array_map(function ($action) {
			if (isset($action->name)) {
				$icon = $this->agencyActionService->getActionIcon($action->name);
				$title = $this->agencyActionService->getActionTitle($action->name);
				if ($icon !== null) {
					$action->icon = $icon;
				}
				if ($title !== null) {
					$action->name = $title;
				}
			}
			return $action;
		}, $actions);
	}

	private function messageToJson(Message $message, int $sessionId): array {
		$jsonMessage = $message->jsonSerialize();
		$session = $this->sessionMapper->getUserSession($this->userId, $sessionId);
		$jsonMessage['sessionAgencyPendingActions'] = $session->getAgencyPendingActions();
		if ($jsonMessage['sessionAgencyPendingActions'] !== null) {
			$jsonMessage['sessionAgencyPendingActions'] = json_decode($jsonMessage['sessionAgencyPendingActions']);
			$jsonMessage['sessionAgencyPendingActions'] = $this->improveAgencyActionNames($jsonMessage['sessionAgencyPendingActions']);
		}
		return $jsonMessage;
	}

	/**
	 * Create chat session
	 *
	 * Create a new chat session, add a system message with user instructions
	 *
	 * @param ?int $timestamp The session creation date
	 * @param ?string $title The session title
	 * @return JSONResponse<Http::STATUS_OK, array{session: AssistantChatSession}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 * @throws AppConfigTypeConflictException
	 *
	 * 200: Chat session has been successfully created
	 * 401: User is either not logged in or not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function newSession(?int $timestamp = null, ?string $title = null): JSONResponse {
		try {
			$session = $this->chatService->createChatSession($this->userId, $timestamp, $title);
			return new JSONResponse([
				'session' => $session->jsonSerialize(),
			]);
		} catch (InternalException $e) {
			$this->logger->warning('Failed to create a chat session', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to create a chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('Unauthorized')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Create chat session from a message
	 *
	 * Create a new chat session that starts with a copy of an assistant message of another session
	 *
	 * @param int $sessionId The ID of the session that contains the message
	 * @param int $messageId The ID of the assistant message
	 * @return JSONResponse<Http::STATUS_OK, array{session: AssistantChatSession}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Chat session has been successfully created
	 * 400: The message is not an assistant message
	 * 401: User is either not logged in or not found
	 * 404: The session or the message was not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function newSessionFromMessage(int $sessionId, int $messageId): JSONResponse {
		try {
			$session = $this->chatService->createSessionFromMessage($this->userId, $sessionId, $messageId);
			return new JSONResponse([
				'session' => $session->jsonSerialize(),
			]);
		} catch (InternalException $e) {
			$this->logger->warning('Failed to create a chat session from a message', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to create a chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('Unauthorized')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Update session title
	 *
	 * Update the title of a chat session
	 *
	 * @param integer $sessionId The chat session ID
	 * @param string $title The new chat session title
	 * @return JSONResponse<Http::STATUS_OK, list{}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The title has been updated successfully
	 * 404: Session not found
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function updateSessionTitle(int $sessionId, string $title): JSONResponse {
		try {
			$this->chatService->updateSession($this->userId, $sessionId, $title);
			return new JSONResponse();
		} catch (InternalException  $e) {
			$this->logger->warning('Failed to update the chat session', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to update the chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $this->l10n->t('Session not found')], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('Unauthorized')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Update session
	 *
	 * @param integer $sessionId The chat session ID
	 * @param string|null $title The new chat session title
	 * @param bool|null $is_remembered The new is_remembered status: Whether to remember the insights from this chat session across all chat session
	 * @return JSONResponse<Http::STATUS_OK, list{}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: The title has been updated successfully
	 * 404: The session was not found
	 * 401: User is not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function updateChatSession(int $sessionId, ?string $title = null, ?bool $is_remembered = null): JSONResponse {
		try {
			$this->chatService->updateSession($this->userId, $sessionId, $title, $is_remembered);
			return new JSONResponse();
		} catch (InternalException $e) {
			$this->logger->warning('Failed to update the chat session', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to update the chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException) {
			return new JSONResponse(['error' => $this->l10n->t('Could not find session')], Http::STATUS_NOT_FOUND);
		} catch (UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User is not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Delete a chat session
	 *
	 * Delete a chat session by ID
	 *
	 * @param integer $sessionId The session ID
	 * @return JSONResponse<Http::STATUS_OK, list{}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: The session has been deleted successfully
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function deleteSession(int $sessionId): JSONResponse {
		try {
			// we don't delete the tasks
			$this->chatService->deleteSession($this->userId, $sessionId);
			return new JSONResponse();
		} catch (InternalException $e) {
			$this->logger->warning('Failed to delete the chat session', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to delete the chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Delete chat sessions
	 *
	 * Delete several chat sessions by ID
	 *
	 * @param list<int> $sessionIds The session IDs
	 * @return JSONResponse<Http::STATUS_OK, list{}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
	 *
	 * 200: The sessions have been deleted successfully
	 * 400: The list of session IDs is empty or invalid
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function deleteSessions(array $sessionIds): JSONResponse {
		if ($sessionIds === []) {
			return new JSONResponse(['error' => $this->l10n->t('Invalid session IDs')], Http::STATUS_BAD_REQUEST);
		}
		try {
			// we don't delete the tasks
			$this->chatService->deleteSessions($this->userId, $sessionIds);
			return new JSONResponse();
		} catch (InternalException $e) {
			$this->logger->warning('Failed to delete the chat sessions', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to delete the chat sessions')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Get chat sessions
	 *
	 * Get all chat sessions for the current user
	 *
	 * @param bool|null $isAssignment Whether to get only the sessions for assignments (true) or not (false) defaults to false
	 * @return JSONResponse<Http::STATUS_OK, list<AssistantChatSession>, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: The session list has been obtained successfully
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function getSessions(?bool $isAssignment = false): JSONResponse {
		try {
			$sessions = $this->chatService->getSessionsForUser($this->userId, $isAssignment);
			/** @var list<AssistantChatSession> $serializedSessions */
			$serializedSessions = array_map(static function ($session) {
				return $session->jsonSerialize();
			}, $sessions);
			return new JSONResponse($serializedSessions);
		} catch (InternalException $e) {
			$this->logger->warning('Failed to get chat sessions', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to get chat sessions')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Search chat messages
	 *
	 * Count the messages of each of the current user's chat sessions matching the search query, and get the newest matching message
	 *
	 * @param string $query Text to search for in the message contents (case-insensitive)
	 * @param bool $isAssignment Whether to search only the sessions for assignments (true) or not (false) defaults to false
	 * @return JSONResponse<Http::STATUS_OK, list<AssistantChatSearchMatch>, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
	 *
	 * 200: The sessions with matching messages and their number of matches have been obtained successfully
	 * 400: The search query is too short
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function searchMessages(string $query, bool $isAssignment = false): JSONResponse {
		try {
			$sessionMatches = $this->chatService->searchMessages($this->userId, $query, $isAssignment);
			$matches = [];
			foreach ($sessionMatches as $sessionId => $sessionMatch) {
				$matches[] = ['session_id' => $sessionId, 'count' => $sessionMatch['count'], 'last_match_id' => $sessionMatch['last_match_id']];
			}
			return new JSONResponse($matches);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (InternalException $e) {
			$this->logger->warning('Failed to search chat messages', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to search chat messages')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Add a message
	 *
	 * Add a new chat message to the session
	 *
	 * @param int $sessionId The chat session ID
	 * @param string $role Role of the message (human, assistant etc...)
	 * @param string $content Content of the message
	 * @param ?int $timestamp Date of the message
	 * @param ?list<array{type: string, file_id: int}> $attachments List of attachment objects
	 * @param bool $firstHumanMessage Is it the first human message of the session?
	 * @return JSONResponse<Http::STATUS_OK, AssistantChatMessage, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The session list has been obtained successfully
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: Message is malformed
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function newMessage(
		int $sessionId, string $role, string $content, ?int $timestamp = null, ?array $attachments = null, bool $firstHumanMessage = false,
	): JSONResponse {
		try {
			$message = $this->chatService->createMessage($this->userId, $sessionId, $role, $content, $timestamp, $attachments, $firstHumanMessage);
			return new JSONResponse($message->jsonSerialize());
		} catch (InternalException $e) {
			$this->logger->warning('Failed to add a chat message', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to add a chat message')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Get session messages
	 *
	 * Get chat messages for the session without the system message
	 *
	 * @param int $sessionId The session ID
	 * @param int $limit The max number of messages to return
	 * @param int $cursor The index of the first result to return
	 * @param string $filterByRole Only role to include in the response
	 * @return JSONResponse<Http::STATUS_OK, list<AssistantChatMessage>, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The message list has been successfully obtained
	 * 401: Not logged in
	 * 404: The session was not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function getMessages(int $sessionId, int $limit = 20, int $cursor = 0, string $filterByRole = ''): JSONResponse {
		try {
			$messages = $this->chatService->getSessionMessages($this->userId, $sessionId, $limit, $cursor, $filterByRole);
			return new JSONResponse(array_map(static function (Message $message) {
				return $message->jsonSerialize();
			}, $messages));
		} catch (InternalException $e) {
			$this->logger->warning('Failed to get chat messages', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to get chat messages')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Get a chat session as Markdown
	 *
	 * Get the Markdown document of a chat session, the same as when it is exported to a folder
	 *
	 * @param int $sessionId The session ID
	 * @return JSONResponse<Http::STATUS_OK, array{fileName: string, content: string}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: The Markdown document and a file name for it
	 * 401: Not logged in
	 * 404: The session was not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function getSessionExport(int $sessionId): JSONResponse {
		try {
			return new JSONResponse($this->chatService->getSessionExport($this->userId, $sessionId));
		} catch (InternalException $e) {
			$this->logger->error('Failed to get the Markdown of a chat session', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Error exporting chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Export a chat session
	 *
	 * Save a chat session as a Markdown file in a folder of the current user's files
	 *
	 * @param int $sessionId The session ID
	 * @param int $folderId The file ID of the folder to save the file in
	 * @return JSONResponse<Http::STATUS_OK, array{path: string}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: The session has been exported
	 * 400: The folder ID does not belong to a folder
	 * 401: Not logged in
	 * 403: No permission to write to the folder
	 * 404: The session or the folder was not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function exportSession(int $sessionId, int $folderId): JSONResponse {
		try {
			$exportPath = $this->chatService->exportSession($this->userId, $sessionId, $folderId);
			return new JSONResponse(['path' => $exportPath]);
		} catch (InternalException $e) {
			$this->logger->error('Failed to export chat session', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Error exporting chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (ForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Get a message
	 *
	 * Get a chat message in a session
	 *
	 * @param int $sessionId The session ID
	 * @param int $messageId The message ID
	 * @return JSONResponse<Http::STATUS_OK, AssistantChatMessage, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The message has been successfully obtained
	 * 401: Not logged in
	 * 404: The session or the message was not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function getMessage(int $sessionId, int $messageId): JSONResponse {
		try {
			$message = $this->chatService->getSessionMessage($this->userId, $sessionId, $messageId);
			return new JSONResponse($message->jsonSerialize());
		} catch (InternalException $e) {
			$this->logger->warning('Failed to get chat messages', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to get chat message')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Delete a message
	 *
	 * Delete a chat message by ID
	 *
	 * @param integer $messageId The message ID
	 * @param integer $sessionId The session ID
	 * @return JSONResponse<Http::STATUS_OK, list{}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The message has been successfully deleted
	 * 401: Not logged in
	 * 404: The session was not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function deleteMessage(int $messageId, int $sessionId): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->chatService->deleteSessionMessage($this->userId, $sessionId, $messageId);
			return new JSONResponse();
		} catch (InternalException $e) {
			$this->logger->warning('Failed to delete a chat message', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to delete a chat message')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Generate a new assistant message
	 *
	 * Schedule a task to generate a new message for a session
	 *
	 * @param integer $sessionId The session ID
	 * @param int $agencyConfirm Potential agency sensitive actions confirmation (1: accept, 0: reject)
	 * @return JSONResponse<Http::STATUS_OK, array{taskId: int}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 * @throws AppConfigTypeConflictException
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 *
	 * 200: The task has been successfully scheduled
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: Task was not scheduled
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function generateForSession(int $sessionId, int $agencyConfirm = 0): JSONResponse {
		try {
			$taskId = $this->chatService->scheduleMessageGeneration($this->userId, $sessionId, $agencyConfirm);
		} catch (InternalException $e) {
			$this->logger->warning('Failed to schedule message generation', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to schedule message generation')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}

		return new JSONResponse(['taskId' => $taskId]);
	}

	/**
	 * Cancel a scheduled task run
	 *
	 * End a scheduled task run that waits for its actions to be confirmed, instead of asking the agent to go on without them
	 *
	 * @param int $sessionId The session ID of the scheduled task
	 * @return JSONResponse<Http::STATUS_OK, AssistantChatMessage, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The run has been cancelled, the message telling so is returned
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: The session is no scheduled task, has no run waiting for a confirmation or is generating a message
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function cancelAssignmentRun(int $sessionId): JSONResponse {
		try {
			$message = $this->chatService->cancelAssignmentRun($this->userId, $sessionId);
			return new JSONResponse($message->jsonSerialize());
		} catch (InternalException $e) {
			$this->logger->warning('Failed to cancel the scheduled task run', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to cancel the scheduled task run')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
	}

	/**
	 * Regenerate response for a message
	 *
	 * Schedule a task to generate a replacement for the message with the given message ID.
	 * The original message is kept until the replacement has been generated successfully.
	 *
	 * @param int $sessionId The chat session ID
	 * @param int $messageId The chat message ID
	 * @return JSONResponse<Http::STATUS_OK, array{taskId: int}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, userFacingErrorMessage: string}, array{}>
	 * @throws AppConfigTypeConflictException
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws \OCP\DB\Exception
	 *
	 * 200: The task has been successfully scheduled
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: The message cannot be regenerated, e.g. because the session belongs to a scheduled task, or the task was not scheduled, the message is not deleted then
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function regenerateForSession(int $sessionId, int $messageId): JSONResponse {
		try {
			$taskId = $this->chatService->regenerateMessage($this->userId, $sessionId, $messageId);
			return new JSONResponse(['taskId' => $taskId]);
		} catch (InternalException $e) {
			$this->logger->warning('Failed to regenerate the message', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to regenerate the message')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		} catch (RegenerationRefusedException $e) {
			return new JSONResponse(['error' => $e->getMessage(), 'userFacingErrorMessage' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Check the status of a generation task. The value of slow_pickup will be set to true if the task is not being picked up.
	 *
	 * Used by the frontend to poll a generation task status. If the task succeeds, a new message is stored and returned.
	 *
	 * @param int $taskId The message generation task ID
	 * @param int $sessionId The chat session ID
	 * @return JSONResponse<Http::STATUS_OK, AssistantChatAgencyMessage, array{}>|JSONResponse<Http::STATUS_EXPECTATION_FAILED, array{task_status: int, slow_pickup: bool, task_output?: array<string, list<numeric|string>|numeric|string>|null}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, task_status?: int, userFacingErrorMessage?: ?string}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 * @throws \OCP\DB\Exception
	 *
	 * 200: The task was successful, a message has been generated
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: Task processing failed
	 * 417: The task is still running or has not been picked up yet
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function checkMessageGenerationTask(int $taskId, int $sessionId): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}

		$sessionExists = $this->sessionMapper->exists($this->userId, $sessionId);
		if (!$sessionExists) {
			return new JSONResponse(['error' => $this->l10n->t('Session not found')], Http::STATUS_NOT_FOUND);
		}

		try {
			$task = $this->taskProcessingManager->getUserTask($taskId, $this->userId);
		} catch (NotFoundException $e) {
			return new JSONResponse(['error' => 'task_not_found'], Http::STATUS_NOT_FOUND);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			return new JSONResponse(['error' => 'task_query_failed'], Http::STATUS_BAD_REQUEST);
		}
		if ($task->getStatus() === Task::STATUS_SUCCESSFUL) {
			try {
				$message = $this->messageMapper->getMessageByTaskId($sessionId, $taskId);
				// do not insert here, it is done by the listener
				return new JSONResponse($this->messageToJson($message, $sessionId));
			} catch (\OCP\DB\Exception $e) {
				$this->logger->warning('Failed to add a chat message into the DB', ['exception' => $e]);
				return new JSONResponse(['error' => $this->l10n->t('Failed to add a chat message into DB')], Http::STATUS_INTERNAL_SERVER_ERROR);
			} catch (DoesNotExistException $e) {
				// the listener tracks the persistence of the message in the
				// app's own table: a fresh pending record means its synchronous
				// post-processing is still running, its recorded outcome is
				// reported once its retries are exhausted
				try {
					$persistence = $this->messagePersistenceMapper->getByTaskId($taskId);
				} catch (DoesNotExistException) {
					$persistence = null;
				}
				if ($persistence !== null && $persistence->getSessionId() === $sessionId) {
					// a persistence the user stopped reads like a cancelled task:
					// the poller treats it as a clean stop, not a storage failure
					if ($persistence->getStatus() === MessagePersistence::STATUS_CANCELLED) {
						// a tombstone can outlive a store that committed around
						// it: the stored reply wins over the cancellation flag
						try {
							$message = $this->messageMapper->getMessageByTaskId($sessionId, $taskId);
							return new JSONResponse($this->messageToJson($message, $sessionId));
						} catch (DoesNotExistException) {
						}
						return new JSONResponse([
							'error' => 'task_failed_or_canceled',
							'task_status' => Task::STATUS_CANCELLED,
						], Http::STATUS_BAD_REQUEST);
					}
					$inProgress = $persistence->getStatus() === MessagePersistence::STATUS_PENDING
						&& time() - $persistence->getCreatedAt() <= MessagePersistence::PENDING_MAX_AGE_SECONDS;
					if ($inProgress) {
						return new JSONResponse(['task_status' => $task->getstatus()], Http::STATUS_EXPECTATION_FAILED);
					}
					$this->logger->warning('No chat message was stored for a successful task', [
						'taskId' => $taskId,
						'sessionId' => $sessionId,
						'persistenceStatus' => $persistence->getStatus(),
					]);
					return new JSONResponse([
						'error' => 'task_persistence_failed',
						'task_status' => $task->getstatus(),
						'userFacingErrorMessage' => $this->l10n->t('The generated response could not be stored'),
					], Http::STATUS_BAD_REQUEST);
				}
				// no record: the listener never ran or died before writing it,
				// so the bound stays on the task end
				$endedAt = $task->getEndedAt() ?? time();
				if (time() - $endedAt > self::MESSAGE_PERSISTENCE_GRACE_SECONDS) {
					// the record is removed by the transaction that stores the
					// message: a commit landing between the two lookups makes
					// both miss, so check the message once more
					try {
						$message = $this->messageMapper->getMessageByTaskId($sessionId, $taskId);
						return new JSONResponse($this->messageToJson($message, $sessionId));
					} catch (DoesNotExistException) {
					}
					// a worker may also have claimed the record between our two
					// reads: reporting a failure while it is still building the
					// reply would be wrong, so its outcome applies instead
					try {
						$persistence = $this->messagePersistenceMapper->getByTaskId($taskId);
						if ($persistence->getStatus() === MessagePersistence::STATUS_PENDING) {
							return new JSONResponse(['task_status' => $task->getstatus()], Http::STATUS_EXPECTATION_FAILED);
						}
						if ($persistence->getStatus() === MessagePersistence::STATUS_CANCELLED) {
							try {
								$message = $this->messageMapper->getMessageByTaskId($sessionId, $taskId);
								return new JSONResponse($this->messageToJson($message, $sessionId));
							} catch (DoesNotExistException) {
							}
							return new JSONResponse([
								'error' => 'task_failed_or_canceled',
								'task_status' => Task::STATUS_CANCELLED,
							], Http::STATUS_BAD_REQUEST);
						}
					} catch (DoesNotExistException) {
					}
					$this->logger->warning('No chat message was stored for a successful task', [
						'taskId' => $taskId,
						'sessionId' => $sessionId,
					]);
					return new JSONResponse([
						'error' => 'task_persistence_failed',
						'task_status' => $task->getstatus(),
						'userFacingErrorMessage' => $this->l10n->t('The generated response could not be stored'),
					], Http::STATUS_BAD_REQUEST);
				}
				$this->logger->debug('Task finished successfully but failed to find the chat message in the DB. It should be created soon.', ['exception' => $e]);
				return new JSONResponse(['task_status' => $task->getstatus()], Http::STATUS_EXPECTATION_FAILED);
			}
		} elseif ($task->getstatus() === Task::STATUS_RUNNING || $task->getstatus() === Task::STATUS_SCHEDULED) {
			$startTime = $task->getStartedAt() ?? time();
			$slowPickup = ($task->getScheduledAt() + (60 * 5)) < $startTime;
			$responsePayload = [
				'task_status' => $task->getstatus(),
				'slow_pickup' => $slowPickup,
			];
			if ($task->getstatus() === Task::STATUS_RUNNING) {
				$responsePayload['task_output'] = $task->getOutput();
			}
			return new JSONResponse($responsePayload, Http::STATUS_EXPECTATION_FAILED);
		} elseif ($task->getstatus() === Task::STATUS_FAILED || $task->getstatus() === Task::STATUS_CANCELLED) {
			return new JSONResponse([
				'error' => 'task_failed_or_canceled',
				'task_status' => $task->getstatus(),
				'userFacingErrorMessage' => $task->getUserFacingErrorMessage(),
			], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['error' => 'unknown_error', 'task_status' => $task->getstatus()], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Stop the message persistence of a finished task
	 *
	 * Core task cancellation ignores a task that already succeeded, so a Stop
	 * pressed during the synchronous post-processing would still commit the
	 * generated message (and drop the original a regeneration was replacing).
	 * This flags the persistence record instead: the storing transaction
	 * re-reads it and aborts.
	 *
	 * @param int $taskId The id of the task whose message persistence to stop
	 * @param int $sessionId The chat session ID
	 * @return JSONResponse<Http::STATUS_OK, array{cancelled: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
	 * @throws \OCP\DB\Exception
	 *
	 * 200: The request was handled; `cancelled` tells whether a pending persistence was flagged
	 * 401: Not logged in
	 * 404: Session or task was not found
	 * 400: Task processing failed
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function cancelMessagePersistence(int $taskId, int $sessionId): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}

		$sessionExists = $this->sessionMapper->exists($this->userId, $sessionId);
		if (!$sessionExists) {
			return new JSONResponse(['error' => $this->l10n->t('Session not found')], Http::STATUS_NOT_FOUND);
		}

		try {
			$task = $this->taskProcessingManager->getUserTask($taskId, $this->userId);
		} catch (NotFoundException $e) {
			return new JSONResponse(['error' => 'task_not_found'], Http::STATUS_NOT_FOUND);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			return new JSONResponse(['error' => 'task_query_failed'], Http::STATUS_BAD_REQUEST);
		}

		$cancelled = false;
		// only a successful task can be in the persistence window; anything
		// else is covered by the regular task cancellation
		if ($task->getStatus() === Task::STATUS_SUCCESSFUL) {
			try {
				$this->messageMapper->getMessageByTaskId($sessionId, $taskId);
				// the message is already stored: nothing left to stop
				return new JSONResponse(['cancelled' => false]);
			} catch (DoesNotExistException) {
				// not stored yet
			}
			try {
				$persistence = $this->messagePersistenceMapper->getByTaskId($taskId);
				if ($persistence->getSessionId() === $sessionId) {
					// the listener's storing transaction re-reads the record
					// and releases the regeneration marker when it aborts
					$cancelled = $this->messagePersistenceMapper->markCancelled($taskId);
				}
			} catch (DoesNotExistException) {
				// no record yet: the listener may not have claimed the task.
				// A cancelled tombstone makes the Stop durable — its unique
				// task id loses the race against the listener's own claim —
				// and since the store can no longer start, the regeneration
				// marker is released here
				if (preg_match('/^chatty-llm:(\d+)/', (string)$task->getCustomId(), $matches)
					&& (int)$matches[1] === $sessionId) {
					try {
						$this->messagePersistenceMapper->insertCancelledRecord($sessionId, $taskId);
						// a commit between the earlier message lookup and this
						// insert means the reply is stored after all: the
						// tombstone is stale and must not outlive it
						try {
							$this->messageMapper->getMessageByTaskId($sessionId, $taskId);
							$this->messagePersistenceMapper->deleteByTaskIdIfStatus($taskId, MessagePersistence::STATUS_CANCELLED);
						} catch (DoesNotExistException) {
							$this->messageMapper->clearReplacementTaskId($sessionId, $taskId);
							$cancelled = true;
						}
					} catch (\Throwable) {
						// raced with the listener's claim: flag its pending record
						try {
							$persistence = $this->messagePersistenceMapper->getByTaskId($taskId);
							if ($persistence->getSessionId() === $sessionId) {
								$cancelled = $this->messagePersistenceMapper->markCancelled($taskId);
							}
						} catch (\Throwable) {
						}
					}
				}
			}
		}
		return new JSONResponse(['cancelled' => $cancelled]);
	}

	/**
	 * Check the status of a session
	 *
	 * Used by the frontend to determine if it should poll a generation task status.
	 *
	 * @param int $sessionId The chat session ID
	 * @return JSONResponse<Http::STATUS_OK, AssistantChatSessionCheck, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws \JsonException
	 * @throws \OCP\DB\Exception
	 *
	 * 200: The session status has been successfully obtained
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: Task processing failed, impossible to check the related tasks
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function checkSession(int $sessionId): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}

		$sessionExists = $this->sessionMapper->exists($this->userId, $sessionId);
		if (!$sessionExists) {
			return new JSONResponse(['error' => $this->l10n->t('Session not found')], Http::STATUS_NOT_FOUND);
		}

		try {
			$messageTasks = $this->taskProcessingManager->getUserTasksByApp($this->userId, Application::APP_ID . ':chatty-llm', 'chatty-llm:' . $sessionId);
			$titleTasks = $this->taskProcessingManager->getUserTasksByApp($this->userId, Application::APP_ID . ':chatty-llm', 'chatty-title:' . $sessionId);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			return new JSONResponse(['error' => 'task_query_failed'], Http::STATUS_BAD_REQUEST);
		}
		$messageTasks = array_filter($messageTasks, static function (Task $task) {
			return $task->getStatus() === Task::STATUS_RUNNING || $task->getStatus() === Task::STATUS_SCHEDULED;
		});
		$titleTasks = array_filter($titleTasks, static function (Task $task) {
			return $task->getStatus() === Task::STATUS_RUNNING || $task->getStatus() === Task::STATUS_SCHEDULED;
		});
		$session = $this->sessionMapper->getUserSession($this->userId, $sessionId);
		$pendingActions = $session->getAgencyPendingActions();
		if ($pendingActions !== null) {
			$pendingActions = json_decode($pendingActions);
			$pendingActions = $this->improveAgencyActionNames($pendingActions);
		}
		/** @var ?array<string, mixed> $p */
		$p = $pendingActions;
		$responseData = [
			'messageTaskId' => null,
			'titleTaskId' => null,
			'sessionTitle' => $session->getTitle(),
			'is_remembered' => $session->getIsRemembered(),
			'sessionAgencyPendingActions' => $p,
		];
		if (!empty($messageTasks)) {
			$task = array_pop($messageTasks);
			$responseData['messageTaskId'] = $task->getId();
		} else {
			// a successful task keeps its status while the listener stores its
			// message: a fresh pending record means that persistence is still
			// running and the client should keep polling it
			try {
				$persistence = $this->messagePersistenceMapper->getActiveBySessionId($sessionId);
				if ($persistence !== null) {
					$responseData['messageTaskId'] = $persistence->getTaskId();
				}
			} catch (\OCP\DB\Exception $e) {
				$this->logger->warning('Failed to look up a pending message persistence', [
					'exception' => $e,
					'sessionId' => $sessionId,
				]);
			}
		}
		if (!empty($titleTasks)) {
			$task = array_pop($titleTasks);
			$responseData['titleTaskId'] = $task->getId();
		}
		return new JSONResponse($responseData);
	}

	/**
	 * Generate a session title
	 *
	 * Schedule a task to generate a title for a chat session
	 *
	 * @param integer $sessionId The chat session ID
	 * @return JSONResponse<Http::STATUS_OK, array{taskId: int}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: The task has been successfully scheduled
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: Task was not scheduled
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function generateTitle(int $sessionId): JSONResponse {
		try {
			$taskId = $this->chatService->scheduleTitleGeneration($this->userId, $sessionId);
			return new JSONResponse(['taskId' => $taskId]);
		} catch (InternalException|\JsonException $e) {
			$this->logger->warning('Failed to generate a title for the chat session', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to generate a title for the chat session')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\OCA\Assistant\Service\NotFoundException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (\OCA\Assistant\Service\UnauthorizedException $e) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		} catch (BadRequestException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Check the status of a title generation task
	 *
	 * Used by the frontend to poll a title generation task status. If the task succeeds, the new title is set and returned.
	 *
	 * @param int $taskId The title generation task ID
	 * @param int $sessionId The chat session ID
	 * @return JSONResponse<Http::STATUS_OK, array{result: string}, array{}>|JSONResponse<Http::STATUS_EXPECTATION_FAILED, array{task_status: int}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 * @throws AppConfigTypeConflictException
	 * @throws \OCP\DB\Exception 200: The task was successful, a message has been generated
	 *
	 * 200: Title has been successfully generated
	 * 401: Not logged in
	 * 404: Session was not found
	 * 400: Task processing failed
	 * 417: The task is still running or has not been picked up yet
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function checkTitleGenerationTask(int $taskId, int $sessionId): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}

		$user = $this->userManager->get($this->userId);
		if ($user === null) {
			return new JSONResponse(['error' => $this->l10n->t('User not found')], Http::STATUS_UNAUTHORIZED);
		}

		$sessionExists = $this->sessionMapper->exists($this->userId, $sessionId);
		if (!$sessionExists) {
			return new JSONResponse(['error' => $this->l10n->t('Session not found')], Http::STATUS_NOT_FOUND);
		}

		try {
			$task = $this->taskProcessingManager->getUserTask($taskId, $this->userId);
		} catch (NotFoundException $e) {
			return new JSONResponse(['error' => 'task_not_found'], Http::STATUS_NOT_FOUND);
		} catch (\OCP\TaskProcessing\Exception\Exception $e) {
			return new JSONResponse(['error' => 'task_query_failed'], Http::STATUS_BAD_REQUEST);
		}

		if ($task->getStatus() === Task::STATUS_SUCCESSFUL) {
			// do not write the title here since it's done in the listener
			$title = $this->chatService->cleanGeneratedTitle($this->userId, $task->getOutput()['output'] ?? '');
			return new JSONResponse(['result' => $title]);
		} elseif ($task->getstatus() === Task::STATUS_RUNNING || $task->getstatus() === Task::STATUS_SCHEDULED) {
			return new JSONResponse(['task_status' => $task->getstatus()], Http::STATUS_EXPECTATION_FAILED);
		} elseif ($task->getstatus() === Task::STATUS_FAILED || $task->getstatus() === Task::STATUS_CANCELLED) {
			return new JSONResponse(['error' => 'task_failed_or_canceled', 'task_status' => $task->getstatus()], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['error' => 'unknown_error', 'task_status' => $task->getstatus()], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Get the agent folders
	 *
	 * Get the file IDs of the user's Context Agent skills and memories folders, creating them if needed
	 *
	 * @return JSONResponse<Http::STATUS_OK, array{skills: int, memories: int}, array{}>|JSONResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: The folder IDs have been obtained successfully
	 * 401: Not logged in
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['chat_api'])]
	public function getAgentFolders(): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse(['error' => $this->l10n->t('User not logged in')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new JSONResponse([
				'skills' => $this->agentSkillsService->getSkillsFolder($this->userId)->getId(),
				'memories' => $this->agentMemoriesService->getMemoriesFolder($this->userId)->getId(),
			]);
		} catch (\Exception|\Throwable $e) {
			$this->logger->error('Failed to get the agent folders', ['exception' => $e]);
			return new JSONResponse(['error' => $this->l10n->t('Failed to get the agent folders')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
