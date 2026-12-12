<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use OCA\Assistant\ResponseDefinitions;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Calendar\CalendarEventStatus;
use OCP\Calendar\ICalendar;
use OCP\Calendar\ICalendarIsShared;
use OCP\Calendar\ICalendarIsWritable;
use OCP\Calendar\ICreateFromString;
use OCP\Calendar\IManager;
use OCP\Config\IUserConfig;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use Sabre\VObject\FreeBusyGenerator;
use Sabre\VObject\Reader;

/**
 * Finds times when the current user and other users of this instance are all free, and invites them.
 *
 * Busy times come from the calendar free/busy API, so no details of other users' events are read.
 * Working hours come from each user's availability settings of the Calendar app; users without them
 * are assumed to work on weekdays from 9:00 to 17:00 in their time zone.
 *
 * @psalm-import-type AssistantMeetingTimeSlots from ResponseDefinitions
 */
class MeetingTimeService {

	public const MAX_ATTENDEES = 20;
	public const MIN_DURATION = 15;
	public const MAX_DURATION = 480;
	public const MAX_RANGE_DAYS = 31;
	private const MAX_SLOTS = 3;
	private const STEP_SECONDS = 1800;
	// every free/busy query takes a few milliseconds, this bounds the time a search takes
	private const MAX_AVAILABILITY_CHECKS = 200;
	private const DEFAULT_WORKDAY_START = '09:00';
	private const DEFAULT_WORKDAY_END = '17:00';
	// slots outside someone's working hours are offered as a fallback, but never at night for anyone
	private const EARLIEST_LOCAL_TIME = '07:00';
	private const LATEST_LOCAL_TIME = '21:00';
	private const AVAILABILITY_PROPERTY = '{urn:ietf:params:xml:ns:caldav}calendar-availability';

	public function __construct(
		private IManager $calendarManager,
		private IUserManager $userManager,
		private IDateTimeZone $dateTimeZone,
		private IDBConnection $db,
		private IUserConfig $userConfig,
		private ITimeFactory $timeFactory,
		private IL10N $l10n,
	) {
	}

	/**
	 * Finds up to three non-overlapping slots in which everyone is free, inside everyone's working hours first, then the earliest
	 *
	 * @param list<string> $attendeeIds
	 * @param int $duration in minutes
	 * @param int $rangeStart Unix timestamp, slots in the past are skipped
	 * @param int $rangeEnd Unix timestamp
	 * @return AssistantMeetingTimeSlots
	 * @throws BadRequestException
	 */
	public function findSlots(string $userId, array $attendeeIds, int $duration, int $rangeStart, int $rangeEnd): array {
		$this->validateDuration($duration);
		$rangeStart = max($rangeStart, $this->timeFactory->getTime());
		$rangeStart = (int)ceil($rangeStart / self::STEP_SECONDS) * self::STEP_SECONDS;
		if ($rangeEnd - $rangeStart < $duration * 60 || $rangeEnd - $rangeStart > self::MAX_RANGE_DAYS * 86400) {
			throw new BadRequestException($this->l10n->t('Choose a time range in the future of at most %d days', [self::MAX_RANGE_DAYS]));
		}
		$users = $this->getParticipants($userId, $attendeeIds);

		$from = new DateTimeImmutable('@' . $rangeStart);
		$to = new DateTimeImmutable('@' . $rangeEnd);
		$participants = [];
		$workingHours = [];
		foreach ($users as $user) {
			$timezone = $this->dateTimeZone->getTimeZone(false, $user->getUID());
			$participants[] = [
				'userId' => $user->getUID(),
				'displayName' => $user->getDisplayName(),
				'timezone' => $timezone->getName(),
			];
			$workingHours[$user->getUID()] = [$timezone, $this->getWorkingHours($user->getUID(), $timezone, $from, $to)];
		}

		$candidates = [];
		for ($start = $rangeStart; $start + $duration * 60 <= $rangeEnd; $start += self::STEP_SECONDS) {
			$outsideWorkingHours = $this->getUsersOutsideWorkingHours($workingHours, $start, $start + $duration * 60);
			if ($outsideWorkingHours !== null) {
				$candidates[] = ['start' => $start, 'end' => $start + $duration * 60, 'outsideWorkingHours' => $outsideWorkingHours];
			}
		}
		usort($candidates, static fn (array $a, array $b): int => [count($a['outsideWorkingHours']), $a['start']] <=> [count($b['outsideWorkingHours']), $b['start']]);

		$organizer = array_shift($users);
		$attendeeEmails = array_map(static fn (IUser $user): string => (string)$user->getEMailAddress(), $users);
		$slots = [];
		$checks = 0;
		foreach ($candidates as $candidate) {
			if (count($slots) === self::MAX_SLOTS || $checks === self::MAX_AVAILABILITY_CHECKS) {
				break;
			}
			foreach ($slots as $slot) {
				if ($candidate['start'] < $slot['end'] && $candidate['end'] > $slot['start']) {
					continue 2;
				}
			}
			$checks++;
			if ($this->isEveryoneFree($organizer, $attendeeEmails, $candidate['start'], $candidate['end'])) {
				$slots[] = $candidate;
			}
		}

		return ['participants' => $participants, 'slots' => $slots];
	}

