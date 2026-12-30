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
 * It only limits the agent once the user chose so, until then everything is in scope.
 */
class AgentScopeService {
	use TTransactional;

	public const APP_FILES = 'files';
	public const APP_MCP = 'mcp';
	// the tool of the Context Agent asking the user for access to more of the scope
	public const REQUEST_ACCESS_ACTION = 'request_access';
	// where a pending request for access keeps the item it grants
	public const RESOLVED_ITEM_KEY = 'scopeItem';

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
	// The item id of an entry that lets the agent create items in an app, without opening those it already has
	public const NEW_ITEM = 'new';

	private const APP_PATTERN = '/^[a-z0-9_]{1,64}$/';
	private const ITEM_ID_PATTERN = '/^[a-z_]+:.{1,240}$/s';
	// paths are only looked up, never stored, so the length of the column does not limit them
	private const PATH_PATTERN = '/^path:.+$/s';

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
	 * The scope; file and folder entries come with their path and whether they are gone,
	 * other names are looked up by the client
	 *
	 * @return array{isUnrestricted: ?bool, entries: list<array{app: string, itemId: ?string, name: ?string, missing: bool}>}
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
			'isUnrestricted' => $agent->getIsUnrestricted(),
			'entries' => array_map(function (AgentScope $entry) use ($userFolder): array {
				[$name, $missing] = $this->describeFileEntry($userFolder, $entry);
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
	 * The item {@see self::NEW_ITEM} stands for creating an item in the app.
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
		return $this->areInScope($userId, $agentId, [['app' => $app, 'itemId' => $itemId]], $attachedFileIds)[0];
	}

	/**
	 * Check several apps or items at once, see {@see self::isInScope()}
	 *
	 * @param list<array{app: string, itemId: ?string}> $items
	 * @param list<int> $attachedFileIds
	 * @return list<bool> one answer per item, in the same order
	 * @throws NotFoundException
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	public function areInScope(string $userId, int $agentId, array $items, array $attachedFileIds = []): array {
		foreach ($items as $item) {
			$this->validate($item['app'], $item['itemId']);
		}
		$agent = $this->getUserAgent($userId, $agentId);
		if (!$agent->isLimited()) {
			return array_map(static fn (array $item): bool => true, $items);
		}

		$scopeItemIds = [];
		$answers = [];
		foreach ($items as ['app' => $app, 'itemId' => $itemId]) {
			$scopeItemIds[$app] ??= $this->getScopeItemIds($agentId, $app);
			$answers[] = match (true) {
				in_array(null, $scopeItemIds[$app], true) => true,
				$itemId === null => false,
				$app === self::APP_FILES => $this->isFileInScope($userId, $itemId, $scopeItemIds[$app], $attachedFileIds),
				default => in_array($itemId, $scopeItemIds[$app], true),
			};
		}
		return $answers;
	}

	/**
	 * @return list<?string> the item ids of an app in scope, null for the whole app
	 * @throws InternalException
	 */
	private function getScopeItemIds(int $agentId, string $app): array {
		try {
			$entries = $this->agentScopeMapper->getByAgentIdAndApp($agentId, $app);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		return array_map(static fn (AgentScope $entry): ?string => $entry->getItemId(), $entries);
	}

	/**
	 * Add an app (no item id) or an item to the scope. Adding a whole app replaces its item entries.
	 * When the user had not chosen yet, this limits the agent to this entry alone; an agent
	 * that may access everything on their choice still may, the entry counts once it is limited.
	 * See also {@see self::normalizeStoredItemId()}.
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
				// only one request can start the scope; another one that started at the same time adds to it
				if ($agent->getIsUnrestricted() === null && $this->personalAgentMapper->setUnrestrictedIfUnset($agentId, false)) {
					$this->agentScopeMapper->deleteByAgentId($agentId);
					$this->insertEntry($agentId, $app, $itemId);
					$agent->setIsUnrestricted(false);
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
		if ($agent->getIsUnrestricted() === null) {
			throw new BadRequestException($this->l10n->t('Choose the scope of the agent first'));
		}

		try {
			$this->atomic(function () use ($agentId, $app, $itemId): void {
				// an item that is being created meanwhile is added either before this or not at all
				$this->personalAgentMapper->lock($agentId);
				if ($itemId === null) {
					$this->agentScopeMapper->deleteByAgentId($agentId, $app);
					return;
				}
				foreach ($this->agentScopeMapper->getByAgentIdAndApp($agentId, $app) as $entry) {
					if ($entry->getItemId() === $itemId) {
						$this->agentScopeMapper->delete($entry);
					}
				}
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Choose whether the agent may access everything, and replace the whole scope;
	 * with $onlyIfUnset, only if the user has not chosen yet. Entries the scope has already
	 * are kept as they are, even if their file or folder is gone.
	 *
	 * @param list<array{app: string, itemId: ?string}>|null $entries null keeps the entries
	 * @throws NotFoundException
	 * @throws BadRequestException
	 * @throws InternalException
	 */
	public function setScope(string $userId, int $agentId, ?array $entries, bool $isUnrestricted = false, bool $onlyIfUnset = false): void {
		$this->getUserAgent($userId, $agentId);
		if ($entries !== null) {
			$currentItemIds = [];
			foreach ($entries as &$entry) {
				$app = $entry['app'];
				$currentItemIds[$app] ??= $this->getScopeItemIds($agentId, $app);
				if (!in_array($entry['itemId'], $currentItemIds[$app], true)) {
					$entry['itemId'] = $this->normalizeStoredItemId($userId, $app, $entry['itemId']);
				}
			}
			unset($entry);
		}

		try {
			$this->atomic(function () use ($agentId, $entries, $isUnrestricted, $onlyIfUnset): void {
				// storing this first locks the agent row, so a concurrent replacement waits for this one
				if ($onlyIfUnset) {
					if (!$this->personalAgentMapper->setUnrestrictedIfUnset($agentId, $isUnrestricted)) {
						return;
					}
				} else {
					$this->personalAgentMapper->setUnrestricted($agentId, $isUnrestricted);
				}
				if ($entries === null) {
					return;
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
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Add an item the Context Agent just created for the user to the scope of their agent,
	 * so the agent can go on using it. An agent that is not limited can already.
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
		if (!$agent->isLimited()) {
			return;
		}
		try {
			$this->atomic(function () use ($userId, $agent, $app, $itemId): void {
				// the user may be taking the app out of the scope at the same time
				$this->personalAgentMapper->lock($agent->getId());
				if (!$this->isInScope($userId, $agent->getId(), $app, self::NEW_ITEM)) {
					throw new BadRequestException($this->l10n->t('The agent may not create items in this app'));
				}
				$this->addToScope($userId, $agent->getId(), $app, $itemId);
			}, $this->db);
		} catch (NotFoundException|Exception $e) {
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
		if ($itemId === self::NEW_ITEM && in_array($app, self::CREATED_ITEM_APPS, true)) {
			return;
		}
		if ($app === self::APP_FILES && $itemId !== null && preg_match(self::PATH_PATTERN, $itemId) === 1) {
			return;
		}
		if ($itemId !== null && preg_match(self::ITEM_ID_PATTERN, $itemId) !== 1) {
			throw new BadRequestException($this->l10n->t('Invalid item id'));
		}
	}

	/**
	 * Only files and folders the user can access are stored, by id so renames and moves keep them.
	 * A path ("path:{path}") stands for the file or folder it leads to.
	 *
	 * @throws BadRequestException
	 */
	private function normalizeStoredItemId(string $userId, string $app, ?string $itemId): ?string {
		$this->validate($app, $itemId);
		if ($app !== self::APP_FILES || $itemId === null) {
			return $itemId;
		}
		$node = $this->getGrantedNode($userId, $itemId);
		return ($node instanceof Folder ? 'folder:' : 'file:') . $node->getId();
	}

	/**
	 * The file or folder that adding a files item to the scope adds
	 *
	 * @throws BadRequestException
	 */
	private function getGrantedNode(string $userId, string $itemId): Node {
		[$type, $value] = explode(':', $itemId, 2);
		$node = match ($type) {
			'folder', 'file' => $this->getNodeById($userId, $value),
			// the closest folder that exists could be a lot more than what was asked for
			'path' => $this->getNodeByPath($userId, $value, mustExist: true),
			default => null,
		};
		if ($node === null || ($type === 'folder' && !$node instanceof Folder)) {
			throw new BadRequestException($this->l10n->t('File or folder not found'));
		}
		return $node;
	}

	/**
	 * What granting a request of the agent for an app or an item adds to the scope, for the user to confirm
	 *
	 * @return array{app: string, appName: string, itemId: ?string, file: ?string, folder: ?string}
	 * @throws BadRequestException
	 */
	public function describeRequest(string $userId, string $app, ?string $itemId): array {
		$this->validate($app, $itemId);
		$names = array_column($this->getAvailableApps($userId), 'name', 'id');
		$path = null;
		$isFolder = false;
		if ($app === self::APP_FILES && $itemId !== null) {
			$granted = $this->getGrantedNode($userId, $itemId);
			$path = $this->rootFolder->getUserFolder($userId)->getRelativePath($granted->getPath());
			$isFolder = $granted instanceof Folder;
		}
		return [
			'app' => $app,
			'appName' => $names[$app] ?? $app,
			'itemId' => $itemId,
			'file' => $isFolder ? null : $path,
			'folder' => $isFolder ? $path : null,
		];
	}

	/**
	 * Store in each request for access which item it stands for now, so that the user is shown and
	 * grants the same file or folder even if something else is at the requested path later.
	 * A request for something that does not exist gets none and grants nothing.
	 *
	 * @param string $pendingActions the JSON list of actions, as the agent sent it
	 */
	public function resolveRequestedAccess(string $userId, string $pendingActions): string {
		$actions = json_decode($pendingActions);
		if (!is_array($actions)) {
			return $pendingActions;
		}
		$hasRequests = false;
		foreach ($actions as $action) {
			if (!is_object($action) || ($action->name ?? null) !== self::REQUEST_ACCESS_ACTION) {
				continue;
			}
			$hasRequests = true;
			unset($action->{self::RESOLVED_ITEM_KEY});
			$args = $action->args ?? null;
			$app = is_object($args) ? ($args->app ?? null) : null;
			$item = is_object($args) ? ($args->item ?? null) : null;
			if (!is_string($app) || ($item !== null && !is_string($item))) {
				continue;
			}
			try {
				$action->{self::RESOLVED_ITEM_KEY} = $this->normalizeStoredItemId($userId, $app, $item);
			} catch (BadRequestException $e) {
				$this->logger->debug('The agent asked for access to something that cannot be granted', ['exception' => $e]);
			}
		}
		return $hasRequests ? json_encode($actions, JSON_THROW_ON_ERROR) : $pendingActions;
	}

	/**
	 * Add what the agent asked for in the pending actions the user confirmed
	 *
	 * @param list<mixed> $pendingActions the actions of the session, see {@see self::resolveRequestedAccess()}
	 * @throws InternalException
	 */
	public function grantRequestedAccess(string $userId, array $pendingActions): void {
		$requests = [];
		foreach ($pendingActions as $action) {
			if (is_array($action) && ($action['name'] ?? null) === self::REQUEST_ACCESS_ACTION
				&& is_array($action['args'] ?? null) && is_string($action['args']['app'] ?? null)
				&& array_key_exists(self::RESOLVED_ITEM_KEY, $action)) {
				$requests[] = [$action['args']['app'], $action[self::RESOLVED_ITEM_KEY]];
			}
		}
		if ($requests === []) {
			return;
		}
		$agent = $this->getOrCreateAgent($userId);
		// an agent that is not limited has the access already, adding would limit it to this item
		if (!$agent->isLimited()) {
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
	 * @param list<?string> $scopeItemIds
	 * @param list<int> $attachedFileIds
	 * @throws BadRequestException
	 */
	private function isFileInScope(string $userId, string $itemId, array $scopeItemIds, array $attachedFileIds): bool {
		[$type, $value] = explode(':', $itemId, 2);
		$node = match ($type) {
			'folder', 'file' => $this->getNodeById($userId, $value),
			'path' => $this->getNodeByPath($userId, $value),
			default => throw new BadRequestException($this->l10n->t('Invalid item id')),
		};
		if ($node === null) {
			return false;
		}
		// the user handed these files to the agent themselves
		if (in_array($node->getId(), $attachedFileIds, true)) {
			return true;
		}

		if (!$node instanceof Folder && in_array('file:' . $node->getId(), $scopeItemIds, true)) {
			return true;
		}

		$userFolder = $this->rootFolder->getUserFolder($userId);
		$current = $node;
		while (true) {
			if (in_array('folder:' . $current->getId(), $scopeItemIds, true)) {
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
	 * The path of a file or folder entry, and whether it is gone; one that could not
	 * be looked up has no path but is not reported as gone
	 *
	 * @return array{0: ?string, 1: bool}
	 */
	private function describeFileEntry(?Folder $userFolder, AgentScope $entry): array {
		$itemId = $entry->getItemId();
		if ($userFolder === null || $entry->getApp() !== self::APP_FILES || $itemId === null) {
			return [null, false];
		}
		try {
			$node = $userFolder->getFirstNodeById((int)explode(':', $itemId, 2)[1]);
			if ($node === null) {
				return [null, true];
			}
			return [$userFolder->getRelativePath($node->getPath()), false];
		} catch (\Throwable $e) {
			$this->logger->debug('Could not get the path of ' . $itemId, ['exception' => $e]);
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

	/**
	 * The file or folder at a path; for one that does not exist yet the closest folder above it,
	 * or null with $mustExist or if there is a file in its way
	 */
	private function getNodeByPath(string $userId, string $path, bool $mustExist = false): ?Node {
		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not get the files of user ' . $userId, ['exception' => $e]);
			return null;
		}
		$path = '/' . trim($path, '/');
		$requestedPath = $path;
		if (in_array('..', explode('/', $path), true)) {
			return null;
		}
		while ($path !== '/') {
			try {
				$node = $userFolder->get($path);
				return $path === $requestedPath || $node instanceof Folder ? $node : null;
			} catch (FilesNotFoundException) {
				if ($mustExist) {
					return null;
				}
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
