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
 * @extends QBMapper<PersonalAgent>
 */
class PersonalAgentMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'assistant_personal_agents', PersonalAgent::class);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getById(int $id): PersonalAgent {
		$qb = $this->db->getQueryBuilder();
		$qb->select(PersonalAgent::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getByUserId(string $userId): PersonalAgent {
		$qb = $this->db->getQueryBuilder();
		$qb->select(PersonalAgent::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		return $this->findEntity($qb);
	}

	/**
	 * Store whether the agent may access everything, unless the user has chosen that already
	 *
	 * @return bool whether this call stored it
	 * @throws Exception
	 */
	public function setUnrestrictedIfUnset(int $id, bool $isUnrestricted): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('is_unrestricted', $qb->createPositionalParameter((int)$isUnrestricted, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('is_unrestricted'));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Store whether the agent may access everything, even if it does not change, so the
	 * agent row is locked until the transaction ends
	 *
	 * @throws Exception
	 */
	public function setUnrestricted(int $id, bool $isUnrestricted): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('is_unrestricted', $qb->createPositionalParameter((int)$isUnrestricted, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Lock the agent row until the transaction ends, without changing it, so that what is
	 * read afterwards stays as it is for the rest of the transaction
	 *
	 * @throws Exception
	 */
	public function lock(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('is_unrestricted', 'is_unrestricted')
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Delete the agents of a user together with their scope
	 *
	 * @throws Exception
	 */
	public function deleteByUserId(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		$result = $qb->executeQuery();
		$agentIds = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$agentIds[] = (int)$row['id'];
		}
		$result->closeCursor();

		if ($agentIds === []) {
			return;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->delete('assistant_agent_scope')
			->where($qb->expr()->in('agent_id', $qb->createPositionalParameter($agentIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('id', $qb->createPositionalParameter($agentIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}
}
