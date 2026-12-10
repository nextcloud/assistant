<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\MeetingPrepService;
use OCA\Assistant\Service\NotificationService;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Calendar\ICalendarQuery;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Comments\ICommentsManager;
use OCP\Files\File;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MeetingPrepServiceTest extends TestCase {

	private const NOW = 1_800_000_000;

	/** @var array<string, string> the assistant user config of alice */
	private array $userConfig = [];
	private ICalendarManager&MockObject $calendarManager;
	private IShareManager&MockObject $shareManager;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private ChatService&MockObject $chatService;
	private NotificationService&MockObject $notificationService;
	private IUser&MockObject $alice;
	private MeetingPrepService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->userConfig = [];

		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn (string $userId, string $app, string $key, string $default = ''): string => $this->userConfig[$key] ?? $default);
		$config->method('setUserValue')->willReturnCallback(function (string $userId, string $app, string $key, string $value): void {
			$this->userConfig[$key] = $value;
		});

		$this->alice = $this->getUser('alice', 'Alice Martin', 'alice@example.com');
		$bob = $this->getUser('bob', 'Bob Fischer', 'bob@example.com');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('getByEmail')->willReturnCallback(fn (string $email): array => match ($email) {
			'alice@example.com' => [$this->alice],
			'bob@example.com' => [$bob],
			default => [],
		});

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l);

		$dateTimeFormatter = $this->createMock(IDateTimeFormatter::class);
		$dateTimeFormatter->method('formatTime')->willReturn('2:30 PM');
		$dateTimeFormatter->method('formatDate')->willReturn('Dec 10, 2026');
		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->method('getTimeZone')->willReturn(new \DateTimeZone('UTC'));

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $args): string => 'https://cloud.example/f/' . $args['fileid']);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));

		$this->calendarManager = $this->createMock(ICalendarManager::class);
		$this->calendarManager->method('newQuery')->with('principals/users/alice')->willReturn($this->createMock(ICalendarQuery::class));
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->chatService = $this->createMock(ChatService::class);
		$this->chatService->method('truncateTitle')->willReturnArgument(0);
		$this->notificationService = $this->createMock(NotificationService::class);

		// Talk is not enabled, its messages need a database
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(false);

		$this->service = new MeetingPrepService(
			$config,
			$this->createMock(IJobList::class),
			$this->calendarManager,
			$userManager,
			$this->shareManager,
			$this->createMock(ICommentsManager::class),
			$this->createMock(IDBConnection::class),
			$appManager,
			$this->taskProcessingManager,
			$this->chatService,
			$this->notificationService,
			$l10nFactory,
			$dateTimeFormatter,
			$dateTimeZone,
			$urlGenerator,
			$timeFactory,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function getUser(string $uid, string $displayName, string $email): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($displayName);
		$user->method('getEMailAddress')->willReturn($email);
		return $user;
	}

	/**
	 * A calendar search result in the format of the CalDAV backend
	 */
	private function getEvent(string $uri, int $startOffset, array $properties = []): array {
		return [
			'calendar-uri' => 'personal',
			'uri' => $uri,
			'objects' => [$properties + [
				'SUMMARY' => ['Launch planning', []],
				'DTSTART' => [new \DateTimeImmutable('@' . (self::NOW + $startOffset)), []],
				'LOCATION' => ['https://cloud.example/call/abc', []],
				'ORGANIZER' => ['mailto:alice@example.com', ['CN' => 'Alice Martin']],
				'ATTENDEE' => [
					['mailto:alice@example.com', ['PARTSTAT' => 'ACCEPTED']],
					['mailto:bob@example.com', ['CN' => 'Bob']],
					['mailto:dana@partner.example', ['CN' => 'Dana Weber']],
				],
			]],
		];
	}

	private function getShare(string $sharedWith, int $fileId, string $name, int $mtime): IShare {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn($fileId);
		$node->method('getName')->willReturn($name);
		$node->method('getMTime')->willReturn($mtime);
		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn($sharedWith);
		$share->method('getNode')->willReturn($node);
		return $share;
	}

	public function testPreparesMeetingWithOtherAttendees(): void {
		$this->calendarManager->method('searchForPrincipal')->willReturn([$this->getEvent('launch.ics', 300)]);
		$this->shareManager->method('getSharesBy')->willReturn([
			$this->getShare('bob', 7, 'Budget 2027.ods', self::NOW - 100),
			$this->getShare('zoe', 8, 'Not with an attendee.odt', self::NOW),
			$this->getShare('bob', 9, 'Q1_roadmap.md', self::NOW - 50),
		]);
		$this->shareManager->method('getSharedWith')->willReturn([]);

		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn(['core:text2text' => []]);
		$this->taskProcessingManager->expects($this->once())->method('runTask')
			->with($this->callback(static fn (Task $task): bool => $task->getUserId() === 'alice'
				&& str_contains($task->getInput()['input'], 'Budget 2027.ods')))
			->willReturnCallback(static function (Task $task): Task {
				$task->setStatus(Task::STATUS_SUCCESSFUL);
				$task->setOutput(['output' => ' Bob shared the budget. ']);
				return $task;
			});

		$session = new Session();
		$session->setId(42);
		$this->chatService->expects($this->once())->method('createChatSession')
			->with('alice', null, 'Prepare: Launch planning', $this->stringContains('Bob shared the budget.'))
			->willReturn($session);
		$this->chatService->expects($this->once())->method('createMessage')
			->with('alice', 42, 'assistant', $this->callback(function (string $brief): bool {
				$this->assertStringContainsString('**Launch planning**', $brief);
				$this->assertStringContainsString('Starts at 2:30 PM', $brief);
				$this->assertStringContainsString('Location: https://cloud.example/call/abc', $brief);
				$this->assertStringContainsString('Attendees: Bob Fischer, Dana Weber', $brief);
				$this->assertStringContainsString("Bob shared the budget.\n\n**Shared files**", $brief);
				// the most recently changed file first, Markdown characters in names are escaped
				$this->assertStringContainsString("- [Q1\\_roadmap.md](https://cloud.example/f/9) · changed Dec 10, 2026\n- [Budget 2027.ods]", $brief);
				$this->assertStringNotContainsString('Not with an attendee', $brief);
				return true;
			}));
		$this->notificationService->expects($this->once())->method('sendMeetingPrepNotification')
			->with('alice', 42, 'Launch planning', '2:30 PM');

		$this->service->prepareUpcomingMeetings($this->alice);

		$this->assertSame(['personal/launch.ics/' . (self::NOW + 300) => self::NOW + 300], json_decode($this->userConfig['meeting_prep_prepared'], true));
	}

	public function testBriefWithoutMaterialHasNoSummary(): void {
		$this->calendarManager->method('searchForPrincipal')->willReturn([$this->getEvent('launch.ics', 300)]);
		$this->shareManager->method('getSharesBy')->willReturn([]);
		$this->shareManager->method('getSharedWith')->willReturn([]);
		$this->taskProcessingManager->expects($this->never())->method('runTask');
		$session = new Session();
		$session->setId(42);
		$this->chatService->method('createChatSession')->willReturn($session);
		$this->chatService->expects($this->once())->method('createMessage')
			->with('alice', 42, 'assistant', $this->stringEndsWith("Attendees: Bob Fischer, Dana Weber\n\nNo shared files or recent messages with the attendees."));

		$this->service->prepareUpcomingMeetings($this->alice);
	}

	public function testSkipsEventsThatNeedNoPreparation(): void {
		$this->userConfig['meeting_prep_prepared'] = json_encode([
			'personal/prepared.ics/' . (self::NOW + 300) => self::NOW + 300,
		]);
		$this->calendarManager->method('searchForPrincipal')->willReturn([
			$this->getEvent('prepared.ics', 300),
			$this->getEvent('started.ics', -60),
			$this->getEvent('all-day.ics', 300, ['DTSTART' => [new \DateTimeImmutable('@' . (self::NOW + 300)), ['VALUE' => 'DATE']]]),
			$this->getEvent('cancelled.ics', 300, ['STATUS' => ['CANCELLED', []]]),
			$this->getEvent('alone.ics', 300, ['ATTENDEE' => [['mailto:alice@example.com', []]]]),
			$this->getEvent('declined.ics', 300, ['ATTENDEE' => [
				['mailto:alice@example.com', ['PARTSTAT' => 'DECLINED']],
				['mailto:bob@example.com', []],
			]]),
		]);
		$this->chatService->expects($this->never())->method('createChatSession');
		$this->notificationService->expects($this->never())->method('sendMeetingPrepNotification');

		$this->service->prepareUpcomingMeetings($this->alice);
	}
}
