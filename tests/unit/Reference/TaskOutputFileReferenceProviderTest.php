<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Reference;

use OCA\Assistant\Reference\TaskOutputFileReferenceProvider;
use OCA\Assistant\Service\AssistantService;
use OCP\App\IAppManager;
use OCP\Collaboration\Reference\IReferenceManager;
use OCP\Collaboration\Reference\LinkReferenceProvider;
use OCP\IURLGenerator;
use OCP\TaskProcessing\IManager as TaskProcessingManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * When the assistant app is restricted to some groups, its task output
 * file links must not be claimed by the assistant reference provider
 * anymore, so that the generic link reference provider can render them.
 */
class TaskOutputFileReferenceProviderTest extends TestCase {

	private const ASSISTANT_URL = 'https://nextcloud.local/ocs/v2.php/apps/assistant/api/v1/task/42/output-file/398/download';
	private const TASK_PROCESSING_URL = 'https://nextcloud.local/ocs/v2.php/taskprocessing/tasks/42/file/398';

	private IReferenceManager&MockObject $referenceManager;
	private LinkReferenceProvider&MockObject $linkReferenceProvider;
	private IURLGenerator&MockObject $urlGenerator;
	private TaskProcessingManager&MockObject $taskProcessingManager;
	private AssistantService&MockObject $assistantService;
	private IAppManager&MockObject $appManager;

	protected function setUp(): void {
		parent::setUp();

		$this->referenceManager = $this->createMock(IReferenceManager::class);
		$this->linkReferenceProvider = $this->createMock(LinkReferenceProvider::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->taskProcessingManager = $this->createMock(TaskProcessingManager::class);
		$this->assistantService = $this->createMock(AssistantService::class);
		$this->appManager = $this->createMock(IAppManager::class);

		$this->urlGenerator->method('linkToOCSRouteAbsolute')->willReturnCallback(
			static function (string $route, array $arguments): string {
				if ($route === 'assistant.assistantApi.getOutputFile') {
					return 'https://nextcloud.local/ocs/v2.php/apps/assistant/api/v1/task/123/output-file/123/download';
				}
				if ($route === 'core.taskProcessingApi.getFileContents') {
					return 'https://nextcloud.local/ocs/v2.php/taskprocessing/tasks/123/file/123';
				}
				return '';
			});
	}

	private function getProvider(): TaskOutputFileReferenceProvider {
		return new TaskOutputFileReferenceProvider(
			$this->referenceManager,
			$this->linkReferenceProvider,
			$this->urlGenerator,
			$this->taskProcessingManager,
			$this->assistantService,
			'admin',
			$this->appManager,
		);
	}

	public function testMatchesAssistantAndTaskProcessingUrlsWhenAppEnabled(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$provider = $this->getProvider();
		$this->assertTrue($provider->matchReference(self::ASSISTANT_URL));
		$this->assertTrue($provider->matchReference(self::TASK_PROCESSING_URL));
		$this->assertFalse($provider->matchReference('https://example.org/something-else'));
	}

	public function testDoesNotMatchAnythingWhenAppRestricted(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(false);

		$provider = $this->getProvider();
		$this->assertFalse($provider->matchReference(self::ASSISTANT_URL));
		$this->assertFalse($provider->matchReference(self::TASK_PROCESSING_URL));
	}
}
