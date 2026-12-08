<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\AgentsService;
use OCP\DB\Exception;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<GroupDeletedEvent>
 */
class GroupDeletedListener implements IEventListener {

	public function __construct(
		private AgentsService $agentsService,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof GroupDeletedEvent)) {
			return;
		}

		try {
			$this->agentsService->deleteAgentAclEntries(AgentsService::ACL_TYPE_GROUP, $event->getGroup()->getGid());
		} catch (Exception $e) {
			$this->logger->error('Error while deleting the agent ACL entries of group ' . $event->getGroup()->getGid(), ['exception' => $e]);
		}
	}
}
