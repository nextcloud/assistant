<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\SmartAlertsService;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class SmartAlertsServiceTest extends TestCase {

	/** @var array<string, string> user config of the test user, by key */
	private array $userConfig = [];
	private Folder&MockObject $userFolder;
	private Folder&MockObject $contracts;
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
			default => null,
		});
		$this->userFolder->method('getRelativePath')->willReturnCallback(fn (string $path) => substr($path, strlen('/alice/files')));
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$this->service = new SmartAlertsService($config, $rootFolder, $l10n);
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
}
