<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Settings;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\AgentsService;
use OCA\Assistant\Service\AgentStatusService;
use OCA\Assistant\Service\McpServersService;
use OCA\Assistant\TaskProcessing\TextToStickerTaskType;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Settings\ISettings;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Psr\Log\LoggerInterface;

class Admin implements ISettings {

	public function __construct(
		private IAppConfig $appConfig,
		private IInitialState $initialStateService,
		private ITaskProcessingManager $taskProcessingManager,
		private AgentSkillsService $agentSkillsService,
		private AgentsService $agentsService,
		private AgentStatusService $agentStatusService,
		private IUserManager $userManager,
		private McpServersService $mcpServersService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return TemplateResponse
	 */
	public function getForm(): TemplateResponse {
		$availableTaskTypes = $this->taskProcessingManager->getAvailableTaskTypes();

		$taskProcessingAvailable = $this->taskProcessingManager->hasProviders();

		$freePromptTaskTypeAvailable = array_key_exists(TextToText::ID, $availableTaskTypes);
		$speechToTextAvailable = array_key_exists(AudioToText::ID, $availableTaskTypes);
		$textToImageAvailable = array_key_exists(TextToImage::ID, $availableTaskTypes);
		$textToStickerAvailable = array_key_exists(TextToStickerTaskType::ID, $availableTaskTypes);
		$contextAgentAvailable = class_exists('OCP\\TaskProcessing\\TaskTypes\\ContextAgentInteraction')
			&& array_key_exists(\OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID, $availableTaskTypes);

		$assistantEnabled = $this->appConfig->getValueString(Application::APP_ID, 'assistant_enabled', '1', lazy: true) === '1';

		$freePromptPickerEnabled = $this->appConfig->getValueString(Application::APP_ID, 'free_prompt_picker_enabled', '1', lazy: true) === '1';
		$textToImagePickerEnabled = $this->appConfig->getValueString(Application::APP_ID, 'text_to_image_picker_enabled', '1', lazy: true) === '1';
		// if we can't generate images, let's assume the sticker picker is disabled
		// but when image generation will be available again, we have kept the value set by the admin
		$textToStickerPickerEnabled = $this->appConfig->getValueString(Application::APP_ID, 'text_to_sticker_picker_enabled', '1', lazy: true) === '1';

		$speechToTextEnabled = $this->appConfig->getValueString(Application::APP_ID, 'speech_to_text_picker_enabled', '1', lazy: true) === '1';
		$chattyLLMUserInstructions = $this->appConfig->getValueString(Application::APP_ID, 'chat_user_instructions', Application::CHAT_USER_INSTRUCTIONS, lazy: true) ?: Application::CHAT_USER_INSTRUCTIONS;
		$commonUserInstructions = $this->appConfig->getValueString(Application::APP_ID, 'common_user_instructions', '', lazy: true);
		$assignmentUserInstructions = $this->appConfig->getValueString(Application::APP_ID, 'assignment_user_instructions', Application::ASSIGNMENT_USER_INSTRUCTIONS, lazy: true) ?: Application::ASSIGNMENT_USER_INSTRUCTIONS;
		$chattyLLMUserInstructionsTitle = $this->appConfig->getValueString(Application::APP_ID, 'chat_user_instructions_title', Application::CHAT_USER_INSTRUCTIONS_TITLE, lazy: true) ?: Application::CHAT_USER_INSTRUCTIONS_TITLE;
		$chatAutoTitleEnabled = $this->appConfig->getValueString(Application::APP_ID, 'chat_auto_title_enabled', '1', lazy: true) === '1';
		$chatPersonalInstructionsEnabled = $this->appConfig->getValueString(Application::APP_ID, 'chat_personal_instructions_enabled', '0', lazy: true) === '1';
		$chattyLLMLastNMessages = (int)$this->appConfig->getValueString(Application::APP_ID, 'chat_last_n_messages', '10', lazy: true);
		$defaultDataFolder = $this->appConfig->getValueString(Application::APP_ID, 'default_data_folder', Application::ASSISTANT_DATA_FOLDER_NAME, lazy: true);
		if ($defaultDataFolder === '') {
			$defaultDataFolder = Application::ASSISTANT_DATA_FOLDER_NAME;
		}

		$globalSkillsConfig = $this->agentSkillsService->getGlobalSkillsConfig();

		$agents = [];
		try {
			foreach ($this->agentsService->getAllAgents() as $agent) {
				$user = $this->userManager->get($agent->getUserId());
				$access = $this->agentsService->getAgentAccess((int)$agent->getId());
				$agents[] = [
					'id' => (int)$agent->getId(),
					'user_id' => $agent->getUserId(),
					'display_name' => $user?->getDisplayName() ?: $agent->getUserId(),
					'personality' => $agent->getPersonality(),
					'scope' => $agent->getScope(),
					'status' => $this->agentStatusService->getStatus($agent->getUserId()),
					'access_users' => $access['users'],
					'access_groups' => $access['groups'],
				];
			}
		} catch (Exception $e) {
			$this->logger->warning('Could not load the agents', ['exception' => $e]);
		}

		$adminConfig = [
			'task_processing_available' => $taskProcessingAvailable,
			'assistant_enabled' => $assistantEnabled,
			'text_to_image_picker_available' => $textToImageAvailable,
			'text_to_sticker_available' => $textToStickerAvailable,
			'text_to_image_picker_enabled' => $textToImagePickerEnabled,
			'text_to_sticker_picker_enabled' => $textToStickerPickerEnabled,
			'free_prompt_task_type_available' => $freePromptTaskTypeAvailable,
			'free_prompt_picker_enabled' => $freePromptPickerEnabled,
			'speech_to_text_picker_available' => $speechToTextAvailable,
			'speech_to_text_picker_enabled' => $speechToTextEnabled,
			'common_user_instructions' => $commonUserInstructions,
			'chat_user_instructions' => $chattyLLMUserInstructions,
			'assignment_user_instructions' => $assignmentUserInstructions,
			'chat_user_instructions_title' => $chattyLLMUserInstructionsTitle,
			'chat_auto_title_enabled' => $chatAutoTitleEnabled,
			'chat_personal_instructions_enabled' => $chatPersonalInstructionsEnabled,
			'chat_last_n_messages' => $chattyLLMLastNMessages,
			'default_data_folder' => $defaultDataFolder,
			'context_agent_available' => $contextAgentAvailable,
			'global_skills_admin_uid' => $globalSkillsConfig['admin_uid'],
			'global_skills_path' => $globalSkillsConfig['path'],
			'default_status' => $this->agentStatusService->getDefaultStatusMessage(),
			'agents' => $agents,
			'mcp_user_servers_enabled' => $this->mcpServersService->isEnabled(),
			'mcp_only_presets' => $this->mcpServersService->onlyPresets(),
			'mcp_server_presets' => $this->mcpServersService->listPresets(),
		];
		$this->initialStateService->provideInitialState('admin-config', $adminConfig);

		return new TemplateResponse(Application::APP_ID, 'adminSettings');
	}

	public function getSection(): string {
		return 'ai';
	}

	public function getPriority(): int {
		return 10;
	}
}
