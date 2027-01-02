<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use DateTime;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\TeamAgent;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Comments\IComment;
use OCP\DB\Exception;
use OCP\Files\ISetupManager;
use OCP\IConfig;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Connects Nextcloud Assistant chat sessions with Talk conversations.
 *
 * Talk integration uses OCA\Talk classes which are internal API.
 * The integration is disabled (this service does nothing) when Talk is not available.
 */
class TeamAgentTalkService {

	public const CONFIRMATION_REFERENCE_PREFIX = 'assistant-conf:';
	public const REACTION_APPROVE = '👍';
	public const REACTION_REJECT = '👎';
	public const REACTION_STOP = '⏹️';
	// the prefix of the scheduled task run marker message, see getRunMarkerContent()
	private const RUN_MARKER_PREFIX = '⏳ _';

	public const THREAD_TITLE_SEPARATOR = ' - ';

	/**
	 * Talk does not post a generic "file_shared" system message for the
	 * folder-level room share created by its attachment endpoint, because
	 * that endpoint posts its own file_shared message like the team agent does.
	 */
	private const TALK_ATTACHMENT_FOLDER_ROUTE = 'ocs.spreed.chat.postattachmenttoroom';

	public function __construct(
		private IUserManager $userManager,
		private TeamAgentsService $teamAgentsService,
		private ChatService $chatService,
		private SessionMapper $sessionMapper,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
		private AgencyActionService $agencyActionService,
		private TeamAgentTalkFileService $teamAgentTalkFileService,
		private TaskProcessingService $taskProcessingService,
		private LoggerInterface $logger,
		private IConfig $config,
		private IFactory $l10nFactory,
		private ISetupManager $setupManager,
		private IDateTimeZone $dateTimeZone,
		private IDBConnection $db,
	) {
	}

	/**
	 * Handle a Talk message that mentions a team agent user
	 * or is a direct message in a 1-1 conversation with a team agent user.
	 *
	 * @return void
	 */
	public function handleIncomingTalkMessage(
		\OCA\Talk\Room $room,
		IComment $comment,
	): void {
		if (!class_exists('OCA\Talk\Chat\ChatManager')) {
			return;
		}
		try {
			$authorActorType = $comment->getActorType();
			$authorActorId = $comment->getActorId();
			if ($authorActorType !== 'users') {
				return;
			}

			// only chat messages and file shares are handled;
			// other system messages (calls, polls, ...) never trigger a team agent.
			// The check comes before the team agent lookup: the listener also fires
			// for system messages, which must not trigger a database query
			// per message on instances without team agents.
			$verb = $comment->getVerb();
			$fileShare = null;
			if ($verb === \OCA\Talk\Chat\ChatManager::VERB_OBJECT_SHARED) {
				// file shares (voice messages, attachments) are "file_shared"
				// system messages; other object shares (polls, ...) are ignored
				$fileShare = $this->teamAgentTalkFileService->parseFileShareMessage($comment);
				if ($fileShare === null) {
					return;
				}
			} elseif ($verb !== \OCA\Talk\Chat\ChatManager::VERB_MESSAGE) {
				return;
			}

			// Ignore messages sent by team agent users to avoid loops
			if ($this->teamAgentsService->getTeamAgentByUserId($authorActorId) !== null) {
				return;
			}

			$teamAgent = $this->getTeamAgentTarget($room, $comment, $authorActorId, $fileShare);
			if ($teamAgent === null) {
				return;
			}

			$humanUser = $this->userManager->get($authorActorId);
			if ($humanUser === null) {
				return;
			}

			if (!$this->teamAgentsService->canUserAccessTeamAgent($teamAgent, $humanUser)) {
				$this->handleTeamAgentAccessDenied($teamAgent, $humanUser, $comment, $room);
				return;
			}

			$this->processTeamAgentInteraction(
				$room,
				$teamAgent,
				$humanUser,
				$comment,
				$fileShare,
			);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to handle a Talk message for a team agent', ['exception' => $e]);
		}
	}

	/**
	 * Find the team agent user targeted by a Talk message:
	 * - in a 1-1 conversation: the other attendee, if it is a registered team agent
	 * - in a group room: a mentioned registered team agent that is a participant of the room.
	 *   Mentions of a file share are stored in its caption, not in the message.
	 * The team agent must always answer in the private 1-1 conversation
	 * with the user who sent the message.
	 */
	private function getTeamAgentTarget(
		\OCA\Talk\Room $room,
		IComment $comment,
		string $authorActorId,
		?array $fileShare,
	): ?TeamAgent {
		if ($room->getType() === \OCA\Talk\Room::TYPE_ONE_TO_ONE) {
			$partnerUserId = $this->getOneToOnePartnerUserId($room, $authorActorId);
			if ($partnerUserId !== null) {
				return $this->teamAgentsService->getTeamAgentByUserId($partnerUserId);
			}
			return null;
		}

		// In a group room the mentioned team agent must already be a participant of the room
		/** @var \OCA\Talk\Manager $talkManager */
		$talkManager = Server::get(\OCA\Talk\Manager::class);
		$mentions = $comment->getMentions();
		if ($fileShare !== null) {
			$mentions = $this->teamAgentTalkFileService->getCaptionMentions($comment, $fileShare);
		}
		foreach ($mentions as $mention) {
			if ($mention['type'] !== 'user') {
				continue;
			}
			$mentionId = $mention['id'];
			if ($this->teamAgentsService->getTeamAgentByUserId($mentionId) !== null
				&& $talkManager->isUserAttendeeInRoom($mentionId, $room->getToken())) {
				return $this->teamAgentsService->getTeamAgentByUserId($mentionId);
			}
		}
		return null;
	}

	/**
	 * @return string|null The user id of the other actor in the room
	 */
	private function getOneToOnePartnerUserId(\OCA\Talk\Room $room, string $authorUserId): ?string {
		try {
			return $room->getSecondParticipant($authorUserId);
		} catch (\InvalidArgumentException|\JsonException|\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			return null;
		}
	}

	/**
	 * The user does not have access to the team agent: no session is created and no
	 * answer is generated. A short notice is sent as the team agent in the private
	 * 1-1 conversation, as a reply to the triggering message when it was
	 * written in that 1-1 conversation (or one of its threads).
	 *
	 * The message is marked as read like in the answer flow, so that room
	 * members cannot infer who has access to the team agent.
	 */
	private function handleTeamAgentAccessDenied(TeamAgent $teamAgent, IUser $humanUser, IComment $comment, \OCA\Talk\Room $originRoom): void {
		if (!class_exists('OCA\Talk\Chat\ChatManager')) {
			return;
		}
		$teamAgentUserId = $teamAgent->getUserId();
		$messageId = (int)$comment->getId();

		// like the answer flow: read while being handled
		$this->markTalkMessageRead($originRoom, $teamAgentUserId, $messageId);
		try {
			$oneToOneRoom = $this->getOrCreateOneToOneRoom($humanUser, $teamAgentUserId);
		} catch (TeamAgentUserException|\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			$this->logger->warning('Could not get the 1-1 Talk room to post the access notice', [
				'teamAgentUserId' => $teamAgentUserId,
				'humanUserId' => $humanUser->getUID(),
				'exception' => $e,
			]);
			return;
		}

		$content = '🚫 _' . $this->getUserL10n($humanUser->getUID())->t(
			'You do not have access to the team agent "%s". Please contact your administrator if you need access.',
			[$this->getTeamAgentDisplayName($teamAgent)]
		) . '_';
		try {
			/** @var \OCA\Talk\Chat\ChatManager $chatManager */
			$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
			$handledInOneToOne = ($comment->getObjectType() === 'chat'
				&& $comment->getObjectId() === (string)$oneToOneRoom->getId());
			$noticeComment = $chatManager->sendMessage(
				$oneToOneRoom,
				null,
				'users',
				$teamAgentUserId,
				$content,
				new DateTime(),
				replyTo: $handledInOneToOne ? $comment : null,
			);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to post the team agent access notice in Talk', ['exception' => $e]);
			return;
		}

		if ($originRoom->getType() !== \OCA\Talk\Room::TYPE_ONE_TO_ONE) {
			// the mention happened in a group room: post the same pointer
			// message as the answer flow, so that room members cannot infer
			// who has access to the team agent
			try {
				$this->postRoomPointer($originRoom, $comment, $oneToOneRoom, $noticeComment, $teamAgentUserId);
			} catch (\Throwable $e) {
				$this->logger->error('Failed to post the access notice pointer message in the origin Talk room', ['exception' => $e]);
			}
		}
	}

	/**
	 * @throws Exception
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws NotFoundException
	 * @throws BadRequestException
	 */
	private function processTeamAgentInteraction(
		\OCA\Talk\Room $room,
		TeamAgent $teamAgent,
		IUser $humanUser,
		IComment $comment,
		?array $fileShare,
	): void {
		$humanUserId = $humanUser->getUID();

		// when the message is a reply inside the Talk thread of a team agent session,
		// the generation happens in that session and the answer goes back to the same thread
		if ($room->getType() === \OCA\Talk\Room::TYPE_ONE_TO_ONE) {
			$triggerThreadId = (int)($comment->getTopmostParentId() ?? 0);
			if ($triggerThreadId !== 0) {
				try {
					$threadSession = $this->sessionMapper->getTeamAgentSessionByThread($teamAgent->getUserId(), $triggerThreadId);
				} catch (DoesNotExistException) {
					// the reply is not in the thread of a team agent session: handle it below
					$threadSession = null;
				}
				if ($threadSession !== null) {
					if ($threadSession->getAssignmentId() !== null) {
						// the reply is in the Talk thread of a scheduled task: that
						// thread only carries the results of the runs, the team agent
						// does not converse there
						$this->handleScheduledTaskThreadMessage($threadSession, $room, $comment, $teamAgent);
						return;
					}
					$this->storeAndSchedule($threadSession, $comment, $room, $teamAgent, $fileShare);
					return;
				}
			}
		}

		// the name of the context is the origin room of the mention/message,
		// or the human display name when it was a direct 1-1 conversation
		$contextRoomName = ($room->getType() === \OCA\Talk\Room::TYPE_ONE_TO_ONE)
			? $humanUser->getDisplayName()
			: $room->getName();

		// find or create the assistant chat session dedicated to this team agent/origin-room context
		$session = $this->getOrCreateTeamAgentSession($humanUserId, $teamAgent, $contextRoomName, $room->getToken());

		$this->storeAndSchedule($session, $comment, $room, $teamAgent, $fileShare);
	}

	/**
	 * The human wrote in the Talk thread of a scheduled task: that thread only
	 * carries the results of the runs, the team agent does not converse there.
	 * A short notice is posted as a reply, as the team agent, and the message is
	 * marked as read. Nothing is stored and no generation is scheduled; the
	 * 👍/👎 confirmations of the runs are handled through reactions and keep
	 * working.
	 */
	private function handleScheduledTaskThreadMessage(Session $session, \OCA\Talk\Room $room, IComment $comment, TeamAgent $teamAgent): void {
		$this->markTalkMessageRead($room, $teamAgent->getUserId(), (int)$comment->getId());
		$requesterUserId = (string)$session->getRequesterUserId();
		if ($requesterUserId === '') {
			return;
		}
		$content = '🧵 _' . $this->getUserL10n($requesterUserId)->t(
			'This thread only carries the results of the scheduled task "%s" — the team agent does not converse here. To talk to me, send a message in this conversation, outside of this thread.',
			[$session->getTitle() ?? $this->getUserL10n($requesterUserId)->t('Scheduled task')]
		) . '_';
		$this->postTeamAgentMessage($room, $session, $content, threaded: false, replyTo: $comment);
	}

