<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<AgentScope>
 */
class AgentScopeMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'assistant_agent_scope', AgentScope::class);
	}

	/**
	 * @return list<AgentScope>
	 * @throws Exception
	 */
	public function getByAgentId(int $agentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(AgentScope::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('agent_id', $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT)))
			->orderBy('app', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @return list<AgentScope>
	 * @throws Exception
	 */
	public function getByAgentIdAndApp(int $agentId, string $app): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(AgentScope::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('agent_id', $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('app', $qb->createPositionalParameter($app, IQueryBuilder::PARAM_STR)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Delete the entries of one app of an agent's scope, or all of them when $app is null
	 *
	 * @throws Exception
	 */
	public function deleteByAgentId(int $agentId, ?string $app = null): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('agent_id', $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT)));
		if ($app !== null) {
			$qb->andWhere($qb->expr()->eq('app', $qb->createPositionalParameter($app, IQueryBuilder::PARAM_STR)));
		}
		$qb->executeStatement();
	}
}
