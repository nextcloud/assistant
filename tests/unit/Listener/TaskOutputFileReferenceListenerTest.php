<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\TaskOutputFileReferenceListener;
use OCA\Assistant\Tests\Unit\ResetUtilStaticPropertiesTrait;
use OCP\App\IAppManager;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

require_once __DIR__ . '/../ResetUtilStaticPropertiesTrait.php';

/**
 * When the assistant app is restricted to some groups, the task output
 * file reference widget must not be loaded for users outside of these
 * groups.
 */
class TaskOutputFileReferenceListenerTest extends TestCase {

	use ResetUtilStaticPropertiesTrait;

	private const SCRIPT = 'assistant/js/assistant-taskOutputFileReference';

	private IAppManager&MockObject $appManager;

	protected function setUp(): void {
		parent::setUp();

		$this->appManager = $this->createMock(IAppManager::class);

		self::resetUtilStaticProperties();
	}

	protected function tearDown(): void {
		self::resetUtilStaticProperties();
		parent::tearDown();
	}

	private function getListener(): TaskOutputFileReferenceListener {
		return new TaskOutputFileReferenceListener($this->appManager);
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
