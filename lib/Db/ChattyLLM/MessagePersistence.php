<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db\ChattyLLM;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * Tracks the persistence of the chat message of a successful task: the task
 * keeps the status its provider gave it while the listener builds and stores
 * the message, which synchronous post-processing can delay. The record is
 * written when the listener starts and removed in the same transaction as the
 * message insert, so a poller can tell an ongoing persistence from a failed
 * or a lost one.
 *
 * @method int getSessionId()
 * @method void setSessionId(int $sessionId)
 * @method int getTaskId()
 * @method void setTaskId(int $taskId)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method string getStatus()
 * @method void setStatus(string $status)
 */
class MessagePersistence extends Entity {
	/** the listener is building or storing the message */
	public const STATUS_PENDING = 'pending';
	/** the listener gave up on storing the message */
	public const STATUS_FAILED = 'failed';
	/** the user stopped the generation while the message was being stored */
	public const STATUS_CANCELLED = 'cancelled';

	/**
	 * Age after which a pending record is no longer trusted: synchronous
	 * post-processing has no bound of its own, so this only catches a listener
	 * that died between writing the record and the storing transaction
	 */
	public const PENDING_MAX_AGE_SECONDS = 3600;

	/** @var int */
	protected $sessionId;
	/** @var int */
	protected $taskId;
	/** @var int */
	protected $createdAt;
	/** @var string */
	protected $status;

	public static $columns = [
		'id',
		'session_id',
		'task_id',
		'created_at',
		'status',
	];
	public static $fields = [
		'id',
		'sessionId',
		'taskId',
		'createdAt',
		'status',
	];

	public function __construct() {
		$this->addType('sessionId', Types::BIGINT);
		$this->addType('taskId', Types::BIGINT);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('status', Types::STRING);
	}
}
