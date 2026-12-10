<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\Db\ResearchJob;

/**
 * The research ends early. Without an error code it was stopped by the user or deleted with its chat session and ends quietly.
 */
class ResearchEndedException extends \Exception {
	/**
	 * @param ResearchJob::ERROR_*|null $errorCode
	 */
	public function __construct(
		public readonly ?string $errorCode = null,
	) {
		parent::__construct($errorCode ?? 'deleted');
	}
}
