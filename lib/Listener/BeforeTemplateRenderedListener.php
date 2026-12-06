<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\AssistantService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\TaskProcessing\IManager;
use OCP\Util;

/**
 * @template-implements IEventListener<Event>
 */
class BeforeTemplateRenderedListener implements IEventListener {

	/**
	 * Apps that the Context Agent has tools for, used to pick the chat suggestions
	 */
	private const SUGGESTION_APPS = ['calendar', 'deck', 'mail', 'spreed', 'tables'];

	/**
	 * Task types that the Context Agent can use, used to pick the chat suggestions
	 */
	private const SUGGESTION_TASK_TYPES = [
		'core:text2image',
		'core:audio2text',
		'context_chat:context_chat',
		'richdocuments:text_to_text_document',
		'richdocuments:slide_deck_generation',
		'slideprepper:slide_deck_generation',
	];

	public function __construct(
		private IUserSession $userSession,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IInitialState $initialStateService,
		private IEventDispatcher $eventDispatcher,
		private AssistantService $assistantService,
		private ?string $userId,
		private IManager $taskProcessingManager,
		private IAppManager $appManager,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof BeforeTemplateRenderedEvent)) {
			// Unrelated
			return;
		}

		if ($event->getResponse()->getRenderAs() !== TemplateResponse::RENDER_AS_USER) {
			return;
		}

		if (!$this->userSession->getUser() instanceof IUser) {
			return;
		}

		$this->eventDispatcher->dispatchTyped(new RenderReferenceEvent());

		$adminAssistantEnabled = $this->appConfig->getValueString(Application::APP_ID, 'assistant_enabled', '1', lazy: true) === '1';
		$userAssistantEnabled = $this->config->getUserValue($this->userId, Application::APP_ID, 'assistant_enabled', '1') === '1';
		$assistantEnabled = $adminAssistantEnabled && $userAssistantEnabled;
		$this->initialStateService->provideInitialState('assistant-enabled', $assistantEnabled);
		if ($assistantEnabled) {
			$useModernStyle = version_compare($this->config->getSystemValueString('version', '0.0.0'), '32.0.0', '>=');
			$this->initialStateService->provideInitialState('use-modern-style', $useModernStyle);

			$lastTargetLanguage = $this->config->getUserValue($this->userId, Application::APP_ID, 'last_target_language', '');
			$this->initialStateService->provideInitialState('last-target-language', $lastTargetLanguage);
			$indexingComplete = $this->appConfig->getValueInt('context_chat', 'last_indexed_time', 0, lazy: true) !== 0;
			$this->initialStateService->provideInitialState('contextChatIndexingComplete', $indexingComplete);
			$this->initialStateService->provideInitialState('contextAgentToolSources', $this->assistantService->informationSources);
			$this->initialStateService->provideInitialState('audio_chat_available', $this->assistantService->isAudioChatAvailable());
			$autoplayAudioChat = $this->config->getUserValue($this->userId, Application::APP_ID, 'autoplay_audio_chat', '1') === '1';
			$this->initialStateService->provideInitialState('autoplay_audio_chat', $autoplayAudioChat);
			$autoTitleEnabled = $this->appConfig->getValueString(Application::APP_ID, 'chat_auto_title_enabled', '1', lazy: true) === '1';
			$this->initialStateService->provideInitialState('chat_auto_title_enabled', $autoTitleEnabled);
			$agencyAvailable = class_exists('OCP\\TaskProcessing\\TaskTypes\\ContextAgentInteraction') && array_key_exists(\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID, $this->taskProcessingManager->getAvailableTaskTypes());
			$this->initialStateService->provideInitialState('agency_available', $agencyAvailable);

			$multimodalChatAvailable = $agencyAvailable
				? (class_exists('OCP\\TaskProcessing\\TaskTypes\\MultimodalContextAgentInteraction') && array_key_exists(\OCP\TaskProcessing\TaskTypes\MultimodalContextAgentInteraction::ID, $this->taskProcessingManager->getAvailableTaskTypes()))
				: (class_exists('OCP\\TaskProcessing\\TaskTypes\\MultimodalChatWithTools') && array_key_exists(\OCP\TaskProcessing\TaskTypes\MultimodalChatWithTools::ID, $this->taskProcessingManager->getAvailableTaskTypes()));
			$this->initialStateService->provideInitialState('multimodal_chat_available', $multimodalChatAvailable);

			// lets the chat welcome screen only suggest what the user can actually do
			$user = $this->userSession->getUser();
			$this->initialStateService->provideInitialState('chat_suggestion_context', [
				'apps' => array_values(array_filter(
					self::SUGGESTION_APPS,
					fn (string $appId) => $this->appManager->isEnabledForUser($appId, $user),
				)),
				'taskTypes' => array_values(array_intersect(
					self::SUGGESTION_TASK_TYPES,
					array_keys($this->taskProcessingManager->getAvailableTaskTypes()),
				)),
			]);
		}
		if (class_exists(\OCA\Viewer\Event\LoadViewer::class)) {
			$this->eventDispatcher->dispatchTyped(new \OCA\Viewer\Event\LoadViewer());
		}
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
	}
}
