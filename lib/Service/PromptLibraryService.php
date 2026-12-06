<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;

/**
 * Prompts that can be inserted into the chat input: the personal ones of each user,
 * stored in their preferences, and the ones of the organization, stored in the app config
 * and managed by the administrators.
 *
 * @psalm-import-type AssistantPrompt from \OCA\Assistant\ResponseDefinitions
 */
class PromptLibraryService {

	public const MAX_PROMPTS = 50;
	public const MAX_TITLE_LENGTH = 100;
	public const MAX_TEXT_LENGTH = 4_000;

	// Not settable through ConfigController, which would skip the checks below
	public const USER_CONFIG_KEY = 'chat_prompts';
	public const ADMIN_CONFIG_KEY = 'chat_organization_prompts';

	public function __construct(
		private IConfig $config,
		private IAppConfig $appConfig,
		private IL10N $l10n,
	) {
	}

	/**
	 * @return list<AssistantPrompt>
	 */
	public function listPrompts(?string $userId): array {
		return $this->load($userId);
	}

	/**
	 * Add a prompt to the end of the list
	 *
	 * @param string|null $userId The owner of the prompt, null for the organization
	 * @return AssistantPrompt
	 * @throws BadRequestException
	 */
	public function createPrompt(?string $userId, string $title, string $text): array {
		$prompts = $this->load($userId);
		if (count($prompts) >= self::MAX_PROMPTS) {
			throw new BadRequestException($this->l10n->t('There can be at most %d prompts', [self::MAX_PROMPTS]));
		}
		$prompt = [
			'id' => bin2hex(random_bytes(8)),
			'title' => $this->validateTitle($title),
			'text' => $this->validateText($text),
		];
		$prompts[] = $prompt;
		$this->save($userId, $prompts);
		return $prompt;
	}

	/**
	 * @param string|null $userId The owner of the prompt, null for the organization
	 * @return AssistantPrompt
	 * @throws BadRequestException
	 * @throws NotFoundException
	 */
	public function updatePrompt(?string $userId, string $promptId, string $title, string $text): array {
		$prompts = $this->load($userId);
		$index = $this->findIndex($prompts, $promptId);
		$prompts[$index]['title'] = $this->validateTitle($title);
		$prompts[$index]['text'] = $this->validateText($text);
		$this->save($userId, $prompts);
		return $prompts[$index];
	}

	/**
	 * @param string|null $userId The owner of the prompt, null for the organization
	 * @throws NotFoundException
	 */
	public function deletePrompt(?string $userId, string $promptId): void {
		$prompts = $this->load($userId);
		array_splice($prompts, $this->findIndex($prompts, $promptId), 1);
		$this->save($userId, $prompts);
	}

	/**
	 * @throws BadRequestException
	 */
	private function validateTitle(string $title): string {
		$title = trim($title);
		if ($title === '') {
			throw new BadRequestException($this->l10n->t('The title of a prompt cannot be empty'));
		}
		if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
			throw new BadRequestException($this->l10n->t('The title of a prompt can be at most %d characters long', [self::MAX_TITLE_LENGTH]));
		}
		return $title;
	}

	/**
	 * @throws BadRequestException
	 */
	private function validateText(string $text): string {
		$text = trim($text);
		if ($text === '') {
			throw new BadRequestException($this->l10n->t('The text of a prompt cannot be empty'));
		}
		if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
			throw new BadRequestException($this->l10n->t('The text of a prompt can be at most %d characters long', [self::MAX_TEXT_LENGTH]));
		}
		return $text;
	}

	/**
	 * @param list<AssistantPrompt> $prompts
	 * @throws NotFoundException
	 */
	private function findIndex(array $prompts, string $promptId): int {
		foreach ($prompts as $index => $prompt) {
			if ($prompt['id'] === $promptId) {
				return $index;
			}
		}
		throw new NotFoundException($this->l10n->t('Prompt not found'));
	}

	/**
	 * @return list<AssistantPrompt>
	 */
	private function load(?string $userId): array {
		$json = $userId === null
			? $this->appConfig->getValueString(Application::APP_ID, self::ADMIN_CONFIG_KEY, '[]', lazy: true)
			: $this->config->getUserValue($userId, Application::APP_ID, self::USER_CONFIG_KEY, '[]');
		$prompts = json_decode($json, true);
		if (!is_array($prompts)) {
			return [];
		}
		$valid = [];
		foreach ($prompts as $prompt) {
			if (is_array($prompt)
				&& is_string($prompt['id'] ?? null)
				&& is_string($prompt['title'] ?? null)
				&& is_string($prompt['text'] ?? null)) {
				$valid[] = ['id' => $prompt['id'], 'title' => $prompt['title'], 'text' => $prompt['text']];
			}
		}
		return $valid;
	}

	/**
	 * @param list<AssistantPrompt> $prompts
	 */
	private function save(?string $userId, array $prompts): void {
		$json = json_encode($prompts, JSON_THROW_ON_ERROR);
		if ($userId === null) {
			$this->appConfig->setValueString(Application::APP_ID, self::ADMIN_CONFIG_KEY, $json, lazy: true);
		} else {
			$this->config->setUserValue($userId, Application::APP_ID, self::USER_CONFIG_KEY, $json);
		}
	}
}
