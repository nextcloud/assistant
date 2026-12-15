<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service\A2a;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\ChatService;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * The Agent Card that describes this Nextcloud instance's assistant to other agents,
 * as defined by the Agent2Agent (A2A) protocol.
 *
 * The public card is served at /.well-known/agent-card.json and holds no user data.
 * The extended card, only for authenticated agents, adds the skills of the user they act for.
 */
class AgentCardService {

	public const ADMIN_ENABLED_KEY = 'a2a_enabled';
	public const PROTOCOL_VERSION = '1.0';
	public const AGENT_NAME = 'Nextcloud Assistant';
	public const CHAT_SKILL_ID = 'chat';
	public const AGENT_SKILL_ID_PREFIX = 'skill:';
	public const DOCUMENTATION_URL = 'https://github.com/nextcloud/assistant/blob/main/docs/developer/a2a.md';

	private const TEXT_MODES = ['text/plain', 'text/markdown'];
	private const IMAGE_MODES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
	private const DOCUMENT_MODES = ['application/pdf', 'application/vnd.oasis.opendocument.text', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
	private const AUDIO_MODES = ['audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/webm', 'audio/mp4'];

	public function __construct(
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private IURLGenerator $urlGenerator,
		private Defaults $defaults,
		private ChatService $chatService,
		private AgentSkillsService $agentSkillsService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether the administrator exposes the assistant to other agents.
	 * Not stored lazily as it is needed for capabilities.
	 */
	public function isEnabled(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::ADMIN_ENABLED_KEY, '0') === '1';
	}

	/**
	 * The URL of the JSON-RPC endpoint
	 */
	public function getRpcUrl(): string {
		return $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.a2a.rpc');
	}

	/**
	 * The URL of the public agent card
	 */
	public function getAgentCardUrl(): string {
		return $this->urlGenerator->getAbsoluteURL('/.well-known/agent-card.json');
	}

	/**
	 * The public agent card
	 *
	 * @return array<string, mixed>
	 */
	public function getAgentCard(): array {
		$contextAgentAvailable = $this->chatService->isContextAgentAvailable();
		$filesAccepted = $this->chatService->isMultimodalContextAgentAvailable() || $this->chatService->isMultimodalChatAvailable();
		$audioAccepted = $this->chatService->isContextAgentAudioAvailable();

		$inputModes = self::TEXT_MODES;
		$outputModes = self::TEXT_MODES;
		if ($filesAccepted) {
			$inputModes = array_merge($inputModes, self::IMAGE_MODES, self::DOCUMENT_MODES);
			$outputModes = array_merge($outputModes, self::IMAGE_MODES, self::DOCUMENT_MODES);
		}
		if ($audioAccepted) {
			$inputModes = array_merge($inputModes, self::AUDIO_MODES);
			$outputModes = array_merge($outputModes, self::AUDIO_MODES);
		}

		return [
			'name' => self::AGENT_NAME,
			'description' => $this->getDescription($contextAgentAvailable),
			'version' => $this->appManager->getAppVersion(Application::APP_ID),
			'provider' => [
				'organization' => $this->defaults->getEntity(),
				'url' => $this->defaults->getBaseUrl(),
			],
			'iconUrl' => $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app.svg')),
			'documentationUrl' => self::DOCUMENTATION_URL,
			'supportedInterfaces' => [
				[
					'url' => $this->getRpcUrl(),
					'protocolBinding' => 'JSONRPC',
					'protocolVersion' => self::PROTOCOL_VERSION,
				],
			],
			'capabilities' => [
				'streaming' => false,
				'pushNotifications' => false,
				'extendedAgentCard' => true,
			],
			'defaultInputModes' => array_values($inputModes),
			'defaultOutputModes' => array_values($outputModes),
			'skills' => [$this->getChatSkill($contextAgentAvailable)],
			'securitySchemes' => [
				'bearer' => [
					'httpAuthSecurityScheme' => [
						'scheme' => 'Bearer',
						'bearerFormat' => 'Nextcloud app password',
						'description' => 'An app password of the Nextcloud user the agent acts for, generated in the security settings of that user',
					],
				],
				'basic' => [
					'httpAuthSecurityScheme' => [
						'scheme' => 'Basic',
						'description' => 'The user ID and an app password of the Nextcloud user the agent acts for',
					],
				],
			],
			'securityRequirements' => [
				['schemes' => ['bearer' => ['list' => []]]],
				['schemes' => ['basic' => ['list' => []]]],
			],
		];
	}

	/**
	 * The agent card for an authenticated agent, with the skills of the user it acts for
	 *
	 * @return array<string, mixed>
	 */
	public function getExtendedAgentCard(string $userId): array {
		$card = $this->getAgentCard();
		if (!$this->chatService->isContextAgentAvailable()) {
			return $card;
		}
		try {
			$skills = $this->agentSkillsService->listSkills($userId);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to list the agent skills for the extended agent card', ['exception' => $e, 'userId' => $userId]);
			return $card;
		}
		foreach ($skills as $skill) {
			$card['skills'][] = [
				'id' => self::AGENT_SKILL_ID_PREFIX . $skill['name'],
				'name' => $skill['name'],
				'description' => $skill['description'],
				'tags' => ['skill', 'context-agent'],
			];
		}
		return $card;
	}

	private function getDescription(bool $contextAgentAvailable): string {
		$description = 'The AI assistant of the Nextcloud instance at ' . $this->defaults->getBaseUrl()
			. '. It chats on behalf of the authenticated Nextcloud user, in the language of the messages it receives, and answers in markdown.';
		if ($contextAgentAvailable) {
			$description .= ' As the Context Agent it can look things up in and act on the user\'s files, calendars, contacts, mails, Talk conversations and other Nextcloud apps.'
				. ' Actions with side effects need a confirmation: the task is then interrupted with TASK_STATE_INPUT_REQUIRED'
				. ' and is resumed with a message that carries a data part {"confirmation": true} or {"confirmation": false}.';
		}
		return $description;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function getChatSkill(bool $contextAgentAvailable): array {
		$tags = ['chat', 'assistant', 'nextcloud'];
		$examples = [
			'Summarize the following text: ...',
			'Translate this paragraph to French: ...',
		];
		$description = 'A conversation with the assistant. Each task is one turn, the contextId keeps the conversation across turns.';
		if ($contextAgentAvailable) {
			$tags = array_merge($tags, ['agent', 'files', 'calendar', 'contacts', 'mail', 'talk']);
			$examples = array_merge($examples, [
				'Which files did I change this week?',
				'What is on my calendar tomorrow?',
				'Send a message to the "Project" Talk conversation saying that the report is ready.',
			]);
			$description .= ' The assistant can read and act on the user\'s Nextcloud data; actions with side effects are only run after a confirmation.';
		}
		return [
			'id' => self::CHAT_SKILL_ID,
			'name' => 'Chat with ' . self::AGENT_NAME,
			'description' => $description,
			'tags' => $tags,
			'examples' => $examples,
		];
	}
}
