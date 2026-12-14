<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener\FreePrompt;

use OCA\Assistant\Listener\FreePrompt\FreePromptReferenceListener;
use OCA\Assistant\Tests\Unit\ResetUtilStaticPropertiesTrait;
use OCP\App\IAppManager;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\TaskTypes\TextToText;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

require_once __DIR__ . '/../../ResetUtilStaticPropertiesTrait.php';

/**
 * When the assistant app is restricted to some groups, the smart picker
 * scripts must not be loaded for users outside of these groups.
 */
class FreePromptReferenceListenerTest extends TestCase {

	use ResetUtilStaticPropertiesTrait;

	private const SCRIPT = 'assistant/js/assistant-textGenerationReference';

	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private IAppManager&MockObject $appManager;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->appManager = $this->createMock(IAppManager::class);

		$this->config->method('getUserValue')->willReturn('1');
		$this->appConfig->method('getValueString')->willReturn('1');
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);

		self::resetUtilStaticProperties();
	}

	protected function tearDown(): void {
		self::resetUtilStaticProperties();
		parent::tearDown();
	}

	private function getListener(): FreePromptReferenceListener {
		return new FreePromptReferenceListener(
			$this->config,
			$this->appConfig,
			'admin',
			$this->taskProcessingManager,
			$this->appManager,
		);
	}

	public function testScriptLoadedWhenAppEnabled(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$this->getListener()->handle(new RenderReferenceEvent());

		$this->assertContains(self::SCRIPT, Util::getScripts());
	}

	public function testScriptNotLoadedWhenAppRestricted(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(false);

		$this->getListener()->handle(new RenderReferenceEvent());

		$this->assertNotContains(self::SCRIPT, Util::getScripts());
	}
}
