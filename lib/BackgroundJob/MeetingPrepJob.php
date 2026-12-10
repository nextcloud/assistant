<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\BackgroundJob;

use OCA\Assistant\Service\MeetingPrepService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use OCP\IUserManager;

/**
 * Prepares one user for their upcoming meetings, scheduled when they opt in
 */
class MeetingPrepJob extends TimedJob {
	public function __construct(
		ITimeFactory $timeFactory,
		private MeetingPrepService $meetingPrepService,
		private IUserManager $userManager,
		private IJobList $jobList,
	) {
		parent::__construct($timeFactory);
		$this->setTimeSensitivity(self::TIME_SENSITIVE);
		$this->setInterval(60 * 5); // 5min
	}

	public function run($argument) {
		$user = $this->userManager->get($argument['userId']);
		if ($user === null || !$this->meetingPrepService->isEnabled($user->getUID())) {
			$this->jobList->remove(self::class, $argument);
			return;
		}
		$this->meetingPrepService->prepareUpcomingMeetings($user);
	}
}
