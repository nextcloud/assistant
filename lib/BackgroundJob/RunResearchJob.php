<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\BackgroundJob;

use OCA\Assistant\Service\ResearchRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

class RunResearchJob extends QueuedJob {
	public function __construct(
		ITimeFactory $timeFactory,
		private ResearchRunner $researchRunner,
	) {
		parent::__construct($timeFactory);
	}

	/**
	 * @param array{jobId: int} $argument
	 */
	public function run($argument): void {
		$this->researchRunner->run($argument['jobId']);
	}
}
