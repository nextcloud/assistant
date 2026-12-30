<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db\ChattyLLM;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * @method \string getUserId()
 * @method \void setUserId(string $userId)
 * @method \string|null getTitle()
 * @method \void setTitle(?string $title)
 * @method \string|null getSummary()
 * @method \void setSummary(?string $title)
 * @method \int getTimestamp()
 * @method \void setTimestamp(int $timestamp)
 * @method \string|null getAgencyConversationToken()
 * @method \void setAgencyConversationToken(?string $agencyConversationToken)
 * @method \string|null getAgencyPendingActions()
 * @method \void setAgencyPendingActions(?string $agencyPendingActions)
 * @method \void setAssignmentId(?int $id)
 * @method \int|null getAssignmentId()
 * @method \string|null getRequesterUserId()
 * @method \void setRequesterUserId(?string $requesterUserId)
 * @method \string|null getRoomToken()
 * @method \void setRoomToken(?string $roomToken)
 * @method \int|null getThreadId()
 * @method \void setThreadId(?int $threadId)
 * @method \string|null getTeamAgentSeenRoomToken()
 * @method \void setTeamAgentSeenRoomToken(?string $agentSeenRoomToken)
 * @method \int|null getTeamAgentSeenCommentId()
 * @method \void setTeamAgentSeenCommentId(?int $agentSeenCommentId)
 * @method \string|null getAgencyConfirmationRoomToken()
 * @method \void setAgencyConfirmationRoomToken(?string $agencyConfirmationRoomToken)
 * @method \int|null getAgencyConfirmationCommentId()
 * @method \void setAgencyConfirmationCommentId(?int $agencyConfirmationCommentId)
 * @method \string|null getTeamAgentReplyRoomToken()
 * @method \void setTeamAgentReplyRoomToken(?string $agentExplanationRoomToken)
 * @method \int|null getTeamAgentReplyMessageId()
 * @method \void setTeamAgentReplyMessageId(?int $agentExplanationMessageId)
 * @method \int getSummaryAttempts()
 * @method \void setSummaryAttempts(int $summaryAttempts)
 * @method \int getSummaryRetryAfter()
 * @method \void setSummaryRetryAfter(int $summaryRetryAfter)
 */
class Session extends Entity implements \JsonSerializable {
	/** @var string */
	protected $userId;
	/** @var ?string */
	protected $title;
	/** @var int */
	protected $timestamp;
	/** @var ?string */
	protected $agencyConversationToken;
	/** @var ?string */
	protected $agencyPendingActions;

	/**
	 * Will be used to inject into assistant memories upon calling LLM
	 *
	 * @var ?string
	 */
	protected $summary;

	/** @var int */
	protected $isSummaryUpToDate;

	/**
	 * Failed summary attempts since the last successful one
	 *
	 * @var int
	 */
	protected $summaryAttempts;

	/**
	 * Unix time before which no new summary attempt is made
	 *
	 * @var int
	 */
	protected $summaryRetryAfter;

	/**
	 * Whether to remember the insights from this chat session across all chat sessions
	 *
	 * @var int
	 */
	protected $isRemembered;

	/**
	 * Session can be linked to assignments that run in this session
	 * @var ?int
	 */
	protected $assignmentId;

	/**
	 * When the session is owned by a team agent (team agent-as-a-user feature): the NC user id
	 * of the human user the team agent converses with
	 * @var ?string
	 */
	protected $requesterUserId;

	/**
	 * When the session is used by a team agent through Talk: the token of the
	 * Talk room where the conversation started (the 1-1 conversation for
	 * direct messages, the origin room for mentions)
	 * @var ?string
	 */
	protected $roomToken;

	/**
	 * When the session is used by a team agent through Talk: the id of the Talk thread for this session
	 * @var ?int
	 */
	protected $threadId;

	/**
	 * The Talk room + comment of the last human message read by the team agent,
	 * used to post the failure notice and the origin room pointer message
	 * once the requested message generation completed/failed
	 * @var ?string
	 */
	protected $teamAgentSeenRoomToken;

	/** @var ?int */
	protected $teamAgentSeenCommentId;

	/**
	 * The Talk room + comment of the pending confirmation message
	 * (sensitive actions of the agency feature), used to remove the
	 * 👍/👎 reactions when the confirmation is answered implicitly
	 * @var ?string
	 */
	protected $agencyConfirmationRoomToken;

	/** @var ?int */
	protected $agencyConfirmationCommentId;

	/**
	 * The Talk room + comment of the pending "generating an answer"
	 * explanation message, posted where the answer will be posted and
	 * deleted again when the answer is posted or the generation
	 * fails or is stopped
	 * @var ?string
	 */
	protected $teamAgentReplyRoomToken;

	/** @var ?int */
	protected $teamAgentReplyMessageId;