	/**
	 * @throws Exception
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws NotFoundException
	 * @throws BadRequestException
	 */
	private function storeAndSchedule(Session $session, IComment $comment, \OCA\Talk\Room $room, TeamAgent $teamAgent, ?array $fileShare): void {
		// a new human message implicitly answers a pending confirmation
		// like a rejection would: remove the now meaningless 👍/👎 reactions
		// and the pending actions, then generate a new answer
		$this->removePendingConfirmationReactions($session);
		$session->setAgencyPendingActions(null);

		// store the human Talk message in the chat session
		$creationTimestamp = $comment->getCreationDateTime()->getTimestamp();
		[$talkContent, $attachments] = $this->getTalkMessageContentAndAttachments($comment, $room, $fileShare);
		$this->chatService->createMessage(
			$session->getUserId(),
			(int)$session->getId(),
			Message::ROLE_HUMAN,
			$talkContent,
			$creationTimestamp,
			$attachments,
		);

		// mark the message as read before scheduling, so that the reading
		// status is also set when the generation cannot be scheduled right
		// away (the session answers one message at a time)
		$this->markTalkMessageRead($room, $teamAgent->getUserId(), (int)$comment->getId());
		// remember the seen message to post the failure notice if the
		// generation fails, and to find the mention to reply to with the
		// pointer message
		$session->setTeamAgentSeenRoomToken($room->getToken());
		$session->setTeamAgentSeenCommentId((int)$comment->getId());
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to store the seen message of the team agent session', ['exception' => $e]);
		}

		// tell the user the answer is being generated, in the place where it
		// will be posted: the explanation message carries the ⏹️ stop button,
		// so a new message supersedes the previous explanation with its own
		$this->postGenerationExplanation($session);

