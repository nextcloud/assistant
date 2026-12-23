<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\ResponseDefinitions;
use OCA\Assistant\Service\AgentScopeService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\NotFoundException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ExAppRequired;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\RequestHeader;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;

/**
 * @psalm-import-type AssistantAgentScopeListEntry from ResponseDefinitions
 * @psalm-import-type AssistantPersonalAgent from ResponseDefinitions
 */
class AgentScopeApiController extends OCSController {

	private const CONTEXT_AGENT_APP_ID = 'context_agent';
	private const MAX_CHECKED_ITEMS = 500;

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private AgentScopeService $agentScopeService,
		private ISession $session,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the agent of the current user
	 *
	 * The agent is created on the first request.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{agent: AssistantPersonalAgent}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Agent returned; isUnrestricted is true when it may access everything, false when only its scope, and null while the user has not chosen, which allows everything too
	 * 401: User is not authenticated
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agent_scope'])]
	public function getAgent(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$agent = $this->agentScopeService->getOrCreateAgent($this->userId);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not get the agent')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return new DataResponse(['agent' => [
			'id' => $agent->getId(),
			'isUnrestricted' => $agent->getIsUnrestricted(),
		]]);
	}

	/**
	 * Get the scope of an agent of the current user
	 *
	 * @param int $agentId ID of the agent
	 * @return DataResponse<Http::STATUS_OK, array{isUnrestricted: ?bool, entries: list<AssistantAgentScopeListEntry>}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Scope returned; an entry without an item ID covers the whole app; files and folders come with their path as name, and missing is true for those that are gone; the scope only limits the agent while isUnrestricted is false
	 * 401: User is not authenticated
	 * 404: Agent not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agent_scope'])]
	public function getScope(int $agentId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new DataResponse($this->agentScopeService->getScope($this->userId, $agentId));
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not get the scope')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Choose what an agent of the current user may access: everything or only its scope, and replace the scope
	 *
	 * Only the user can change the scope, external apps acting for the user cannot.
	 *
	 * @param int $agentId ID of the agent
	 * @param list<array{app: string, itemId?: ?string}>|null $entries The new scope; an entry without an item ID covers the whole app. Without it, the scope is kept
	 * @param bool $isUnrestricted Whether the agent may access everything instead of only its scope
	 * @param bool $onlyIfUnset Only change anything if the user has not chosen yet
	 * @return DataResponse<Http::STATUS_OK, array{isUnrestricted: ?bool, entries: list<AssistantAgentScopeListEntry>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Changed, or kept because the user had chosen already
	 * 400: Invalid entry
	 * 401: User is not authenticated
	 * 403: Requested by an external app
	 * 404: Agent not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agent_scope'])]
	public function setScope(int $agentId, ?array $entries = null, bool $isUnrestricted = false, bool $onlyIfUnset = false): DataResponse {
		$error = $this->checkUserRequest();
		if ($error !== null) {
			return $error;
		}
		/** @var string $userId */
		$userId = $this->userId;
		$validEntries = $entries === null ? null : self::normalizeEntries($entries);
		if ($entries !== null && $validEntries === null) {
			return new DataResponse(['error' => $this->l10n->t('Invalid scope entry')], Http::STATUS_BAD_REQUEST);
		}
		try {
			$this->agentScopeService->setScope($userId, $agentId, $validEntries, $isUnrestricted, $onlyIfUnset);
			return new DataResponse($this->agentScopeService->getScope($userId, $agentId));
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not change the scope')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Check whether an app or an item is in the scope of an agent of the current user
	 *
	 * Only external apps acting for the user can call this. It is meant for the Context Agent.
	 *
	 * @param int $agentId ID of the agent
	 * @param string $app ID of the app, e.g. "deck"
	 * @param string|null $itemId ID of a container item, e.g. "board:12"; files also accept "file:{fileId}" and "path:{path}", and "new" asks whether the agent may create an item in the app. Without it, whether the whole app is in scope
	 * @param string|null $attachedFileIds Comma-separated IDs of the files attached to the message the agent answers; they are in scope for that answer
	 * @return DataResponse<Http::STATUS_OK, array{inScope: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Checked
	 * 400: Invalid app or item ID
	 * 401: User is not authenticated
	 * 404: Agent not found
	 */
	#[ExAppRequired]
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_EX_APP, tags: ['agent_scope'])]
	public function isInScope(int $agentId, string $app, ?string $itemId = null, ?string $attachedFileIds = null): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		$attached = array_values(array_map('intval', array_filter(
			explode(',', $attachedFileIds ?? ''),
			static fn (string $id): bool => preg_match('/^\d+$/', $id) === 1,
		)));
		try {
			return new DataResponse(['inScope' => $this->agentScopeService->isInScope($this->userId, $agentId, $app, $itemId, $attached)]);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not check the scope')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Check several apps or items against the scope of an agent of the current user
	 *
	 * Only external apps acting for the user can call this. It is meant for the Context Agent.
	 *
	 * @param int $agentId ID of the agent
	 * @param list<array{app: string, itemId?: ?string}> $items What to check, at most 500 items; each like the app and item ID of a single check
	 * @param list<int> $attachedFileIds IDs of the files attached to the message the agent answers; they are in scope for that answer
	 * @return DataResponse<Http::STATUS_OK, array{inScope: list<bool>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Checked, with one answer per item in the same order
	 * 400: Invalid app or item ID, or too many items
	 * 401: User is not authenticated
	 * 404: Agent not found
	 */
	#[ExAppRequired]
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_EX_APP, tags: ['agent_scope'])]
	public function areInScope(int $agentId, array $items, array $attachedFileIds = []): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		$validItems = self::normalizeEntries($items);
		if ($validItems === null || count($validItems) > self::MAX_CHECKED_ITEMS) {
			return new DataResponse(['error' => $this->l10n->t('Invalid items')], Http::STATUS_BAD_REQUEST);
		}
		$attached = array_values(array_filter($attachedFileIds, 'is_int'));
		try {
			return new DataResponse(['inScope' => $this->agentScopeService->areInScope($this->userId, $agentId, $validItems, $attached)]);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not check the scope')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Add an item the Context Agent just created to the scope of the current user's agent
	 *
	 * Only the Context Agent can call this, right after it created the item, so the agent can go on using it.
	 * Other external apps are refused.
	 *
	 * @param string $app ID of the app, e.g. "deck"
	 * @param string $itemId ID of the new container item, e.g. "board:12"
	 * @return DataResponse<Http::STATUS_OK, array{added: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Added, or nothing to add because the agent may access everything
	 * 400: Invalid app or item ID
	 * 401: User is not authenticated
	 * 403: Requested by another external app
	 */
	#[ExAppRequired]
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_EX_APP, tags: ['agent_scope'])]
	#[RequestHeader(name: 'ex-app-id', description: 'ID of the external app, set and authenticated by AppAPI')]
	public function addCreatedItem(string $app, string $itemId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		// AppAPI has authenticated the external app this header names
		if ($this->request->getHeader('ex-app-id') !== self::CONTEXT_AGENT_APP_ID) {
			return new DataResponse(['error' => $this->l10n->t('Only the Context Agent can add the items it created')], Http::STATUS_FORBIDDEN);
		}
		try {
			$this->agentScopeService->addCreatedItem($this->userId, $app, $itemId);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not change the scope')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return new DataResponse(['added' => true]);
	}

	/**
	 * Add an app or an item to the scope of an agent of the current user
	 *
	 * Only the user can change the scope, external apps acting for the user cannot.
	 * Adding a whole app replaces its item entries. If the user had not chosen yet, this limits the agent to this entry alone.
	 *
	 * @param int $agentId ID of the agent
	 * @param string $app ID of the app, e.g. "deck"
	 * @param string|null $itemId ID of a container item, e.g. "board:12" or "folder:345". Without it, the whole app
	 * @return DataResponse<Http::STATUS_OK, array{isUnrestricted: ?bool, entries: list<AssistantAgentScopeListEntry>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Added
	 * 400: Invalid app or item ID
	 * 401: User is not authenticated
	 * 403: Requested by an external app
	 * 404: Agent not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agent_scope'])]
	public function addToScope(int $agentId, string $app, ?string $itemId = null): DataResponse {
		$error = $this->checkUserRequest();
		if ($error !== null) {
			return $error;
		}
		/** @var string $userId */
		$userId = $this->userId;
		try {
			$this->agentScopeService->addToScope($userId, $agentId, $app, $itemId);
			return new DataResponse($this->agentScopeService->getScope($userId, $agentId));
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not change the scope')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Remove an app with all its items, or one item, from the scope of an agent of the current user
	 *
	 * Only the user can change the scope, external apps acting for the user cannot.
	 *
	 * @param int $agentId ID of the agent
	 * @param string $app ID of the app, e.g. "deck"
	 * @param string|null $itemId ID of a container item, e.g. "board:12". Without it, the whole app with all its items
	 * @return DataResponse<Http::STATUS_OK, array{isUnrestricted: ?bool, entries: list<AssistantAgentScopeListEntry>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Removed
	 * 400: Invalid app or item ID, or the user has not chosen yet
	 * 401: User is not authenticated
	 * 403: Requested by an external app
	 * 404: Agent not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['agent_scope'])]
	public function removeFromScope(int $agentId, string $app, ?string $itemId = null): DataResponse {
		$error = $this->checkUserRequest();
		if ($error !== null) {
			return $error;
		}
		/** @var string $userId */
		$userId = $this->userId;
		try {
			$this->agentScopeService->removeFromScope($userId, $agentId, $app, $itemId);
			return new DataResponse($this->agentScopeService->getScope($userId, $agentId));
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (InternalException) {
			return new DataResponse(['error' => $this->l10n->t('Could not change the scope')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * The request body is not checked against the documented shape
	 *
	 * @param array<mixed> $entries
	 * @return list<array{app: string, itemId: ?string}>|null null if an entry is malformed
	 */
	private static function normalizeEntries(array $entries): ?array {
		$validEntries = [];
		foreach ($entries as $entry) {
			if (!is_array($entry) || !isset($entry['app']) || !is_string($entry['app'])
				|| (isset($entry['itemId']) && !is_string($entry['itemId']))) {
				return null;
			}
			$validEntries[] = ['app' => $entry['app'], 'itemId' => $entry['itemId'] ?? null];
		}
		return $validEntries;
	}

	/**
	 * Only the user changes the scope: an external app acts for the user,
	 * so a change it requests could be the agent granting itself access.
	 *
	 * @return DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN, array{error: string}, array{}>|null
	 */
	private function checkUserRequest(): ?DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		if ($this->session->get('app_api') === true) {
			return new DataResponse(['error' => $this->l10n->t('Only the user can change the scope of the agent')], Http::STATUS_FORBIDDEN);
		}
		return null;
	}
}
