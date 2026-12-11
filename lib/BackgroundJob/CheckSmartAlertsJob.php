<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\BackgroundJob;

use OCA\Assistant\Service\SmartAlertsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Checks one created or changed file against the smart alerts of its owner
 */
class CheckSmartAlertsJob extends QueuedJob {
	public function __construct(
		ITimeFactory $timeFactory,
		private SmartAlertsService $smartAlertsService,
	) {
		parent::__construct($timeFactory);
	}

	/**
	 * @param array{userId: string, fileId: int} $argument
	 */
	public function run($argument): void {
		$this->smartAlertsService->checkFile($argument['userId'], $argument['fileId']);
	}
}
