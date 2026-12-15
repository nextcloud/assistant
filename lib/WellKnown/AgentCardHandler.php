<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\WellKnown;

use OCA\Assistant\Service\A2a\AgentCardService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Http\WellKnown\GenericResponse;
use OCP\Http\WellKnown\IHandler;
use OCP\Http\WellKnown\IRequestContext;
use OCP\Http\WellKnown\IResponse;

/**
 * Serves the public Agent2Agent agent card at /.well-known/agent-card.json
 */
class AgentCardHandler implements IHandler {

	public const SERVICE = 'agent-card.json';

	public function __construct(
		private AgentCardService $agentCardService,
	) {
	}

	public function handle(string $service, IRequestContext $context, ?IResponse $previousResponse): ?IResponse {
		if ($service !== self::SERVICE || !$this->agentCardService->isEnabled()) {
			return $previousResponse;
		}
		$response = new JSONResponse($this->agentCardService->getAgentCard());
		$response->addHeader('Access-Control-Allow-Origin', '*');
		return new GenericResponse($response);
	}
}
