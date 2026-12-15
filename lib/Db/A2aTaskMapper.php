<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<A2aTask>
 */
class A2aTaskMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'assistant_a2a_tasks', A2aTask::class);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findByTaskId(string $userId, string $taskId): A2aTask {
		$qb = $this->db->getQueryBuilder();
		$qb->select(A2aTask::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('task_id', $qb->createPositionalParameter($taskId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		return $this->findEntity($qb);
	}

	/**
	 * The A2A task whose reply the given task processing task generates, if any
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findByOcpTaskId(int $ocpTaskId): A2aTask {
		$qb = $this->db->getQueryBuilder();
		$qb->select(A2aTask::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('ocp_task_id', $qb->createPositionalParameter($ocpTaskId, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * The tasks of a session that are waiting for input
	 *
	 * @return list<A2aTask>
	 * @throws Exception
	 */
	public function findInterruptedForSession(string $userId, int $sessionId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(A2aTask::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('state', $qb->createPositionalParameter(A2aTask::INTERRUPTED_STATES, IQueryBuilder::PARAM_STR_ARRAY)));
		return $this->findEntities($qb);
	}

	/**
	 * The first message of the task that follows the one starting with the given message in its session, null if there is none
	 *
	 * @throws Exception
	 */
	public function findNextFirstMessageId(string $userId, int $sessionId, int $firstMessageId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->min('first_message_id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('first_message_id', $qb->createPositionalParameter($firstMessageId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$next = $result->fetchOne();
		$result->closeCursor();
		return $next === null || $next === false ? null : (int)$next;
	}

	/**
	 * A page of the tasks of a user, the most recently changed first
	 *
	 * @param int|null $sessionId Only the tasks of this session
	 * @param string|null $state Only the tasks in this state
	 * @param int|null $stateChangedAfter Only the tasks whose state changed after this timestamp
	 * @return list<A2aTask>
	 * @throws Exception
	 */
	public function findForUser(string $userId, ?int $sessionId, ?string $state, ?int $stateChangedAfter, int $limit, int $offset): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(A2aTask::$columns)
			->from($this->getTableName());
		$this->filter($qb, $userId, $sessionId, $state, $stateChangedAfter);
		$qb->orderBy('state_timestamp', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		return $this->findEntities($qb);
	}

	/**
	 * How many tasks {@see findForUser()} would return without a limit
	 *
	 * @throws Exception
	 */
	public function countForUser(string $userId, ?int $sessionId, ?string $state, ?int $stateChangedAfter): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'count'))
			->from($this->getTableName());
		$this->filter($qb, $userId, $sessionId, $state, $stateChangedAfter);
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	private function filter(IQueryBuilder $qb, string $userId, ?int $sessionId, ?string $state, ?int $stateChangedAfter): void {
		$qb->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		if ($sessionId !== null) {
			$qb->andWhere($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)));
		}
		if ($state !== null) {
			$qb->andWhere($qb->expr()->eq('state', $qb->createPositionalParameter($state, IQueryBuilder::PARAM_STR)));
		}
		if ($stateChangedAfter !== null) {
			$qb->andWhere($qb->expr()->gt('state_timestamp', $qb->createPositionalParameter($stateChangedAfter, IQueryBuilder::PARAM_INT)));
		}
	}

	/**
	 * @throws Exception
	 */
	public function deleteAllForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}

	/**
	 * @param list<int> $sessionIds
	 * @throws Exception
	 */
	public function deleteForSessions(string $userId, array $sessionIds): void {
		foreach (array_chunk($sessionIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->getTableName())
				->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)))
				->andWhere($qb->expr()->in('session_id', $qb->createPositionalParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}
}
