<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\ErrorCode;

class ErrorCodeTest extends \PHPUnit\Framework\TestCase {

	/**
	 * @dataProvider providerMessageDataProvider
	 */
	public function testFromProviderMessage(?string $message, string $expected): void {
		self::assertSame($expected, ErrorCode::fromProviderMessage($message));
	}

	public function providerMessageDataProvider(): array {
		return [
			// empty
			[null, ErrorCode::UNKNOWN],
			['', ErrorCode::UNKNOWN],
			['  ', ErrorCode::UNKNOWN],
			// credentials
			['Client error: `POST https://api.example.com/v1/chat/completions` resulted in a `401 Unauthorized` response: Incorrect API key provided', ErrorCode::SERVICE_AUTH],
			['Invalid API key', ErrorCode::SERVICE_AUTH],
			['403 Forbidden', ErrorCode::SERVICE_AUTH],
			// rate limits and quotas
			['Client error: resulted in a `429 Too Many Requests` response: Rate limit reached for requests', ErrorCode::RATE_LIMITED],
			['You exceeded your current quota, please check your plan and billing details. (insufficient_quota)', ErrorCode::RATE_LIMITED],
			['Rate limit reached on tokens per min (TPM): Limit 10000, Requested 12000', ErrorCode::RATE_LIMITED],
			// request too long
			['This model\'s maximum context length is 8192 tokens. However, your messages resulted in 12840 tokens.', ErrorCode::INPUT_TOO_LONG],
			['context_length_exceeded', ErrorCode::INPUT_TOO_LONG],
			['The prompt is too long for this model', ErrorCode::INPUT_TOO_LONG],
			['413 Payload Too Large', ErrorCode::INPUT_TOO_LONG],
			// content refused
			['Your request was rejected as a result of our safety system', ErrorCode::CONTENT_REFUSED],
			['The response was filtered due to the prompt triggering content management policy', ErrorCode::CONTENT_REFUSED],
			// timeouts
			['cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received', ErrorCode::TIMEOUT],
			['504 Gateway Timeout', ErrorCode::TIMEOUT],
			// service not reachable
			['cURL error 7: Failed to connect to localhost port 8080: Connection refused', ErrorCode::SERVICE_UNAVAILABLE],
			['cURL error 6: Could not resolve host: llm.example.com', ErrorCode::SERVICE_UNAVAILABLE],
			['Server error: `POST https://api.example.com` resulted in a `503 Service Unavailable` response', ErrorCode::SERVICE_UNAVAILABLE],
			['The model is overloaded, please try again later', ErrorCode::SERVICE_UNAVAILABLE],
			// files
			['Unsupported file type: application/zip', ErrorCode::UNSUPPORTED_FILE],
			['Could not read the input file', ErrorCode::UNSUPPORTED_FILE],
			// nothing known
			['Unexpected value in field "choices": null', ErrorCode::UNKNOWN],
			['The task was processed successfully but the provider\'s output doesn\'t pass validation against the task type\'s outputShape spec', ErrorCode::UNKNOWN],
		];
	}

	/**
	 * @dataProvider schedulingErrorDataProvider
	 */
	public function testFromSchedulingError(string $message, string $expected): void {
		self::assertSame($expected, ErrorCode::fromSchedulingError($message));
	}

	public function schedulingErrorDataProvider(): array {
		return [
			['pre_condition_not_met', ErrorCode::NO_PROVIDER],
			['context_agent_not_available', ErrorCode::NO_PROVIDER],
			['unauthorized', ErrorCode::FORBIDDEN],
			['validation_failed', ErrorCode::INVALID_INPUT],
			['session_already_thinking', ErrorCode::ALREADY_RUNNING],
			['task_query_failed', ErrorCode::UNKNOWN],
			['Something else', ErrorCode::UNKNOWN],
		];
	}
}
