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
 * @extends QBMapper<Message>
 */
class MessageMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'assistant_chat_msgs', Message::class);
	}

	/**
	 * @param integer $sessionId
	 * @param integer $n
	 * @param string|null $role
	 * @return Message
	 * @throws \OCP\DB\Exception
	 * @throws \RuntimeException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 */
	public function getFirstNMessages(int $sessionId, int $n = 1, ?string $role = null): Message {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Message::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)));
		if ($role !== null) {
			$qb->andWhere($qb->expr()->eq('role', $qb->createPositionalParameter($role, IQueryBuilder::PARAM_STR)));
		}
		$qb->orderBy('timestamp', 'ASC')
			->setMaxResults($n);

		return $this->findEntity($qb);
	}

	/**
	 * @param integer $sessionId
	 * @return Message
	 * @throws \OCP\DB\Exception
	 * @throws \RuntimeException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
	 */
	public function getLastHumanMessage(int $sessionId): Message {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Message::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('role', $qb->createPositionalParameter(Message::ROLE_HUMAN, IQueryBuilder::PARAM_STR)))
			->orderBy('timestamp', 'DESC')
			->setMaxResults(1);

		return $this->findEntity($qb);
	}

	public function getLastNonEmptyHumanMessage(int $sessionId): Message {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Message::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('role', $qb->createPositionalParameter(Message::ROLE_HUMAN, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->nonEmptyString('content'))
			->orderBy('timestamp', 'DESC')
			->setMaxResults(1);

		return $this->findEntity($qb);
	}

	/**
	 * @param int $sessionId
	 * @param int $cursor
	 * @param int $limit
	 * @param string $filterByRole Only include messages with this role (empty to include all)
	 * @param int|null $excludeMessageId Exclude this message before applying the limit
	 * @return list<Message>
	 * @throws \OCP\DB\Exception
	 */
	public function getMessages(int $sessionId, int $cursor, int $limit, string $filterByRole = '', ?int $excludeMessageId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Message::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setFirstResult($cursor);

		if ($filterByRole !== '') {
			$qb->andWhere($qb->expr()->eq('role', $qb->createPositionalParameter($filterByRole, IQueryBuilder::PARAM_STR)));
		}

		if ($excludeMessageId !== null) {
			$qb->andWhere($qb->expr()->neq('id', $qb->createPositionalParameter($excludeMessageId, IQueryBuilder::PARAM_INT)));
		}

		if ($limit > 0) {
			$qb->setMaxResults($limit);
		}

		$messages = $this->findEntities($qb);
		return array_reverse($messages);
	}

	/**
	 * Count the messages of each of a user's sessions whose content contains the query (case-insensitive).
	 * Only the messages displayed in the UI are searched: no system messages, and only the assistant messages of assignments.
	 *
	 * @param string $userId
	 * @param string $query
	 * @param bool $isAssignment Whether to search in the sessions for assignments (true) or not (false)
	 * @return array<int, array{count: int, last_match_id: int}> Session ID => number of matching messages and ID of the newest one, only sessions with matches
	 * @throws \OCP\DB\Exception
	 */
	public function countUserMessageMatches(string $userId, string $query, bool $isAssignment): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.session_id')
			->selectAlias($qb->func()->count('m.id'), 'match_count')
			->selectAlias($qb->func()->max('m.id'), 'last_match_id')
			->from($this->getTableName(), 'm')
			->innerJoin('m', 'assistant_chat_sns', 's', $qb->expr()->eq('m.session_id', 's.id'))
			->where($qb->expr()->eq('s.user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->iLike('m.content', $qb->createPositionalParameter('%' . $this->db->escapeLikeParameter($query) . '%', IQueryBuilder::PARAM_STR)))
			->groupBy('m.session_id');

		if ($isAssignment) {
			$qb->andWhere($qb->expr()->isNotNull('s.assignment_id'))
				->andWhere($qb->expr()->eq('m.role', $qb->createPositionalParameter(Message::ROLE_ASSISTANT, IQueryBuilder::PARAM_STR)));
		} else {
			$qb->andWhere($qb->expr()->isNull('s.assignment_id'))
				->andWhere($qb->expr()->neq('m.role', $qb->createPositionalParameter(Message::ROLE_SYSTEM, IQueryBuilder::PARAM_STR)));
		}

		$counts = [];
		$result = $qb->executeQuery();
		try {
			while ($row = $result->fetch()) {
				$counts[(int)$row['session_id']] = [
					'count' => (int)$row['match_count'],
					'last_match_id' => (int)$row['last_match_id'],
				];
			}
		} finally {
			$result->closeCursor();
		}
		return $counts;
	}

	/**
	 * Get the content of the given messages
	 *
	 * @param list<int> $messageIds
	 * @return array<int, string> Message ID => content
	 * @throws \OCP\DB\Exception
	 */
	public function getMessageContentsByIds(array $messageIds): array {
		if ($messageIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'content')
			->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($messageIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$contents = [];
		$result = $qb->executeQuery();
		try {
			while ($row = $result->fetch()) {
				$contents[(int)$row['id']] = (string)$row['content'];
			}
		} finally {
			$result->closeCursor();
		}
		return $contents;
	}

	/**
	 * Whether the session has human messages that were created before the given message
	 *
	 * @param int $sessionId
	 * @param int $messageId
	 * @return bool
	 * @throws Exception
	 */
	public function hasHumanMessagesBefore(int $sessionId, int $messageId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('role', $qb->createPositionalParameter(Message::ROLE_HUMAN, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->lt('id', $qb->createPositionalParameter($messageId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		$result = $qb->executeQuery();
		try {
			return $result->fetchOne() !== false;
		} finally {
			$result->closeCursor();
		}
	}

	/**
	 * Get the last human message that was created before the given message
	 *
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getLastHumanMessageBefore(int $sessionId, int $messageId): Message {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Message::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('role', $qb->createPositionalParameter(Message::ROLE_HUMAN, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->lt('id', $qb->createPositionalParameter($messageId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults(1);

		return $this->findEntity($qb);
	}

	/**
	 * @param int $sessionId
	 * @param integer $messageId
	 * @return Message
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getMessageById(int $sessionId, int $messageId): Message {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Message::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($messageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * @param int $sessionId
	 * @param int $ocpTaskId
	 * @return Message
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function getMessageByTaskId(int $sessionId, int $ocpTaskId): Message {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Message::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('ocp_task_id', $qb->createPositionalParameter($ocpTaskId, IQueryBuilder::PARAM_INT)))
			// concurrent task processing executors may run the same task twice,
			// which results in duplicate rows with the same ocp_task_id
			->orderBy('id', 'ASC')
			->setMaxResults(1);

		$entities = $this->findEntities($qb);
		if ($entities === []) {
			throw new DoesNotExistException('Assistant chat message with session_id ' . $sessionId . ' and ocp_task_id ' . $ocpTaskId . ' does not exist');
		}
		return $entities[0];
	}

	/**
	 * @param int $sessionId
	 * @throws \OCP\DB\Exception
	 * @throws \RuntimeException
	 * @return void
	 */
	public function deleteMessagesBySession(int $sessionId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	/**
	 * @param list<int> $sessionIds
	 * @throws \OCP\DB\Exception
	 * @throws \RuntimeException
	 * @return void
	 */
	public function deleteMessagesBySessions(array $sessionIds): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('session_id', $qb->createParameter('ids')));

		foreach (array_chunk($sessionIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}

	/**
	 * Delete the message whose regeneration replacement is the given task.
	 * A missing marker is not an error: the task may have been cancelled or the user may have deleted the message.
	 *
	 * @param int $sessionId
	 * @param int $replacementTaskId
	 * @return void
	 * @throws Exception
	 */
	public function deleteByReplacementTaskId(int $sessionId, int $replacementTaskId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('replacement_task_id', $qb->createPositionalParameter($replacementTaskId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	/**
	 * Clear the regeneration marker of a failed replacement task.
	 *
	 * @param int $sessionId
	 * @param int $replacementTaskId
	 * @return void
	 * @throws Exception
	 */
	public function clearReplacementTaskId(int $sessionId, int $replacementTaskId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('replacement_task_id', $qb->createPositionalParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('replacement_task_id', $qb->createPositionalParameter($replacementTaskId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	/**
	 * @param int $sessionId
	 * @param integer $messageId
	 * @return void
	 * @throws Exception
	 */
	public function deleteMessageById(int $sessionId, int $messageId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($messageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}
}
