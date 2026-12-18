<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\TeamAgentsService;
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
		private TeamAgentsService $teamAgentsService,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof GroupDeletedEvent)) {
			return;
		}

		try {
			$this->teamAgentsService->deleteTeamAgentAclEntries(TeamAgentsService::ACL_TYPE_GROUP, $event->getGroup()->getGid());
		} catch (Exception $e) {
			$this->logger->error('Error while deleting the team agent ACL entries of group ' . $event->getGroup()->getGid(), ['exception' => $e]);
		}
	}
}
