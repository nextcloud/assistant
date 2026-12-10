<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

/**
 * Stable error codes sent to the frontend in the `error_code` field of error responses,
 * next to the human readable `error` text. The frontend turns them into plain-language
 * messages (src/errors.js), so the values must not change.
 *
 * The provider error messages are free text: the classification only looks for
 * well known patterns (HTTP status codes, wording used by common AI APIs) and falls
 * back to UNKNOWN when nothing matches.
 */
final class ErrorCode {
	/** No AI provider is installed or enabled for the requested feature */
	public const NO_PROVIDER = 'no_provider';
	/** The AI service could not be reached or answered with a server error */
	public const SERVICE_UNAVAILABLE = 'service_unavailable';
	/** The AI service rejected the credentials of the server (invalid API key...) */
	public const SERVICE_AUTH = 'service_auth';
	/** The AI service did not answer in time */
	public const TIMEOUT = 'timeout';
	/** The request is too long for the AI model (context length, too many tokens...) */
	public const INPUT_TOO_LONG = 'input_too_long';
	/** A rate limit or a quota of the AI service or of the server was reached */
	public const RATE_LIMITED = 'rate_limited';
	/** The AI service refused to process the content (content policy, safety filter) */
	public const CONTENT_REFUSED = 'content_refused';
	/** A file of the request has an unsupported type or could not be read */
	public const UNSUPPORTED_FILE = 'unsupported_file';
	/** The input of the request is not valid */
	public const INVALID_INPUT = 'invalid_input';
	/** The requested item does not exist (anymore) or belongs to someone else */
	public const NOT_FOUND = 'not_found';
	/** The user is not allowed to do this or to access a file of the request */
	public const FORBIDDEN = 'forbidden';
	/** An answer is already being generated in this conversation */
	public const ALREADY_RUNNING = 'already_running';
	/** The task was cancelled */
	public const CANCELLED = 'cancelled';
	/** Nothing more specific is known */
	public const UNKNOWN = 'unknown';

	/**
	 * Patterns of provider error messages, checked in this order
	 */
	private const PROVIDER_MESSAGE_PATTERNS = [
		self::RATE_LIMITED => '/rate[ _-]?limit|too many requests|\b429\b|quota|requests per (min|minute|day)/i',
		self::INPUT_TOO_LONG => '/context[ _]?(length|window)|maximum context|too many tokens|token limit|max(imum)?[ _]tokens|(prompt|input|request|message)s? (is )?too long|reduce the length|\b413\b|payload too large/i',
		self::CONTENT_REFUSED => '/content[ _]?(policy|filter|management)|safety (system|filter|setting)|flagged|responsible ai/i',
		self::SERVICE_AUTH => '/\b401\b|\b403\b|unauthori[sz]ed|forbidden|api[ _-]?key|authentication|access denied|permission denied/i',
		self::TIMEOUT => '/timed? ?out|timeout|curl error 28|deadline exceeded|\b504\b|\b408\b/i',
		self::UNSUPPORTED_FILE => '/unsupported (file|mime|media|format|image|audio)|(file|mime|media) ?type|could not (read|parse|decode|open) (the )?(input )?file|invalid (image|audio|video) /i',
		self::SERVICE_UNAVAILABLE => '/could not resolve host|connection refused|failed to connect|connection (reset|error)|curl error \d+|\b50[023]\b|service unavailable|bad gateway|overloaded|server error|unreachable|no route to host|ssl/i',
	];

	/**
	 * Map the error message of a failed task (written by the provider or the task processing) to an error code
	 */
	public static function fromProviderMessage(?string $message): string {
		if ($message === null || trim($message) === '') {
			return self::UNKNOWN;
		}
		foreach (self::PROVIDER_MESSAGE_PATTERNS as $code => $pattern) {
			if (preg_match($pattern, $message) === 1) {
				return $code;
			}
		}
		return self::UNKNOWN;
	}

	/**
	 * Map the internal message of a BadRequestException thrown while scheduling a chat task to an error code
	 */
	public static function fromSchedulingError(string $message): string {
		return match ($message) {
			'pre_condition_not_met', 'context_agent_not_available' => self::NO_PROVIDER,
			'unauthorized' => self::FORBIDDEN,
			'validation_failed' => self::INVALID_INPUT,
			'session_already_thinking' => self::ALREADY_RUNNING,
			default => self::UNKNOWN,
		};
	}
}
