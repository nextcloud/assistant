<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\MeetingTimeService;
use OCA\Assistant\Service\NotFoundException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Calendar\IAvailabilityResult;
use OCP\Calendar\ICalendar;
use OCP\Calendar\ICalendarEventBuilder;
use OCP\Calendar\ICalendarIsShared;
use OCP\Calendar\ICalendarIsWritable;
use OCP\Calendar\ICreateFromString;
use OCP\Calendar\IManager;
use OCP\Config\IUserConfig;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

interface TestCalendar extends ICalendar, ICreateFromString, ICalendarIsWritable, ICalendarIsShared {
}

class MeetingTimeServiceTest extends TestCase {

	// Alice works Monday to Friday from 9:00 to 17:00 in Berlin
	private const ALICE_AVAILABILITY = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VAVAILABILITY\r\nUID:a\r\nBEGIN:AVAILABLE\r\nUID:a1\r\nDTSTART;TZID=Europe/Berlin:20261207T090000\r\nDTEND;TZID=Europe/Berlin:20261207T170000\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR\r\nEND:AVAILABLE\r\nEND:VAVAILABILITY\r\nEND:VCALENDAR\r\n";

	private IManager&MockObject $calendarManager;
	private IUserManager&MockObject $userManager;
	private IDBConnection&MockObject $db;
	private IUserConfig&MockObject $userConfig;
	private MeetingTimeService $service;
	/** @var array<string, list<array{string, string}>> busy times per email, as local Berlin times */
	private array $busy = [];
	/** @var array<string, string> emails missing from the free/busy results before a local Berlin time */
	private array $unknownUntil = [];

	protected function setUp(): void {
		parent::setUp();
		$this->calendarManager = $this->createMock(IManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->userConfig = $this->createMock(IUserConfig::class);

		$users = [
			'alice' => $this->user('alice', 'Alice', 'alice@example.com'),
			'bob' => $this->user('bob', 'Bob', 'bob@example.com'),
			'nomail' => $this->user('nomail', 'No Mail', null),
		];
		$this->userManager->method('get')->willReturnCallback(static fn (string $id): ?IUser => $users[$id] ?? null);

		$timezones = ['alice' => 'Europe/Berlin', 'bob' => 'America/New_York'];
		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->method('getTimeZone')->willReturnCallback(static fn ($timestamp, string $userId): DateTimeZone => new DateTimeZone($timezones[$userId] ?? 'UTC'));

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn($this->berlin('2026-12-10 12:00')->getTimestamp());

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->givenAvailabilitySettings(['alice' => self::ALICE_AVAILABILITY]);
		$this->calendarManager->method('checkAvailability')->willReturnCallback($this->checkAvailability(...));

		$this->service = new MeetingTimeService($this->calendarManager, $this->userManager, $dateTimeZone, $this->db, $this->userConfig, $timeFactory, $l10n);
	}

	private function user(string $id, string $displayName, ?string $email): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($id);
		$user->method('getDisplayName')->willReturn($displayName);
		$user->method('getEMailAddress')->willReturn($email);
		return $user;
	}

	private function berlin(string $time): DateTimeImmutable {
		return new DateTimeImmutable($time, new DateTimeZone('Europe/Berlin'));
	}

	/**
	 * @param array<string, string> $availabilities VAVAILABILITY per user id
	 */
	private function givenAvailabilitySettings(array $availabilities): void {
		$parameters = [];
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'andWhere', 'setMaxResults'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('createNamedParameter')->willReturnCallback(static function ($value) use (&$parameters): string {
			$parameters[] = $value;
			return ':param';
		});
		$qb->method('executeQuery')->willReturnCallback(function () use (&$parameters, $availabilities): IResult {
			$result = $this->createMock(IResult::class);
			// the first parameter is the user id
			$result->method('fetchOne')->willReturn($availabilities[$parameters[0]] ?? false);
			$parameters = [];
			return $result;
		});
		$this->db->method('getQueryBuilder')->willReturn($qb);
	}

	/**
	 * @param list<string> $attendees
	 * @return list<IAvailabilityResult>
	 */
	private function checkAvailability(DateTimeInterface $start, DateTimeInterface $end, IUser $organizer, array $attendees): array {
		$results = [];
		foreach ([$organizer->getEMailAddress(), ...$attendees] as $email) {
			if (isset($this->unknownUntil[$email]) && $start < $this->berlin($this->unknownUntil[$email])) {
				continue;
			}
			$available = true;
			foreach ($this->busy[$email] ?? [] as [$busyStart, $busyEnd]) {
				if ($start < $this->berlin($busyEnd) && $end > $this->berlin($busyStart)) {
					$available = false;
				}
			}
			$result = $this->createMock(IAvailabilityResult::class);
			$result->method('getAttendeeEmail')->willReturn((string)$email);
			$result->method('isAvailable')->willReturn($available);
			$results[] = $result;
		}
		return $results;
	}

