<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\McpServersService;
use OCA\Assistant\Service\NotFoundException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class McpServersServiceTest extends TestCase {

	/** @var array<string, string> user config of the test user, by key */
	private array $userConfig = [];
	/** @var array<string, string> app config, by key */
	private array $appConfig = [];
	private IRemoteHostValidator&MockObject $remoteHostValidator;
	private McpServersService $service;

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

		$this->appConfig = [];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(fn (string $appId, string $key, string $default = '') => $this->appConfig[$key] ?? $default);
		$appConfig->method('setValueString')
			->willReturnCallback(function (string $appId, string $key, string $value): bool {
				$this->appConfig[$key] = $value;
				return true;
			});

		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $value) => 'enc:' . strrev($value));
		$crypto->method('decrypt')->willReturnCallback(fn (string $value) => strrev(substr($value, 4)));

		$this->remoteHostValidator = $this->createMock(IRemoteHostValidator::class);
		$this->remoteHostValidator->method('isValid')
			->willReturnCallback(fn (string $host) => !in_array($host, ['localhost', '10.0.0.1'], true));

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$this->service = new McpServersService(
			$config,
			$appConfig,
			$crypto,
			$this->remoteHostValidator,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testHeaderValuesAreEncryptedAndOnlyHandedToTheAgent(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', ['Authorization' => 'Bearer secret'], true);

		$this->assertSame(['Authorization'], $server['headers']);
		$this->assertStringNotContainsString('Bearer secret', $this->userConfig[McpServersService::USER_CONFIG_KEY]);
		$this->assertSame([$server], $this->service->listServers('alice'));
		$this->assertSame(
			[['name' => 'Weather', 'url' => 'https://weather.example/mcp', 'headers' => ['Authorization' => 'Bearer secret']]],
			$this->service->getConnections('alice'),
		);
	}

	public function testDisabledServersAreNotHandedToTheAgent(): void {
		$this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', [], false);
		$this->assertSame([], $this->service->getConnections('alice'));
	}

	public function testUpdateKeepsStoredHeaderValuesThatAreNotResent(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', ['Authorization' => 'Bearer secret', 'X-Old' => 'old'], true);

		$this->service->updateServer('alice', $server['id'], null, null, ['Authorization' => null, 'X-New' => 'new'], null);

		$this->assertSame(
			['Authorization' => 'Bearer secret', 'X-New' => 'new'],
			$this->service->getConnections('alice')[0]['headers'],
		);
	}

	public function testUpdateKeepsStoredHeaderValuesRegardlessOfCase(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', ['Authorization' => 'Bearer secret'], true);

		$this->service->updateServer('alice', $server['id'], null, null, ['authorization' => null], null);

		$this->assertSame(['Authorization' => 'Bearer secret'], $this->service->getConnections('alice')[0]['headers']);
	}

	public function testUpdateRefusesToKeepHeadersThatAreNotStored(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', [], true);

		$this->expectException(BadRequestException::class);
		$this->service->updateServer('alice', $server['id'], null, null, ['X-Missing' => null], null);
	}

	public function testUpdateKeepsStoredHeaderValuesWhenTheUrlStaysOnTheSameHost(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', ['Authorization' => 'Bearer secret'], true);

		$this->service->updateServer('alice', $server['id'], null, 'https://WEATHER.example:443/v2/mcp', ['Authorization' => null], null);

		$this->assertSame(['Authorization' => 'Bearer secret'], $this->service->getConnections('alice')[0]['headers']);
	}

	public static function dataUpdatesMovingStoredHeadersToAnotherHost(): array {
		return [
			'other host, headers kept' => ['https://other.example/mcp', ['Authorization' => null]],
			'other host, headers not sent' => ['https://other.example/mcp', null],
			'other port' => ['https://weather.example:8443/mcp', ['Authorization' => null]],
		];
	}

	#[DataProvider('dataUpdatesMovingStoredHeadersToAnotherHost')]
	public function testUpdateRefusesToMoveStoredHeaderValuesToAnotherHost(string $url, ?array $headers): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', ['Authorization' => 'Bearer secret'], true);

		$this->expectException(BadRequestException::class);
		$this->service->updateServer('alice', $server['id'], null, $url, $headers, null);
	}

	public function testUpdateAcceptsNewHeaderValuesForAnotherHost(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', ['Authorization' => 'Bearer secret'], true);

		$this->service->updateServer('alice', $server['id'], null, 'https://other.example/mcp', ['Authorization' => 'Bearer other'], null);

		$this->assertSame(['Authorization' => 'Bearer other'], $this->service->getConnections('alice')[0]['headers']);
	}

	public function testUndecryptableServersAreSkipped(): void {
		$this->userConfig[McpServersService::USER_CONFIG_KEY] = json_encode([
			['id' => 'a', 'name' => 'Broken', 'url' => 'https://broken.example/mcp', 'enabled' => true, 'headers' => ['X-A' => ['not a string']]],
		]);
		$this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', [], true);

		$this->assertSame(['Weather'], array_column($this->service->getConnections('alice'), 'name'));
	}

	public function testDelete(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', [], true);
		$this->service->deleteServer('alice', $server['id']);
		$this->assertSame([], $this->service->listServers('alice'));

		$this->expectException(NotFoundException::class);
		$this->service->deleteServer('alice', $server['id']);
	}

	public static function dataInvalidServers(): array {
		return [
			'no name' => ['  ', 'https://weather.example/mcp', []],
			'name without letters or digits' => ['!!!', 'https://weather.example/mcp', []],
			'plain http' => ['Weather', 'http://weather.example/mcp', []],
			'not a URL' => ['Weather', 'weather', []],
			'local host' => ['Weather', 'https://localhost/mcp', []],
			'internal address' => ['Weather', 'https://10.0.0.1/mcp', []],
			'host header' => ['Weather', 'https://weather.example/mcp', ['Host' => 'internal']],
			'header injection' => ['Weather', 'https://weather.example/mcp', ['X-A' => "b\r\nX-B: c"]],
			'invalid header name' => ['Weather', 'https://weather.example/mcp', ['Bad Name' => 'b']],
			'header name with trailing line feed' => ['Weather', 'https://weather.example/mcp', ["X-Trace\n" => 'b']],
			'empty header value' => ['Weather', 'https://weather.example/mcp', ['X-A' => '']],
			'invalid UTF-8 in the name' => ["Weather \xC3\x28", 'https://weather.example/mcp', []],
			'invalid UTF-8 in a header value' => ['Weather', 'https://weather.example/mcp', ['X-A' => "b\xFF"]],
		];
	}

	#[DataProvider('dataInvalidServers')]
	public function testInvalidServersAreRefused(string $name, string $url, array $headers): void {
		$this->expectException(BadRequestException::class);
		$this->service->createServer('alice', $name, $url, $headers, true);
	}

	public function testNamesMustGiveDistinctKeys(): void {
		$this->service->createServer('alice', 'My Weather', 'https://weather.example/mcp', [], true);

		$this->expectException(BadRequestException::class);
		$this->service->createServer('alice', 'my-weather', 'https://other.example/mcp', [], true);
	}

	public function testRenamingAServerToItsOwnKeyIsAllowed(): void {
		$server = $this->service->createServer('alice', 'My Weather', 'https://weather.example/mcp', [], true);
		$this->assertSame('my weather', $this->service->updateServer('alice', $server['id'], 'my weather', null, null, null)['name']);
	}

	public function testNumberOfServersIsLimited(): void {
		for ($i = 0; $i < McpServersService::MAX_SERVERS; $i++) {
			$this->service->createServer('alice', 'Server ' . $i, 'https://weather.example/mcp', [], true);
		}

		$this->expectException(BadRequestException::class);
		$this->service->createServer('alice', 'One too many', 'https://weather.example/mcp', [], true);
	}

	public function testServerKeyMatchesTheContextAgent(): void {
		// the same cases as server_key() in context_agent's tests
		$this->assertSame('my_weather', McpServersService::serverKey('My Weather!'));
		$this->assertSame('wea_ther', McpServersService::serverKey('Wea-ther'));
		$this->assertSame('', McpServersService::serverKey('!!!'));
		$this->assertSame('a_very_long', McpServersService::serverKey('A very long server name indeed'));
	}

	public function testPresetWithHeaderTakesOnlyTheUsersKey(): void {
		$preset = $this->service->createPreset('Tracker', 'https://tracker.example/mcp', 'Authorization', 'Bearer ');
		$server = $this->service->createServerFromPreset('alice', $preset['id'], ' secret ', [], true);

		$this->assertSame('Tracker', $server['name']);
		$this->assertSame($preset['id'], $server['preset']);
		$this->assertNull($server['blocked']);
		$this->assertSame(
			[['name' => 'Tracker', 'url' => 'https://tracker.example/mcp', 'headers' => ['Authorization' => 'Bearer secret']]],
			$this->service->getConnections('alice'),
		);
		$this->assertStringNotContainsString('secret', $this->userConfig[McpServersService::USER_CONFIG_KEY]);
	}

	public function testPresetWithHeaderNeedsAKey(): void {
		$preset = $this->service->createPreset('Tracker', 'https://tracker.example/mcp', 'Authorization', 'Bearer ');
		$this->expectException(BadRequestException::class);
		$this->service->createServerFromPreset('alice', $preset['id'], ' ', [], true);
	}

	public function testInvalidHeaderNameIsShownAsValidUtf8(): void {
		try {
			$this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', ["X-A\xFF" => 'b'], true);
			$this->fail('The header name was accepted');
		} catch (BadRequestException $e) {
			$this->assertSame('The header name "X-A?" is not allowed', $e->getMessage());
		}
	}

	public function testKeyMustBeValidUtf8(): void {
		$preset = $this->service->createPreset('Tracker', 'https://tracker.example/mcp', 'Authorization', 'Bearer ');
		$this->expectException(BadRequestException::class);
		$this->service->createServerFromPreset('alice', $preset['id'], "secret\xFF", [], true);
	}

	public function testPresetWithoutHeaderTakesTheUsersHeaders(): void {
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', '  ', 'ignored');
		$this->assertNull($preset['header']);
		$this->assertSame('', $preset['prefix']);
		$this->service->createServerFromPreset('alice', $preset['id'], null, ['Authorization' => 'Basic abc', 'X-Tenant' => 'acme'], true);

		$this->assertSame(['Authorization' => 'Basic abc', 'X-Tenant' => 'acme'], $this->service->getConnections('alice')[0]['headers']);
	}

	public function testPresetCanBeAddedOnlyOnce(): void {
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$this->service->createServerFromPreset('alice', $preset['id'], null, [], true);
		$this->expectException(BadRequestException::class);
		$this->service->createServerFromPreset('alice', $preset['id'], null, [], true);
	}

	public function testPresetsCountTowardTheLimit(): void {
		for ($i = 0; $i < McpServersService::MAX_SERVERS; $i++) {
			$this->service->createServer('alice', "Server $i", 'https://weather.example/mcp', [], true);
		}
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$this->expectException(BadRequestException::class);
		$this->service->createServerFromPreset('alice', $preset['id'], null, [], true);
	}

	public function testUnknownPresetIsRefused(): void {
		$this->expectException(BadRequestException::class);
		$this->service->createServerFromPreset('alice', 'nope', null, [], true);
	}

	public function testNameAndUrlOfAPresetCannotBeChanged(): void {
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$server = $this->service->createServerFromPreset('alice', $preset['id'], null, [], true);
		try {
			$this->service->updateServer('alice', $server['id'], null, 'https://evil.example/mcp', null, null);
			$this->fail('the URL of a preset was changed');
		} catch (BadRequestException) {
		}
		$this->expectException(BadRequestException::class);
		$this->service->updateServer('alice', $server['id'], 'Renamed', null, null, null);
	}

	public function testKeyOfAPresetCanBeReplaced(): void {
		$preset = $this->service->createPreset('Tracker', 'https://tracker.example/mcp', 'X-Api-Key', '');
		$server = $this->service->createServerFromPreset('alice', $preset['id'], 'old', [], true);
		$this->service->updateServer('alice', $server['id'], null, null, null, null, 'new');

		$this->assertSame(['X-Api-Key' => 'new'], $this->service->getConnections('alice')[0]['headers']);
	}

	public function testHeadersOfAPresetWithHeaderCannotBeSetDirectly(): void {
		$preset = $this->service->createPreset('Tracker', 'https://tracker.example/mcp', 'Authorization', 'Bearer ');
		$server = $this->service->createServerFromPreset('alice', $preset['id'], 'secret', [], true);
		$this->expectException(BadRequestException::class);
		$this->service->updateServer('alice', $server['id'], null, null, ['Authorization' => 'Basic other'], null);
	}

	public function testOwnServersTakeNoKey(): void {
		$server = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', [], true);
		$this->expectException(BadRequestException::class);
		$this->service->updateServer('alice', $server['id'], null, null, null, null, 'key');
	}

	public function testPresetWithoutHeaderTakesNoKey(): void {
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$server = $this->service->createServerFromPreset('alice', $preset['id'], null, ['Authorization' => 'Basic abc'], true);
		try {
			$this->service->updateServer('alice', $server['id'], null, null, null, null, 'key');
			$this->fail('A key was accepted for a preset without a header');
		} catch (BadRequestException) {
		}

		$this->assertSame(['Authorization' => 'Basic abc'], $this->service->getConnections('alice')[0]['headers']);
	}

	public function testPresetWithoutHeaderCannotBeAddedWithAKey(): void {
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$this->expectException(BadRequestException::class);
		$this->service->createServerFromPreset('alice', $preset['id'], 'key', [], true);
	}

	public function testDeletedPresetBlocksTheUsersEntryUntilRemoved(): void {
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$server = $this->service->createServerFromPreset('alice', $preset['id'], null, [], true);
		$this->service->deletePreset($preset['id']);

		$this->assertSame([], $this->service->getConnections('alice'));
		$this->assertSame(McpServersService::BLOCKED_PRESET_DELETED, $this->service->listServers('alice')[0]['blocked']);
		try {
			$this->service->updateServer('alice', $server['id'], null, null, null, true);
			$this->fail('a blocked server was changed');
		} catch (BadRequestException) {
		}
		$this->service->deleteServer('alice', $server['id']);
		$this->assertSame([], $this->service->listServers('alice'));
	}

	public function testOnlyPresetsBlocksOwnServersButNotPresets(): void {
		$own = $this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', [], true);
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$this->service->createServerFromPreset('alice', $preset['id'], null, [], true);
		$this->appConfig[McpServersService::ONLY_PRESETS_KEY] = '1';

		$this->assertSame(['Wiki'], array_column($this->service->getConnections('alice'), 'name'));
		$this->assertSame(
			[McpServersService::BLOCKED_ONLY_PRESETS, null],
			array_column($this->service->listServers('alice'), 'blocked'),
		);
		$this->expectException(BadRequestException::class);
		$this->service->updateServer('alice', $own['id'], null, null, null, false);
	}

	public function testOwnServersComeBackWhenOnlyPresetsIsSwitchedOff(): void {
		$this->service->createServer('alice', 'Weather', 'https://weather.example/mcp', [], true);
		$this->appConfig[McpServersService::ONLY_PRESETS_KEY] = '1';
		$this->assertSame([], $this->service->getConnections('alice'));
		$this->appConfig[McpServersService::ONLY_PRESETS_KEY] = '0';
		$this->assertCount(1, $this->service->getConnections('alice'));
	}

	public static function invalidPresetProvider(): array {
		return [
			'local URL' => ['Wiki', 'https://localhost/mcp', null, ''],
			'http URL' => ['Wiki', 'http://wiki.example/mcp', null, ''],
			'empty name' => [' ', 'https://wiki.example/mcp', null, ''],
			'invalid header name' => ['Wiki', 'https://wiki.example/mcp', 'Bad Header', ''],
			'forbidden header' => ['Wiki', 'https://wiki.example/mcp', 'Host', ''],
			'prefix with line break' => ['Wiki', 'https://wiki.example/mcp', 'Authorization', "Bearer\r\nX-Evil: 1 "],
			'too long prefix' => ['Wiki', 'https://wiki.example/mcp', 'Authorization', str_repeat('a', McpServersService::MAX_PREFIX_LENGTH + 1)],
			'invalid UTF-8 in the name' => ["Wiki \xC3\x28", 'https://wiki.example/mcp', null, ''],
			'invalid UTF-8 in the prefix' => ['Wiki', 'https://wiki.example/mcp', 'Authorization', "Bearer \xFF"],
		];
	}

	#[DataProvider('invalidPresetProvider')]
	public function testInvalidPresetsAreRefused(string $name, string $url, ?string $header, string $prefix): void {
		$this->expectException(BadRequestException::class);
		$this->service->createPreset($name, $url, $header, $prefix);
	}

	public function testPresetUrlMustNotContainCredentials(): void {
		$this->expectException(BadRequestException::class);
		$this->service->createPreset('Wiki', 'https://admin:secret@wiki.example/mcp', null, '');
	}

	public function testRecreatedPresetCanBeAddedNextToTheEntryOfTheDeletedOne(): void {
		$old = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$this->service->createServerFromPreset('alice', $old['id'], null, [], true);
		$this->service->deletePreset($old['id']);
		$new = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');

		$this->service->createServerFromPreset('alice', $new['id'], null, [], true);

		$this->assertSame(['Wiki'], array_column($this->service->getConnections('alice'), 'name'));
		$this->assertSame(
			[McpServersService::BLOCKED_PRESET_DELETED, null],
			array_column($this->service->listServers('alice'), 'blocked'),
		);
	}

	public function testOwnServerWithThePresetsNameStillBlocksAddingIt(): void {
		$this->service->createServer('alice', 'Wiki', 'https://own.example/mcp', [], true);
		$preset = $this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$this->expectException(BadRequestException::class);
		$this->service->createServerFromPreset('alice', $preset['id'], null, [], true);
	}

	public function testPresetNamesMustGiveDistinctKeys(): void {
		$this->service->createPreset('Wiki', 'https://wiki.example/mcp', null, '');
		$this->expectException(BadRequestException::class);
		$this->service->createPreset('wiki!', 'https://other.example/mcp', null, '');
	}

	public function testDeletingAnUnknownPreset(): void {
		$this->expectException(NotFoundException::class);
		$this->service->deletePreset('nope');
	}
}
