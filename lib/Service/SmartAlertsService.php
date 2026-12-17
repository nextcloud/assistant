<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IL10N;

/**
 * Smart alerts: users describe in plain words what they want to know about in one of their
 * own folders, optionally with keywords.
 *
 * The alerts are stored as JSON in the user's config: there are only a few per user and
 * they are only read for one user at a time.
 *
 * @psalm-import-type AssistantSmartAlert from \OCA\Assistant\ResponseDefinitions
 * @psalm-type StoredSmartAlert = array{id: string, folderId: int, condition: string, keywords: list<string>, enabled: bool}
 */
class SmartAlertsService {

	// Not settable through ConfigController::setConfig, which would skip the validation below
	public const USER_CONFIG_KEY = 'smart_alerts';
	public const MAX_ALERTS = 10;
	public const MAX_CONDITION_LENGTH = 500;
	public const MAX_KEYWORDS = 10;
	public const MAX_KEYWORD_LENGTH = 64;

	public function __construct(
		private IConfig $config,
		private IRootFolder $rootFolder,
		private IL10N $l10n,
	) {
	}

	/**
	 * @return list<AssistantSmartAlert>
	 */
	public function listAlerts(string $userId): array {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		return array_map(fn (array $alert) => $this->toPublic($userFolder, $alert), $this->load($userId));
	}

	/**
	 * @param list<string> $keywords
	 * @return AssistantSmartAlert
	 * @throws BadRequestException
	 */
	public function createAlert(string $userId, string $folderPath, string $condition, array $keywords): array {
		$alerts = $this->load($userId);
		if (count($alerts) >= self::MAX_ALERTS) {
			throw new BadRequestException($this->l10n->t('You can add at most %d alerts', [self::MAX_ALERTS]));
		}
		$userFolder = $this->rootFolder->getUserFolder($userId);
		try {
			$folder = $userFolder->get($folderPath);
		} catch (\OCP\Files\NotFoundException) {
			$folder = null;
		}
		if (!$folder instanceof Folder || $folder->getId() === $userFolder->getId()
			|| $folder->getOwner()?->getUID() !== $userId || !$folder->isReadable()) {
			throw new BadRequestException($this->l10n->t('Choose one of your own folders'));
		}
		// on one line, so that it reads well in the prompt and in notifications
		$condition = trim(preg_replace('/\s+/u', ' ', $condition) ?? '');
		if ($condition === '' || mb_strlen($condition) > self::MAX_CONDITION_LENGTH) {
			throw new BadRequestException($this->l10n->t('Describe what you want to be alerted about in at most %d characters', [self::MAX_CONDITION_LENGTH]));
		}
		$keywords = array_map(static fn ($keyword) => is_string($keyword) ? trim($keyword) : '', $keywords);
		$keywords = array_values(array_unique(array_filter($keywords, static fn (string $keyword) => $keyword !== '')));
		if (count($keywords) > self::MAX_KEYWORDS) {
			throw new BadRequestException($this->l10n->t('Enter at most %d keywords', [self::MAX_KEYWORDS]));
		}
		foreach ($keywords as $keyword) {
			if (mb_strlen($keyword) > self::MAX_KEYWORD_LENGTH) {
				throw new BadRequestException($this->l10n->t('A keyword can be at most %d characters long', [self::MAX_KEYWORD_LENGTH]));
			}
		}
		$alert = [
			'id' => bin2hex(random_bytes(8)),
			'folderId' => $folder->getId(),
			'condition' => $condition,
			'keywords' => $keywords,
			'enabled' => true,
		];
		$alerts[] = $alert;
		$this->save($userId, $alerts);
		return $this->toPublic($userFolder, $alert);
	}

	/**
	 * @return AssistantSmartAlert
	 * @throws NotFoundException
	 */
	public function setEnabled(string $userId, string $alertId, bool $enabled): array {
		$alerts = $this->load($userId);
		$index = $this->findIndex($alerts, $alertId);
		$alerts[$index]['enabled'] = $enabled;
		$this->save($userId, $alerts);
		return $this->toPublic($this->rootFolder->getUserFolder($userId), $alerts[$index]);
	}

	/**
	 * @throws NotFoundException
	 */
	public function deleteAlert(string $userId, string $alertId): void {
		$alerts = $this->load($userId);
		array_splice($alerts, $this->findIndex($alerts, $alertId), 1);
		$this->save($userId, $alerts);
	}

	/**
	 * @param StoredSmartAlert $alert
	 * @return AssistantSmartAlert
	 */
	private function toPublic(Folder $userFolder, array $alert): array {
		$folder = $userFolder->getFirstNodeById($alert['folderId']);
		return [
			'id' => $alert['id'],
			'folderId' => $alert['folderId'],
			// null once the folder is deleted
			'folderPath' => $folder instanceof Folder ? $userFolder->getRelativePath($folder->getPath()) : null,
			'condition' => $alert['condition'],
			'keywords' => $alert['keywords'],
			'enabled' => $alert['enabled'],
		];
	}

	/**
	 * @param list<StoredSmartAlert> $alerts
	 * @throws NotFoundException
	 */
	private function findIndex(array $alerts, string $alertId): int {
		foreach ($alerts as $index => $alert) {
			if ($alert['id'] === $alertId) {
				return $index;
			}
		}
		throw new NotFoundException($this->l10n->t('Alert not found'));
	}

	/**
	 * @return list<StoredSmartAlert>
	 */
	private function load(string $userId): array {
		$alerts = json_decode($this->config->getUserValue($userId, Application::APP_ID, self::USER_CONFIG_KEY, '[]'), true);
		if (!is_array($alerts)) {
			return [];
		}
		// skip entries that were changed by hand and lost their shape
		return array_values(array_filter($alerts, static fn ($alert) => is_array($alert)
			&& is_string($alert['id'] ?? null)
			&& is_int($alert['folderId'] ?? null)
			&& is_string($alert['condition'] ?? null)
			&& is_array($alert['keywords'] ?? null) && array_is_list($alert['keywords'])
			&& array_filter($alert['keywords'], static fn ($keyword) => !is_string($keyword)) === []
			&& is_bool($alert['enabled'] ?? null)));
	}

	/**
	 * @param list<StoredSmartAlert> $alerts
	 */
	private function save(string $userId, array $alerts): void {
		$this->config->setUserValue($userId, Application::APP_ID, self::USER_CONFIG_KEY, json_encode($alerts, JSON_THROW_ON_ERROR));
	}
}
