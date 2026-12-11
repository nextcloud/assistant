<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\BeforeTemplateRenderedListener;
use OCA\Assistant\Service\AssistantService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\TaskProcessing\IManager;
use Test\TestCase;

class BeforeTemplateRenderedListenerTest extends TestCase {

	private const USER_ID = 'alice';

	/** @var array<string, mixed> */
	private array $initialState = [];

	/**
	 * @param array<string, string> $appValues
	 * @param array<string, string> $userValues
	 */
	private function render(array $appValues, array $userValues): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->createMock(IUser::class));

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(fn (string $app, string $key, string $default = '') => $appValues[$key] ?? $default);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('35.0.0');
		$config->method('getUserValue')
			->willReturnCallback(fn (string $userId, string $app, string $key, mixed $default = '') => $userValues[$key] ?? $default);

		$initialStateService = $this->createMock(IInitialState::class);
		$initialStateService->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $data): void {
				$this->initialState[$key] = $data;
			});

		$assistantService = $this->createMock(AssistantService::class);
		$assistantService->informationSources = [];

		$listener = new BeforeTemplateRenderedListener(
			$userSession,
			$config,
			$appConfig,
			$initialStateService,
			$this->createMock(IEventDispatcher::class),
			$assistantService,
			self::USER_ID,
			$this->createMock(IManager::class),
		);
		$listener->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse('files', 'index')));
	}

	public static function tourProvider(): array {
		return [
			'new user' => [[], [], true],
			'tour seen' => [[], ['tour_seen' => '1'], false],
			'tour requested again' => [[], ['tour_seen' => '0'], true],
			'disabled by the admin' => [['tour_enabled' => '0'], [], false],
		];
	}

	/**
	 * @dataProvider tourProvider
	 * @param array<string, string> $appValues
	 * @param array<string, string> $userValues
	 */
	public function testShowTour(array $appValues, array $userValues, bool $expected): void {
		$this->render($appValues, $userValues);

		$this->assertSame($expected, $this->initialState['show_tour']);
	}

	public function testNoTourStateWhenTheAssistantIsDisabled(): void {
		$this->render([], ['assistant_enabled' => '0']);

		$this->assertFalse($this->initialState['assistant-enabled']);
		$this->assertArrayNotHasKey('show_tour', $this->initialState);
	}
}
