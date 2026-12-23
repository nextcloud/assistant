<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\Db\AgentScope;
use OCA\Assistant\Db\AgentScopeMapper;
use OCA\Assistant\Db\PersonalAgent;
use OCA\Assistant\Db\PersonalAgentMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\IDBConnection;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Decides which apps and container items a user's agent may access.
 *
 * The scope is an allow-list: an entry without an item id covers the whole app,
 * entries with item ids cover only those items. A folder covers everything below it.
 * Until the user sets the scope, everything is in scope.
 */
class AgentScopeService {
	use TTransactional;

	public const APP_FILES = 'files';
	public const APP_MCP = 'mcp';
	// the tool of the Context Agent asking the user for access to more of the scope
	public const REQUEST_ACCESS_ACTION = 'request_access';

	/**
	 * Apps that can be in scope, with the type of their container items (null: only the whole app).
	 * Calendars are part of the server, MCP servers are not an app.
	 */
	private const SCOPE_APPS = [
		self::APP_FILES => 'folder',
		'deck' => 'board',
		'spreed' => 'conversation',
		'calendar' => 'calendar',
		'mail' => 'account',
		'tables' => 'table',
		'forms' => 'form',
		'collectives' => 'collective',
		'cookbook' => null,
		'bookmarks' => null,
		'circles' => null,
		'integration_openproject' => null,
		'integration_zammad' => null,
		self::APP_MCP => null,
	];
	private const ALWAYS_AVAILABLE_APPS = [self::APP_FILES, 'calendar', self::APP_MCP];
	// Apps whose container items the Context Agent creates
	private const CREATED_ITEM_APPS = ['deck', 'spreed', 'tables', 'forms', 'collectives'];

	private const APP_PATTERN = '/^[a-z0-9_]{1,64}$/';
	private const ITEM_ID_PATTERN = '/^[a-z_]+:.{1,240}$/s';

