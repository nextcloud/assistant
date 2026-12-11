<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\BackgroundJob\CheckSmartAlertsJob;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\NotificationService;
use OCA\Assistant\Service\SmartAlertsService;
use OCA\Assistant\Service\TaskProcessingService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class SmartAlertsServiceTest extends TestCase {

	private const TEXT = "Supplier agreement\nEither party may terminate this agreement with three months' notice.";

	/** @var array<string, string> user config of the test user, by key */
	private array $userConfig = [];
	private Folder&MockObject $userFolder;
	private Folder&MockObject $contracts;
	private File&MockObject $file;
	private IJobList&MockObject $jobList;
	private AssistantService&MockObject $assistantService;
	private TaskProcessingService&MockObject $taskProcessingService;
	private NotificationService&MockObject $notificationService;
	private SmartAlertsService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->userConfig = [];
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')
			->willReturnCallback(fn (string $userId, string $appId, string $key, string $default) => $this->userConfig[$key] ?? $default);
		$config->method('setUserValue')
			->willReturnCallback(function (string $userId, string $appId, string $key, string $value): void {
				$this->userConfig[$key] = $value;
			});

		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');

		$this->contracts = $this->createMock(Folder::class);
		$this->contracts->method('getId')->willReturn(23);
		$this->contracts->method('getPath')->willReturn('/alice/files/Contracts');
		$this->contracts->method('getOwner')->willReturn($alice);
		$this->contracts->method('isReadable')->willReturn(true);

		$this->file = $this->createMock(File::class);
		$this->file->method('getId')->willReturn(42);
		$this->file->method('getName')->willReturn('lease.txt');
		$this->file->method('getPath')->willReturn('/alice/files/Contracts/lease.txt');
		$this->file->method('getMimetype')->willReturn('text/plain');
		$this->file->method('getOwner')->willReturn($alice);
		$this->file->method('isReadable')->willReturn(true);
		$this->contracts->method('isSubNode')->willReturnCallback(fn ($node) => $node === $this->file);

		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$sharedWithAlice = $this->createMock(Folder::class);
		$sharedWithAlice->method('getId')->willReturn(24);
		$sharedWithAlice->method('getOwner')->willReturn($bob);
		$sharedWithAlice->method('isReadable')->willReturn(true);

		$this->userFolder = $this->createMock(Folder::class);
		$this->userFolder->method('getId')->willReturn(1);
		$this->userFolder->method('get')->willReturnCallback(fn (string $path) => match ($path) {
			'/Contracts' => $this->contracts,
			'/Shared' => $sharedWithAlice,
			'/' => $this->userFolder,
			default => throw new \OCP\Files\NotFoundException(),
		});
		$this->userFolder->method('getFirstNodeById')->willReturnCallback(fn (int $id) => match ($id) {
			23 => $this->contracts,
			42 => $this->file,
			default => null,
		});
		$this->userFolder->method('getRelativePath')->willReturnCallback(fn (string $path) => substr($path, strlen('/alice/files')));
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);

		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(fn (string $userId) => $userId === 'alice' ? $alice : null);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new \DateTimeImmutable('2026-12-11 10:00:00'));

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$this->jobList = $this->createMock(IJobList::class);
		$this->assistantService = $this->createMock(AssistantService::class);
		$this->assistantService->method('parseTextFromFile')->willReturn(self::TEXT);
		$this->taskProcessingService = $this->createMock(TaskProcessingService::class);
		$this->notificationService = $this->createMock(NotificationService::class);

		$this->service = new SmartAlertsService(
			$config,
			$rootFolder,
			$l10n,
			$this->jobList,
			$userManager,
			$timeFactory,
			$this->assistantService,
			$this->taskProcessingService,
			$this->notificationService,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testCreateListPauseAndDelete(): void {
		$alert = $this->service->createAlert('alice', '/Contracts', "  Mentions a\ntermination clause ", [' Termination ', '', 'termination ']);

		$this->assertSame(23, $alert['folderId']);
		$this->assertSame('/Contracts', $alert['folderPath']);
		$this->assertSame('Mentions a termination clause', $alert['condition']);
		$this->assertSame(['Termination', 'termination'], $alert['keywords']);
		$this->assertTrue($alert['enabled']);
		$this->assertSame([$alert], $this->service->listAlerts('alice'));

		$this->assertFalse($this->service->setEnabled('alice', $alert['id'], false)['enabled']);
		$this->service->deleteAlert('alice', $alert['id']);
		$this->assertSame([], $this->service->listAlerts('alice'));

		$this->expectException(NotFoundException::class);
		$this->service->deleteAlert('alice', $alert['id']);
	}

	public static function invalidAlerts(): array {
		return [
			'missing folder' => ['/Missing', 'Something', []],
			'home folder' => ['/', 'Something', []],
			'folder of someone else' => ['/Shared', 'Something', []],
			'empty condition' => ['/Contracts', " \n ", []],
			'long condition' => ['/Contracts', str_repeat('a', SmartAlertsService::MAX_CONDITION_LENGTH + 1), []],
			'too many keywords' => ['/Contracts', 'Something', array_map(strval(...), range(0, SmartAlertsService::MAX_KEYWORDS))],
			'long keyword' => ['/Contracts', 'Something', [str_repeat('a', SmartAlertsService::MAX_KEYWORD_LENGTH + 1)]],
		];
	}

	/**
	 * @dataProvider invalidAlerts
	 */
	public function testCreateRejectsInvalidAlerts(string $folderPath, string $condition, array $keywords): void {
		$this->expectException(BadRequestException::class);
		$this->service->createAlert('alice', $folderPath, $condition, $keywords);
	}

	public function testCreateRejectsMoreThanTheMaximum(): void {
		for ($i = 0; $i < SmartAlertsService::MAX_ALERTS; $i++) {
			$this->service->createAlert('alice', '/Contracts', 'Alert ' . $i, []);
		}

		$this->expectException(BadRequestException::class);
		$this->service->createAlert('alice', '/Contracts', 'One more', []);
	}

	public function testListSkipsStoredEntriesWithoutTheirShape(): void {
		$alert = $this->service->createAlert('alice', '/Contracts', 'Mentions a termination clause', []);
		$stored = json_decode($this->userConfig[SmartAlertsService::USER_CONFIG_KEY], true);
		$stored[] = ['id' => 'x', 'folderId' => '23', 'condition' => 'Something', 'keywords' => [], 'enabled' => true];
		$stored[] = 'not an alert';
		$this->userConfig[SmartAlertsService::USER_CONFIG_KEY] = json_encode($stored);

		$this->assertSame([$alert], $this->service->listAlerts('alice'));
	}

	public function testQueueCheckOnlyForFilesInTheFolderOfAnEnabledAlert(): void {
		$this->service->queueCheck($this->file);

		$alert = $this->service->createAlert('alice', '/Contracts', 'Mentions a termination clause', []);
		$this->jobList->expects($this->once())
			->method('add')
			->with(CheckSmartAlertsJob::class, ['userId' => 'alice', 'fileId' => 42]);
		$this->service->queueCheck($this->file);

		$this->service->setEnabled('alice', $alert['id'], false);
		$this->service->queueCheck($this->file);
	}

	public function testQueueCheckSkipsUnsupportedFiles(): void {
		$this->service->createAlert('alice', '/Contracts', 'Mentions a termination clause', []);
		$image = $this->createMock(File::class);
		$image->method('getMimetype')->willReturn('image/png');

		$this->jobList->expects($this->never())->method('add');
		$this->service->queueCheck($image);
		$this->service->queueCheck($this->contracts);
	}

	public function testCheckFileNotifiesWithTheVerifiedQuote(): void {
		$alert = $this->service->createAlert('alice', '/Contracts', 'Mentions a termination clause', ['terminate']);
		$this->taskProcessingService->expects($this->once())
			->method('runTaskProcessingTask')
			->willReturn(['output' => "```json\n{\"match\": true, \"quote\": \"Either party may terminate  this agreement\"}\n```"]);
		$this->notificationService->expects($this->once())
			->method('sendSmartAlertNotification')
			->with('alice', $alert['id'], 'Mentions a termination clause', 42, 'lease.txt', '/Contracts/lease.txt', 'Either party may terminate this agreement');

		$this->service->checkFile('alice', 42);
	}

	public function testCheckFileSkipsTheAiWithoutKeyword(): void {
		$this->service->createAlert('alice', '/Contracts', 'Mentions a termination clause', ['invoice']);
		$this->taskProcessingService->expects($this->never())->method('runTaskProcessingTask');

		$this->service->checkFile('alice', 42);
	}

	public function testCheckFileStopsAtTheDailyLimit(): void {
		$this->service->createAlert('alice', '/Contracts', 'Mentions a termination clause', []);
		$this->userConfig[SmartAlertsService::CHECKS_CONFIG_KEY] = '2026-12-10:' . SmartAlertsService::MAX_CHECKS_PER_DAY;
		$this->taskProcessingService->expects($this->exactly(SmartAlertsService::MAX_CHECKS_PER_DAY))
			->method('runTaskProcessingTask')
			->willReturn(['output' => '{"match": false, "quote": ""}']);

		// a new day starts with a new limit
		for ($i = 0; $i <= SmartAlertsService::MAX_CHECKS_PER_DAY; $i++) {
			$this->service->checkFile('alice', 42);
		}
		$this->assertSame('2026-12-11:' . SmartAlertsService::MAX_CHECKS_PER_DAY, $this->userConfig[SmartAlertsService::CHECKS_CONFIG_KEY]);
	}

	public function testCheckFileSkipsFilesOfOthersAndDeletedUsers(): void {
		$this->service->createAlert('alice', '/Contracts', 'Mentions a termination clause', []);
		$this->taskProcessingService->expects($this->never())->method('runTaskProcessingTask');

		$this->service->checkFile('alice', 99);
		$this->service->checkFile('deleted-user', 42);
	}

	public static function answers(): array {
		return [
			'match' => ['{"match": true, "quote": "may terminate this agreement"}', 'may terminate this agreement'],
			'other case and quotes' => ['Sure! {"match": true, "quote": "“Either PARTY may”"}', 'Either PARTY may'],
			'quote not in the text' => ['{"match": true, "quote": "The supplier must pay a penalty"}', null],
			'no match' => ['{"match": false, "quote": "may terminate"}', null],
			'empty quote' => ['{"match": true, "quote": ""}', null],
			'match as string' => ['{"match": "true", "quote": "may terminate"}', null],
			'no JSON' => ['Yes, it matches.', null],
		];
	}

	/**
	 * @dataProvider answers
	 */
	public function testFindQuote(string $answer, ?string $expected): void {
		$this->assertSame($expected, SmartAlertsService::findQuote($answer, self::TEXT));
	}

	public function testContainsKeyword(): void {
		$this->assertTrue(SmartAlertsService::containsKeyword(self::TEXT, []));
		$this->assertTrue(SmartAlertsService::containsKeyword(self::TEXT, ['invoice', 'TERMINATE']));
		$this->assertFalse(SmartAlertsService::containsKeyword(self::TEXT, ['invoice']));
	}
}
