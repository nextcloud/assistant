<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * What the installed version of the Context Agent supports
 */
class ContextAgentInfoService {

	private const APP_ID = 'context_agent';
	// the first versions with each feature
	private const MCP_MIN_VERSION = '2.1.0';
	private const SCOPE_MIN_VERSION = '2.14.0';

	public function __construct(
		private IAppManager $appManager,
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether it exposes its tools through an MCP server
	 */
	public function hasMcpServer(): bool {
		return $this->isVersionAtLeast(self::MCP_MIN_VERSION);
	}

	/**
	 * Whether it keeps to the scope of the agent; older versions access everything
	 */
	public function enforcesScope(): bool {
		return $this->isVersionAtLeast(self::SCOPE_MIN_VERSION);
	}

	private function isVersionAtLeast(string $minVersion): bool {
		if (!$this->appManager->isEnabledForUser('app_api')
			|| !class_exists('OCA\\AppAPI\\PublicFunctions')) {
			return false;
		}
		try {
			$exApp = $this->container->get(\OCA\AppAPI\PublicFunctions::class)->getExApp(self::APP_ID);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not get the Context Agent ExApp info', ['exception' => $e]);
			return false;
		}
		return $exApp !== null
			&& $exApp['enabled']
			&& version_compare((string)$exApp['version'], $minVersion, '>=');
	}
}
