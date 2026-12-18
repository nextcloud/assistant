<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use RuntimeException;
use Throwable;

/**
 * A SKILL.md whose header cannot be read, with what is wrong in a form the user can be told about.
 */
class UnreadableSkillException extends RuntimeException {

	/** The file does not start with a header between two "---" lines */
	public const PROBLEM_NO_HEADER = 'no_header';
	/** The header is not valid YAML or not a list of fields */
	public const PROBLEM_INVALID_HEADER = 'invalid_header';
	/** The header lacks a required field, or the field is empty */
	public const PROBLEM_MISSING_FIELD = 'missing_field';

	/**
	 * @param self::PROBLEM_* $problem
	 * @param ?int $skillLine the line of the file the problem was found on, if known
	 * @param ?string $field the missing field, for PROBLEM_MISSING_FIELD
	 */
	public function __construct(
		string $message,
		public readonly string $problem,
		public readonly ?int $skillLine = null,
		public readonly ?string $field = null,
		?Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}
}
