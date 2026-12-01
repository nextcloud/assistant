<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\A2a\AgentCardService;
use OCP\App\IAppManager;
use OCP\Capabilities\IPublicCapability;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;

class Capabilities implements IPublicCapability {

	public function __construct(
		private IAppManager $appManager,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IManager $taskProcessingManager,
		private IL10N $l,
		private IUrlGenerator $urlGenerator,
		private ?string $userId,
	) {
	}

	/**
	 * @return array{
	 *     assistant: array{
	 *         version: string,
	 *         enabled?: bool,
	 *         a2a?: array{enabled: bool, agent_card_url: string},
	 *     },
	 *     client_integration?: array<string, array{
	 *         version: float,
	 *         context-menu: list<array{
	 *                 name: string,
	 *                 url: string,
	 *                 method: string,
	 *                 mimetype_filters: string,
	 *                 icon: string,
	 *         }>
	 *	   }>,
	 * }
	 */
	public function getCapabilities(): array {
		// App version
		$appVersion = $this->appManager->getAppVersion(Application::APP_ID);
		$capabilities = [
			Application::APP_ID => [
				'version' => $appVersion,
			],
		];
		if ($this->userId === null) {
			return $capabilities;
		}

		// the app may be restricted to some groups, in that case
		// do not advertise any assistant capability to this user
		if (!$this->appManager->isEnabledForUser(Application::APP_ID)) {
			$capabilities[Application::APP_ID]['enabled'] = false;
			return $capabilities;
		}

		$adminAssistantEnabled = $this->appConfig->getValueString(Application::APP_ID, 'assistant_enabled', '1') === '1';
		$userAssistantEnabled = $this->config->getUserValue($this->userId, Application::APP_ID, 'assistant_enabled', '1') === '1';
		$assistantEnabled = $adminAssistantEnabled && $userAssistantEnabled;
		$capabilities[Application::APP_ID]['enabled'] = $assistantEnabled;

		// Agent2Agent protocol, for clients that hand the assistant to other agents
		$a2aEnabled = $this->appConfig->getValueString(Application::APP_ID, AgentCardService::ADMIN_ENABLED_KEY, '0', lazy: true) === '1';
		$capabilities[Application::APP_ID]['a2a'] = [
			'enabled' => $a2aEnabled,
			'agent_card_url' => $this->urlGenerator->getAbsoluteURL('/.well-known/agent-card.json'),
		];

		// client integration UI
		$availableTaskTypes = $this->taskProcessingManager->getAvailableTaskTypes();
		$summarizeAvailable = array_key_exists(TextToTextSummary::ID, $availableTaskTypes);
		$sttAvailable = array_key_exists(AudioToText::ID, $availableTaskTypes);
		$sttSubtitlesAvailable = class_exists('OCP\\TaskProcessing\\TaskTypes\\AudioToTextSubtitles')
			&& array_key_exists(\OCP\TaskProcessing\TaskTypes\AudioToTextSubtitles::ID, $availableTaskTypes);
		$ttsAvailable = false;
		if (class_exists('OCP\\TaskProcessing\\TaskTypes\\TextToSpeech')) {
			if (array_key_exists(\OCP\TaskProcessing\TaskTypes\TextToSpeech::ID, $availableTaskTypes)) {
				$ttsAvailable = true;
			}
		}

		if ($summarizeAvailable || $sttAvailable || $sttSubtitlesAvailable || $ttsAvailable) {
			$capabilities['client_integration'] = [
				Application::APP_ID => [
					'version' => 0.1,
					'context-menu' => [],
				],
			];

			$textMimeTypes = [
				'text/',
				'application/msword',
				'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'application/vnd.oasis.opendocument.text',
				'application/pdf',
			];
			if ($summarizeAvailable) {
				$url = $this->urlGenerator->linkToOCSRouteAbsolute(Application::APP_ID . '.assistantApi.runFileAction', [
					'apiVersion' => 'v1',
					'fileId' => '123456789',
					'taskTypeId' => TextToTextSummary::ID,
				]);
				$url = str_replace($this->urlGenerator->getBaseUrl(), '', $url);
				$url = str_replace('123456789', '{fileId}', $url);
				$endpoint = [
					'name' => $this->l->t('Summarize using AI'),
					'url' => $url,
					'method' => 'POST',
					'mimetype_filters' => implode(', ', $textMimeTypes),
					'icon' => $this->urlGenerator->imagePath(Application::APP_ID, 'client_integration/summarize.svg'),
				];
				$capabilities['client_integration'][Application::APP_ID]['context-menu'][] = $endpoint;
			}

			if ($sttAvailable) {
				$url = $this->urlGenerator->linkToOCSRouteAbsolute(Application::APP_ID . '.assistantApi.runFileAction', [
					'apiVersion' => 'v1',
					'fileId' => '123456789',
					'taskTypeId' => AudioToText::ID,
				]);
				$url = str_replace($this->urlGenerator->getBaseUrl(), '', $url);
				$url = str_replace('123456789', '{fileId}', $url);
				$endpoint = [
					'name' => $this->l->t('Transcribe media using AI'),
					'url' => $url,
					'method' => 'POST',
					'mimetype_filters' => 'audio/, video/',
					'icon' => $this->urlGenerator->imagePath(Application::APP_ID, 'client_integration/speech_to_text.svg'),
				];
				$capabilities['client_integration'][Application::APP_ID]['context-menu'][] = $endpoint;
			}

			if ($sttSubtitlesAvailable) {
				$url = $this->urlGenerator->linkToOCSRouteAbsolute(Application::APP_ID . '.assistantApi.runFileAction', [
					'apiVersion' => 'v1',
					'fileId' => '123456789',
					'taskTypeId' => \OCP\TaskProcessing\TaskTypes\AudioToTextSubtitles::ID,
				]);
				$url = str_replace($this->urlGenerator->getBaseUrl(), '', $url);
				$url = str_replace('123456789', '{fileId}', $url);
				$endpoint = [
					'name' => $this->l->t('Generate subtitles using AI'),
					'url' => $url,
					'method' => 'POST',
					'mimetype_filters' => 'audio/, video/',
					'icon' => $this->urlGenerator->imagePath(Application::APP_ID, 'client_integration/speech_to_text.svg'),
				];
				$capabilities['client_integration'][Application::APP_ID]['context-menu'][] = $endpoint;
			}

			if ($ttsAvailable) {
				$url = $this->urlGenerator->linkToOCSRouteAbsolute(Application::APP_ID . '.assistantApi.runFileAction', [
					'apiVersion' => 'v1',
					'fileId' => '123456789',
					'taskTypeId' => \OCP\TaskProcessing\TaskTypes\TextToSpeech::ID,
				]);
				$url = str_replace($this->urlGenerator->getBaseUrl(), '', $url);
				$url = str_replace('123456789', '{fileId}', $url);
				$endpoint = [
					'name' => $this->l->t('Text-To-Speech using AI'),
					'url' => $url,
					'method' => 'POST',
					'mimetype_filters' => implode(', ', $textMimeTypes),
					'icon' => $this->urlGenerator->imagePath(Application::APP_ID, 'client_integration/text_to_speech.svg'),
				];
				$capabilities['client_integration'][Application::APP_ID]['context-menu'][] = $endpoint;
			}
		}

		return $capabilities;
	}
}