	/**
	 * Creates the event in the current user's default calendar, the calendar server sends the invitations
	 *
	 * @param list<string> $attendeeIds
	 * @throws BadRequestException
	 * @throws NotFoundException
	 */
	public function createEvent(string $userId, array $attendeeIds, int $start, int $end, string $title): void {
		$this->validateDuration(intdiv($end - $start, 60));
		if ($start < $this->timeFactory->getTime()) {
			throw new BadRequestException($this->l10n->t('This time is in the past'));
		}
		$title = trim($title);
		if ($title === '') {
			$title = $this->l10n->t('Meeting');
		}
		$users = $this->getParticipants($userId, $attendeeIds);
		$calendar = $this->getDefaultCalendar($userId);
		if ($calendar === null) {
			throw new NotFoundException($this->l10n->t('No calendar found to add the event to'));
		}

		$organizer = array_shift($users);
		$builder = $this->calendarManager->createEventBuilder()
			->setSummary(mb_substr($title, 0, 256))
			// UTC needs no VTIMEZONE, which the event builder can't add, so every calendar client reads the times right
			->setStartDate(new DateTimeImmutable('@' . $start))
			->setEndDate(new DateTimeImmutable('@' . $end))
			->setStatus(CalendarEventStatus::CONFIRMED)
			->setOrganizer((string)$organizer->getEMailAddress(), $organizer->getDisplayName());
		foreach ($users as $user) {
			$builder->addAttendee((string)$user->getEMailAddress(), $user->getDisplayName());
		}
		$builder->createInCalendar($calendar);
	}

	/**
	 * @throws BadRequestException
	 */
	private function validateDuration(int $duration): void {
		if ($duration < self::MIN_DURATION || $duration > self::MAX_DURATION) {
			throw new BadRequestException($this->l10n->t('The meeting must be between %1$d and %2$d minutes long', [self::MIN_DURATION, self::MAX_DURATION]));
		}
	}

	/**
	 * @param list<string> $attendeeIds
	 * @return non-empty-list<IUser> the current user first, then the attendees
	 * @throws BadRequestException
	 */
	private function getParticipants(string $userId, array $attendeeIds): array {
		$organizer = $this->userManager->get($userId);
		if ($organizer === null) {
			throw new BadRequestException($this->l10n->t('Unknown user'));
		}
		$attendeeIds = array_values(array_unique(array_diff($attendeeIds, [$userId])));
		if ($attendeeIds === [] || count($attendeeIds) > self::MAX_ATTENDEES) {
			throw new BadRequestException($this->l10n->t('Choose between 1 and %d people', [self::MAX_ATTENDEES]));
		}
		if (($organizer->getEMailAddress() ?? '') === '') {
			throw new BadRequestException($this->l10n->t('Add an email address to your account to find a meeting time'));
		}

		$users = [$organizer];
		foreach ($attendeeIds as $attendeeId) {
			$user = $this->userManager->get($attendeeId);
			if ($user === null) {
				throw new BadRequestException($this->l10n->t('Unknown user'));
			}
			// free/busy and invitations both work with email addresses
			if (($user->getEMailAddress() ?? '') === '') {
				throw new BadRequestException($this->l10n->t('%s has no email address, so their calendar cannot be checked', [$user->getDisplayName()]));
			}
			$users[] = $user;
		}
		return $users;
	}

