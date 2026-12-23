<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\BeforeTemplateRenderedListener;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\ContextAgentInfoService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

/**
 * When the assistant app is restricted to some groups, the main script,
 * the assistant state and the reference event dispatch must be skipped
 * for users outside of these groups. The reference event must only be
 * dispatched when the app is available, otherwise the reference
 * widgets' scripts of other apps would be loaded for nothing.
 */
class BeforeTemplateRenderedListenerTest extends TestCase {

	private IUserSession&MockObject $userSession;
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private IInitialState&MockObject $initialStateService;
	private IEventDispatcher&MockObject $eventDispatcher;
	private AssistantService&MockObject $assistantService;
	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private IAppManager&MockObject $appManager;
	private ContextAgentInfoService&MockObject $contextAgentInfoService;
	/** @var list<Event> */
	private array $dispatchedEvents;

	protected function setUp(): void {
		parent::setUp();

		$this->userSession = $this->createMock(IUserSession::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->initialStateService = $this->createMock(IInitialState::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->assistantService = $this->createMock(AssistantService::class);
		// the mock constructor does not run, initialize the typed public property used by the listener
		$informationSourcesProperty = new \ReflectionProperty(AssistantService::class, 'informationSources');
		$informationSourcesProperty->setValue($this->assistantService, []);
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->contextAgentInfoService = $this->createMock(ContextAgentInfoService::class);

		$this->dispatchedEvents = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event): void {
				$this->dispatchedEvents[] = $event;
			});

		$this->config->method('getSystemValueString')->willReturn('36.0.0');
		$this->config->method('getUserValue')->willReturn('1');
		$this->appConfig->method('getValueString')->willReturn('1');
		$this->appConfig->method('getValueInt')->willReturn(0);

		Util::resetStaticProperties();
	}

	protected function tearDown(): void {
		Util::resetStaticProperties();
		parent::tearDown();
	}

	private function getListener(): BeforeTemplateRenderedListener {
		return new BeforeTemplateRenderedListener(
			$this->userSession,
			$this->config,
			$this->appConfig,
			$this->initialStateService,
			$this->eventDispatcher,
			$this->assistantService,
			'admin',
			$this->taskProcessingManager,
			$this->appManager,
			$this->contextAgentInfoService,
		);
	}

	private function getEvent(): BeforeTemplateRenderedEvent {
		$response = $this->createMock(TemplateResponse::class);
		$response->method('getRenderAs')->willReturn(TemplateResponse::RENDER_AS_USER);
		return new BeforeTemplateRenderedEvent(true, $response);
	}

	private function assertReferenceEventDispatched(bool $expected): void {
		$referenceEvents = array_filter($this->dispatchedEvents, static function (Event $event): bool {
			return $event instanceof RenderReferenceEvent;
		});
		$this->assertSame($expected, $referenceEvents !== []);
	}

	public function testAppRestrictedForUserDoesNotDispatchReferenceEventNorLoadScriptNorState(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->appManager->method('isEnabledForUser')->willReturn(false);
		$this->initialStateService->expects($this->never())->method('provideInitialState');

		$this->getListener()->handle($this->getEvent());

		$this->assertReferenceEventDispatched(false);
		$this->assertNotContains('assistant/js/assistant-main', Util::getScripts());
	}

	public function testAppEnabledForUserLoadsScriptAndState(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$this->getListener()->handle($this->getEvent());

		$this->assertReferenceEventDispatched(true);
		$this->assertContains('assistant/js/assistant-main', Util::getScripts());
	}

	/**
	 * @return array<string, mixed>
	 */
	private function handleAndCollectState(): array {
		$state = [];
		$this->initialStateService->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $data) use (&$state): void {
				$state[$key] = $data;
			});
		$this->getListener()->handle($this->getEvent());
		return $state;
	}

	/**
	 * @return array<string, array{array<string, array>, bool, bool}>
	 */
	public static function scopeAvailableProvider(): array {
		$agent = [\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID => []];
		return [
			'agent that enforces the scope' => [$agent, true, true],
			'agent that does not enforce the scope' => [$agent, false, false],
			'no agent' => [[], true, false],
		];
	}

	#[DataProvider('scopeAvailableProvider')]
	public function testTheScopeIsOfferedOnlyWhenTheAgentEnforcesIt(array $taskTypes, bool $enforced, bool $expected): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn($taskTypes);
		$this->contextAgentInfoService->method('enforcesScope')->willReturn($enforced);

		$this->assertSame($expected, $this->handleAndCollectState()['agent_scope_available']);
	}

	public function testMailIsAScopeQuickStartOptionWhenTheAgentAndMailAreAvailable(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->taskProcessingManager->method('getAvailableTaskTypes')
			->willReturn([\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID => []]);

		$this->assertTrue($this->handleAndCollectState()['agent_scope_mail_available']);
	}

	public function testMailIsNoScopeQuickStartOptionWithoutMail(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->appManager->method('isEnabledForUser')->willReturnCallback(static fn (string $app) => $app !== 'mail');
		$this->taskProcessingManager->method('getAvailableTaskTypes')
			->willReturn([\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID => []]);

		$this->assertFalse($this->handleAndCollectState()['agent_scope_mail_available']);
	}

	public function testMailIsNoScopeQuickStartOptionWithoutTheAgent(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn([]);

		$this->assertFalse($this->handleAndCollectState()['agent_scope_mail_available']);
	}
}
