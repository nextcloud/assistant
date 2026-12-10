<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\ResponseDefinitions;

/**
 * The user has reached the AI request limit of the current period
 *
 * @psalm-import-type AssistantQuotaExceeded from ResponseDefinitions
 */
class QuotaExceededException extends \Exception {

	public const ERROR_CODE = 'quota_exceeded';

	public function __construct(
		string $message,
		private int $resetsAt,
	) {
		parent::__construct($message);
	}

	/**
	 * When the next period starts, as a Unix timestamp
	 */
	public function getResetsAt(): int {
		return $this->resetsAt;
	}

	/**
	 * The body of the error response
	 *
	 * @return AssistantQuotaExceeded
	 */
	public function getResponseData(): array {
		return [
			'error' => $this->getMessage(),
			'code' => self::ERROR_CODE,
			'resetsAt' => $this->resetsAt,
		];
	}
}