	/**
	 * @return Closure(DateTimeImmutable, DateTimeImmutable): bool tells if a time span is inside the user's working hours
	 */
	private function getWorkingHours(string $userId, DateTimeZone $timezone, DateTimeImmutable $from, DateTimeImmutable $to): Closure {
		// the dav app stores the availability settings as VAVAILABILITY on the user's scheduling inbox,
		// there is no public API to read them for another user
		$qb = $this->db->getQueryBuilder();
		$qb->select('propertyvalue')
			->from('properties')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('propertypath', $qb->createNamedParameter('calendars/' . $userId . '/inbox')))
			->andWhere($qb->expr()->eq('propertyname', $qb->createNamedParameter(self::AVAILABILITY_PROPERTY)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$availability = $result->fetchOne();
		$result->closeCursor();

		if (is_string($availability) && $availability !== '') {
			// the generator skips recurrences that start before the range, so start a day earlier to include working hours in progress
			$generator = new FreeBusyGenerator($from->modify('-1 day'), $to);
			$generator->setVAvailability(Reader::read($availability));
			$freeBusy = $generator->getResult()->VFREEBUSY;
			return static fn (DateTimeImmutable $start, DateTimeImmutable $end): bool => $freeBusy->isFree($start, $end);
		}
		return fn (DateTimeImmutable $start, DateTimeImmutable $end): bool => (int)$start->setTimezone($timezone)->format('N') <= 5
			&& $this->isBetweenLocalTimes($start, $end, $timezone, self::DEFAULT_WORKDAY_START, self::DEFAULT_WORKDAY_END);
	}

	/**
	 * @param array<string, array{DateTimeZone, Closure(DateTimeImmutable, DateTimeImmutable): bool}> $workingHours
	 * @return list<string>|null the ids of users for whom the slot is outside their working hours, null if it is at night for anyone
	 */
	private function getUsersOutsideWorkingHours(array $workingHours, int $start, int $end): ?array {
		$startTime = new DateTimeImmutable('@' . $start);
		$endTime = new DateTimeImmutable('@' . $end);
		$outside = [];
		foreach ($workingHours as $userId => [$timezone, $isInWorkingHours]) {
			if (!$this->isBetweenLocalTimes($startTime, $endTime, $timezone, self::EARLIEST_LOCAL_TIME, self::LATEST_LOCAL_TIME)) {
				return null;
			}
			if (!$isInWorkingHours($startTime, $endTime)) {
				$outside[] = (string)$userId;
			}
		}
		return $outside;
	}

	private function isBetweenLocalTimes(DateTimeImmutable $start, DateTimeImmutable $end, DateTimeZone $timezone, string $earliest, string $latest): bool {
		$localStart = $start->setTimezone($timezone);
		return $start >= $localStart->modify($earliest) && $end <= $localStart->modify($latest);
	}

	/**
	 * @param list<string> $attendeeEmails
	 */
	private function isEveryoneFree(IUser $organizer, array $attendeeEmails, int $start, int $end): bool {
		$results = $this->calendarManager->checkAvailability(
			new DateTimeImmutable('@' . $start),
			new DateTimeImmutable('@' . $end),
			$organizer,
			$attendeeEmails,
		);
		$free = [];
		foreach ($results as $result) {
			if ($result->isAvailable()) {
				$free[] = strtolower($result->getAttendeeEmail());
			}
		}
		// someone missing from the results could not be checked, so the slot is not offered
		$emails = array_map('strtolower', [(string)$organizer->getEMailAddress(), ...$attendeeEmails]);
		return array_diff($emails, $free) === [];
	}

	private function getDefaultCalendar(string $userId): ?ICreateFromString {
		$defaultUri = $this->userConfig->getValueString($userId, 'dav', 'defaultCalendar', 'personal');
		$calendars = array_filter(
			$this->calendarManager->getCalendarsForPrincipal('principals/users/' . $userId),
			static fn (ICalendar $calendar): bool => $calendar instanceof ICreateFromString
				&& $calendar instanceof ICalendarIsWritable && $calendar->isWritable()
				&& !($calendar instanceof ICalendarIsShared && $calendar->isShared())
				&& !$calendar->isDeleted(),
		);
		foreach ($calendars as $calendar) {
			if ($calendar->getUri() === $defaultUri) {
				return $calendar;
			}
		}
		return array_values($calendars)[0] ?? null;
	}
}
