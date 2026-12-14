<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\LoadAdditionalScriptsListener;
use OCA\Assistant\Tests\Unit\ResetUtilStaticPropertiesTrait;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

require_once __DIR__ . '/../ResetUtilStaticPropertiesTrait.php';

/**
 * When the assistant app is restricted to some groups, the file action
 * and new file menu scripts must not be loaded for users outside of
 * these groups.
 */
class LoadAdditionalScriptsListenerTest extends TestCase {

	use ResetUtilStaticPropertiesTrait;

	private IAppConfig&MockObject $appConfig;
	private IInitialState&MockObject $initialStateService;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private IAppManager&MockObject $appManager;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->initialStateService = $this->createMock(IInitialState::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->appManager = $this->createMock(IAppManager::class);

		$this->appConfig->method('getValueInt')->willReturn(1);
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn([
			TextToTextSummary::ID => [],
			AudioToText::ID => [],
			TextToImage::ID => [],
		]);

		self::resetUtilStaticProperties();
	}

	protected function tearDown(): void {
		self::resetUtilStaticProperties();
		parent::tearDown();
	}

	private function getListener(): LoadAdditionalScriptsListener {
		return new LoadAdditionalScriptsListener(
			$this->appConfig,
			$this->initialStateService,
			$this->taskProcessingManager,
			$this->appManager,
		);
	}

	public function testScriptsLoadedWhenAppEnabled(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$this->getListener()->handle(new LoadAdditionalScriptsEvent());

		$this->assertContains('assistant/js/assistant-fileActions', Util::getScripts());
		$this->assertContains('assistant/js/assistant-filesNewMenu', Util::getScripts());
	}

	public function testScriptsNotLoadedWhenAppRestricted(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(false);
		$this->initialStateService->expects($this->never())->method('provideInitialState');

		$this->getListener()->handle(new LoadAdditionalScriptsEvent());

		$this->assertNotContains('assistant/js/assistant-fileActions', Util::getScripts());
		$this->assertNotContains('assistant/js/assistant-filesNewMenu', Util::getScripts());
	}
}
