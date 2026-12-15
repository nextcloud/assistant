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
 * @extends QBMapper<Agent>
 */
class AgentMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'assistant_agents', Agent::class);
	}

	/**
	 * @param int $id
	 * @return Agent
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getById(int $id): Agent {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Agent::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @return list<Agent>
	 * @throws Exception
	 */
	public function getAllAgents(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Agent::$columns)
			->from($this->getTableName())
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @param string $userId
	 * @return Agent
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getByUserId(string $userId): Agent {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Agent::$columns)
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId, IQueryBuilder::PARAM_STR)));
		return $this->findEntity($qb);
	}

	/**
	 * @param Agent $agent
	 * @return Agent
	 * @throws Exception
	 */
	public function deleteAgent(Agent $agent): Agent {
		$this->delete($agent);

		$qb = $this->db->getQueryBuilder();
		$qb->delete('assistant_agents_acl')
			->where($qb->expr()->eq('agent_id', $qb->createPositionalParameter($agent->getId(), IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();

		return $agent;
	}

	/**
	 * The access control entries of an agent, as a list of {type, target}
	 *
	 * @param int $agentId
	 * @return list<array{type: string, target: string}>
	 * @throws Exception
	 */
	public function getAcl(int $agentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('type', 'target')
			->from('assistant_agents_acl')
			->where($qb->expr()->eq('agent_id', $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();

		$entries = [];
		while (($row = $result->fetchAssociative()) !== false) {
			$entries[] = [
				'type' => (string)$row['type'],
				'target' => (string)$row['target'],
			];
		}
		$result->closeCursor();
		return $entries;
	}

	/**
	 * Replace the access control entries of an agent and its restriction flag.
	 * A restricted agent only grants access to the users and groups of its
	 * access list; a restricted agent with an empty list grants access to
	 * nobody. Restricting an agent without selecting anybody is therefore
	 * possible, e.g. when the last entry was deleted along with the user or
	 * group it targeted.
	 *
	 * @param int $agentId
	 * @param list<array{type: string, target: string}> $entries
	 * @param bool $restricted
	 * @return void
	 * @throws Exception
	 */
	public function setAcl(int $agentId, array $entries, bool $restricted): void {
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('assistant_agents_acl')
				->where($qb->expr()->eq('agent_id', $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();

			foreach ($entries as $entry) {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('assistant_agents_acl')
					->values([
						'agent_id' => $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT),
						'type' => $qb->createPositionalParameter($entry['type'], IQueryBuilder::PARAM_STR),
						'target' => $qb->createPositionalParameter($entry['target'], IQueryBuilder::PARAM_STR),
					]);
				$qb->executeStatement();
			}

			$qb = $this->db->getQueryBuilder();
			$qb->update('assistant_agents')
				->set('restricted', $qb->createPositionalParameter($restricted ? 1 : 0, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();

			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw new Exception('Failed to store the agent access list: ' . $e->getMessage(), $e instanceof Exception ? $e->getCode() : 0, $e);
		}
	}

	/**
	 * Lock the row of an agent, so that concurrent get-or-create of its
	 * sessions serialize: the row exists whether or not the agent already
	 * has sessions, unlike a FOR UPDATE on the agent's session rows, which
	 * locks nothing while the first session of a context is created.
	 * No-op on SQLite.
	 *
	 * @param string $agentUserId
	 * @return void
	 * @throws Exception
	 */
	public function lockAgentRow(string $agentUserId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($agentUserId, IQueryBuilder::PARAM_STR)))
			->forUpdate();
		$result = $qb->executeQuery();
		$result->closeCursor();
	}

	/**
	 * Remove the access control entries of all agents targeting the same user or group
	 *
	 * @param string $type The ACL entry type, 'user' or 'group'
	 * @param string $target The user id or group id
	 * @return void
	 * @throws Exception
	 */
	public function deleteAclEntries(string $type, string $target): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('assistant_agents_acl')
			->where($qb->expr()->eq('type', $qb->createPositionalParameter($type, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('target', $qb->createPositionalParameter($target, IQueryBuilder::PARAM_STR)));
		$qb->executeStatement();
	}

	/**
	 * Whether the user (by own id or group membership) matches an entry of the agent ACL.
	 * An empty ACL means every user has access, unless the agent is restricted:
	 * the empty list of a restricted agent means nobody has access.
	 *
	 * @param int $agentId
	 * @param string $userId
	 * @param list<string> $groupIds
	 * @return bool
	 * @throws Exception
	 */
	public function canUserAccess(int $agentId, string $userId, array $groupIds): bool {
		return self::evaluateAcl(
			$this->getAcl($agentId),
			$this->isAgentRestricted($agentId),
			$userId,
			$groupIds,
		);
	}

	/**
	 * Whether the agent access list is a restriction.
	 * An agent that does not exist anymore is considered restricted, so it denies access.
	 *
	 * @param int $agentId
	 * @return bool
	 * @throws Exception
	 */
	private function isAgentRestricted(int $agentId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('restricted')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createPositionalParameter($agentId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$restricted = $result->fetchOne();
		$result->closeCursor();
		if ($restricted === false) {
			// the agent row is gone, e.g. the agent was deleted while a Talk
			// handler was still running with the loaded agent: deny access
			return true;
		}
		return (int)$restricted === 1;
	}

	/**
	 * The ACL decision, as pure logic so it can be tested without a database:
	 * a non-empty access list grants access to the listed users and groups only,
	 * an empty one grants access to everybody, unless the agent is restricted.
	 *
	 * @param list<array{type: string, target: string}> $entries
	 * @param bool $restricted
	 * @param string $userId
	 * @param list<string> $groupIds
	 * @return bool
	 */
	public static function evaluateAcl(array $entries, bool $restricted, string $userId, array $groupIds): bool {
		if ($entries === []) {
			return !$restricted;
		}
		foreach ($entries as $entry) {
			if ($entry['type'] === 'user' && $entry['target'] === $userId) {
				return true;
			}
			if ($entry['type'] === 'group' && in_array($entry['target'], $groupIds, true)) {
				return true;
			}
		}
		return false;
	}
}
