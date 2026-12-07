<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version040300Date20261203120000 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * Delete the chat sessions, and their messages, of scheduled tasks that were already deleted.
	 * Deleting a scheduled task through the API used to leave its session behind, still listed as a scheduled task.
	 *
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->db->tableExists('assistant_chat_sns')
			|| !$this->db->tableExists('assistant_chat_msgs')
			|| !$this->db->tableExists('assistant_assignments')) {
			return;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('s.id')
			->from('assistant_chat_sns', 's')
			->leftJoin('s', 'assistant_assignments', 'a', $qb->expr()->eq('s.assignment_id', 'a.id'))
			->where($qb->expr()->isNotNull('s.assignment_id'))
			->andWhere($qb->expr()->isNull('a.id'));
		$result = $qb->executeQuery();
		$orphanedSessionIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();

		if ($orphanedSessionIds === []) {
			return;
		}

		$deleteMessages = $this->db->getQueryBuilder();
		$deleteMessages->delete('assistant_chat_msgs')
			->where($deleteMessages->expr()->in('session_id', $deleteMessages->createParameter('ids')));
		$deleteSessions = $this->db->getQueryBuilder();
		$deleteSessions->delete('assistant_chat_sns')
			->where($deleteSessions->expr()->in('id', $deleteSessions->createParameter('ids')));

		foreach (array_chunk($orphanedSessionIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$deleteMessages->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$deleteMessages->executeStatement();
			$deleteSessions->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$deleteSessions->executeStatement();
		}

		$output->info('Deleted ' . count($orphanedSessionIds) . ' chat session(s) of scheduled tasks that were already deleted');
	}
}
