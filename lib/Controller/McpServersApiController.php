<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\ResponseDefinitions;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\McpServersService;
use OCA\Assistant\Service\NotFoundException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ExAppRequired;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * @psalm-import-type AssistantMcpServer from ResponseDefinitions
 * @psalm-import-type AssistantMcpConnection from ResponseDefinitions
 * @psalm-import-type AssistantMcpPreset from ResponseDefinitions
 */
class McpServersApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private IL10N $l10n,
		private McpServersService $mcpServersService,
		private IEventDispatcher $eventDispatcher,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the MCP servers of the current user
	 *
	 * Header values are not returned, only the header names.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{enabled: bool, onlyPresets: bool, presets: list<AssistantMcpPreset>, servers: list<AssistantMcpServer>}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: Servers listed, with the presets the administrator offers; enabled is false if the administrator does not allow users to add MCP servers, onlyPresets is true if users can only add presets
	 * 401: User is not authenticated
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['mcp_servers'])]
	public function listServers(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		return new DataResponse([
			'enabled' => $this->mcpServersService->isEnabled(),
			'onlyPresets' => $this->mcpServersService->onlyPresets(),
			'presets' => $this->mcpServersService->listPresets(),
			'servers' => $this->mcpServersService->listServers($this->userId),
		]);
	}

	/**
	 * Add an MCP server for the current user
	 *
	 * @param string $name Name of the server, shown to the user and used in the names of its tools
	 * @param string $url HTTPS URL of the server's streamable HTTP endpoint
	 * @param array<string, string> $headers HTTP headers to send to the server, for example for authorization
	 * @param bool $enabled Whether the agent may use the server
	 * @return DataResponse<Http::STATUS_CREATED, array{server: AssistantMcpServer}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN, array{error: string}, array{}>
	 *
	 * 201: Server added
	 * 400: Invalid server
	 * 401: User is not authenticated
	 * 403: The administrator does not allow users to add MCP servers, or only presets
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['mcp_servers'])]
	public function createServer(string $name, string $url, array $headers = [], bool $enabled = true): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->mcpServersService->isEnabled()) {
			return new DataResponse(['error' => $this->l10n->t('Adding MCP servers is not allowed')], Http::STATUS_FORBIDDEN);
		}
		if ($this->mcpServersService->onlyPresets()) {
			return new DataResponse(['error' => $this->l10n->t('Your administrator only allows the MCP servers they offer')], Http::STATUS_FORBIDDEN);
		}
		try {
			$server = $this->mcpServersService->createServer($this->userId, $name, $url, $headers, $enabled);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['server' => $server], Http::STATUS_CREATED);
	}

	/**
	 * Add an MCP server the administrator offers as a preset for the current user
	 *
	 * The name and URL come from the preset.
	 *
	 * @param string $presetId ID of the preset
	 * @param string|null $key The user's key, for a preset that names the header it goes into
	 * @param array<string, string> $headers HTTP headers to send to the server, for a preset that names no header
	 * @param bool $enabled Whether the agent may use the server
	 * @return DataResponse<Http::STATUS_CREATED, array{server: AssistantMcpServer}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN, array{error: string}, array{}>
	 *
	 * 201: Server added
	 * 400: Invalid server or unknown preset
	 * 401: User is not authenticated
	 * 403: The administrator does not allow users to add MCP servers
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['mcp_servers'])]
	public function createServerFromPreset(string $presetId, ?string $key = null, array $headers = [], bool $enabled = true): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->mcpServersService->isEnabled()) {
			return new DataResponse(['error' => $this->l10n->t('Adding MCP servers is not allowed')], Http::STATUS_FORBIDDEN);
		}
		try {
			$server = $this->mcpServersService->createServerFromPreset($this->userId, $presetId, $key, $headers, $enabled);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['server' => $server], Http::STATUS_CREATED);
	}

	/**
	 * Change an MCP server of the current user
	 *
	 * Fields that are not passed are left unchanged.
	 *
	 * @param string $serverId ID of the server
	 * @param string|null $name New name of the server
	 * @param string|null $url New URL of the server
	 * @param array<string, ?string>|null $headers All the headers the server should have afterwards; a null value keeps the stored value of that header
	 * @param bool|null $enabled Whether the agent may use the server
	 * @param string|null $key New key, for a server added from a preset that names the header it goes into
	 * @return DataResponse<Http::STATUS_OK, array{server: AssistantMcpServer}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Server changed
	 * 400: Invalid server, or the server is blocked and can only be removed
	 * 401: User is not authenticated
	 * 403: The administrator does not allow users to use MCP servers
	 * 404: Server not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['mcp_servers'])]
	public function updateServer(string $serverId, ?string $name = null, ?string $url = null, ?array $headers = null, ?bool $enabled = null, ?string $key = null): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->mcpServersService->isEnabled()) {
			return new DataResponse(['error' => $this->l10n->t('Your administrator no longer allows MCP servers, you can only remove them')], Http::STATUS_FORBIDDEN);
		}
		try {
			$server = $this->mcpServersService->updateServer($this->userId, $serverId, $name, $url, $headers, $enabled, $key);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['server' => $server]);
	}

	/**
	 * Remove an MCP server of the current user
	 *
	 * This is possible even if the administrator no longer allows users to add MCP servers.
	 *
	 * @param string $serverId ID of the server
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Server removed
	 * 401: User is not authenticated
	 * 404: Server not found
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['mcp_servers'])]
	public function deleteServer(string $serverId): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->mcpServersService->deleteServer($this->userId, $serverId);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse([]);
	}

	/**
	 * Offer an MCP server to all users as a preset
	 *
	 * Presets can't be changed, only removed, so a user's key is never sent to a URL the user did not add it for.
	 *
	 * @param string $name Name of the server, shown to users and used in the names of its tools
	 * @param string $url HTTPS URL of the server's streamable HTTP endpoint
	 * @param string|null $header Header that the user's key goes into, e.g. Authorization; without one, users enter the headers themselves
	 * @param string $prefix Text in front of the user's key in the header, e.g. "Bearer "
	 * @return DataResponse<Http::STATUS_CREATED, array{preset: AssistantMcpPreset}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
	 *
	 * 201: Preset added
	 * 400: Invalid preset
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION, tags: ['mcp_servers'])]
	public function createPreset(string $name, string $url, ?string $header = null, string $prefix = ''): DataResponse {
		try {
			$preset = $this->mcpServersService->createPreset($name, $url, $header, $prefix);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		$this->audit(
			'The MCP server preset "%s" (%s) was added by "%s"',
			['name' => $preset['name'], 'url' => $preset['url'], 'user' => $this->userId],
			'assistant.mcp_preset.created',
		);
		return new DataResponse(['preset' => $preset], Http::STATUS_CREATED);
	}

	/**
	 * Remove a preset
	 *
	 * Users keep their entries for it, but can only remove them.
	 *
	 * @param string $presetId ID of the preset
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
	 *
	 * 200: Preset removed
	 * 404: Preset not found
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION, tags: ['mcp_servers'])]
	public function deletePreset(string $presetId): DataResponse {
		try {
			$preset = $this->mcpServersService->deletePreset($presetId);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		$this->audit(
			'The MCP server preset "%s" (%s) was removed by "%s"',
			['name' => $preset['name'], 'url' => $preset['url'], 'user' => $this->userId],
			'assistant.mcp_preset.deleted',
		);
		return new DataResponse([]);
	}

	/**
	 * Get the enabled MCP servers of the current user, with their header values
	 *
	 * Only external apps acting for the user can call this. It is meant for the Context Agent, but any external app
	 * installed by the administrator can call it, as external apps are not told apart here.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{enabled: bool, servers: list<AssistantMcpConnection>}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED, array{error: string}, array{}>
	 *
	 * 200: Servers returned; enabled is false, and the list empty, if the administrator does not allow users to add MCP servers
	 * 401: User is not authenticated
	 */
	#[ExAppRequired]
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_EX_APP, tags: ['mcp_servers'])]
	public function getConnections(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->mcpServersService->isEnabled()) {
			return new DataResponse(['enabled' => false, 'servers' => []]);
		}
		return new DataResponse([
			'enabled' => true,
			'servers' => $this->mcpServersService->getConnections($this->userId),
		]);
	}

	/**
	 * Log a critical action to the admin audit log, like ConfigController::audit()
	 */
	private function audit(string $message, array $params, string $operation): void {
		/** @psalm-suppress TooManyArguments */
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			$message,
			$params,
			false,
			$operation,
		));
	}
}
