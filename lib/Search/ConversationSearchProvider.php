<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Search;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCP\DB\Exception;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IFilteringProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;
use Psr\Log\LoggerInterface;

/**
 * Finds the user's chat conversations by title and message content in the unified search
 */
class ConversationSearchProvider implements IFilteringProvider {
	/** Number of characters of the matching message shown in a result */
	private const SNIPPET_LENGTH = 120;
	/** Number of characters shown before the match in a snippet */
	private const SNIPPET_CONTEXT = 30;
	/** Shorter terms are not searched: the search scans all of the user's messages */
	private const MIN_TERM_LENGTH = 3;

	public function __construct(
		private SessionMapper $sessionMapper,
		private MessageMapper $messageMapper,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	public function getId(): string {
		return Application::APP_ID . '_conversations';
	}

	public function getName(): string {
		return $this->l10n->t('Assistant conversations');
	}

	public function getOrder(string $route, array $routeParameters): ?int {
		if (str_starts_with($route, Application::APP_ID . '.')) {
			// conversations first when searching from the assistant page
			return -1;
		}
		return 40;
	}

	public function getSupportedFilters(): array {
		return ['term', 'since', 'until'];
	}

	public function getAlternateIds(): array {
		return [];
	}

	public function getCustomFilters(): array {
		return [];
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult {
		$term = trim($query->getTerm());
		if (mb_strlen($term) < self::MIN_TERM_LENGTH) {
			return SearchResult::complete($this->getName(), []);
		}
		$limit = $query->getLimit();
		$offset = (int)$query->getCursor();
		$since = $query->getFilter('since')?->get();
		$until = $query->getFilter('until')?->get();
		$userId = $user->getUID();

		try {
			$lastMatchIds = $this->sessionMapper->searchUserSessionIds(
				$userId,
				$term,
				$since instanceof \DateTimeInterface ? $since->getTimestamp() : null,
				$until instanceof \DateTimeInterface ? $until->getTimestamp() : null,
				$limit,
				$offset,
			);
			$sessions = [];
			foreach ($this->sessionMapper->getUserSessionsByIds($userId, array_keys($lastMatchIds)) as $session) {
				$sessions[$session->getId()] = $session;
			}
			$contents = $this->messageMapper->getMessageContentsByIds(
				array_values(array_filter($lastMatchIds, static fn (?int $id) => $id !== null)),
			);
		} catch (Exception $e) {
			$this->logger->warning('Failed to search the chat conversations', ['exception' => $e]);
			return SearchResult::complete($this->getName(), []);
		}

		$iconUrl = $this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg');
		$entries = [];
		// keep the order of the search query: newest first
		foreach (array_keys($lastMatchIds) as $sessionId) {
			if (!isset($sessions[$sessionId])) {
				continue;
			}
			$session = $sessions[$sessionId];
			$messageId = $lastMatchIds[$sessionId];
			$subline = isset($contents[$messageId])
				? $this->getSnippet($contents[$messageId], $term)
				: (string)$this->l10n->l('date', $session->getTimestamp());
			$entries[] = new SearchResultEntry(
				'',
				$this->getTitle($session),
				$subline,
				$this->urlGenerator->linkToRouteAbsolute('assistant.assistant.getAssistantStandalonePage', ['sessionId' => $sessionId]),
				$iconUrl,
			);
		}

		if (count($lastMatchIds) < $limit) {
			return SearchResult::complete($this->getName(), $entries);
		}
		return SearchResult::paginated($this->getName(), $entries, $offset + count($lastMatchIds));
	}

	private function getTitle(Session $session): string {
		$title = trim($session->getTitle() ?? '');
		if ($title !== '') {
			return $title;
		}
		return $this->l10n->t('Untitled conversation');
	}

	/**
	 * Get a short single-line excerpt of a message around the first occurrence of the term.
	 * The match is looked up in the raw content: the flattened text that is displayed does
	 * not contain the markdown characters and doubled spaces the term may contain.
	 */
	private function getSnippet(string $content, string $term): string {
		$position = mb_stripos($content, $term);
		if ($position === false) {
			// the database and PHP may disagree about the case of some characters,
			// fall back to searching the flattened text
			$flattened = $this->flatten($content);
			$position = mb_stripos($flattened, $term);
			$content = $flattened;
		}

		$start = 0;
		if ($position !== false && $position > self::SNIPPET_CONTEXT) {
			$start = $position - self::SNIPPET_CONTEXT;
			// start at a word boundary
			$space = mb_strpos($content, ' ', $start);
			if ($space !== false && $space < $position) {
				$start = $space + 1;
			}
		}

		$snippet = $this->flatten(mb_substr($content, $start, self::SNIPPET_LENGTH));
		if ($start > 0) {
			$snippet = '…' . $snippet;
		}
		if ($start + self::SNIPPET_LENGTH < mb_strlen($content)) {
			$snippet = rtrim($snippet) . '…';
		}
		return $snippet;
	}

	/**
	 * Flatten the markdown a bit, the result is shown as plain text on one line
	 */
	private function flatten(string $text): string {
		$flattened = preg_replace(['/\*\*|__|`|#|\|/u', '/-{3,}/u', '/\s+/u'], ['', ' ', ' '], $text) ?? $text;
		return trim($flattened);
	}
}
