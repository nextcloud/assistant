<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service\A2a;

/**
 * An error of the Agent2Agent protocol, with the JSON-RPC error code the client gets
 */
class A2aException extends \Exception {
	// JSON-RPC 2.0
	public const PARSE_ERROR = -32700;
	public const INVALID_REQUEST = -32600;
	public const METHOD_NOT_FOUND = -32601;
	public const INVALID_PARAMS = -32602;
	public const INTERNAL_ERROR = -32603;
	// A2A
	public const TASK_NOT_FOUND = -32001;
	public const TASK_NOT_CANCELABLE = -32002;
	public const PUSH_NOTIFICATION_NOT_SUPPORTED = -32003;
	public const UNSUPPORTED_OPERATION = -32004;
	public const CONTENT_TYPE_NOT_SUPPORTED = -32005;
	public const VERSION_NOT_SUPPORTED = -32009;

	private const REASONS = [
		self::PARSE_ERROR => 'JSON_PARSE_ERROR',
		self::INVALID_REQUEST => 'INVALID_REQUEST',
		self::METHOD_NOT_FOUND => 'METHOD_NOT_FOUND',
		self::INVALID_PARAMS => 'INVALID_PARAMS',
		self::INTERNAL_ERROR => 'INTERNAL_ERROR',
		self::TASK_NOT_FOUND => 'TASK_NOT_FOUND',
		self::TASK_NOT_CANCELABLE => 'TASK_NOT_CANCELABLE',
		self::PUSH_NOTIFICATION_NOT_SUPPORTED => 'PUSH_NOTIFICATION_NOT_SUPPORTED',
		self::UNSUPPORTED_OPERATION => 'UNSUPPORTED_OPERATION',
		self::CONTENT_TYPE_NOT_SUPPORTED => 'CONTENT_TYPE_NOT_SUPPORTED',
		self::VERSION_NOT_SUPPORTED => 'VERSION_NOT_SUPPORTED',
	];

	/**
	 * @param array<string, string> $metadata Details for the client, for example the task ID
	 */
	public function __construct(
		int $code,
		string $message,
		private readonly array $metadata = [],
		?\Throwable $previous = null,
	) {
		parent::__construct($message, $code, $previous);
	}

	public static function parseError(string $detail): self {
		return new self(self::PARSE_ERROR, 'Invalid JSON: ' . $detail);
	}

	public static function invalidRequest(string $detail): self {
		return new self(self::INVALID_REQUEST, $detail);
	}

	public static function methodNotFound(string $method): self {
		return new self(self::METHOD_NOT_FOUND, 'Method not found: ' . $method, ['method' => $method]);
	}

	public static function invalidParams(string $detail): self {
		return new self(self::INVALID_PARAMS, 'Invalid parameters: ' . $detail);
	}

	public static function internal(?\Throwable $previous = null): self {
		return new self(self::INTERNAL_ERROR, 'Internal error', [], $previous);
	}

	public static function taskNotFound(string $taskId): self {
		return new self(self::TASK_NOT_FOUND, 'Task not found', ['taskId' => $taskId]);
	}

	public static function taskNotCancelable(string $taskId, string $state): self {
		return new self(self::TASK_NOT_CANCELABLE, 'Task cannot be canceled in state ' . $state, ['taskId' => $taskId, 'state' => $state]);
	}

	public static function pushNotificationNotSupported(): self {
		return new self(self::PUSH_NOTIFICATION_NOT_SUPPORTED, 'Push notifications are not supported');
	}

	public static function unsupportedOperation(string $detail, array $metadata = []): self {
		return new self(self::UNSUPPORTED_OPERATION, 'Unsupported operation: ' . $detail, $metadata);
	}

	public static function contentTypeNotSupported(string $detail): self {
		return new self(self::CONTENT_TYPE_NOT_SUPPORTED, 'Content type not supported: ' . $detail);
	}

	public static function versionNotSupported(string $requested, string $supported): self {
		return new self(
			self::VERSION_NOT_SUPPORTED,
			'Protocol version ' . ($requested === '' ? '0.3 (no A2A-Version header)' : $requested) . ' is not supported, use ' . $supported,
			['requestedVersion' => $requested, 'supportedVersion' => $supported],
		);
	}

	/**
	 * The JSON-RPC error object
	 *
	 * @return array{code: int, message: string, data: list<array<string, mixed>>}
	 */
	public function toJsonRpcError(string $timestamp): array {
		return [
			'code' => $this->getCode(),
			'message' => $this->getMessage(),
			'data' => [
				[
					'@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
					'reason' => self::REASONS[$this->getCode()] ?? 'UNKNOWN',
					'domain' => 'a2a-protocol.org',
					'metadata' => array_merge($this->metadata, ['timestamp' => $timestamp]),
				],
			],
		];
	}
}
