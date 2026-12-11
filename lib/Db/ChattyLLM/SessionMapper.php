<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db\ChattyLLM;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Session>
 */
class SessionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'assistant_chat_sns', Session::class);
	}

	/**
	 * @param string $userId
	 * @param integer $sessionId
	 * @return boolean
	 * @throws \OCP\DB\Exception
	 */
	public function exists(string $userId, int $sessionId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));

		try {
			return $this->findEntity($qb) !== null;
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return false;
		} catch (\OCP\AppFramework\Db\MultipleObjectsReturnedException $e) {
			return true;
		}
	}

	/**
	 * @param string $userId
	 * @param int $sessionId
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getUserSession(string $userId, int $sessionId): Session {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));

		return $this->findEntity($qb);
	}

	/**
	 * @param string $userId
	 * @param int $assignmentId
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getUserSessionForAssignment(string $userId, int $assignmentId): Session {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('assignment_id', $qb->createPositionalParameter($assignmentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));

		return $this->findEntity($qb);
	}

	/**
	 * @return list<int>
	 * @throws \OCP\DB\Exception
	 */
	public function getUserSessionIdsForAssignment(string $userId, int $assignmentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('assignment_id', $qb->createPositionalParameter($assignmentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		$result = $qb->executeQuery();
		$sessionIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();
		return $sessionIds;
	}

	/**
	 * Get the session ids for the given assignments owned by the user.
	 *
	 * @param list<int> $assignmentIds
	 * @return array<int, int> session ids by assignment id
	 * @throws \OCP\DB\Exception
	 */
	public function getSessionIdsForAssignments(string $userId, array $assignmentIds): array {
		$sessionIds = [];
		foreach (array_chunk($assignmentIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'assignment_id')
				->from($this->getTableName())
				->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
				->andWhere($qb->expr()->in('assignment_id', $qb->createPositionalParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$sessionIds[(int)$row['assignment_id']] = (int)$row['id'];
			}
			$result->closeCursor();
		}
		return $sessionIds;
	}

	/**
	 * Get the team agent session owned by the given team agent user for the requester
	 * in the origin Talk room.
	 *
	 * @param string $userId The team agent user id (owner of the session)
	 * @param string $requesterUserId
	 * @param string $roomToken
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getTeamAgentSession(string $userId, string $requesterUserId, string $roomToken): Session {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('requester_user_id', $qb->createPositionalParameter($requesterUserId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('room_token', $qb->createPositionalParameter($roomToken, IQueryBuilder::PARAM_STR)))
			->orderBy('timestamp', 'DESC')
			->setMaxResults(1);
		return $this->findEntity($qb);
	}

	/**
	 * Lock the team agent session rows of the given team agent user and requester, so
	 * that a concurrent get-or-create waits for the transaction to end before
	 * it creates a second session for the same context. No-op on SQLite.
	 *
	 * @param string $userId The team agent user id (owner of the sessions)
	 * @param string $requesterUserId
	 * @return void
	 * @throws Exception
	 */
	public function lockTeamAgentSessionsForRequester(string $userId, string $requesterUserId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('requester_user_id', $qb->createPositionalParameter($requesterUserId, IQueryBuilder::PARAM_STR)))
			->forUpdate();
		$result = $qb->executeQuery();
		$result->closeCursor();
	}

	/**
	 * Get the team agent session owned by the given team agent user that posts in the given Talk thread.
	 *
	 * @param string $userId The team agent user id (owner of the session)
	 * @param int $threadId The Talk thread id (same as the id of the thread starter Talk comment)
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getTeamAgentSessionByThread(string $userId, int $threadId): Session {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('thread_id', $qb->createPositionalParameter($threadId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('requester_user_id'))
			->orderBy('timestamp', 'DESC')
			->setMaxResults(1);
		return $this->findEntity($qb);
	}

	/**
	 * Get the team agent session owned by the given team agent user that currently holds
	 * the given agency conversation token.
	 *
	 * The tasks of a voice interaction carry the conversation token that was
	 * stored on the team agent session when they were scheduled, so the token
	 * identifies the session they run in.
	 *
	 * The token column is a TEXT one that cannot be fully indexed; the lookup
	 * still scans only the sessions of the given team agent user through the
	 * user_id index, which are few.
	 *
	 * @param string $userId The team agent user id (owner of the session)
	 * @param string $conversationToken The agency conversation token of the session
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getTeamAgentSessionByAgencyConversationToken(string $userId, string $conversationToken): Session {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('agency_conversation_token', $qb->createPositionalParameter($conversationToken, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->isNotNull('requester_user_id'))
			->orderBy('timestamp', 'DESC')
			->setMaxResults(1);
		return $this->findEntity($qb);
	}

	/**
	 * Get the team agent session whose currently pending "generating an answer"
	 * explanation (or scheduled task run marker) is the given Talk message.
	 *
	 * The session stores the room token and comment id of the pending
	 * explanation it will edit the answer into, so they identify the session
	 * that is currently generating: a ⏹️ reaction added there by the requester
	 * stops the generation of that session.
	 *
	 * @param string $roomToken The Talk room token of the explanation message
	 * @param int $commentId The Talk comment id of the explanation message
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getTeamAgentSessionByExplanationMessage(string $roomToken, int $commentId): Session {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('team_agent_reply_room_token', $qb->createPositionalParameter($roomToken, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('team_agent_reply_message_id', $qb->createPositionalParameter($commentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('requester_user_id'))
			->orderBy('timestamp', 'DESC')
			->setMaxResults(1);
		return $this->findEntity($qb);
	}

	/**
	 * @param int $sessionId
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getSessionById(int $sessionId): Session {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @return \Generator<array-key, Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getAllUserSessions(string $userId): \Generator {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));

		yield from $this->yieldEntities($qb);
	}

	/**
	 * @param string $userId
	 * @param bool $isAssignment
	 * @return list<Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getUserSessions(string $userId, bool $isAssignment): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->orderBy('timestamp', 'DESC');

		if ($isAssignment) {
			$qb->andWhere($qb->expr()->isNotNull('assignment_id'));
		} else {
			$qb->andWhere($qb->expr()->isNull('assignment_id'));
		}

		return $this->findEntities($qb);
	}

	/**
	 * Find the user's chat sessions (not the ones of assignments) whose title or a visible message
	 * (not a system message) contains the search term, case-insensitive. Newest sessions first.
	 *
	 * @param string $userId
	 * @param string $term
	 * @param int|null $since Only sessions created at or after this Unix timestamp
	 * @param int|null $until Only sessions created at or before this Unix timestamp
	 * @param int $limit
	 * @param int $offset
	 * @return array<int, int|null> Session ID => ID of the newest matching message, or null when only the title matches
	 * @throws \OCP\DB\Exception
	 */
	public function searchUserSessionIds(string $userId, string $term, ?int $since, ?int $until, int $limit, int $offset = 0): array {
		$qb = $this->db->getQueryBuilder();
		$pattern = '%' . $this->db->escapeLikeParameter($term) . '%';
		$qb->select('s.id', 's.timestamp')
			->selectAlias($qb->func()->max('m.id'), 'last_match_id')
			->from($this->getTableName(), 's')
			->leftJoin('s', 'assistant_chat_msgs', 'm', $qb->expr()->andX(
				$qb->expr()->eq('m.session_id', 's.id'),
				$qb->expr()->neq('m.role', $qb->createNamedParameter(Message::ROLE_SYSTEM, IQueryBuilder::PARAM_STR)),
				$qb->expr()->iLike('m.content', $qb->createNamedParameter($pattern, IQueryBuilder::PARAM_STR)),
			))
			->where($qb->expr()->eq('s.user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->isNull('s.assignment_id'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('s.title', $qb->createNamedParameter($pattern, IQueryBuilder::PARAM_STR)),
				$qb->expr()->isNotNull('m.id'),
			))
			->groupBy('s.id', 's.timestamp')
			->orderBy('s.timestamp', 'DESC')
			->addOrderBy('s.id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);

		if ($since !== null) {
			$qb->andWhere($qb->expr()->gte('s.timestamp', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		}
		if ($until !== null) {
			$qb->andWhere($qb->expr()->lte('s.timestamp', $qb->createNamedParameter($until, IQueryBuilder::PARAM_INT)));
		}

		$lastMatchIds = [];
		$result = $qb->executeQuery();
		try {
			while ($row = $result->fetch()) {
				$lastMatchIds[(int)$row['id']] = $row['last_match_id'] === null ? null : (int)$row['last_match_id'];
			}
		} finally {
			$result->closeCursor();
		}
		return $lastMatchIds;
	}

	/**
	 * @return array<Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getRememberedUserSessions(string $userId, int $limit = 0, ?int $excludeSessionId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('is_remembered', $qb->createPositionalParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('timestamp', 'DESC');

		if ($excludeSessionId !== null) {
			$qb->andWhere($qb->expr()->neq('id', $qb->createPositionalParameter($excludeSessionId, IQueryBuilder::PARAM_INT)));
		}

		if ($limit > 0) {
			$qb->setMaxResults($limit);
		}

		return $this->findEntities($qb);
	}

	/**
	 * Remembered sessions that are due for a summary attempt
	 *
	 * @param int $maxAttempts sessions with this many failed attempts are skipped
	 * @param int $now sessions whose retry time is later are skipped
	 * @return array<Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getRememberedUserSessionsWithOutdatedSummaries(string $userId, int $limit, int $maxAttempts, int $now): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('is_remembered', $qb->createPositionalParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_summary_up_to_date', $qb->createPositionalParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('summary_attempts', $qb->createPositionalParameter($maxAttempts, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('summary_retry_after', $qb->createPositionalParameter($now, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit)
			->orderBy('timestamp', 'DESC');

		return $this->findEntities($qb);
	}

	/**
	 * @return array<Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getRememberedSessionsWithOutdatedSummaries(int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('is_remembered', $qb->createPositionalParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_summary_up_to_date', $qb->createPositionalParameter(0, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit)
			->orderBy('timestamp', 'DESC');

		return $this->findEntities($qb);
	}

	/**
	 * Remembered sessions that are due for a summary attempt
	 *
	 * @param int $maxAttempts sessions with this many failed attempts are skipped
	 * @param int $now sessions whose retry time is later are skipped
	 * @return array<Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getRememberedUserSessionsWithoutSummaries(string $userId, int $limit, int $maxAttempts, int $now): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('is_remembered', $qb->createPositionalParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('summary'))
			->andWhere($qb->expr()->lt('summary_attempts', $qb->createPositionalParameter($maxAttempts, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('summary_retry_after', $qb->createPositionalParameter($now, IQueryBuilder::PARAM_INT)))
			->setMaxResults($limit)
			->orderBy('timestamp', 'DESC');

		return $this->findEntities($qb);
	}

	/**
	 * @param string $userId
	 * @param integer $sessionId
	 * @param string $title
	 * @throws \OCP\DB\Exception
	 * @throws \RuntimeException
	 */
	public function updateSessionTitle(string $userId, int $sessionId, string $title) {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('title', $qb->createPositionalParameter($title, IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));

		$qb->executeStatement();
	}

	/**
	 * @param string $userId
	 * @param list<int> $sessionIds
	 * @return list<Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getUserSessionsByIds(string $userId, array $sessionIds): array {
		$sessions = [];
		foreach (array_chunk($sessionIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select(Session::$columns)
				->from($this->getTableName())
				->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
				->andWhere($qb->expr()->in('id', $qb->createPositionalParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$sessions = array_merge($sessions, $this->findEntities($qb));
		}
		return $sessions;
	}

	/**
	 * @param string $requesterUserId
	 * @return list<Session>
	 * @throws \OCP\DB\Exception
	 */
	public function getTeamAgentSessionsByRequester(string $requesterUserId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Session::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('requester_user_id', $qb->createPositionalParameter($requesterUserId, IQueryBuilder::PARAM_STR)));
		return $this->findEntities($qb);
	}

	/**
	 * @param string $userId
	 * @param list<int> $sessionIds
	 * @throws \OCP\DB\Exception
	 * @throws \RuntimeException
	 */
	public function deleteSessionsByUser(string $userId, array $sessionIds): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->in('id', $qb->createParameter('ids')));

		foreach (array_chunk($sessionIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function deleteAllSessionsForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));

		$qb->executeStatement();
	}

	/**
	 * @param string $requesterUserId
	 * @throws \OCP\DB\Exception
	 */
	public function deleteAllSessionsForRequester(string $requesterUserId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('requester_user_id', $qb->createPositionalParameter($requesterUserId, IQueryBuilder::PARAM_STR)));

		$qb->executeStatement();
	}

	public function updateSessionIsRemembered(?string $userId, int $sessionId, bool $is_remembered) {
		$session = $this->getUserSession($userId, $sessionId);
		$session->setIsRemembered($is_remembered);
		$this->update($session);
	}
}
