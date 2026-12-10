<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\TalkBotService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TalkBotServiceTest extends TestCase {

	private const SECRET = 'the-shared-bot-secret-of-at-least-forty-characters';

	public function testSendMessagePostsASignedReply(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn(self::SECRET);
		$secureRandom = $this->createMock(ISecureRandom::class);
		$secureRandom->method('generate')->willReturn(str_repeat('r', 64));
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToOCSRouteAbsolute')
			->with('spreed.Bot.sendMessage', ['apiVersion' => 'v1', 'token' => 'abc123'])
			->willReturn('https://cloud.example/ocs/v2.php/apps/spreed/api/v1/bot/abc123/message');

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(201);
		$client = $this->createMock(IClient::class);
		$client->expects($this->once())
			->method('request')
			->with('POST', 'https://cloud.example/ocs/v2.php/apps/spreed/api/v1/bot/abc123/message', $this->callback(function (array $options): bool {
				$this->assertSame(hash_hmac('sha256', str_repeat('r', 64) . 'Hello **team**', self::SECRET), $options['headers']['X-Nextcloud-Talk-Bot-Signature']);
				$this->assertSame(str_repeat('r', 64), $options['headers']['X-Nextcloud-Talk-Bot-Random']);
				$this->assertSame(['message' => 'Hello **team**', 'replyTo' => 42], json_decode($options['body'], true));
				return true;
			}))
			->willReturn($response);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$service = new TalkBotService(
			$appConfig,
			$this->createMock(IAppManager::class),
			$this->createMock(IEventDispatcher::class),
			$clientService,
			$urlGenerator,
			$secureRandom,
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IDBConnection::class),
		);

		$this->assertTrue($service->sendMessage('abc123', 'Hello **team**', 42));
	}
}
