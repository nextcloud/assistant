<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db\ChattyLLM;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<MessagePersistence>
 */
class MessagePersistenceMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'assistant_chat_persist', MessagePersistence::class);
	}

	/**
	 * Open a persistence record for a task. Inserting twice fails on the
	 * unique task_id index, which also deduplicates a success event that two
	 * workers picked up.
	 *
	 * @param int $sessionId
	 * @param int $taskId
	 * @return MessagePersistence
	 * @throws \OCP\DB\Exception
	 */
	public function insertRecord(int $sessionId, int $taskId): MessagePersistence {
		$record = new MessagePersistence();
		$record->setSessionId($sessionId);
		$record->setTaskId($taskId);
		$record->setCreatedAt(time());
		$record->setStatus(MessagePersistence::STATUS_PENDING);
		return $this->insert($record);
	}

	/**
	 * @param int $taskId
	 * @return MessagePersistence
	 * @throws DoesNotExistException
	 * @throws \OCP\DB\Exception
	 */
	public function getByTaskId(int $taskId): MessagePersistence {
		$qb = $this->db->getQueryBuilder();
		$qb->select(MessagePersistence::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('task_id', $qb->createPositionalParameter($taskId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		$entities = $this->findEntities($qb);
		if ($entities === []) {
			throw new DoesNotExistException('Message persistence record for task ' . $taskId . ' does not exist');
		}
		return $entities[0];
	}

	/**
	 * The pending record of a session that a listener is still expected to be
	 * working on: an exhausted or expired record does not count as active.
	 *
	 * @param int $sessionId
	 * @return MessagePersistence|null
	 * @throws \OCP\DB\Exception
	 */
	public function getActiveBySessionId(int $sessionId): ?MessagePersistence {
		$qb = $this->db->getQueryBuilder();
		$qb->select(MessagePersistence::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('session_id', $qb->createPositionalParameter($sessionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createPositionalParameter(MessagePersistence::STATUS_PENDING, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->gt('created_at', $qb->createPositionalParameter(time() - MessagePersistence::PENDING_MAX_AGE_SECONDS, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		$entities = $this->findEntities($qb);
		return $entities[0] ?? null;
	}

	/**
	 * @param int $taskId
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByTaskId(int $taskId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('task_id', $qb->createPositionalParameter($taskId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	/**
	 * Delete the record only while it still carries the expected status: a
	 * concurrent flag (a Stop flipping it to cancelled, a retry marking it
	 * failed) loses the row to the status condition, and the caller aborts
	 * instead of erasing a decision it did not see.
	 *
	 * @param int $taskId
	 * @param string $status
	 * @return bool true when a record in the expected status was deleted
	 * @throws \OCP\DB\Exception
	 */
	public function deleteByTaskIdIfStatus(int $taskId, string $status): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('task_id', $qb->createPositionalParameter($taskId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createPositionalParameter($status, IQueryBuilder::PARAM_STR)));

		return $qb->executeStatement() > 0;
	}

	/**
	 * Record the terminal outcome of a persistence whose retries are
	 * exhausted: the task stays untouched, check_generation reads the record.
	 *
	 * @param int $taskId
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function markFailed(int $taskId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createPositionalParameter(MessagePersistence::STATUS_FAILED, IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('task_id', $qb->createPositionalParameter($taskId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	/**
	 * Write the cancelled record of a persistence the listener has not claimed
	 * yet: a Stop after the task succeeded but before the listener opened its
	 * own record would otherwise be lost. The unique task id makes the race
	 * atomic — whichever insert lands first wins.
	 *
	 * @param int $sessionId
	 * @param int $taskId
	 * @return MessagePersistence
	 * @throws \OCP\DB\Exception
	 */
	public function insertCancelledRecord(int $sessionId, int $taskId): MessagePersistence {
		$record = new MessagePersistence();
		$record->setSessionId($sessionId);
		$record->setTaskId($taskId);
		$record->setCreatedAt(time());
		$record->setStatus(MessagePersistence::STATUS_CANCELLED);
		return $this->insert($record);
	}

	/**
	 * Flag a persistence the user stopped so its storing transaction aborts
	 * instead of committing a cancelled generation's message. Only a record
	 * still pending flips: a finished or already failed store is left alone.
	 *
	 * @param int $taskId
	 * @return bool true when a pending record was flagged
	 * @throws \OCP\DB\Exception
	 */
	public function markCancelled(int $taskId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createPositionalParameter(MessagePersistence::STATUS_CANCELLED, IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('task_id', $qb->createPositionalParameter($taskId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createPositionalParameter(MessagePersistence::STATUS_PENDING, IQueryBuilder::PARAM_STR)));

		return $qb->executeStatement() > 0;
	}

	/**
	 * @param list<int> $sessionIds
	 * @return void
	 * @throws \OCP\DB\Exception
	 */
	public function deleteBySessionIds(array $sessionIds): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('session_id', $qb->createParameter('ids')));

		foreach (array_chunk($sessionIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}
}
