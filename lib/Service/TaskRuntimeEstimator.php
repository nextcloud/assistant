<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\TaskProcessing\Exception\Exception;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;

/**
 * Estimates how long a task processing task takes on this server, so the user can be told before starting a long job
 */
class TaskRuntimeEstimator {
	public const HISTORY_DAYS = 30;
	// fewer tasks don't give a meaningful average
	public const MIN_SAMPLES = 3;

	public function __construct(
		private IDBConnection $db,
		private IManager $taskProcessingManager,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Returns the seconds a task of this type takes from being scheduled to its result: the average of the successful
	 * tasks of the last HISTORY_DAYS days (of the given app if it has enough of them, otherwise of all apps),
	 * or the expected runtime the provider declares, or null if neither is known
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function estimate(string $taskTypeId, ?string $appId = null): ?int {
		$average = ($appId !== null ? $this->getAverageRuntime($taskTypeId, $appId) : null)
			?? $this->getAverageRuntime($taskTypeId);
		if ($average !== null) {
			return $average;
		}
		try {
			$expected = $this->taskProcessingManager->getPreferredProvider($taskTypeId)->getExpectedRuntime();
		} catch (Exception) {
			return null;
		}
		return $expected > 0 ? $expected : null;
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	private function getAverageRuntime(string $taskTypeId, ?string $appId = null): ?int {
		$since = $this->timeFactory->now()->getTimestamp() - self::HISTORY_DAYS * 24 * 60 * 60;
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'samples'))
			->selectAlias($qb->func()->sum($qb->func()->subtract('ended_at', 'scheduled_at')), 'total')
			->from('taskprocessing_tasks')
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Task::STATUS_SUCCESSFUL, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($taskTypeId)))
			// covered by the (status, type, last_updated) index, a finished task is not updated anymore
			->andWhere($qb->expr()->gte('last_updated', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('ended_at', 'scheduled_at'));
		if ($appId !== null) {
			$qb->andWhere($qb->expr()->eq('app_id', $qb->createNamedParameter($appId)));
		}
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		$samples = (int)($row['samples'] ?? 0);
		if ($samples < self::MIN_SAMPLES) {
			return null;
		}
		return (int)round((int)$row['total'] / $samples);
	}
}