	/**
	 * @param list<array{start: int, end: int, outsideWorkingHours: list<string>}> $slots
	 * @return list<string>
	 */
	private function describe(array $slots): array {
		return array_map(fn (array $slot): string => (new DateTimeImmutable('@' . $slot['start']))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('D H:i')
			. ' ' . implode(',', $slot['outsideWorkingHours']), $slots);
	}

	public function testFindSlotsOffersWorkingHoursFirstThenEarliestDaytimeSlot(): void {
		// Bob has no working hours set, so 9:00 to 17:00 in New York (15:00 to 23:00 in Berlin) is assumed
		$this->busy = [
			'alice@example.com' => [['2026-12-14 15:00', '2026-12-14 16:00'], ['2026-12-15 16:00', '2026-12-15 17:00']],
		];

		$result = $this->service->findSlots('alice', ['bob'], 60, $this->berlin('2026-12-14 00:00')->getTimestamp(), $this->berlin('2026-12-16 00:00')->getTimestamp());

		// Monday 13:00 is 7:00 in New York, earlier slots would be at night for Bob
		$this->assertSame(['Mon 16:00 ', 'Tue 15:00 ', 'Mon 13:00 bob'], $this->describe($result['slots']));
		$this->assertSame([
			['userId' => 'alice', 'displayName' => 'Alice', 'timezone' => 'Europe/Berlin'],
			['userId' => 'bob', 'displayName' => 'Bob', 'timezone' => 'America/New_York'],
		], $result['participants']);
	}

	public function testFindSlotsSkipsTimesWithoutFreeBusyInformation(): void {
		// no free/busy information for Bob before 16:00
		$this->unknownUntil = ['bob@example.com' => '2026-12-10 16:00'];

		$result = $this->service->findSlots('alice', ['bob'], 30, $this->berlin('2026-12-10 08:00')->getTimestamp(), $this->berlin('2026-12-10 17:00')->getTimestamp());

		$this->assertSame(['Thu 16:00 ', 'Thu 16:30 '], $this->describe($result['slots']));
	}

	public function testFindSlotsRejectsUsersWithoutEmailAddress(): void {
		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('No Mail has no email address');

		$this->service->findSlots('alice', ['bob', 'nomail'], 60, $this->berlin('2026-12-14 00:00')->getTimestamp(), $this->berlin('2026-12-16 00:00')->getTimestamp());
	}

	public function testFindSlotsRejectsAnEmptyList(): void {
		$this->expectException(BadRequestException::class);

		$this->service->findSlots('alice', ['alice'], 60, $this->berlin('2026-12-14 00:00')->getTimestamp(), $this->berlin('2026-12-16 00:00')->getTimestamp());
	}

	public function testCreateEventInvitesFromTheDefaultCalendar(): void {
		$this->userConfig->method('getValueString')->with('alice', 'dav', 'defaultCalendar', 'personal')->willReturn('work');
		$shared = $this->calendar('shared', isShared: true);
		$personal = $this->calendar('personal');
		$work = $this->calendar('work');
		$this->calendarManager->method('getCalendarsForPrincipal')->with('principals/users/alice')->willReturn([$shared, $personal, $work]);

		$builder = $this->createMock(ICalendarEventBuilder::class);
		foreach (['setSummary', 'setStartDate', 'setEndDate', 'setStatus', 'setOrganizer', 'addAttendee'] as $method) {
			$builder->method($method)->willReturnSelf();
		}
		$builder->expects($this->once())->method('setSummary')->with('Launch review');
		$builder->expects($this->once())->method('setStartDate')->with($this->berlin('2026-12-14 16:00'));
		$builder->expects($this->once())->method('setOrganizer')->with('alice@example.com', 'Alice');
		$builder->expects($this->once())->method('addAttendee')->with('bob@example.com', 'Bob');
		$builder->expects($this->once())->method('createInCalendar')->with($work);
		$this->calendarManager->method('createEventBuilder')->willReturn($builder);

		$this->service->createEvent('alice', ['bob'], $this->berlin('2026-12-14 16:00')->getTimestamp(), $this->berlin('2026-12-14 17:00')->getTimestamp(), ' Launch review ');
	}

	public function testCreateEventWithoutWritableCalendar(): void {
		$this->calendarManager->method('getCalendarsForPrincipal')->willReturn([$this->calendar('personal', isWritable: false)]);

		$this->expectException(NotFoundException::class);

		$this->service->createEvent('alice', ['bob'], $this->berlin('2026-12-14 16:00')->getTimestamp(), $this->berlin('2026-12-14 17:00')->getTimestamp(), '');
	}

	private function calendar(string $uri, bool $isWritable = true, bool $isShared = false): TestCalendar&MockObject {
		$calendar = $this->createMock(TestCalendar::class);
		$calendar->method('getUri')->willReturn($uri);
		$calendar->method('isWritable')->willReturn($isWritable);
		$calendar->method('isShared')->willReturn($isShared);
		$calendar->method('isDeleted')->willReturn(false);
		return $calendar;
	}
}
