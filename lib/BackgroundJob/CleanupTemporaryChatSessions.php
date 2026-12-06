<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\BackgroundJob;

use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\InternalException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Temporary chat sessions are deleted when the user leaves them. This job deletes the ones
 * the user left without the frontend noticing, e.g. by closing the browser, a day after they were created.
 * It removes itself when the user has no temporary sessions anymore.
 */
class CleanupTemporaryChatSessions extends TimedJob {
	public const MAX_AGE = 24 * 60 * 60;

	public function __construct(
		ITimeFactory $timeFactory,
		private ChatService $chatService,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($timeFactory);
		$this->setInterval(60 * 60);
	}

	public function run($argument) {
		$userId = $argument['userId'];
		try {
			$left = $this->chatService->deleteTemporarySessions($userId, $this->time->getTime() - self::MAX_AGE);
		} catch (InternalException $e) {
			$this->logger->warning('Failed to delete the temporary chat sessions of user ' . $userId, ['exception' => $e]);
			return;
		}
		if ($left === 0) {
			$this->jobList->remove(self::class, $argument);
		}
	}
}