		// schedule generation of the team agent answer; the generation for a
		// superseded message is cancelled, so only the latest message is answered
		try {
			$this->scheduleTeamAgentGeneration($session);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to schedule the generation of a team agent answer', ['exception' => $e]);
			$this->handleGenerationFailure($session);
		}
	}

	/**
	 * Schedule the generation of a team agent answer, cancelling the pending
	 * generation of a superseded message if there is one.
	 *
	 * A concurrent request can schedule a task between the cancellation and the
	 * "session is thinking" check: in that case the tasks are cancelled again
	 * and the scheduling is retried once, so that the latest input wins and no
	 * two generations of the session overlap.
	 *
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	private function scheduleTeamAgentGeneration(Session $session, int $agencyConfirm = 0): void {
		$userId = $session->getUserId();
		$sessionId = (int)$session->getId();
		$originRoomInfo = $this->getOriginRoomInfo($session);
		try {
			$this->chatService->scheduleMessageGeneration($userId, $sessionId, $agencyConfirm, $originRoomInfo, cancelRunningTask: true);
			return;
		} catch (BadRequestException $e) {
			// fall through to the retry below
		}
		$this->chatService->cancelPendingGenerationTasks($userId, $sessionId);
		$this->chatService->scheduleMessageGeneration($userId, $sessionId, $agencyConfirm, $originRoomInfo, cancelRunningTask: true);
	}

	/**
	 * Post the "generating an answer" explanation message of a pending
	 * generation, as the team agent.
	 *
	 * When the handled message was a mention in a group room, the explanation
	 * is posted there, as a reply to the mention: the group room shows that
	 * the answer is being generated, and the explanation is later edited
	 * into the pointer to the answer posted in the private 1-1 conversation.
	 * Otherwise, the explanation is posted in the private 1-1 conversation,
	 * where the answer will be posted: threaded like the answers.
	 *
	 * The message is silent: the user just sent a message to the team agent, they
	 * do not need a notification about the team agent starting to answer.
	 * When an explanation message is already displayed for the session (a
	 * superseding message was sent during the generation), it is turned into
	 * a "✋ You interrupted me." notice and a new explanation is posted: the
	 * explanation stands before the latest human message, and the answer is
	 * later edited into the explanation, so the explanation must always stand
	 * after the last human message.
	 *
	 * The explanation message carries the ⏹️ stop button as a reaction:
	 * clicking it adds the ⏹️ as the clicking user, which triggers the stop
	 * in the listener. As the reaction stands on the team agent's own message, it
	 * generates no notification, unlike a stop button on the human message.
	 */
	private function postGenerationExplanation(Session $session): void {
		$this->markGenerationExplanationInterrupted($session);
		$humanUser = $this->userManager->get((string)$session->getRequesterUserId());
		if ($humanUser === null) {
			return;
		}
		$teamAgentUserId = (string)$session->getUserId();
		if ($this->userManager->get($teamAgentUserId) === null) {
			return;
		}

		// italic, like the voice message transcript, so that the explanation
		// is visually distinct from the team agent answers
		$content = $this->getGenerationExplanationContent($humanUser->getUID());

		$mentionComment = $this->getGroupMentionComment($session);
		if ($mentionComment !== null) {
			try {
				$groupRoom = $this->getRoomByToken((string)$session->getTeamAgentSeenRoomToken());
			} catch (\OCA\Talk\Exceptions\RoomNotFoundException $e) {
				$groupRoom = null;
			}
			if ($groupRoom !== null) {
				$explanationComment = $this->postTeamAgentMessage(
					$groupRoom,
					$session,
					$content,
					threaded: false,
					silent: true,
					replyTo: $mentionComment,
				);
				if ($explanationComment !== null) {
					$session->setTeamAgentReplyRoomToken($groupRoom->getToken());
					$session->setTeamAgentReplyMessageId((int)$explanationComment->getId());
					try {
						$this->sessionMapper->update($session);
					} catch (Exception $e) {
						$this->logger->error('Failed to store the generation explanation of the team agent session', ['exception' => $e]);
					}
					// the stop button is added after the tracking was persisted, so that
					// the listener can resolve the session when the user clicks it
					$this->addTeamAgentReaction($groupRoom, $teamAgentUserId, (int)$explanationComment->getId(), self::REACTION_STOP);
					return;
				}
				// the explanation could not be posted in the group room: fall
				// back to the 1-1 conversation below
			}
		}

		try {
			$oneToOneRoom = $this->getOrCreateOneToOneRoom($humanUser, $teamAgentUserId);
		} catch (TeamAgentUserException|\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			$this->logger->warning('Could not get the 1-1 Talk room to post the generation explanation', [
				'teamAgentUserId' => $teamAgentUserId,
				'humanUserId' => $humanUser->getUID(),
				'exception' => $e,
			]);
			return;
		}

		$explanationComment = $this->postTeamAgentMessage(
			$oneToOneRoom,
			$session,
			$content,
			threaded: $this->isAnswerThreaded($session),
			silent: true,
		);
		if ($explanationComment === null) {
			return;
		}
		$session->setTeamAgentReplyRoomToken($oneToOneRoom->getToken());
		$session->setTeamAgentReplyMessageId((int)$explanationComment->getId());
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to store the generation explanation of the team agent session', ['exception' => $e]);
		}
		// the stop button is added after the tracking was persisted, so that
		// the listener can resolve the session when the user clicks it
		$this->addTeamAgentReaction($oneToOneRoom, $teamAgentUserId, (int)$explanationComment->getId(), self::REACTION_STOP);
	}

	/**
	 * The mention message handled by a session, when it was posted in a group
	 * room: the generation explanation is posted as a reply to it there, and
	 * is later edited into the pointer to the answer.
	 * null when the message was sent in the 1-1 conversation (or one of its
	 * threads), or when the mention cannot be resolved.
	 */
	private function getGroupMentionComment(Session $session): ?IComment {
		$seenRoomToken = $session->getTeamAgentSeenRoomToken();
		$seenCommentId = $session->getTeamAgentSeenCommentId();
		if ($seenRoomToken === null || $seenCommentId === null) {
			return null;
		}
		try {
			$seenRoom = $this->getRoomByToken($seenRoomToken);
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			return null;
		}
		if ($seenRoom->getType() === \OCA\Talk\Room::TYPE_ONE_TO_ONE) {
			return null;
		}
		$requesterUserId = $session->getRequesterUserId();
		if ($requesterUserId === null) {
			return null;
		}
		try {
			/** @var \OCA\Talk\Chat\CommentsManager $commentsManager */
			$commentsManager = Server::get(\OCA\Talk\Chat\CommentsManager::class);
			$mentionComment = $commentsManager->getCommentsById([(string)$seenCommentId])[(string)$seenCommentId] ?? null;
		} catch (\Throwable $e) {
			$this->logger->warning('Cannot resolve the handled Talk message of a team agent session', ['commentId' => $seenCommentId]);
			return null;
		}
		if ($mentionComment === null
			|| $mentionComment->getObjectType() !== 'chat'
			|| $mentionComment->getObjectId() !== (string)$seenRoom->getId()
			|| $mentionComment->getActorType() !== 'users'
			|| $mentionComment->getActorId() !== $requesterUserId) {
			return null;
		}
		return $mentionComment;
	}

	/**
	 * The content of the "generating an answer" explanation message, italic
	 * like the voice message transcript, so that it is visually distinct
	 * from the team agent answers.
	 */
	private function getGenerationExplanationContent(string $humanUserId): string {
		return '_' . $this->getUserL10n($humanUserId)->t(
			'I am generating an answer, you can interrupt me by clicking the ⏹️ reaction or by sending another message.'
		) . '_';
	}

	/**
	 * Whether the tracked message of a session is still the pending
	 * "generating an answer" explanation (or the scheduled task run marker,
	 * which the run output is edited into): false when it was already edited
	 * into a stop, interruption or failure notice, or into another message,
	 * e.g. when the caller holds a session loaded before a stop reaction was
	 * processed.
	 */
	private function isPendingGenerationExplanation(Session $session, IComment $comment): bool {
		$content = $comment->getMessage();
		$humanUserId = (string)$session->getRequesterUserId();
		return $content === $this->getGenerationExplanationContent($humanUserId)
			|| str_starts_with($content, self::RUN_MARKER_PREFIX);
	}

	/**
	 * Turn the pending "generating an answer" explanation message of a
	 * superseded generation into a "✋ You interrupted me." notice, instead
	 * of deleting it: the notice explains why the message before the latest
	 * one was not answered, without leaving a "message deleted" tombstone.
	 *
	 * A running generation can edit its answer into the explanation right
	 * before clearing the tracking: only edit while the message is still the
	 * explanation, so that a just-posted answer is not overwritten.
	 *
	 * Called before a new explanation is posted; the tracking is cleared by
	 * the edit, or left alone when there is nothing to edit.
	 */
	private function markGenerationExplanationInterrupted(Session $session): void {
		$explanationComment = $this->getGenerationExplanationComment($session);
		if ($explanationComment === null) {
			return;
		}
		$humanUserId = (string)$session->getRequesterUserId();
		try {
			$room = $this->getRoomByToken((string)$session->getTeamAgentReplyRoomToken());
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			// the room was deleted, the message is gone with it
			return;
		}
		$content = '✋ _' . $this->getUserL10n($humanUserId)->t('You interrupted me.') . '_';
		// editGenerationExplanation() refuses to edit a message that is not
		// the pending explanation anymore (e.g. a just-posted answer, from a
		// session loaded before it completed)
		$editedComment = $this->editGenerationExplanation($session, $room, $explanationComment, $content);
		if ($editedComment === null) {
			// the edit failed: fall back to the tombstone
			$this->deleteGenerationExplanation($session);
		}
	}

	/**
	 * The pending "generating an answer" explanation message of a session,
	 * to be edited into the answer: null when there is none, or when it
	 * cannot be edited anymore (gone, tombstoned by a moderator).
	 * The tracking is not touched, the caller decides to edit or delete.
	 */
	private function getGenerationExplanationComment(Session $session): ?IComment {
		$commentId = $session->getTeamAgentReplyMessageId();
		$roomToken = $session->getTeamAgentReplyRoomToken();
		if ($commentId === null || $roomToken === null) {
			return null;
		}
		$teamAgentUserId = (string)$session->getUserId();
		try {
			$room = $this->getRoomByToken($roomToken);
			if ($this->userManager->get($teamAgentUserId) === null) {
				return null;
			}
			/** @var \OCA\Talk\Chat\ChatManager $chatManager */
			$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
			$comment = $chatManager->getComment($room, (string)$commentId);
			if ($comment->getVerb() !== \OCA\Talk\Chat\ChatManager::VERB_MESSAGE
				|| $comment->getActorType() !== 'users'
				|| $comment->getActorId() !== $teamAgentUserId) {
				// not the team agent's own message, or already tombstoned
				return null;
			}
			return $comment;
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			// the room was deleted, the message is gone with it
			return null;
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to get the generation explanation message of a team agent session in Talk', ['exception' => $e]);
			return null;
		}
	}

	/**
	 * The Talk room of the pending generation explanation message of a
	 * session: null when there is no pending explanation, or when the room
	 * is gone.
	 */
	private function getGenerationExplanationRoom(Session $session): ?\OCA\Talk\Room {
		$roomToken = $session->getTeamAgentReplyRoomToken();
		if ($roomToken === null) {
			return null;
		}
		try {
			return $this->getRoomByToken($roomToken);
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			// the room was deleted, the message is gone with it
			return null;
		}
	}

	/**
	 * Edit the pending generation explanation message into the given content,
	 * so that the answer replaces the explanation in place, at the position
	 * the user expects it, without leaving a deleted-message tombstone.
	 * The editing actor is the team agent, the author of the message.
	 *
	 * The silent flag of the explanation is kept, so that Talk's own
	 * editMessage() mention notification path stays off: Talk does not
	 * notify about silent edited messages, and the callers notify the
	 * recipients of the edited message themselves with
	 * notifyEditedAgentMessage().
	 *
	 * The cleared explanation tracking is persisted right away, but only when
	 * the edit succeeded, so a failed edit can still fall back to deleting
	 * the message.
	 *
	 * @return IComment|null The edited comment, null when the edit failed,
	 *                       or when the tracked message is not the pending
	 *                       explanation anymore
	 */
	private function editGenerationExplanation(Session $session, \OCA\Talk\Room $room, IComment $explanationComment, string $content): ?IComment {
		if (!$this->isPendingGenerationExplanation($session, $explanationComment)) {
			// the tracked message is not the pending explanation anymore: a
			// stop, interruption or failure notice was already edited into
			// it, e.g. from a session loaded before a stop reaction was
			// processed. Do not overwrite it, the caller falls back to
			// posting a new message.
			return null;
		}
		// the ⏹️ stop button of the explanation must not survive as a dead
		// button on the message it is edited into
		$this->removeStopReactions($session, $room, (int)$explanationComment->getId());
		try {
			/** @var \OCA\Talk\Service\ParticipantService $participantService */
			$participantService = Server::get(\OCA\Talk\Service\ParticipantService::class);
			$participant = $participantService->getParticipant($room, (string)$session->getUserId());
			/** @var \OCA\Talk\Chat\ChatManager $chatManager */
			$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
			$chatManager->editMessage($room, $explanationComment, $participant, new DateTime(), $content);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to edit the generation explanation message of a team agent session in Talk', ['exception' => $e]);
			return null;
		}
		$this->clearGenerationExplanation($session);
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to clear the generation explanation of the team agent session', ['exception' => $e]);
		}
		// editMessage() edited the explanation comment in place and only
		// returns the message_edited system message: the edited comment is
		// the explanation comment itself
		return $explanationComment;
	}

	/**
	 * Remove the ⏹️ stop button of an explanation message, and a ⏹️ added by
	 * the requester while the generation was completing (too late to stop it).
	 */
	private function removeStopReactions(Session $session, \OCA\Talk\Room $room, int $messageId): void {
		$this->deleteReaction($room, (string)$session->getUserId(), $messageId, self::REACTION_STOP);
		$requesterUserId = (string)$session->getRequesterUserId();
		if ($requesterUserId !== '') {
			$this->deleteReaction($room, $requesterUserId, $messageId, self::REACTION_STOP);
		}
	}

	/**
	 * Talk generates no chat notification for edited messages: notify the
	 * recipients of an edited team agent message (answer, confirmation request,
	 * failure notice, pointer) like ChatManager::sendMessage would do:
	 * the author of the replied-to message, the mentioned users, then the
	 * other participants according to their notification levels.
	 */
	private function notifyEditedTeamAgentMessage(\OCA\Talk\Room $room, IComment $comment): void {
		try {
			$threadId = (int)($comment->getMetaData()[\OCA\Talk\Model\Message::METADATA_THREAD_ID] ?? 0);
			/** @var \OCA\Talk\Chat\Notifier $notifier */
			$notifier = Server::get(\OCA\Talk\Chat\Notifier::class);
			$alreadyNotifiedUsers = [];
			$parentComment = null;
			$parentId = $comment->getParentId();
			if ($parentId !== null && $parentId !== '0') {
				/** @var \OCA\Talk\Chat\CommentsManager $commentsManager */
				$commentsManager = Server::get(\OCA\Talk\Chat\CommentsManager::class);
				$parentComment = $commentsManager->getCommentsById([$parentId])[$parentId] ?? null;
				if ($parentComment !== null) {
					$alreadyNotifiedUsers = $notifier->notifyReplyToAuthor($room, $comment, $parentComment, false, $threadId);
				}
			}
			$usersDirectlyMentioned = $notifier->getMentionedUserIds($comment);
			if ($parentComment !== null && $parentComment->getActorType() === 'users') {
				$usersDirectlyMentioned[] = $parentComment->getActorId();
			}
			$alreadyNotifiedUsers = $notifier->notifyMentionedUsers($room, $comment, $alreadyNotifiedUsers, silent: false, threadId: $threadId);
			$notifier->notifyOtherParticipant($room, $comment, $alreadyNotifiedUsers, silent: false, threadId: $threadId);
			if (!empty($alreadyNotifiedUsers)) {
				/** @var \OCA\Talk\Service\ParticipantService $participantService */
				$participantService = Server::get(\OCA\Talk\Service\ParticipantService::class);
				$participantService->markUsersAsMentioned($room, 'users', array_column($alreadyNotifiedUsers, 'id'), (int)$comment->getId(), $usersDirectlyMentioned);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to notify the recipients of an edited team agent message', ['exception' => $e]);
		}
	}

	/**
	 * Clear the generation explanation tracking on the session.
	 * The session caller is responsible for persisting the cleared fields.
	 */
	private function clearGenerationExplanation(Session $session): void {
		if ($session->getTeamAgentReplyMessageId() === null
			&& $session->getTeamAgentReplyRoomToken() === null) {
			return;
		}
		$session->setTeamAgentReplyRoomToken(null);
		$session->setTeamAgentReplyMessageId(null);
	}

	/**
	 * Delete the pending "generating an answer" explanation message.
	 *
	 * Talk deletes messages with a tombstone: the deleted message stays in
	 * the conversation as a "Message deleted by author" placeholder, which
	 * is the accepted trade-off when the explanation cannot be edited into
	 * the answer (stop, failure).
	 *
	 * The fallback must not delete a message that is not the pending
	 * explanation anymore: when the tracked message was already edited into
	 * a notice or another message, deleting it would leave a tombstone in
	 * the place of that message.
	 *
	 * The cleared explanation tracking is persisted right away, so callers
	 * do not have to care about it.
	 */
	private function deleteGenerationExplanation(Session $session): void {
		$commentId = $session->getTeamAgentReplyMessageId();
		$roomToken = $session->getTeamAgentReplyRoomToken();
		if ($commentId === null || $roomToken === null) {
			return;
		}
		$this->clearGenerationExplanation($session);
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to clear the generation explanation of the team agent session', ['exception' => $e]);
		}

		$teamAgentUserId = (string)$session->getUserId();
		try {
			$room = $this->getRoomByToken($roomToken);
			if ($this->userManager->get($teamAgentUserId) === null) {
				return;
			}
			/** @var \OCA\Talk\Chat\ChatManager $chatManager */
			$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
			$comment = $chatManager->getComment($room, (string)$commentId);
			if (!$this->isPendingGenerationExplanation($session, $comment)) {
				// the message is not the pending explanation anymore: a
				// stop, interruption or failure notice, or another answer,
				// was already edited into it (e.g. from a session loaded
				// before a stop reaction was processed)
				return;
			}
			/** @var \OCA\Talk\Service\ParticipantService $participantService */
			$participantService = Server::get(\OCA\Talk\Service\ParticipantService::class);
			$participant = $participantService->getParticipant($room, $teamAgentUserId);
			// Talk keeps the reactions of a deleted message
			$this->removeStopReactions($session, $room, (int)$commentId);
			$chatManager->deleteMessage($room, $comment, $participant, new DateTime());
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			// the room was deleted, the message is gone with it
		} catch (\Throwable $e) {
			$this->logger->error('Failed to delete the generation explanation message of a team agent session in Talk', ['exception' => $e]);
		}
	}

	/**
	 * The l10n of a specific user, not the one of the current request context:
	 * the team agent messages are read by the requester, whatever user or background
	 * job handled the Talk listener call. Also used by AssignmentsService for
	 * the user-facing parts of the scheduled task runs.
	 */
	public function getUserL10n(string $userId): IL10N {
		$language = $this->config->getSystemValueString('force_language', '');
		if ($language === '') {
			// the user's own setting, empty when unset
			$language = $this->config->getUserValue($userId, 'core', 'lang', '');
		}
		if ($language === '') {
			$language = $this->config->getSystemValueString('default_language', 'en');
		}
		return $this->l10nFactory->get('assistant', $language);
	}

	/**
	 * Whether the answers of a team agent session are posted as Talk thread replies:
	 * sessions that already have a Talk thread answer in it (e.g. the run
	 * sessions of scheduled tasks), the ones that started in a group room are
	 * threaded too, and the ones of a 1-1 conversation are plain 1-1 messages,
	 * so that the generation explanation message is posted where the answer
	 * will be posted.
	 */
	private function isAnswerThreaded(Session $session): bool {
		if ($session->getThreadId() !== null) {
			// the session already answers in a Talk thread
			return true;
		}
		$roomToken = $session->getRoomToken();
		if ($roomToken === null) {
			return true;
		}
		try {
			$originRoom = $this->getRoomByToken($roomToken);
			return $originRoom->getType() !== \OCA\Talk\Room::TYPE_ONE_TO_ONE;
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			// the origin room may have been deleted, still thread like postAgentTalkReply
			return true;
		}
	}

	/**
	 * Build the chat session content and attachments to store for a Talk message.
	 *
	 * A file share (voice message, attachment) is stored as a chat message with
	 * an attachment referencing the shared file, and its caption (if any) as
	 * the content; plain messages are stored as they are.
	 *
	 * @return array{string, list<array{type: string, file_id: int}>|null} [content, attachments]
	 */
	private function getTalkMessageContentAndAttachments(IComment $comment, \OCA\Talk\Room $room, ?array $fileShare): array {
		if ($fileShare === null) {
			return [(string)$comment->getMessage(), null];
		}

		// the file is read through the storage of the sender, it is an
		// attachment of the room only when the room has a share covering it
		$node = $this->teamAgentTalkFileService->getRoomAttachmentNode($room->getToken(), $comment->getActorId(), $fileShare);
		$caption = $fileShare['caption'];
		if ($node === null) {
			// the file is not accessible as a room attachment (deleted, revoked):
			// fall back to a plain text message
			if ($caption !== '') {
				return [$caption, null];
			}
			return [$this->getUserL10n($comment->getActorId())->t('[A file was shared, but it is no longer available]'), null];
		}

		$attachment = [
			'type' => $this->teamAgentTalkFileService->getAttachmentType($fileShare, $node),
			'file_id' => $node->getId(),
		];
		return [$caption, [$attachment]];
	}

	/**
	 * The session is dedicated to one team agent + human user + origin Talk room context:
	 * the Talk room in which the human mentioned the team agent or wrote to him directly.
	 * All the team agent answers are posted as one Talk thread of the 1-1 room
	 * between the human and the team agent.
	 *
	 * TeamAgent sessions are owned by the team agent user account,
	 * the human user is recorded as the requester.
	 *
	 * @throws Exception
	 */
	private function getOrCreateTeamAgentSession(string $humanUserId, TeamAgent $teamAgent, string $contextRoomName, string $originRoomToken): Session {
		try {
			return $this->sessionMapper->getTeamAgentSession(
				$teamAgent->getUserId(), $humanUserId, $originRoomToken
			);
		} catch (DoesNotExistException) {
			// continue with session creation
		} catch (Exception $e) {
			throw new InternalException($e->getMessage(), previous: $e);
		}

		$teamAgentName = $this->getTeamAgentDisplayName($teamAgent);
		$sessionTitle = $teamAgentName . self::THREAD_TITLE_SEPARATOR . $contextRoomName;

		// the session must not be created twice by concurrent messages: the
		// team agent's row and the team agent's sessions for this requester are locked
		// and re-checked within a transaction before a new one is inserted,
		// the row is stored complete, including the origin room. The team agent
		// row lock serializes the creation even when no session exists yet,
		// which a FOR UPDATE on the session rows alone would not (it locks
		// nothing then). The locking is a no-op on SQLite, the re-check and
		// the fallback cover the callers that do not honor row locks.
		try {
			$this->db->beginTransaction();
		} catch (Exception $e) {
			throw new InternalException($e->getMessage(), previous: $e);
		}
		try {
			$this->teamAgentsService->lockTeamAgentRow($teamAgent->getUserId());
			$this->sessionMapper->lockTeamAgentSessionsForRequester($teamAgent->getUserId(), $humanUserId);
			try {
				$session = $this->sessionMapper->getTeamAgentSession(
					$teamAgent->getUserId(), $humanUserId, $originRoomToken
				);
				$this->db->commit();
				return $session;
			} catch (DoesNotExistException) {
				// continue with session creation inside the lock
			} catch (Exception $e) {
				throw new InternalException($e->getMessage(), previous: $e);
			}
			// the personality replaces the admin instructions as the system
			// prompt, but a blank one must not blank out the instructions
			$personality = $teamAgent->getPersonality();
			$session = $this->chatService->createChatSession(
				$teamAgent->getUserId(),
				timestamp: null,
				title: $sessionTitle,
				systemPrompt: trim($personality ?? '') !== '' ? $personality : null,
				requesterUserId: $humanUserId,
				roomToken: $originRoomToken,
			);
			$this->db->commit();
			return $session;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			// a concurrent request can have created the session for this
			// team agent/room context anyway: use it instead of failing the interaction
			try {
				return $this->sessionMapper->getTeamAgentSession($teamAgent->getUserId(), $humanUserId, $originRoomToken);
			} catch (DoesNotExistException|\OCP\DB\Exception $e2) {
				throw new InternalException('Failed to create the team agent chat session and no concurrent one could be found', previous: $e);
			}
		}
	}

	public function getTeamAgentDisplayName(TeamAgent $teamAgent): string {
		$userId = $teamAgent->getUserId();
		$user = $this->userManager->get($userId);
		$displayName = null;
		if ($user !== null) {
			$displayName = $user->getDisplayName();
		}
		return $displayName ?: $userId;
	}

	/**
	 * The 1-1 Talk room between a human user and a team agent user
	 *
	 * @throws TeamAgentUserException
	 */
	private function getOrCreateOneToOneRoom(IUser $humanUser, string $teamAgentUserId): \OCA\Talk\Room {
		/** @var \OCA\Talk\Manager $talkManager */
		$talkManager = Server::get(\OCA\Talk\Manager::class);
		try {
			$room = $talkManager->getOne2OneRoom($humanUser->getUID(), $teamAgentUserId);
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			$teamAgentUser = $this->userManager->get($teamAgentUserId);
			if ($teamAgentUser === null) {
				throw new TeamAgentUserException('The team agent user ' . $teamAgentUserId . ' does not exist');
			}

			/** @var \OCA\Talk\Service\RoomService $talkRoomService */
			$talkRoomService = Server::get(\OCA\Talk\Service\RoomService::class);
			try {
				$room = $talkRoomService->createOneToOneConversation($humanUser, $teamAgentUser);
			} catch (\OCA\Talk\Exceptions\RoomNotFoundException|\InvalidArgumentException $e) {
				throw new TeamAgentUserException('Failed to create the 1-1 conversation with the team agent user ' . $teamAgentUserId, previous: $e);
			}
		}

		// Either side of the pair can be missing: a freshly created one-to-one
		// conversation only has the human in it, and Talk retains the
		// conversation when one participant of a filled pair leaves — a
		// requester who left must be back in before the reply, or they cannot
		// open it. Filling without an enforced user restores the whole pair.
		/** @var \OCA\Talk\Service\ParticipantService $talkParticipantService */
		$talkParticipantService = Server::get(\OCA\Talk\Service\ParticipantService::class);
		$talkParticipantService->ensureOneToOneRoomIsFilled($room);

		return $room;
	}

	/**
	 * Called by ChattyLLMTaskListener instead of posting the team agent answer
	 * in Talk: it will post the answer in the 1-1 Talk conversation thread.
	 *
	 * When the generation was triggered by a mention in a group room, the
	 * answer is still posted in the private 1-1 conversation, and the
	 * explanation message standing in the group room is edited into the
	 * pointer to the answer (see postGroupRoomPointer).
	 *
	 * @param Session $session
	 * @param string $content The assistant message content
	 * @param string|null $pendingActions The pending sensitive actions (confirmation request) if any
	 * @param string|null $inputTranscript The transcript of the human's audio input, if any:
	 *                                     it is posted before the answer, as the team agent
	 * @param int|null $audioFileId The id of the generated speech audio task output, if any:
	 *                              it is posted after the answer as a Talk voice message
	 * @param list<int> $outputFileIds The ids of the generated files of a multimodal answer:
	 *                                 they are posted after the answer as Talk file shares
	 * @return void
	 */
	public function postTeamAgentTalkReply(
		Session $session,
		string $content,
		?string $pendingActions,
		?string $inputTranscript = null,
		?int $audioFileId = null,
		array $outputFileIds = [],
	): void {
		if ($session->getRequesterUserId() === null) {
			return;
		}
		// only for team agent sessions
		if (!class_exists('OCA\Talk\Chat\ChatManager')) {
			return;
		}
		$teamAgentUser = $this->userManager->get($session->getUserId());
		if ($teamAgentUser === null) {
			$this->logger->warning('The team agent user was deleted while a team agent answer was being handled');
			// the answer will never be posted: the explanation must not linger
			$this->deleteGenerationExplanation($session);
			return;
		}
		$humanUser = $this->userManager->get($session->getRequesterUserId());
		if ($humanUser === null) {
			$this->logger->warning('The requester user was deleted while a team agent answer was being handled');
			// the answer will never be posted: the explanation must not linger
			$this->deleteGenerationExplanation($session);
			return;
		}
		try {
			$room = $this->getOrCreateOneToOneRoom($humanUser, $teamAgentUser->getUID());
		} catch (TeamAgentUserException|\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			$this->logger->warning('Could not get the 1-1 Talk room to post a team agent reply', [
				'agentuserId' => $teamAgentUser->getUID(),
				'humanUserId' => $humanUser->getUID(),
				'exception' => $e,
			]);
			// the answer will never be posted: the explanation must not linger
			$this->deleteGenerationExplanation($session);
			return;
		}

		// answers for sessions that started in a group room are threaded,
		// the ones of a 1-1 conversation are plain 1-1 messages
		$threaded = $this->isAnswerThreaded($session);

		// the answer replaces the pending explanation message in place, so
		// that no deleted-message tombstone is left: the explanation is the
		// last message, standing after the latest human input
		$explanationComment = $this->getGenerationExplanationComment($session);

		// when the session was triggered by a mention in a group room, the
		// pending explanation message stands there, as a reply to the
		// mention: it must not be edited into the messages posted in the
		// 1-1 conversation, it is later edited into the pointer message
		$explanationRoom = $this->getGenerationExplanationRoom($session);
		$groupExplanationRoom = ($explanationRoom !== null
				&& $explanationRoom->getType() !== \OCA\Talk\Room::TYPE_ONE_TO_ONE)
			? $explanationRoom
			: null;
		if ($groupExplanationRoom !== null) {
			$explanationComment = null;
		}

		// when the human sent a voice message, the team agent posts its transcript
		// first, so the human sees what was heard, then the answer;
		// the transcript is the raw speech-to-text output, not translated
		$transcriptContent = null;
		if ($inputTranscript !== null && trim($inputTranscript) !== '') {
			$transcriptContent = '🎙️: _"' . trim($inputTranscript) . '"_';
		}
		if ($transcriptContent !== null) {
			$transcriptComment = null;
			if ($explanationComment !== null) {
				// the transcript becomes the explanation message, the answer
				// is posted right after it as a new message
				$transcriptComment = $this->editGenerationExplanation($session, $room, $explanationComment, $transcriptContent);
			}
			if ($transcriptComment === null) {
				// no editable explanation (none, tombstoned, or it stands in
				// the group room of the mention): the 1-1 explanation is
				// deleted and the transcript is posted as a new message
				if ($groupExplanationRoom === null) {
					$this->deleteGenerationExplanation($session);
				}
				$this->postTeamAgentMessage(
					$room,
					$session,
					$transcriptContent,
					referenceId: null,
					threaded: $threaded,
				);
			}
			$postedComment = $this->postTeamAgentMessage(
				$room,
				$session,
				$content,
				referenceId: null,
				threaded: $threaded,
			);
		} else {
			$postedComment = null;
			// an empty answer content means the turn only carries a confirmation
			// request: the explanation stays pending for it instead of being
			// edited into an empty message
			if (trim($content) !== '' && $explanationComment !== null) {
				$postedComment = $this->editGenerationExplanation($session, $room, $explanationComment, $content);
			}
			if ($postedComment !== null) {
				$this->notifyEditedTeamAgentMessage($room, $postedComment);
			} else {
				// no explanation or the edit failed: it is deleted and the
				// answer is posted as a new message; an empty answer content
				// leaves the explanation pending for the confirmation request
				if (trim($content) !== '' && $groupExplanationRoom === null) {
					$this->deleteGenerationExplanation($session);
				}
				$postedComment = $this->postTeamAgentMessage(
					$room,
					$session,
					$content,
					referenceId: null,
					threaded: $threaded,
				);
			}
		}

		// generated files of a multimodal answer are posted as Talk file
		// shares, then the spoken answer as a voice message; a posted file is
		// a delivered reply of the turn even when there is no text answer
		$fileComment = $this->postGeneratedFileMessages($room, $session, $threaded, $outputFileIds);
		if ($audioFileId !== null) {
			$voiceComment = $this->postTeamAgentTalkFileMessage($room, $session, $threaded, $audioFileId, true);
			$fileComment ??= $voiceComment;
			if ($voiceComment === null) {
				// the audio task did produce the spoken answer, but it could
				// not be shared in Talk: the human must not be left without
				// any clue about the missing voice message
				$this->postTeamAgentMessage(
					$room,
					$session,
					$this->getUserL10n((string)$session->getRequesterUserId())->t('(the voice version of this answer could not be posted)'),
					threaded: $threaded,
				);
			}
		}

		$confirmPosted = false;
		$confirmationComment = null;
		if ($pendingActions !== null && trim($pendingActions) !== '') {
			// a new confirmation supersedes a previous unanswered one:
			// remove the 👍/👎 reactions of the superseded confirmation message
			$this->removePendingConfirmationReactions($session);
			// the confirmation request is posted as natural language;
			// fall back to the raw actions JSON if it cannot be formatted
			$confirmationContent = $this->agencyActionService->formatConfirmationMessage(
				$pendingActions,
				$this->getUserL10n((string)$session->getRequesterUserId()),
			) ?? $pendingActions;
			// the pending explanation message becomes the confirmation request,
			// so that no deleted-message tombstone is left: confirmation requests
			// come alone, without reply content, transcript or attachments
			$confirmationComment = null;
			$explanationComment = $this->getGenerationExplanationComment($session);
			if ($explanationComment !== null && $groupExplanationRoom === null) {
				// the reference id is required for the listener to resolve the
				// session when the user reacts 👍/👎 on the confirmation message
				$explanationComment->setReferenceId(self::CONFIRMATION_REFERENCE_PREFIX . $session->getId() . ':' . time());
				$confirmationComment = $this->editGenerationExplanation($session, $room, $explanationComment, $confirmationContent);
				if ($confirmationComment !== null) {
					$this->addTeamAgentReaction($room, $session->getUserId(), (int)$confirmationComment->getId(), self::REACTION_APPROVE);
					$this->addTeamAgentReaction($room, $session->getUserId(), (int)$confirmationComment->getId(), self::REACTION_REJECT);
					$this->notifyEditedTeamAgentMessage($room, $confirmationComment);
				}
			}
			if ($confirmationComment === null) {
				// no pending explanation or the edit failed: it is deleted and
				// the confirmation request is posted as a new message
				if ($groupExplanationRoom === null) {
					$this->deleteGenerationExplanation($session);
				}
				$confirmationComment = $this->postTeamAgentMessage(
					$room,
					$session,
					$confirmationContent,
					referenceId: self::CONFIRMATION_REFERENCE_PREFIX . $session->getId() . ':' . time(),
					addApproveRejectReactions: true,
					threaded: $threaded,
				);
			}
			if ($confirmationComment !== null) {
				$confirmPosted = true;
				// remember the confirmation message to remove the 👍/👎 reactions
				// if the user sends a new message instead of reacting
				$session->setAgencyConfirmationRoomToken($room->getToken());
				$session->setAgencyConfirmationCommentId((int)$confirmationComment->getId());
				try {
					$this->sessionMapper->update($session);
				} catch (Exception $e) {
					$this->logger->error('Failed to store the pending confirmation of the team agent session', ['exception' => $e]);
				}
			}
		}

		if ($postedComment !== null || $fileComment !== null || $confirmPosted) {
			// the pointer links to the answer, to the posted file when the
			// turn only delivered one, or to the confirmation request
			// when the turn only carries it
			$pointerComment = $postedComment ?? $fileComment ?? $confirmationComment;
			try {
				$this->postGroupRoomPointer($session, $room, $pointerComment, $groupExplanationRoom);
			} catch (\Throwable $e) {
				$this->logger->error('Failed to post the answer pointer message in the origin Talk room', ['exception' => $e]);
			}
			// an explanation that was not edited into the answer, the confirmation
			// request or the pointer (e.g. the turn only delivered a file) must not
			// stay as a stale "generating an answer" message with a dead ⏹️ button.
			// If a newer message superseded this turn, the database already tracks
			// the explanation of the new turn, which must not be cleared
			$explanationComment = $this->getGenerationExplanationComment($session);
			if ($explanationComment !== null && $this->isPendingGenerationExplanation($session, $explanationComment)) {
				$this->deleteGenerationExplanation($session);
			}
		}

		// an agency confirmation turn has no reply content, only the confirmation message
		$this->markGenerationCompleted($session, $postedComment !== null || $fileComment !== null || $confirmPosted);
	}

	/**
	 * Post the silent marker of a scheduled task run in the task's Talk thread,
	 * as the team agent: "⏳ Run of <date>". The run output replaces it in place
	 * (postAgentTalkReply finds it through the generation explanation tracking).
	 * No ⏹️ stop button: a run cannot be meaningfully interrupted between its
	 * start and its end.
	 *
	 * The thread is the only delivery surface of the run results: when no
	 * thread is stored on the assignment yet, the marker opens it, and when
	 * the stored thread no longer exists (the human deleted the thread or the
	 * whole 1-1 conversation), the tracking is forgotten and a new thread is
	 * created. The thread id is stored back on the assignment after the run
	 * reply (storeScheduledTaskThread).
	 *
	 * @param Session $session The run session, with the requester user id and
	 *                         the Talk thread of the assignment stamped on it
	 * @param int $runTimestamp The start time of the run
	 * @param string $humanUserId The requester user id, for l10n
	 * @param string $threadTitle The title of the thread to (re)create
	 * @return void
	 */
	public function postAssignmentRunMarker(Session $session, int $runTimestamp, string $humanUserId, string $threadTitle): void {
		if (!class_exists('OCA\Talk\Chat\ChatManager')) {
			return;
		}
		$teamAgentUser = $this->userManager->get($session->getUserId());
		$humanUser = $this->userManager->get($humanUserId);
		if ($teamAgentUser === null || $humanUser === null) {
			return;
		}
		try {
			$room = $this->getOrCreateOneToOneRoom($humanUser, $teamAgentUser->getUID());
		} catch (TeamAgentUserException|\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			$this->logger->warning('Could not get the 1-1 Talk room to post the run marker of a scheduled task', [
				'teamAgentUserId' => $teamAgentUser->getUID(),
				'humanUserId' => $humanUser->getUID(),
				'exception' => $e,
			]);
			return;
		}

		// the thread id is the id of the thread starter comment: when it is
		// gone, the thread was deleted and a new one must be opened
		if ($session->getThreadId() !== null) {
			try {
				/** @var \OCA\Talk\Chat\ChatManager $chatManager */
				$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
				$chatManager->getComment($room, (string)$session->getThreadId());
			} catch (\Throwable $e) {
				$session->setThreadId(null);
				try {
					$this->sessionMapper->update($session);
				} catch (Exception $e2) {
					$this->logger->error('Failed to forget the deleted Talk thread of a scheduled task', ['exception' => $e2]);
				}
			}
		}

		$content = self::RUN_MARKER_PREFIX . $this->getUserL10n($humanUserId)->t('Run of %s', [$this->formatRunTimestamp($runTimestamp, $humanUserId)]) . '_';
		$markerComment = $this->postTeamAgentMessage(
			$room,
			$session,
			$content,
			threaded: true,
			silent: true,
			threadTitleOverride: $threadTitle,
		);
		if ($markerComment === null) {
			$this->logger->warning('Could not post the run marker of a scheduled task in Talk', [
				'teamAgentUserId' => $teamAgentUser->getUID(),
				'humanUserId' => $humanUser->getUID(),
			]);
			return;
		}
		// the run output is edited into the marker in place
		$session->setTeamAgentReplyRoomToken($room->getToken());
		$session->setTeamAgentReplyMessageId((int)$markerComment->getId());
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to store the run marker of a scheduled task', ['exception' => $e]);
		}
	}

	/**
	 * The header of a scheduled task run output in the Talk thread, so that the
	 * successive runs of a recurring task can be told apart:
	 * "**Run of Tue 24 Nov 2026, 09:00**", in the requester's language and timezone.
	 */
	public function getAssignmentRunHeader(int $runTimestamp, string $humanUserId): string {
		return '**' . $this->getUserL10n($humanUserId)->t('Run of %s', [$this->formatRunTimestamp($runTimestamp, $humanUserId)]) . '**';
	}

	/**
	 * The run time of a scheduled task, formatted in the requester's timezone.
	 */
	private function formatRunTimestamp(int $runTimestamp, string $humanUserId): string {
		try {
			$timezone = $this->dateTimeZone->getTimeZone(userId: $humanUserId);
		} catch (\Throwable $e) {
			$timezone = new \DateTimeZone('UTC');
		}
		return (new \DateTimeImmutable('@' . $runTimestamp))->setTimezone($timezone)->format('D j M Y, H:i');
	}

	/**
	 * Get or create the team agent's conversation subfolder for the room, like
	 * Talk's attachment flow does.
	 *
	 * The folder-level room share Talk creates for access control makes Talk
	 * post a generic "file_shared" system message for the folder. The share is
	 * created from a background job without a user session, so that message
	 * would be posted as "Guest". While the folder is resolved, the request
	 * route is set to Talk's attachment endpoint, for which Talk posts no such
	 * message, and restored afterwards.
	 */
	private function getOrCreateTeamAgentConversationFolder(\OCA\Talk\Room $room, Session $session): \OCP\Files\Folder {
		return $this->runWithAttachmentFolderRoute(function () use ($room, $session): \OCP\Files\Folder {
			/** @var \OCA\Talk\Service\ConversationFolderService $conversationFolderService */
			$conversationFolderService = Server::get(\OCA\Talk\Service\ConversationFolderService::class);
			return $conversationFolderService->getOrCreateSubfolder($session->getUserId(), $room, false);
		});
	}

	/**
	 * Run the callback while the request route points to Talk's attachment
	 * endpoint, so that Talk's system message listener treats the room share
	 * created inside like one of its own attachment flow: no generic
	 * "file_shared" message for the folder share.
	 *
	 * The request parameters cannot be removed again, so the former route
	 * value is restored, or an empty one when there was none (background job).
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	private function runWithAttachmentFolderRoute(callable $callback) {
		$request = Server::get(IRequest::class);
		$previousRoute = null;
		$routeOverridden = false;
		if (method_exists($request, 'setUrlParameters')) {
			$previousRoute = $request->getParam('_route');
			/** @psalm-suppress UndefinedMethod
			 * not part of the public OCP\IRequest API, but provided by the
			 * core request implementation */
			$request->setUrlParameters(['_route' => self::TALK_ATTACHMENT_FOLDER_ROUTE]);
			$routeOverridden = true;
		} else {
			$this->logger->warning(
				'The request does not support overriding URL parameters: Talk will post a generic file_shared message for the team agent conversation folder'
			);
		}
		try {
			return $callback();
		} finally {
			if ($routeOverridden) {
				/** @psalm-suppress UndefinedMethod */
				$request->setUrlParameters(['_route' => $previousRoute ?? '']);
			}
		}
	}

	/**
	 * Shares every generated file of an answer as a Talk file message.
	 *
	 * @return IComment|null The first posted file share message, to be used as
	 *                       the reply pointer of the turn when it delivered no text answer
	 */
	private function postGeneratedFileMessages(\OCA\Talk\Room $room, Session $session, bool $threaded, array $outputFileIds): ?IComment {
		$fileComment = null;
		foreach ($outputFileIds as $outputFileId) {
			$postedFileComment = $this->postTeamAgentTalkFileMessage($room, $session, $threaded, (int)$outputFileId, false);
			$fileComment ??= $postedFileComment;
		}
		return $fileComment;
	}

	/**
	 * Post a generated file of a team agent answer (task output) in Talk:
	 * the file is copied from the task output storage into the team agent's
	 * conversation folder for the room, like Talk's own attachment flow,
	 * and posted as a "file_shared" message as the team agent, in the thread of
	 * the answer.
	 *
	 * The task processing worker may mount the team agent home storage before it
	 * is registered in the database, in which case the freshly created
	 * conversation folder cannot be re-resolved when its room share is
	 * created ("Node does not exist"). The process mounts are therefore torn
	 * down and set up again for the team agent user before a single retry.
	 *
	 * Best effort: failures are logged, the text answer is already posted.
	 *
	 * @return IComment|null The posted file share message, null when it could not be posted
	 */
	private function postTeamAgentTalkFileMessage(\OCA\Talk\Room $room, Session $session, bool $threaded, int $fileId, bool $asVoiceMessage): ?IComment {
		if (!class_exists('OCA\Talk\Service\ConversationFolderService')) {
			return null;
		}
		try {
			return $this->doPostTeamAgentTalkFileMessage($room, $session, $threaded, $fileId, $asVoiceMessage);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not post the generated file of a team agent answer on the first attempt', [
				'teamAgentUserId' => $session->getUserId(),
				'fileId' => $fileId,
				'exception' => $e,
			]);
		}

		$teamAgentUser = $this->userManager->get($session->getUserId());
		if ($teamAgentUser !== null) {
			try {
				$this->setupManager->tearDown();
				$this->setupManager->setupForUser($teamAgentUser);
				$this->logger->warning('The filesystem of the team agent user was re-set up to retry posting a generated file of a team agent answer', [
					'teamAgentUserId' => $teamAgentUser->getUID(),
					'fileId' => $fileId,
				]);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not re-set up the filesystem of the team agent user', [
					'teamAgentUserId' => $teamAgentUser->getUID(),
					'exception' => $e,
				]);
			}
		}

		try {
			return $this->doPostTeamAgentTalkFileMessage($room, $session, $threaded, $fileId, $asVoiceMessage);
		} catch (\Throwable $e) {
			$this->logger->error('Could not store the generated file of a team agent answer in the Talk conversation folder', [
				'teamAgentUserId' => $session->getUserId(),
				'fileId' => $fileId,
				'exception' => $e,
			]);
			return null;
		}
	}

	/**
	 * Attempt to copy a generated file of a team agent answer (task output) into
	 * the team agent's conversation folder for the room and post it as a Talk
	 * file share.
	 *
	 * @return IComment|null The posted file share message, null when it could not be posted
	 * @throws \OCP\Files\NotFoundException
	 * @throws \OCP\Files\NotPermittedException
	 */
	protected function doPostTeamAgentTalkFileMessage(\OCA\Talk\Room $room, Session $session, bool $threaded, int $fileId, bool $asVoiceMessage): ?IComment {
		$node = $this->taskProcessingService->getOutputFile($fileId);

		// the stored mimetype of task output files is unreliable
		// (providers write extension-less names), sniff the real one
		$stream = $node->fopen('rb');
		$head = $stream !== false ? fread($stream, 4096) : false;
		if ($stream !== false) {
			fclose($stream);
		}
		$sniffedMimeType = is_string($head) ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($head) : false;
		/** @var string $mimeType */
		$mimeType = is_string($sniffedMimeType) && $sniffedMimeType !== '' ? $sniffedMimeType : 'application/octet-stream';

		$subfolder = $this->getOrCreateTeamAgentConversationFolder($room, $session);

		$extension = match ($mimeType) {
			'image/png' => 'png',
			'image/jpeg' => 'jpg',
			'image/webp' => 'webp',
			'image/gif' => 'gif',
			'audio/mpeg' => 'mp3',
			'audio/wav', 'audio/x-wav' => 'wav',
			'application/pdf' => 'pdf',
			default => preg_replace('/[^A-Za-z0-9]/', '', substr($mimeType, strpos($mimeType, '/') + 1)) ?: 'bin',
		};
		$baseName = $asVoiceMessage ? 'voice-message' : 'generated';
		$fileName = $baseName . '-' . time() . '-' . random_int(1000, 9999) . '.' . $extension;

		// a server-side copy, the task output file itself stays untouched:
		// the chat message attachment and the task output endpoints reference it
		/** @var \OCP\Files\Node $finalNode */
		$finalNode = $node->copy($subfolder->getPath() . '/' . $fileName);

		$metaData = ['mimeType' => $mimeType];
		if ($asVoiceMessage && ($mimeType === 'audio/mpeg' || $mimeType === 'audio/wav')) {
			// Talk only renders the voice message bubble for these mimetypes
			$metaData['messageType'] = 'voice-message';
		}

		$threadId = \OCA\Talk\Model\Thread::THREAD_NONE;
		if ($threaded && $session->getThreadId() !== null) {
			$threadId = $session->getThreadId();
		}

		/** @var \OCA\Talk\Chat\ChatManager $chatManager */
		$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
		$comment = $chatManager->addSystemMessage(
			$room,
			null,
			'users',
			$session->getUserId(),
			json_encode([
				'message' => 'file_shared',
				'parameters' => [
					'fileId' => (string)$finalNode->getId(),
					'metaData' => $metaData,
				],
			]),
			new DateTime(),
			true,
			null,
			null,
			false,
			false,
			$threadId,
		);
		if ($threaded && $session->getThreadId() === null) {
			// a file-only answer has no text message to open the session
			// thread on: the first shared file becomes the thread root, so
			// the next shares and private follow-ups join it
			$this->openSessionThread($room, $session, $comment, $this->getSessionThreadTitle($session));
		}
		return $comment;
	}

	/**
	 * When the answer was requested by an @mention from a group Talk room,
	 * post a short pointer message there, as the team agent, in reply to the mention:
	 * it mentions the human user and links to the message posted
	 * in the private 1-1 conversation with the team agent.
	 *
	 * When the generation explanation stands in the group room (it was posted
	 * as a reply to the mention), it is edited into the pointer message
	 * instead, so that no tombstone and no additional message is left.
	 *
	 * Messages sent in the 1-1 conversation or in its threads do not trigger
	 * a pointer: their answers are posted in that same conversation.
	 */
	private function postGroupRoomPointer(Session $session, \OCA\Talk\Room $oneToOneRoom, IComment $answerComment, ?\OCA\Talk\Room $explanationRoom = null): void {
		$seenRoomToken = $session->getTeamAgentSeenRoomToken();
		$seenCommentId = $session->getTeamAgentSeenCommentId();
		if ($seenRoomToken === null || $seenCommentId === null) {
			return;
		}
		try {
			$seenRoom = $this->getRoomByToken($seenRoomToken);
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			$this->logger->warning('Cannot post the answer pointer message, the Talk room of the mention was not found', ['token' => $seenRoomToken]);
			return;
		}
		if ($seenRoom->getType() === \OCA\Talk\Room::TYPE_ONE_TO_ONE) {
			// the message was sent in the 1-1 conversation or one of its threads,
			// the answer was posted there: no pointer message needed
			return;
		}
		$requesterUserId = $session->getRequesterUserId();
		if ($requesterUserId === null) {
			return;
		}

		// the mention message to reply to must be a chat message of the handled room
		try {
			/** @var \OCA\Talk\Chat\CommentsManager $commentsManager */
			$commentsManager = Server::get(\OCA\Talk\Chat\CommentsManager::class);
			$mentionComment = $commentsManager->getCommentsById([(string)$seenCommentId])[(string)$seenCommentId] ?? null;
		} catch (\Throwable $e) {
			$this->logger->warning('Cannot post the answer pointer message, the handled Talk message was not found', ['commentId' => $seenCommentId]);
			return;
		}
		if ($mentionComment === null) {
			return;
		}
		if ($mentionComment->getActorId() !== $requesterUserId) {
			return;
		}

		if ($explanationRoom !== null) {
			// the explanation message posted as a reply to the mention becomes
			// the pointer message: no tombstone, no additional message.
			// Only edit while it is still the explanation, so that a notice
			// (interrupted, failure) is not turned into a pointer
			$explanationComment = $this->getGenerationExplanationComment($session);
			if ($explanationComment !== null
				&& $explanationComment->getMessage() === $this->getGenerationExplanationContent($requesterUserId)) {
				$pointerComment = $this->editGenerationExplanation($session, $explanationRoom, $explanationComment, $this->getRoomPointerContent($oneToOneRoom, $answerComment, $requesterUserId, $session));
				if ($pointerComment !== null) {
					$this->notifyEditedTeamAgentMessage($explanationRoom, $pointerComment);
					return;
				}
				// the edit failed: the fallback pointer posted below succeeds,
				// the stale "generating an answer" message must not stay next
				// to it. When the fallback post throws, the caller's cleanup
				// deletes the explanation as well.
				$this->deleteGenerationExplanation($session);
			}
		}

		// no pending explanation, it was already turned into a notice, or the
		// edit failed: the pointer is posted as a new message
		$this->postRoomPointer($seenRoom, $mentionComment, $oneToOneRoom, $answerComment, $session->getUserId(), $session);
	}

	/**
	 * The content of a pointer message: it mentions the human user and links,
	 * inside the sentence, to the message posted in the private 1-1
	 * conversation with the team agent.
	 */
	private function getRoomPointerContent(\OCA\Talk\Room $oneToOneRoom, IComment $answerComment, string $requesterUserId, ?Session $session = null): string {
		$threadId = (int)($answerComment->getMetaData()[\OCA\Talk\Model\Message::METADATA_THREAD_ID] ?? 0);
		if ($threadId === 0) {
			// file share messages carry no thread metadata: they are anchored
			// to the thread they were posted in, or are the thread root
			// themselves, which the session then remembers
			$threadId = (int)$answerComment->getTopmostParentId();
			if ($threadId === 0 && $session !== null && (int)$session->getThreadId() === (int)$answerComment->getId()) {
				$threadId = (int)$session->getThreadId();
			}
		}
		$urlParams = [
			'token' => $oneToOneRoom->getToken(),
			'_fragment' => 'message_' . $answerComment->getId(),
		];
		if ($threadId !== 0) {
			// like Talk's notification links: thread context is needed to open the message
			$urlParams['threadId'] = $threadId;
		}
		$link = $this->urlGenerator->linkToRouteAbsolute('spreed.Page.showCall', $urlParams);
		return '@"' . $requesterUserId . '" '
			. $this->getUserL10n($requesterUserId)->t('I answered to you in [our private conversation](%s)', [$link]);
	}

	/**
	 * Post a pointer message in the origin Talk room, as the team agent, in reply to
	 * the human's message: it mentions the human user and links, inside the
	 * sentence, to the message posted in the private 1-1 conversation with
	 * the team agent.
	 *
	 * The message is identical whether the team agent answered or refused access,
	 * so that room members cannot infer who has access to the team agent.
	 */
	private function postRoomPointer(
		\OCA\Talk\Room $originRoom,
		IComment $mentionComment,
		\OCA\Talk\Room $oneToOneRoom,
		IComment $answerComment,
		string $teamAgentUserId,
		?Session $session = null,
	): void {
		if ($mentionComment->getObjectType() !== 'chat'
			|| $mentionComment->getObjectId() !== (string)$originRoom->getId()
			|| $mentionComment->getActorType() !== 'users') {
			return;
		}

		$content = $this->getRoomPointerContent($oneToOneRoom, $answerComment, $mentionComment->getActorId(), $session);

		/** @var \OCA\Talk\Chat\ChatManager $chatManager */
		$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
		$chatManager->sendMessage(
			$originRoom,
			null,
			'users',
			$teamAgentUserId,
			$content,
			new DateTime(),
			replyTo: $mentionComment,
		);
	}

	/**
	 * Called by AgentReactionListener when a human user reacts ⏹️ in Talk
	 * to stop the current generation of a team agent session.
	 *
	 * The reaction is added by the requester on the ⏹️ reaction of the
	 * pending "generating an answer" explanation message.
	 * The pending generation task is cancelled; when one was cancelled, the
	 * ⏹️ reactions are removed and the explanation message is edited into a
	 * short "stopped" notice (the message will not be answered).
	 * When nothing is running, the reaction is ignored so that a generation
	 * that just completed can still remove its ⏹️ stop button.
	 *
	 * A stopped message stays in the session as a pending human message:
	 * the generation of the next message includes it in the team agent context.
	 *
	 * @param string $humanUserId
	 * @param \OCA\Talk\Room $room
	 * @param IComment $comment
	 * @return void
	 */
	public function handleStopReaction(string $humanUserId, \OCA\Talk\Room $room, IComment $comment): void {
		try {
			$session = $this->sessionMapper->getTeamAgentSessionByExplanationMessage($room->getToken(), (int)$comment->getId());
		} catch (DoesNotExistException|Exception $e) {
			// no session is currently handling this message
			return;
		}
		if ($session->getRequesterUserId() !== $humanUserId) {
			// only the human user the team agent session is dedicated to may stop it
			return;
		}
		if (!$this->teamAgentsService->canRequesterAccessTeamAgent($session, $humanUserId)) {
			// the requester may have lost the access to the team agent since the message was sent
			return;
		}

		$cancelledCount = $this->chatService->cancelPendingGenerationTasks($session->getUserId(), (int)$session->getId());
		if ($cancelledCount === 0) {
			// nothing is scheduled or running: keep the message for the completing generation
			return;
		}

		// the generation will not answer: the team agent forgets the message, so
		// no late answer can be applied to it; the stop button is spent, the
		// stop reactions are cleaned up and the explanation message becomes
		// a short "stopped" notice
		$messageId = (int)$comment->getId();
		$this->deleteReaction($room, (string)$session->getUserId(), $messageId, self::REACTION_STOP);
		$this->deleteReaction($room, $humanUserId, $messageId, self::REACTION_STOP);
		$explanationComment = $this->getGenerationExplanationComment($session);
		$stoppedComment = null;
		if ($explanationComment !== null) {
			// italic, like the explanation message, so that the notice is
			// visually distinct from the team agent answers
			$content = '🛑 _' . $this->getUserL10n($humanUserId)->t('You stopped me.') . '_';
			$stoppedComment = $this->editGenerationExplanation($session, $room, $explanationComment, $content);
		}
		if ($stoppedComment === null) {
			// no pending explanation or the edit failed: the stale
			// "generating an answer" message is deleted
			$this->deleteGenerationExplanation($session);
		}
		$this->endAssignmentRun($session);
		$this->forgetSeenMessage($session);
	}

	/**
	 * Called by a listener when a human user reacts in Talk to a confirmation message
	 * (sensitive actions of the agency feature).
	 *
	 * The team agent removes its own 👍/👎 (only the user's reaction remains),
	 * marks the message as read, and does the same as when confirming
	 * or rejecting from the assistant UI.
	 *
	 * @param string $humanUserId
	 * @param int $sessionId
	 * @param int $messageId The id of the Talk message that was reacted to
	 * @param string $reaction
	 * @return void
	 */
	public function handleConfirmationReaction(string $humanUserId, int $sessionId, int $messageId, string $reaction, \OCA\Talk\Room $room): void {
		if (!in_array($reaction, [self::REACTION_APPROVE, self::REACTION_REJECT], true)) {
			return;
		}
		try {
			$session = $this->sessionMapper->getSessionById($sessionId);
		} catch (DoesNotExistException|Exception $e) {
			$this->logger->warning('Could not find the session matching the Talk reaction', [
				'humanUserId' => $humanUserId,
				'sessionId' => $sessionId,
			]);
			return;
		}
		if ($session->getRequesterUserId() === null) {
			// the session is not a team agent session
			return;
		}
		if ($session->getRequesterUserId() !== $humanUserId) {
			// the reaction was not added by the human user the team agent session is dedicated to
			return;
		}
		if (!$this->teamAgentsService->canRequesterAccessTeamAgent($session, $humanUserId)) {
			// the requester may have lost the access to the team agent since the confirmation
			// was requested: they must not be able to run an action with the team agent's rights
			return;
		}
		if ($session->getAgencyConfirmationCommentId() !== $messageId
			|| $session->getAgencyConfirmationRoomToken() !== $room->getToken()) {
			// the reacted message is not the pending confirmation of the
			// session: it was superseded or implicitly answered, the reaction
			// is stale and must not trigger a confirmation follow-up
			return;
		}
		// the confirmation is being processed: it is not pending anymore
		$session->setAgencyConfirmationRoomToken(null);
		$session->setAgencyConfirmationCommentId(null);

		// remove the team agent's own thumbs so only the one of the user remains,
		// then mark the confirmation as being processed
		$this->deleteReaction($room, $session->getUserId(), $messageId, self::REACTION_APPROVE);
		$this->deleteReaction($room, $session->getUserId(), $messageId, self::REACTION_REJECT);
		$this->markTalkMessageRead($room, $session->getUserId(), $messageId);
		// remember the seen message to post the failure notice if the
		// generation fails, and to find the mention to reply to with the
		// pointer message
		$session->setTeamAgentSeenRoomToken($room->getToken());
		$session->setTeamAgentSeenCommentId($messageId);
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to store the seen confirmation of the team agent session', ['exception' => $e]);
		}
		// tell the user the follow-up answer is being generated, in the place
		// where it will be posted, unless an explanation is already displayed
		$this->postGenerationExplanation($session);
		try {
			$this->scheduleTeamAgentGeneration($session, $reaction === self::REACTION_APPROVE ? 1 : 0);
		} catch (InternalException|NotFoundException|BadRequestException|UnauthorizedException $e) {
			$this->logger->error('Failed to schedule the confirmation follow-up after a Talk reaction', ['exception' => $e]);
			$this->handleGenerationFailure($session);
		}
	}

	private function postTeamAgentMessage(
		\OCA\Talk\Room $room,
		Session $session,
		string $content,
		?string $referenceId = null,
		bool $addApproveRejectReactions = false,
		bool $threaded = true,
		bool $silent = false,
		?IComment $replyTo = null,
		?string $threadTitleOverride = null,
	): ?IComment {
		if (trim($content) === '') {
			return null;
		}
		$teamAgentUser = $this->userManager->get($session->getUserId());
		if ($teamAgentUser === null) {
			return null;
		}
		/** @var \OCA\Talk\Chat\ChatManager $chatManager */
		$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);

		$threadId = \OCA\Talk\Model\Thread::THREAD_NONE;
		$threadTitle = '';
		if ($replyTo !== null) {
			// a reply joins the thread of the replied-to message: the session
			// thread logic does not apply
			$threaded = false;
		}
		if ($threaded) {
			if ($session->getThreadId() !== null) {
				// answer in the existing thread of the session
				$threadId = $session->getThreadId();
			} else {
				// create the thread of the "real chat session"
				$threadId = \OCA\Talk\Model\Thread::THREAD_CREATE;
				$threadTitle = $threadTitleOverride ?? $this->getSessionThreadTitle($session);
			}
		}

		try {
			$comment = $chatManager->sendMessage(
				$room,
				null,
				'users',
				$session->getUserId(),
				$content,
				new DateTime(),
				replyTo: $replyTo,
				referenceId: $referenceId ?? '',
				silent: $silent,
				threadId: $threadId,
				threadTitle: $threadTitle,
			);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to post a team agent message in Talk', ['exception' => $e]);
			return null;
		}

		if ($threadId === \OCA\Talk\Model\Thread::THREAD_CREATE) {
			// ChatManager only sets the thread metadata, the thread and the thread_created
			// system message are created by the caller, like Talk's ChatController does
			$this->openSessionThread($room, $session, $comment, $threadTitle);
		} elseif ($threaded) {
			$this->storeSessionThreadId($session, $comment);
		}

		if ($addApproveRejectReactions) {
			$this->addTeamAgentReaction($room, $session->getUserId(), (int)$comment->getId(), self::REACTION_APPROVE);
			$this->addTeamAgentReaction($room, $session->getUserId(), (int)$comment->getId(), self::REACTION_REJECT);
		}
		return $comment;
	}

	private function getSessionThreadTitle(Session $session): string {
		return $session->getTitle() ?? $this->getTeamAgentDisplayName($this->getTeamAgentByUserIdOrFail($session));
	}

	/**
	 * Open the Talk thread of the session on the posted comment and remember
	 * it, so the next messages of the session are posted in it.
	 */
	private function openSessionThread(\OCA\Talk\Room $room, Session $session, IComment $comment, string $threadTitle): void {
		/** @var \OCA\Talk\Service\ThreadService $threadService */
		$threadService = Server::get(\OCA\Talk\Service\ThreadService::class);
		$thread = null;
		try {
			$thread = $threadService->createThread($room, (int)$comment->getId(), $threadTitle);
		} catch (\Throwable $e) {
			// the message is already posted: this is not a failure for
			// the caller, only the thread could not be created, so the
			// thread id is not remembered and the next message will try
			// to create the thread again
			$this->logger->error('Failed to create the Talk thread of the team agent session', ['exception' => $e]);
		}
		if ($thread === null) {
			return;
		}
		try {
			/** @var \OCA\Talk\Chat\ChatManager $chatManager */
			$chatManager = Server::get(\OCA\Talk\Chat\ChatManager::class);
			$chatManager->addSystemMessage(
				$room,
				null,
				'users',
				$session->getUserId(),
				json_encode([
					'message' => 'thread_created',
					'parameters' => [
						'thread' => (int)$comment->getId(),
						'title' => $thread->getName(),
					],
				]),
				new DateTime(),
				sendNotifications: false,
				replyTo: $comment,
				shouldSkipLastMessageUpdate: true,
			);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to post the thread_created system message', ['exception' => $e]);
		}
		$this->storeSessionThreadId($session, $comment);
	}

	private function storeSessionThreadId(Session $session, IComment $comment): void {
		// remember the thread, so the next messages are posted in it
		$threadId = (int)($comment->getTopmostParentId() ?: $comment->getId());
		if ($session->getThreadId() !== $threadId) {
			$session->setThreadId($threadId);
			try {
				$this->sessionMapper->update($session);
			} catch (Exception $e) {
				$this->logger->error('Failed to store the Talk thread of the team agent session', ['exception' => $e]);
			}
		}
	}

	/**
	 * Forget the seen message once the answer flow is done, so that no late
	 * answer can be applied to it. Its ⏹️ stop button was already handled
	 * through the explanation message lifecycle.
	 */
	private function forgetSeenMessage(Session $session): void {
		if ($session->getTeamAgentSeenRoomToken() === null
			&& $session->getTeamAgentSeenCommentId() === null) {
			return;
		}
		$session->setTeamAgentSeenRoomToken(null);
		$session->setTeamAgentSeenCommentId(null);
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to forget the seen message of the team agent session', ['exception' => $e]);
		}
	}

	/**
	 * The generation failed and no answer will be posted: a failure notice
	 * is posted where the answer would have been posted and the seen message
	 * is forgotten.
	 */
	private function handleGenerationFailure(Session $session): void {
		$this->postGenerationFailureNotice($session);
		$this->endAssignmentRun($session);
		$this->forgetSeenMessage($session);
	}

	/**
	 * End the run of a scheduled task whose generation was stopped or failed:
	 * its pending actions cannot be answered in Talk anymore, and as long as
	 * they are set, the next runs are skipped.
	 */
	private function endAssignmentRun(Session $session): void {
		if ($session->getAssignmentId() === null || $session->getAgencyPendingActions() === null) {
			return;
		}
		$session->setAgencyConversationToken(null);
		$session->setAgencyPendingActions(null);
		try {
			$this->sessionMapper->update($session);
		} catch (Exception $e) {
			$this->logger->error('Failed to clear the pending actions of a scheduled task run', ['exception' => $e]);
		}
	}

	/**
	 * Post the failure notice of a generation that will not be answered,
	 * as the team agent: it replaces the pending explanation message in place,
	 * wherever it stands (the group room of the mention, or the private 1-1
	 * conversation where the answer would have been posted, threaded like
	 * the answers).
	 *
	 * The pending explanation message is edited into the notice, so that no
	 * deleted-message tombstone is left; otherwise the notice is posted as a
	 * new message, as a reply to the group mention when there is one. The
	 * notice is not silent: the user must learn that their message will not
	 * be answered.
	 */
	private function postGenerationFailureNotice(Session $session): void {
		$humanUser = $this->userManager->get((string)$session->getRequesterUserId());
		if ($humanUser === null) {
			return;
		}
		$teamAgentUserId = (string)$session->getUserId();
		if ($this->userManager->get($teamAgentUserId) === null) {
			return;
		}
		try {
			$oneToOneRoom = $this->getOrCreateOneToOneRoom($humanUser, $teamAgentUserId);
		} catch (TeamAgentUserException|\OCA\Talk\Exceptions\RoomNotFoundException $e) {
			$this->logger->warning('Could not get the 1-1 Talk room to post the generation failure notice', [
				'teamAgentUserId' => $teamAgentUserId,
				'humanUserId' => $humanUser->getUID(),
				'exception' => $e,
			]);
			return;
		}

		// italic, like the explanation message, so that the notice is
		// visually distinct from the team agent answers
		$content = '🔴 _' . $this->getUserL10n($humanUser->getUID())->t('Something went wrong when answering your message.') . '_';
		$explanationComment = $this->getGenerationExplanationComment($session);
		$noticeComment = null;
		$explanationRoom = $this->getGenerationExplanationRoom($session);
		if ($explanationComment !== null && $explanationRoom !== null) {
			$noticeComment = $this->editGenerationExplanation($session, $explanationRoom, $explanationComment, $content);
		}
		if ($noticeComment !== null) {
			$this->notifyEditedTeamAgentMessage($explanationRoom, $noticeComment);
			return;
		}
		// no pending explanation or the edit failed
		$this->deleteGenerationExplanation($session);
		$mentionComment = $this->getGroupMentionComment($session);
		if ($mentionComment !== null) {
			try {
				$groupRoom = $this->getRoomByToken((string)$session->getTeamAgentSeenRoomToken());
			} catch (\OCA\Talk\Exceptions\RoomNotFoundException $e) {
				$groupRoom = null;
			}
			if ($groupRoom !== null) {
				$this->postTeamAgentMessage(
					$groupRoom,
					$session,
					$content,
					threaded: false,
					replyTo: $mentionComment,
				);
				return;
			}
		}
		$this->postTeamAgentMessage(
			$oneToOneRoom,
			$session,
			$content,
			threaded: $this->isAnswerThreaded($session),
		);
	}

	/**
	 * Called by postAgentTalkReply once the answer flow is done.
	 *
	 * @param Session $session
	 * @param bool $postedInTalk Whether the answer was successfully posted in Talk
	 * @return void
	 */
	public function markGenerationCompleted(Session $session, bool $postedInTalk): void {
		if ($session->getUserId() === null) {
			return;
		}
		if (!$postedInTalk) {
			// nothing was posted: the user must learn that their message
			// will not be answered
			$this->handleGenerationFailure($session);
			return;
		}
		$this->forgetSeenMessage($session);
	}

	/**
	 * Called by ChattyLLMTaskListener when the generation task of a team agent session failed
	 *
	 * @param string $sessionOwnerUserId The team agent user id owning the session
	 * @param int $sessionId
	 * @return void
	 */
	public function markGenerationFailed(string $sessionOwnerUserId, int $sessionId): void {
		try {
			$session = $this->sessionMapper->getUserSession($sessionOwnerUserId, $sessionId);
		} catch (DoesNotExistException|Exception $e) {
			$this->logger->warning('Cannot find the session of a failed team agent message generation', ['sessionId' => $sessionId]);
			return;
		}
		if ($session->getRequesterUserId() === null) {
			return;
		}
		// the generation failed: the user must learn that their message
		// will not be answered
		$this->handleGenerationFailure($session);
	}

	/**
	 * A pending agency confirmation was implicitly answered
	 * (a new human message was sent, or a new confirmation supersedes it):
	 * remove the team agent's own 👍/👎 reactions on the pending confirmation
	 * message and clear the confirmation tracking.
	 *
	 * The session caller is responsible for persisting the cleared fields.
	 */
	private function removePendingConfirmationReactions(Session $session): void {
		$commentId = $session->getAgencyConfirmationCommentId();
		$roomToken = $session->getAgencyConfirmationRoomToken();
		if ($commentId === null || $roomToken === null) {
			return;
		}
		$session->setAgencyConfirmationRoomToken(null);
		$session->setAgencyConfirmationCommentId(null);
		try {
			$room = $this->getRoomByToken($roomToken);
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			// the room was deleted, the reactions are gone with it
			return;
		}
		$this->deleteReaction($room, $session->getUserId(), $commentId, self::REACTION_APPROVE);
		$this->deleteReaction($room, $session->getUserId(), $commentId, self::REACTION_REJECT);
	}

	/**
	 * Set the read marker of the team agent user in the Talk room to the given
	 * message, so the team agent has really "read" the human message it handles.
	 *
	 * Also dismisses the mention notification of the team agent, like Talk's own
	 * read-marker endpoint does when the marker is set to the last message.
	 *
	 * The marker replaces the former 👀 reaction as the "seen" signal: it is
	 * not visible as a reaction in the room, but it clears the team agent user's
	 * unread state, and with the public read status of team agent users it shows
	 * as a read receipt to the human user.
	 */
	private function markTalkMessageRead(\OCA\Talk\Room $room, string $teamAgentUserId, int $messageId): void {
		if ($this->userManager->get($teamAgentUserId) === null) {
			return;
		}
		try {
			/** @var \OCA\Talk\Service\ParticipantService $participantService */
			$participantService = Server::get(\OCA\Talk\Service\ParticipantService::class);
			$participant = $participantService->getParticipant($room, $teamAgentUserId);
			$participantService->updateLastReadMessage($participant, $messageId);
			/** @var \OCA\Talk\Chat\Notifier $notifier */
			$notifier = Server::get(\OCA\Talk\Chat\Notifier::class);
			$notifier->markMentionNotificationsRead($room, $teamAgentUserId);
		} catch (\OCA\Talk\Exceptions\ParticipantNotFoundException $e) {
			// the team agent is not a participant of the room anymore
			$this->logger->warning('Cannot mark a Talk message as read for a team agent, the team agent is not a participant', ['teamAgentUserId' => $teamAgentUserId, 'messageId' => $messageId]);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to mark a Talk message as read for a team agent', ['exception' => $e, 'teamAgentUserId' => $teamAgentUserId, 'messageId' => $messageId]);
		}
	}

	/**
	 * Delete a reaction of the given user in a Talk room.
	 * Used for the team agent's own automatic reactions and, when a stop was
	 * processed, for the ⏹️ of the human user who requested the stop.
	 */
	private function deleteReaction(\OCA\Talk\Room $room, string $userId, int $messageId, string $reaction): void {
		if (trim($reaction) === '' || $this->userManager->get($userId) === null) {
			return;
		}
		try {
			/** @var \OCA\Talk\Chat\ReactionManager $reactionManager */
			$reactionManager = Server::get(\OCA\Talk\Chat\ReactionManager::class);
			$reactionManager->deleteReactionMessage(
				$room,
				'users',
				$userId,
				$userId,
				$messageId,
				$reaction,
			);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to remove a reaction on a Talk message', ['exception' => $e, 'userId' => $userId, 'messageId' => $messageId]);
		}
	}

	private function addTeamAgentReaction(\OCA\Talk\Room $room, string $teamAgentUserId, int $messageId, string $reaction): void {
		$teamAgentUser = $this->userManager->get($teamAgentUserId);
		if ($teamAgentUser === null) {
			return;
		}
		try {
			/** @var \OCA\Talk\Chat\ReactionManager $reactionManager */
			$reactionManager = Server::get(\OCA\Talk\Chat\ReactionManager::class);
			$reactionManager->addReactionMessage(
				$room,
				'users',
				$teamAgentUserId,
				$teamAgentUser->getDisplayName() ?: $teamAgentUserId,
				$messageId,
				$reaction,
			);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to add an automatic reaction on a team agent message in Talk', ['exception' => $e]);
		}
	}

	private function getRoomByToken(string $token): \OCA\Talk\Room {
		/** @var \OCA\Talk\Manager $talkManager */
		$talkManager = Server::get(\OCA\Talk\Manager::class);
		return $talkManager->getRoomByToken($token);
	}

	/**
	 * The name of the Talk room where the conversation of a team agent session
	 * started, when the origin room is a group room. The identity context of
	 * the generation tasks mentions it, no other task attribute does.
	 *
	 * @param Session $session
	 * @return string|null
	 */
	private function getOriginRoomInfo(Session $session): ?string {
		if ($session->getRoomToken() === null) {
			return null;
		}
		try {
			$originRoom = $this->getRoomByToken($session->getRoomToken());
		} catch (\OCA\Talk\Exceptions\RoomNotFoundException) {
			return null;
		}
		if ($originRoom->getType() === \OCA\Talk\Room::TYPE_ONE_TO_ONE) {
			// 1-1 conversations need no origin mention, everything happens there
			return null;
		}
		return $originRoom->getName();
	}

	private function getTeamAgentByUserIdOrFail(Session $session): TeamAgent {
		$teamAgent = $this->teamAgentsService->getTeamAgentByUserId($session->getUserId());
		if ($teamAgent === null) {
			throw new TeamAgentUserException('TeamAgent user ' . $session->getUserId() . ' not found');
		}
		return $teamAgent;
	}

}
