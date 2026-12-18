<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit;

use OCA\Assistant\Capabilities;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * When the assistant app is restricted to some groups, the assistant
 * capability must report the app as disabled and no declarative file
 * action endpoint must be advertised to users outside of these groups.
 */
class CapabilitiesTest extends TestCase {

	private const APP_VERSION = '4.2.0';

	private IAppManager&MockObject $appManager;
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private IL10N&MockObject $l10n;
	private IURLGenerator&MockObject $urlGenerator;

	protected function setUp(): void {
		parent::setUp();

		$this->appManager = $this->createMock(IAppManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);

		$this->appManager->method('getAppVersion')->willReturn(self::APP_VERSION);
		$this->config->method('getUserValue')->willReturn('1');
		$this->appConfig->method('getValueString')->willReturn('1');
		$this->l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://nextcloud.local');
		$this->urlGenerator->method('imagePath')->willReturn('/apps/assistant/img/icon.svg');
		$this->urlGenerator->method('linkToOCSRouteAbsolute')->willReturn('http://nextcloud.local/ocs/v2.php/apps/assistant/api/v1/fileActions/123456789');
	}

	private function getCapabilities(?string $userId): Capabilities {
		return new Capabilities(
			$this->appManager,
			$this->config,
			$this->appConfig,
			$this->taskProcessingManager,
			$this->l10n,
			$this->urlGenerator,
			$userId,
		);
	}

	public function testVersionOnlyForAnonymousRequests(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$capabilities = $this->getCapabilities(null)->getCapabilities();

		$this->assertSame(['assistant' => ['version' => self::APP_VERSION]], $capabilities);
	}

	public function testDisabledWhenAppRestrictedForUser(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(false);

		$capabilities = $this->getCapabilities('alice')->getCapabilities();

		$this->assertSame(['assistant' => ['version' => self::APP_VERSION, 'enabled' => false]], $capabilities);
	}

	public function testEnabledAndFileActionsReportedWhenAppEnabledForUser(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn([
			TextToTextSummary::ID => [],
			AudioToText::ID => [],
		]);

		$capabilities = $this->getCapabilities('admin')->getCapabilities();

		$this->assertTrue($capabilities['assistant']['enabled']);
		$this->assertTrue($capabilities['assistant']['agent_scope']);
		$this->assertSame(0.1, $capabilities['client_integration']['assistant']['version']);
		$this->assertCount(2, $capabilities['client_integration']['assistant']['context-menu']);
	}
}