	public static $columns = [
		'id',
		'user_id',
		'title',
		'timestamp',
		'agency_conversation_token',
		'agency_pending_actions',
		'summary',
		'is_summary_up_to_date',
		'is_remembered',
		'assignment_id',
		'requester_user_id',
		'room_token',
		'thread_id',
		'team_agent_seen_room_token',
		'team_agent_seen_comment_id',
		'agency_confirmation_room_token',
		'agency_confirmation_comment_id',
		'team_agent_reply_room_token',
		'team_agent_reply_message_id',
		'summary_attempts',
		'summary_retry_after',
	];
	public static $fields = [
		'id',
		'userId',
		'title',
		'timestamp',
		'agencyConversationToken',
		'agencyPendingActions',
		'summary',
		'isSummaryUpToDate',
		'isRemembered',
		'assignmentId',
		'requesterUserId',
		'roomToken',
		'threadId',
		'teamAgentSeenRoomToken',
		'teamAgentSeenCommentId',
		'agencyConfirmationRoomToken',
		'agencyConfirmationCommentId',
		'teamAgentReplyRoomToken',
		'teamAgentReplyMessageId',
		'summaryAttempts',
		'summaryRetryAfter',
	];

	public function __construct() {
		$this->addType('userId', Types::STRING);
		$this->addType('title', Types::STRING);
		$this->addType('timestamp', Types::INTEGER);
		$this->addType('agencyConversationToken', Types::STRING);
		$this->addType('agencyPendingActions', Types::STRING);
		$this->addType('summary', Types::TEXT);
		$this->addType('isSummaryUpToDate', Types::SMALLINT);
		$this->addType('isRemembered', Types::SMALLINT);
		$this->addType('assignmentId', Types::BIGINT);
		$this->addType('requesterUserId', Types::STRING);
		$this->addType('roomToken', Types::STRING);
		$this->addType('threadId', Types::BIGINT);
		$this->addType('teamAgentSeenRoomToken', Types::STRING);
		$this->addType('teamAgentSeenCommentId', Types::BIGINT);
		$this->addType('agencyConfirmationRoomToken', Types::STRING);
		$this->addType('agencyConfirmationCommentId', Types::BIGINT);
		$this->addType('teamAgentReplyRoomToken', Types::STRING);
		$this->addType('teamAgentReplyMessageId', Types::BIGINT);
		$this->addType('summaryAttempts', Types::SMALLINT);
		$this->addType('summaryRetryAfter', Types::BIGINT);
	}

	/**
	 * Identifies the pending actions, so that an answer can be matched with the request it was given to
	 */
	public function getAgencyRequestId(): ?string {
		$pendingActions = $this->getAgencyPendingActions();
		return $pendingActions === null
			? null
			: hash('sha256', $this->getAgencyConversationToken() . "\n" . $pendingActions);
	}

	/**
	 * Whether other actions are pending now than those of the given request
	 *
	 * @param ?string $agencyRequestId null if the client did not tell which request was answered
	 */
	public function isAgencyRequestOutdated(?string $agencyRequestId): bool {
		$current = $this->getAgencyRequestId();
		return $agencyRequestId !== null && $current !== null && $agencyRequestId !== $current;
	}

	/**
	 * Lets the summary be attempted again right away, even after earlier attempts failed
	 */
	public function resetSummaryAttempts(): void {
		$this->setSummaryAttempts(0);
		$this->setSummaryRetryAfter(0);
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return [
			'id' => $this->getId(),
			'user_id' => $this->getUserId(),
			'title' => $this->getTitle(),
			'timestamp' => $this->getTimestamp(),
			'agency_conversation_token' => $this->getAgencyConversationToken(),
			'agency_pending_actions' => $this->getAgencyPendingActions(),
			'summary' => $this->getSummary(),
			'is_summary_up_to_date' => $this->getIsSummaryUpToDate(),
			'is_remembered' => $this->getIsRemembered(),
			'assignment_id' => $this->getAssignmentId(),
			'requester_user_id' => $this->getRequesterUserId(),
			'room_token' => $this->getRoomToken(),
			'thread_id' => $this->getThreadId(),
			'team_agent_seen_room_token' => $this->getTeamAgentSeenRoomToken(),
			'team_agent_seen_comment_id' => $this->getTeamAgentSeenCommentId(),
			'agency_confirmation_room_token' => $this->getAgencyConfirmationRoomToken(),
			'agency_confirmation_comment_id' => $this->getAgencyConfirmationCommentId(),
			'team_agent_reply_room_token' => $this->getTeamAgentReplyRoomToken(),
			'team_agent_reply_message_id' => $this->getTeamAgentReplyMessageId(),
		];
	}

	public function setIsSummaryUpToDate(bool $value): void {
		$this->setter('isSummaryUpToDate', [$value ? 1 : 0]);
	}

	public function setIsRemembered(bool $value): void {
		$this->setter('isRemembered', [$value ? 1 : 0]);
	}

	public function getIsSummaryUpToDate(): bool {
		return $this->getter('isSummaryUpToDate') === 1;
	}

	public function getIsRemembered(): bool {
		return $this->getter('isRemembered') === 1;
	}
}
