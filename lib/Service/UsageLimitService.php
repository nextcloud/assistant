<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use DateTimeImmutable;
use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\TaskProcessing\Task;

/**
 * Optional limit of AI requests per user and period, set by the administrator
 *
 * A request is a task of the user in the task processing table, whichever app scheduled it.
 * Failed tasks are not counted. Periods start at midnight in the user's time zone, weeks on Monday.
 * Only the places where the assistant schedules tasks enforce the limit.
 *
 * @psalm-import-type AssistantUsage from ResponseDefinitions
 */
class UsageLimitService {

	public const PERIOD_DAY = 'day';
	public const PERIOD_WEEK = 'week';
	public const PERIOD_MONTH = 'month';
	public const PERIODS = [self::PERIOD_DAY, self::PERIOD_WEEK, self::PERIOD_MONTH];
	public const DEFAULT_LIMIT = 100;

	public function __construct(
		private IAppConfig $appConfig,
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
		private IDateTimeZone $dateTimeZone,
		private IDateTimeFormatter $dateTimeFormatter,
		private IL10N $l10n,
	) {
	}

	/**
	 * The maximum number of requests per user and period, or null if usage is not limited
	 *
	 * A limit below 1 counts as no limit, so an empty or mistyped value does not block everybody.
	 */
	public function getLimit(): ?int {
		if ($this->appConfig->getValueString(Application::APP_ID, 'usage_limit_enabled', '0', lazy: true) !== '1') {
			return null;
		}
		$limit = (int)$this->appConfig->getValueString(Application::APP_ID, 'usage_limit', (string)self::DEFAULT_LIMIT, lazy: true);
		return $limit > 0 ? $limit : null;
	}

	/**
	 * @return self::PERIOD_*
	 */
	public function getPeriod(): string {
		$period = $this->appConfig->getValueString(Application::APP_ID, 'usage_limit_period', self::PERIOD_MONTH, lazy: true);
		return in_array($period, self::PERIODS, true) ? $period : self::PERIOD_MONTH;
	}

	/**
	 * Where the user stands in the current period, or null if usage is not limited
	 *
	 * @return ?AssistantUsage
	 */
	public function getUsage(string $userId): ?array {
		$limit = $this->getLimit();
		if ($limit === null) {
			return null;
		}
		$period = $this->getPeriod();
		$now = $this->timeFactory->now()->setTimezone($this->dateTimeZone->getTimeZone(false, $userId));
		[$start, $end] = self::getPeriodBounds($period, $now);
		return [
			'limit' => $limit,
			'used' => $this->countRequests($userId, $start->getTimestamp()),
			'period' => $period,
			'periodStart' => $start->getTimestamp(),
			'resetsAt' => $end->getTimestamp(),
		];
	}

	/**
	 * @throws QuotaExceededException if the user may not start another request in this period
	 */
	public function checkLimit(?string $userId): void {
		// requests without a user are refused elsewhere
		if ($userId === null) {
			return;
		}
		$usage = $this->getUsage($userId);
		if ($usage === null || $usage['used'] < $usage['limit']) {
			return;
		}
		$resetDate = $this->dateTimeFormatter->formatDate($usage['resetsAt'], 'long', $this->dateTimeZone->getTimeZone(false, $userId));
		throw new QuotaExceededException(
			$this->l10n->t('You\'ve reached this period\'s AI limit. It resets on %1$s.', [$resetDate]),
			$usage['resetsAt'],
		);
	}

	/**
	 * Start and end of the period that contains $now, in the time zone of $now
	 *
	 * @param self::PERIOD_* $period
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
	 */
	public static function getPeriodBounds(string $period, DateTimeImmutable $now): array {
		$start = match ($period) {
			self::PERIOD_DAY => $now,
			self::PERIOD_WEEK => $now->modify('monday this week'),
			self::PERIOD_MONTH => $now->modify('first day of this month'),
		};
		$start = $start->setTime(0, 0);
		$end = $start->modify(match ($period) {
			self::PERIOD_DAY => '+1 day',
			self::PERIOD_WEEK => '+1 week',
			self::PERIOD_MONTH => '+1 month',
		});
		return [$start, $end];
	}

	private function countRequests(string $userId, int $since): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'request_count'))
			->from('taskprocessing_tasks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->gte('scheduled_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter(Task::STATUS_FAILED, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