	public function __construct(
		private PersonalAgentMapper $personalAgentMapper,
		private AgentScopeMapper $agentScopeMapper,
		private IRootFolder $rootFolder,
		private AssistantService $assistantService,
		private IDBConnection $db,
		private IAppManager $appManager,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws InternalException
	 */
	public function getOrCreateAgent(string $userId): PersonalAgent {
		try {
			return $this->personalAgentMapper->getByUserId($userId);
		} catch (DoesNotExistException) {
			// created below
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}

		$agent = new PersonalAgent();
		$agent->setUserId($userId);
		$agent->setIsScopeSet(false);
		try {
			return $this->personalAgentMapper->insert($agent);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new InternalException(previous: $e);
			}
		}

		// a parallel request created it first
		try {
			return $this->personalAgentMapper->getByUserId($userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Get an agent of the user. Agents of other users are reported as not found.
	 *
	 * @throws NotFoundException
	 * @throws InternalException
	 */
	public function getUserAgent(string $userId, int $agentId): PersonalAgent {
		try {
			$agent = $this->personalAgentMapper->getById($agentId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Agent not found'), previous: $e);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalException(previous: $e);
		}
		if ($agent->getUserId() !== $userId) {
			throw new NotFoundException($this->l10n->t('Agent not found'));
		}
		return $agent;
	}

	/**
	 * The apps the user can add to the scope
	 *
	 * @return list<array{id: string, name: string, itemType: ?string}>
	 */
	public function getAvailableApps(string $userId): array {
		$names = [
			self::APP_FILES => $this->l10n->t('Files'),
			'deck' => $this->l10n->t('Deck'),
			'spreed' => $this->l10n->t('Talk'),
			'calendar' => $this->l10n->t('Calendar'),
			'mail' => $this->l10n->t('Mail'),
			'tables' => $this->l10n->t('Tables'),
			'forms' => $this->l10n->t('Forms'),
			'collectives' => $this->l10n->t('Collectives'),
			'cookbook' => $this->l10n->t('Cookbook'),
			'bookmarks' => $this->l10n->t('Bookmarks'),
			'circles' => $this->l10n->t('Teams'),
			'integration_openproject' => $this->l10n->t('OpenProject'),
			'integration_zammad' => $this->l10n->t('Zammad'),
			self::APP_MCP => $this->l10n->t('MCP servers'),
		];
		$apps = [];
		foreach (self::SCOPE_APPS as $app => $itemType) {
			if (!in_array($app, self::ALWAYS_AVAILABLE_APPS, true) && !$this->appManager->isEnabledForUser($app)) {
				continue;
			}
			$apps[] = ['id' => $app, 'name' => $names[$app], 'itemType' => $itemType];
		}
		return $apps;
	}

	/**
	 * The scope; folder entries come with their path and whether the folder is gone,
	 * other names are looked up by the client
	 *
	 * @return array{isScopeSet: bool, entries: list<array{app: string, itemId: ?string, name: ?string, missing: bool}>}
	 * @throws NotFoundException
	 * @throws InternalException
	 */
	public function getScope(string $userId, int $agentId): array {
		$agent = $this->getUserAgent($userId, $agentId);
		try {
			$entries = $this->agentScopeMapper->getByAgentId($agentId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not get the files of user ' . $userId, ['exception' => $e]);
			$userFolder = null;
		}
		return [
			'isScopeSet' => $agent->getIsScopeSet(),
			'entries' => array_map(function (AgentScope $entry) use ($userFolder): array {
				[$name, $missing] = $this->describeFolderEntry($userFolder, $entry);
				return [
					'app' => $entry->getApp(),
					'itemId' => $entry->getItemId(),
					'name' => $name,
					'missing' => $missing,
				];
			}, $entries),
		];
	}

	/**
	 * Whether the agent may access an app (no item id) or an item of it.
	 * A whole app is only in scope through its app entry.
	 * Files accept "folder:{id}", "file:{id}" and "path:{path}"; a path that does not
	 * exist yet is checked by the closest folder above it that does.
	 * Files attached to the message the agent answers are in scope for that answer.
	 *
	 * @param list<int> $attachedFileIds
	 * @throws NotFoundException
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	public function isInScope(string $userId, int $agentId, string $app, ?string $itemId, array $attachedFileIds = []): bool {
		$this->validate($app, $itemId);
		$agent = $this->getUserAgent($userId, $agentId);
		if (!$agent->getIsScopeSet()) {
			return true;
		}

		try {
			$entries = $this->agentScopeMapper->getByAgentIdAndApp($agentId, $app);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		$itemIds = [];
		foreach ($entries as $entry) {
			$entryItemId = $entry->getItemId();
			if ($entryItemId === null) {
				return true;
			}
			$itemIds[] = $entryItemId;
		}
		if ($itemId === null) {
			return false;
		}
		if ($app !== self::APP_FILES) {
			return in_array($itemId, $itemIds, true);
		}
		return $this->isFileInScope($userId, $itemId, $itemIds, $attachedFileIds);
	}

	/**
	 * Whether the agent may create a new item in the app: when the app or any of its items is in scope.
	 * An app the user left out entirely stays out.
	 *
	 * @throws BadRequestException
	 * @throws NotFoundException
	 * @throws InternalException
	 */
	public function mayCreateIn(string $userId, int $agentId, string $app): bool {
		$this->validate($app, null);
		$agent = $this->getUserAgent($userId, $agentId);
		if (!$agent->getIsScopeSet()) {
			return true;
		}
		try {
			return $this->agentScopeMapper->getByAgentIdAndApp($agentId, $app) !== [];
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Add an app (no item id) or an item to the scope. Adding a whole app replaces its item entries.
	 * When the scope was not set yet, it starts from this entry alone.
	 * A file or path adds the folder it is in, see {@see self::normalizeStoredItemId()}.
	 *
	 * @throws NotFoundException
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	public function addToScope(string $userId, int $agentId, string $app, ?string $itemId): void {
		$itemId = $this->normalizeStoredItemId($userId, $app, $itemId);
		$agent = $this->getUserAgent($userId, $agentId);

		try {
			$this->atomic(function () use ($agent, $agentId, $app, $itemId): void {
				// only one request can set the scope; another one that started at the same time adds to it
				if (!$agent->getIsScopeSet() && $this->personalAgentMapper->markScopeSet($agentId)) {
					$this->agentScopeMapper->deleteByAgentId($agentId);
					$this->insertEntry($agentId, $app, $itemId);
					$agent->setIsScopeSet(true);
					return;
				}

				if ($itemId === null) {
					$this->agentScopeMapper->deleteByAgentId($agentId, $app);
					$this->insertEntry($agentId, $app, null);
					return;
				}
				foreach ($this->agentScopeMapper->getByAgentIdAndApp($agentId, $app) as $entry) {
					if ($entry->getItemId() === null || $entry->getItemId() === $itemId) {
						return;
					}
				}
				$this->insertEntry($agentId, $app, $itemId);
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Remove an app (no item id) with all its items, or one item from the scope
	 *
	 * @throws NotFoundException
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	public function removeFromScope(string $userId, int $agentId, string $app, ?string $itemId): void {
		$this->validate($app, $itemId);
		$agent = $this->getUserAgent($userId, $agentId);
		if (!$agent->getIsScopeSet()) {
			throw new BadRequestException($this->l10n->t('Choose the scope of the agent first'));
		}

		try {
			if ($itemId === null) {
				$this->agentScopeMapper->deleteByAgentId($agentId, $app);
				return;
			}
			foreach ($this->agentScopeMapper->getByAgentIdAndApp($agentId, $app) as $entry) {
				if ($entry->getItemId() === $itemId) {
					$this->agentScopeMapper->delete($entry);
				}
			}
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Replace the whole scope; with $onlyIfUnset, only if no scope is set yet
	 *
	 * @param list<array{app: string, itemId: ?string}> $entries
	 * @return bool whether the scope was replaced
	 * @throws NotFoundException
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	public function setScope(string $userId, int $agentId, array $entries, bool $onlyIfUnset = false): bool {
		$entries = array_map(fn (array $entry): array => [
			'app' => $entry['app'],
			'itemId' => $this->normalizeStoredItemId($userId, $entry['app'], $entry['itemId']),
		], $entries);
		$this->getUserAgent($userId, $agentId);

		try {
			return $this->atomic(function () use ($agentId, $entries, $onlyIfUnset): bool {
				// marking the scope set first locks the agent row, so a concurrent replacement waits for this one
				if ($onlyIfUnset) {
					if (!$this->personalAgentMapper->markScopeSet($agentId)) {
						return false;
					}
				} else {
					$this->personalAgentMapper->setScopeSet($agentId);
				}
				$this->agentScopeMapper->deleteByAgentId($agentId);
				$added = [];
				foreach ($entries as $entry) {
					$key = $entry['app'] . '/' . ($entry['itemId'] ?? '');
					if (isset($added[$key])) {
						continue;
					}
					$added[$key] = true;
					$this->insertEntry($agentId, $entry['app'], $entry['itemId']);
				}
				return true;
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Add an item the Context Agent just created for the user to the scope of their agent,
	 * so the agent can go on using it. While the scope is not set, everything is in scope already.
	 * Only container items the agent creates are accepted, and only in apps it may create items in.
	 *
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	public function addCreatedItem(string $userId, string $app, string $itemId): void {
		if (!in_array($app, self::CREATED_ITEM_APPS, true) || !str_starts_with($itemId, self::SCOPE_APPS[$app] . ':')) {
			throw new BadRequestException($this->l10n->t('The agent does not create such items'));
		}
		$agent = $this->getOrCreateAgent($userId);
		if (!$agent->getIsScopeSet()) {
			return;
		}
		try {
			if (!$this->mayCreateIn($userId, $agent->getId(), $app)) {
				throw new BadRequestException($this->l10n->t('The agent may not create items in this app'));
			}
			$this->addToScope($userId, $agent->getId(), $app, $itemId);
		} catch (NotFoundException $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws InternalException
	 */
	public function deleteForUser(string $userId): void {
		try {
			$this->personalAgentMapper->deleteByUserId($userId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws Exception
	 */
	private function insertEntry(int $agentId, string $app, ?string $itemId): void {
		$entry = new AgentScope();
		$entry->setAgentId($agentId);
		$entry->setApp($app);
		$entry->setItemId($itemId);
		$this->agentScopeMapper->insert($entry);
	}

	/**
	 * @throws BadRequestException
	 */
	private function validate(string $app, ?string $itemId): void {
		if (preg_match(self::APP_PATTERN, $app) !== 1) {
			throw new BadRequestException($this->l10n->t('Invalid app'));
		}
		if ($itemId !== null && preg_match(self::ITEM_ID_PATTERN, $itemId) !== 1) {
			throw new BadRequestException($this->l10n->t('Invalid item id'));
		}
	}

	/**
	 * Only folders the user can access are stored for files, by id so renames and moves keep them.
	 * A file ("file:{id}") or a path ("path:{path}") stands for the folder it is in; a path that
	 * does not exist yet for the closest folder above it that does.
	 *
	 * @throws BadRequestException
	 */
	private function normalizeStoredItemId(string $userId, string $app, ?string $itemId): ?string {
		$this->validate($app, $itemId);
		if ($app !== self::APP_FILES || $itemId === null) {
			return $itemId;
		}
		$folder = $this->getGrantedFolder($userId, $itemId);
		if ($folder === null) {
			throw new BadRequestException($this->l10n->t('Folder not found'));
		}
		return 'folder:' . $folder->getId();
	}

	/**
	 * The folder adding a files item to the scope adds, or null if there is none
	 */
	private function getGrantedFolder(string $userId, string $itemId): ?Folder {
		[$type, $value] = explode(':', $itemId, 2);
		$node = match ($type) {
			'folder', 'file' => $this->getNodeById($userId, $value),
			'path' => $this->getClosestNodeByPath($userId, $value),
			default => null,
		};
		if ($type === 'folder') {
			return $node instanceof Folder ? $node : null;
		}
		if ($node === null || $node instanceof Folder) {
			return $node;
		}
		try {
			return $node->getParent();
		} catch (FilesNotFoundException) {
			return null;
		}
	}

	/**
	 * What granting a request of the agent for an app or an item adds to the scope, for the user to confirm
	 *
	 * @return array{app: string, appName: string, itemId: ?string, folder: ?string}
	 * @throws BadRequestException
	 */
	public function describeRequest(string $userId, string $app, ?string $itemId): array {
		$this->validate($app, $itemId);
		$names = array_column($this->getAvailableApps($userId), 'name', 'id');
		$folder = null;
		if ($app === self::APP_FILES && $itemId !== null) {
			$granted = $this->getGrantedFolder($userId, $itemId);
			if ($granted === null) {
				throw new BadRequestException($this->l10n->t('Folder not found'));
			}
			$folder = $this->rootFolder->getUserFolder($userId)->getRelativePath($granted->getPath());
		}
		return [
			'app' => $app,
			'appName' => $names[$app] ?? $app,
			'itemId' => $itemId,
			'folder' => $folder,
		];
	}

	/**
	 * Add what the agent asked for in the pending actions the user confirmed
	 *
	 * @param list<mixed> $pendingActions the actions of the session, as the agent sent them
	 * @throws InternalException
	 */
	public function grantRequestedAccess(string $userId, array $pendingActions): void {
		$requests = [];
		foreach ($pendingActions as $action) {
			if (is_array($action) && ($action['name'] ?? null) === self::REQUEST_ACCESS_ACTION
				&& is_array($action['args'] ?? null) && is_string($action['args']['app'] ?? null)) {
				$item = $action['args']['item'] ?? null;
				$requests[] = [$action['args']['app'], is_string($item) ? $item : null];
			}
		}
		if ($requests === []) {
			return;
		}
		$agent = $this->getOrCreateAgent($userId);
		// while the scope is not set everything is in scope, adding would narrow it to this item
		if (!$agent->getIsScopeSet()) {
			return;
		}
		// either all the confirmed access is stored or none, so a failure leaves nothing half granted
		try {
			$this->atomic(function () use ($userId, $agent, $requests): void {
				foreach ($requests as [$app, $itemId]) {
					try {
						$this->addToScope($userId, $agent->getId(), $app, $itemId);
					} catch (BadRequestException|NotFoundException $e) {
						// e.g. the requested file was deleted before the user confirmed; the agent finds out
						// it did not get access when it checks again
						$this->logger->warning('Could not grant the access the agent asked for to user ' . $userId, ['exception' => $e]);
					}
				}
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @param list<string> $scopeItemIds
	 * @param list<int> $attachedFileIds
	 * @throws BadRequestException
	 */
	private function isFileInScope(string $userId, string $itemId, array $scopeItemIds, array $attachedFileIds): bool {
		[$type, $value] = explode(':', $itemId, 2);
		$node = match ($type) {
			'folder', 'file' => $this->getNodeById($userId, $value),
			'path' => $this->getClosestNodeByPath($userId, $value),
			default => throw new BadRequestException($this->l10n->t('Invalid item id')),
		};
		if ($node === null) {
			return false;
		}
		// the user handed these files to the agent themselves
		if (in_array($node->getId(), $attachedFileIds, true)) {
			return true;
		}

		$folderIds = [];
		foreach ($scopeItemIds as $scopeItemId) {
			if (str_starts_with($scopeItemId, 'folder:')) {
				$folderIds[(int)substr($scopeItemId, 7)] = true;
			}
		}

		$userFolder = $this->rootFolder->getUserFolder($userId);
		$current = $node;
		while (true) {
			if (isset($folderIds[$current->getId()])) {
				return true;
			}
			if ($current->getPath() === $userFolder->getPath()) {
				break;
			}
			try {
				$current = $current->getParent();
			} catch (FilesNotFoundException) {
				break;
			}
		}

		// attachments, memories and skills live in the Assistant folder, which is always in scope
		try {
			$dataFolder = $this->assistantService->getExistingAssistantDataFolder($userId);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not get the Assistant folder of user ' . $userId, ['exception' => $e]);
			return false;
		}
		return $dataFolder !== null && ($dataFolder->getId() === $node->getId() || $dataFolder->isSubNode($node));
	}

	/**
	 * The path of a folder entry, and whether the folder is gone; a folder that could not
	 * be looked up has no path but is not reported as gone
	 *
	 * @return array{0: ?string, 1: bool}
	 */
	private function describeFolderEntry(?Folder $userFolder, AgentScope $entry): array {
		$itemId = $entry->getItemId();
		if ($userFolder === null || $entry->getApp() !== self::APP_FILES || $itemId === null || !str_starts_with($itemId, 'folder:')) {
			return [null, false];
		}
		try {
			$node = $userFolder->getFirstNodeById((int)substr($itemId, 7));
			if ($node === null) {
				return [null, true];
			}
			return [$userFolder->getRelativePath($node->getPath()), false];
		} catch (\Throwable $e) {
			$this->logger->debug('Could not get the path of folder ' . $itemId, ['exception' => $e]);
			return [null, false];
		}
	}

	private function getNodeById(string $userId, string $fileId): ?Node {
		if (preg_match('/^\d+$/', $fileId) !== 1) {
			return null;
		}
		try {
			return $this->rootFolder->getUserFolder($userId)->getFirstNodeById((int)$fileId);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not get file ' . $fileId . ' of user ' . $userId, ['exception' => $e]);
			return null;
		}
	}

	private function getClosestNodeByPath(string $userId, string $path): ?Node {
		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not get the files of user ' . $userId, ['exception' => $e]);
			return null;
		}
		$path = '/' . trim($path, '/');
		if (in_array('..', explode('/', $path), true)) {
			return null;
		}
		while ($path !== '/') {
			try {
				return $userFolder->get($path);
			} catch (FilesNotFoundException) {
				// not created yet, try the folder above
			} catch (\Throwable $e) {
				$this->logger->debug('Could not get file ' . $path . ' of user ' . $userId, ['exception' => $e]);
				return null;
			}
			$path = dirname($path);
		}
		return $userFolder;
	}
}
