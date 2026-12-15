<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\BackgroundJob;

use OCA\Assistant\Service\TeamAgentsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUserManager;
use OCP\User\Events\UserLiveStatusEvent;
use OCP\UserStatus\IUserStatus;
use Psr\Log\LoggerInterface;

/**
 * Emulates the heartbeat of the team agent users so that their presence
 * stays online: they never log in, so no client would refresh their
 * user status timestamp and user_status would set them offline.
 */
class TeamAgentPresenceJob extends TimedJob {

	public function __construct(
		ITimeFactory $time,
		private TeamAgentsService $teamAgentsService,
		private IUserManager $userManager,
		private IEventDispatcher $eventDispatcher,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);

		// shorter than the 15 minutes after which user_status
		// invalidates an "online" presence
		$this->setInterval(5 * 60);
		// the job must stay time-sensitive: it is deferred to the
		// maintenance window otherwise, so that the team agents would
		// show as offline most of the day on instances with a
		// configured maintenance_window_start
	}

	#[\Override]
	protected function run(mixed $argument): void {
		try {
			$teamAgents = $this->teamAgentsService->getAllTeamAgents();
		} catch (\Throwable $e) {
			$this->logger->warning('Could not load the team agents to keep their presence online', ['exception' => $e]);
			return;
		}
		foreach ($teamAgents as $teamAgent) {
			$user = $this->userManager->get($teamAgent->getUserId());
			if ($user === null) {
				continue;
			}
			try {
				$this->eventDispatcher->dispatchTyped(new UserLiveStatusEvent(
					$user,
					IUserStatus::ONLINE,
					$this->time->getTime(),
				));
			} catch (\Throwable $e) {
				// keep going, the remaining team agents still need their heartbeat
				$this->logger->warning('Could not refresh the presence of the team agent user "' . $teamAgent->getUserId() . '"', ['exception' => $e]);
			}
		}
	}
}
