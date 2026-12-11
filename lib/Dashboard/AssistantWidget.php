<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Dashboard;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IConditionalWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * Latest results of the user's scheduled tasks
 *
 * This is a frontend widget (src/dashboard.js) and not an IAPIWidgetV2: the dashboard
 * renders IAPIWidgetV2 widgets with its generic item list and never mounts their frontend part.
 * The items are also available through the dashboard API for other clients.
 */
class AssistantWidget implements IAPIWidget, IButtonWidget, IConditionalWidget, IIconWidget {

	private const EXCERPT_LENGTH = 200;

	public function __construct(
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private IAppConfig $appConfig,
		private IConfig $config,
		private IUserSession $userSession,
		private SessionMapper $sessionMapper,
		private MessageMapper $messageMapper,
		private LoggerInterface $logger,
	) {
	}

	public function getId(): string {
		return Application::APP_ID;
	}

	public function getTitle(): string {
		return $this->l10n->t('Assistant');
	}

	public function getOrder(): int {
		return 15;
	}

	public function getIconClass(): string {
		return 'icon-assistant-dashboard';
	}

	public function getIconUrl(): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	public function getUrl(): ?string {
		return $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.assistant.getAssistantStandalonePage');
	}

	public function isEnabled(): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}
		$adminAssistantEnabled = $this->appConfig->getValueString(Application::APP_ID, 'assistant_enabled', '1', lazy: true) === '1';
		$userAssistantEnabled = $this->config->getUserValue($user->getUID(), Application::APP_ID, 'assistant_enabled', '1') === '1';
		return $adminAssistantEnabled && $userAssistantEnabled;
	}

	public function load(): void {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-dashboard');
	}

	/**
	 * One item per scheduled task with its latest result, the newest results first.
	 * The item's sinceId is the timestamp of the result, empty for tasks without results.
	 *
	 * @return list<WidgetItem>
	 */
	public function getItems(string $userId, ?string $since = null, int $limit = 7): array {
		try {
			$sessions = $this->sessionMapper->getUserSessions($userId, true);
			$sessionIds = array_map(static fn (Session $session): int => $session->getId(), $sessions);
			$lastResults = $this->messageMapper->getLastMessagesOfSessions($sessionIds, Message::ROLE_ASSISTANT);
		} catch (Exception $e) {
			$this->logger->error('Could not get the scheduled task results for the dashboard', ['exception' => $e]);
			return [];
		}

		// sessions are sorted by creation time, newest first, sort the ones with results by result time
		$withResults = array_values(array_filter($sessions, static fn (Session $session): bool => isset($lastResults[$session->getId()])));
		$withoutResults = array_values(array_filter($sessions, static fn (Session $session): bool => !isset($lastResults[$session->getId()])));
		usort($withResults, static fn (Session $a, Session $b): int => $lastResults[$b->getId()]->getTimestamp() <=> $lastResults[$a->getId()]->getTimestamp());

		$sinceTimestamp = ($since !== null && is_numeric($since)) ? (int)$since : null;
		$iconUrl = $this->getIconUrl();
		$items = [];
		foreach ($withResults as $session) {
			$result = $lastResults[$session->getId()];
			if ($sinceTimestamp !== null && $result->getTimestamp() <= $sinceTimestamp) {
				continue;
			}
			$items[] = new WidgetItem(
				$this->getSessionTitle($session),
				$this->getExcerpt($result->getContent()),
				$this->getSessionLink($session),
				$iconUrl,
				(string)$result->getTimestamp(),
			);
		}
		// tasks that did not run yet only matter for the full list
		if ($sinceTimestamp === null) {
			foreach ($withoutResults as $session) {
				$items[] = new WidgetItem(
					$this->getSessionTitle($session),
					$this->l10n->t('No results yet'),
					$this->getSessionLink($session),
					$iconUrl,
				);
			}
		}
		return array_slice($items, 0, $limit);
	}

	/**
	 * @return list<WidgetButton>
	 */
	public function getWidgetButtons(string $userId): array {
		return [
			new WidgetButton(
				WidgetButton::TYPE_MORE,
				$this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.assistant.getAssistantStandalonePage', ['isAssignment' => 'true']),
				$this->l10n->t('Open scheduled tasks'),
			),
		];
	}

	private function getSessionTitle(Session $session): string {
		$title = trim($session->getTitle() ?? '');
		return $title !== '' ? $title : $this->l10n->t('Scheduled task');
	}

	private function getSessionLink(Session $session): string {
		return $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.assistant.getAssistantStandalonePage', [
			'isAssignment' => 'true',
			'sessionId' => $session->getId(),
		]);
	}

	/**
	 * Plain text beginning of a Markdown result
	 */
	private function getExcerpt(string $markdown): string {
		// images, then links: keep the link text
		$text = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $markdown) ?? $markdown;
		$text = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
		$text = str_replace(['**', '__', '~~', '`'], '', $text);
		$lines = [];
		foreach (preg_split('/\R/u', $text) ?: [] as $line) {
			// headings and list items are separate units, end them like sentences once joined
			if (preg_match('/^[ \t]*(?:#{1,6}|[-*+]|\d+[.)])[ \t]+(.*?)[ \t]*$/u', $line, $matches)) {
				$line = $matches[1];
				if (!preg_match('/[.!?:;,…]$/u', $line)) {
					$line .= '.';
				}
			}
			$lines[] = preg_replace('/^[ \t]*>[ \t]?/u', '', $line) ?? $line;
		}
		$text = trim(preg_replace('/\s+/u', ' ', implode(' ', $lines)) ?? '');
		if (mb_strlen($text) > self::EXCERPT_LENGTH) {
			$text = rtrim(mb_substr($text, 0, self::EXCERPT_LENGTH - 1)) . '…';
		}
		return $text;
	}
}
