<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\QuotaExceededException;
use OCA\Assistant\Service\UsageLimitService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Server;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * @group DB
 */
class UsageLimitServiceTest extends TestCase {

	private const USER_ID = 'usage-limit-test-user';
	private const OTHER_USER_ID = 'usage-limit-test-other';
	// Wednesday 2026-12-16 15:00 in Berlin
	private const NOW = '2026-12-16T14:00:00Z';

	private IDBConnection $db;
	private IAppConfig&MockObject $appConfig;
	private IDateTimeZone&MockObject $dateTimeZone;
	/** @var array<string, string> */
	private array $config = [];
	private UsageLimitService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->deleteTestTasks();

		$this->config = [];
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')
			->willReturnCallback(fn (string $app, string $key, string $default) => $this->config[$key] ?? $default);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new DateTimeImmutable(self::NOW));
		$this->dateTimeZone = $this->createMock(IDateTimeZone::class);
		$this->dateTimeZone->method('getTimeZone')->willReturn(new DateTimeZone('Europe/Berlin'));
		$dateTimeFormatter = $this->createMock(IDateTimeFormatter::class);
		$dateTimeFormatter->method('formatDate')->willReturnCallback(
			static fn (int $timestamp) => (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d'),
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$this->service = new UsageLimitService(
			$this->appConfig,
			$this->db,
			$timeFactory,
			$this->dateTimeZone,
			$dateTimeFormatter,
			$l10n,
		);
	}

	protected function tearDown(): void {
		$this->deleteTestTasks();
		parent::tearDown();
	}

	public static function dataPeriodBounds(): array {
		return [
			'day' => ['day', '2026-12-16 15:00', 'Europe/Berlin', '2026-12-16 00:00', '2026-12-17 00:00'],
			'day at midnight' => ['day', '2026-12-16 00:00', 'Europe/Berlin', '2026-12-16 00:00', '2026-12-17 00:00'],
			'day just before midnight' => ['day', '2026-12-16 23:59:59', 'Europe/Berlin', '2026-12-16 00:00', '2026-12-17 00:00'],
			// the clocks go forward: this day has 23 hours
			'day with DST change' => ['day', '2026-03-29 12:00', 'Europe/Berlin', '2026-03-29 00:00', '2026-03-30 00:00'],
			'week on Wednesday' => ['week', '2026-12-16 15:00', 'Europe/Berlin', '2026-12-14 00:00', '2026-12-21 00:00'],
			'week on Monday' => ['week', '2026-12-14 00:00', 'Europe/Berlin', '2026-12-14 00:00', '2026-12-21 00:00'],
			'week on Sunday' => ['week', '2026-12-20 23:59', 'Europe/Berlin', '2026-12-14 00:00', '2026-12-21 00:00'],
			'week across years' => ['week', '2027-01-01 10:00', 'Europe/Berlin', '2026-12-28 00:00', '2027-01-04 00:00'],
			'month' => ['month', '2026-12-16 15:00', 'Europe/Berlin', '2026-12-01 00:00', '2027-01-01 00:00'],
			'month on the 31st' => ['month', '2027-01-31 23:00', 'Europe/Berlin', '2027-01-01 00:00', '2027-02-01 00:00'],
			'February in a leap year' => ['month', '2028-02-29 12:00', 'Europe/Berlin', '2028-02-01 00:00', '2028-03-01 00:00'],
			'month in another time zone' => ['month', '2026-11-30 20:00', 'America/New_York', '2026-11-01 00:00', '2026-12-01 00:00'],
		];
	}

	/**
	 * @dataProvider dataPeriodBounds
	 */
	public function testGetPeriodBounds(string $period, string $now, string $timeZone, string $expectedStart, string $expectedEnd): void {
		$zone = new DateTimeZone($timeZone);
		[$start, $end] = UsageLimitService::getPeriodBounds($period, new DateTimeImmutable($now, $zone));
		self::assertEquals(new DateTimeImmutable($expectedStart, $zone), $start);
		self::assertEquals(new DateTimeImmutable($expectedEnd, $zone), $end);
	}

	public static function dataLimit(): array {
		return [
			'off by default' => [[], null],
			'switched off' => [['usage_limit_enabled' => '0', 'usage_limit' => '10'], null],
			'switched on' => [['usage_limit_enabled' => '1', 'usage_limit' => '10'], 10],
			'switched on without a number' => [['usage_limit_enabled' => '1'], 100],
			'zero' => [['usage_limit_enabled' => '1', 'usage_limit' => '0'], null],
			'empty' => [['usage_limit_enabled' => '1', 'usage_limit' => ''], null],
			'negative' => [['usage_limit_enabled' => '1', 'usage_limit' => '-5'], null],
		];
	}

	/**
	 * @dataProvider dataLimit
	 */
	public function testGetLimit(array $config, ?int $expected): void {
		$this->config = $config;
		self::assertSame($expected, $this->service->getLimit());
	}

	public function testUnknownPeriodFallsBackToMonth(): void {
		$this->config = ['usage_limit_period' => 'year'];
		self::assertSame('month', $this->service->getPeriod());
	}

	public function testNoUsageWithoutLimit(): void {
		$this->insertTask(self::USER_ID, '2026-12-16T10:00:00Z');
		self::assertNull($this->service->getUsage(self::USER_ID));
	}

	public function testUsageCountsTheUsersRequestsOfThePeriod(): void {
		$this->config = ['usage_limit_enabled' => '1', 'usage_limit' => '10', 'usage_limit_period' => 'day'];
		// the day starts at 2026-12-15T23:00:00Z in Berlin
		$this->insertTask(self::USER_ID, '2026-12-15T22:59:59Z');
		$this->insertTask(self::USER_ID, '2026-12-15T23:00:00Z');
		$this->insertTask(self::USER_ID, '2026-12-16T10:00:00Z', Task::STATUS_RUNNING);
		$this->insertTask(self::USER_ID, '2026-12-16T11:00:00Z', Task::STATUS_CANCELLED);
		$this->insertTask(self::USER_ID, '2026-12-16T12:00:00Z', Task::STATUS_FAILED);
		$this->insertTask(self::OTHER_USER_ID, '2026-12-16T12:00:00Z');

		self::assertSame([
			'limit' => 10,
			'used' => 3,
			'period' => 'day',
			'periodStart' => (new DateTimeImmutable('2026-12-15T23:00:00Z'))->getTimestamp(),
			'resetsAt' => (new DateTimeImmutable('2026-12-16T23:00:00Z'))->getTimestamp(),
		], $this->service->getUsage(self::USER_ID));
	}

	public function testUsagePeriodFollowsTheUsersTimeZone(): void {
		$this->config = ['usage_limit_enabled' => '1', 'usage_limit' => '10', 'usage_limit_period' => 'day'];
		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->expects(self::once())
			->method('getTimeZone')
			->with(false, self::USER_ID)
			->willReturn(new DateTimeZone('Asia/Tokyo'));
		$service = new UsageLimitService(
			$this->appConfig,
			$this->db,
			$this->createConfiguredMock(ITimeFactory::class, ['now' => new DateTimeImmutable(self::NOW)]),
			$dateTimeZone,
			$this->createMock(IDateTimeFormatter::class),
			$this->createMock(IL10N::class),
		);
		// 2026-12-16T14:00:00Z is 23:00 in Tokyo, the day started at 15:00 UTC the day before
		$usage = $service->getUsage(self::USER_ID);
		self::assertNotNull($usage);
		self::assertSame((new DateTimeImmutable('2026-12-15T15:00:00Z'))->getTimestamp(), $usage['periodStart']);
		self::assertSame((new DateTimeImmutable('2026-12-16T15:00:00Z'))->getTimestamp(), $usage['resetsAt']);
	}

	public function testCheckLimitAllowsRequestsBelowTheLimit(): void {
		$this->config = ['usage_limit_enabled' => '1', 'usage_limit' => '2'];
		$this->insertTask(self::USER_ID, '2026-12-16T10:00:00Z');
		$this->service->checkLimit(self::USER_ID);
		$this->addToAssertionCount(1);
	}

	public function testCheckLimitRefusesRequestsAtTheLimit(): void {
		$this->config = ['usage_limit_enabled' => '1', 'usage_limit' => '2'];
		$this->insertTask(self::USER_ID, '2026-12-01T10:00:00Z');
		$this->insertTask(self::USER_ID, '2026-12-16T10:00:00Z');
		try {
			$this->service->checkLimit(self::USER_ID);
			self::fail('The limit was not enforced');
		} catch (QuotaExceededException $e) {
			// the month ends at midnight in Berlin
			self::assertSame((new DateTimeImmutable('2026-12-31T23:00:00Z'))->getTimestamp(), $e->getResetsAt());
			self::assertSame('You\'ve reached this period\'s AI limit. It resets on 2027-01-01.', $e->getMessage());
		}
	}

	public function testCheckLimitIgnoresDisabledLimitAndMissingUser(): void {
		$this->insertTask(self::USER_ID, '2026-12-16T10:00:00Z');
		$this->config = ['usage_limit_enabled' => '0', 'usage_limit' => '1'];
		$this->service->checkLimit(self::USER_ID);
		$this->config = ['usage_limit_enabled' => '1', 'usage_limit' => '1'];
		$this->service->checkLimit(null);
		$this->addToAssertionCount(1);
	}

	private function insertTask(string $userId, string $scheduledAt, int $status = Task::STATUS_SUCCESSFUL): void {
		$timestamp = (new DateTimeImmutable($scheduledAt))->getTimestamp();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('taskprocessing_tasks')
			->values([
				'type' => $qb->createNamedParameter('core:text2text'),
				'input' => $qb->createNamedParameter('{}'),
				'status' => $qb->createNamedParameter($status, IQueryBuilder::PARAM_INT),
				'user_id' => $qb->createNamedParameter($userId),
				'app_id' => $qb->createNamedParameter(Application::APP_ID),
				'last_updated' => $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT),
				'scheduled_at' => $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function deleteTestTasks(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('taskprocessing_tasks')
			->where($qb->expr()->in('user_id', $qb->createNamedParameter([self::USER_ID, self::OTHER_USER_ID], IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
	}
}
