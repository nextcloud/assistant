<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db;

use OCA\Assistant\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * @psalm-import-type AssistantResearchJob from ResponseDefinitions
 *
 * @method \string getUserId()
 * @method \void setUserId(string $userId)
 * @method \int getSessionId()
 * @method \void setSessionId(int $sessionId)
 * @method \string getPrompt()
 * @method \void setPrompt(string $prompt)
 * @method \string|null getTitle()
 * @method \void setTitle(?string $title)
 * @method 'scheduled'|'planning'|'searching'|'writing'|'succeeded'|'failed'|'stopped' getStatus()
 * @method \void setStatus(string $status)
 * @method \string|null getQueries()
 * @method \void setQueries(?string $queries)
 * @method \int getSourceCount()
 * @method \void setSourceCount(int $sourceCount)
 * @method \int|null getReportFileId()
 * @method \void setReportFileId(?int $reportFileId)
 * @method 'no_sources'|'time_limit'|null getErrorCode()
 * @method \void setErrorCode(?string $errorCode)
 * @method \int getCreatedAt()
 * @method \void setCreatedAt(int $createdAt)
 * @method \int getUpdatedAt()
 * @method \void setUpdatedAt(int $updatedAt)
 */
class ResearchJob extends Entity implements \JsonSerializable {
	public const STATUS_SCHEDULED = 'scheduled';
	public const STATUS_PLANNING = 'planning';
	public const STATUS_SEARCHING = 'searching';
	public const STATUS_WRITING = 'writing';
	public const STATUS_SUCCEEDED = 'succeeded';
	public const STATUS_FAILED = 'failed';
	public const STATUS_STOPPED = 'stopped';
	public const ACTIVE_STATUSES = [self::STATUS_SCHEDULED, self::STATUS_PLANNING, self::STATUS_SEARCHING, self::STATUS_WRITING];

	// a research that failed for another reason has no error code
	public const ERROR_NO_SOURCES = 'no_sources';
	public const ERROR_TIME_LIMIT = 'time_limit';

	/** @var string */
	protected $userId;
	/** @var int */
	protected $sessionId;
	/** @var string */
	protected $prompt;
	/** @var ?string */
	protected $title;
	/** @var string */
	protected $status;
	/** @var ?string */
	protected $queries;
	/** @var int */
	protected $sourceCount;
	/** @var ?int */
	protected $reportFileId;
	/** @var ?string */
	protected $errorCode;
	/** @var int */
	protected $createdAt;
	/** @var int */
	protected $updatedAt;

	public static $columns = [
		'id',
		'user_id',
		'session_id',
		'prompt',
		'title',
		'status',
		'queries',
		'source_count',
		'report_file_id',
		'error_code',
		'created_at',
		'updated_at',
	];

	public function __construct() {
		$this->addType('userId', Types::STRING);
		$this->addType('sessionId', Types::BIGINT);
		$this->addType('prompt', Types::STRING);
		$this->addType('title', Types::STRING);
		$this->addType('status', Types::STRING);
		$this->addType('queries', Types::STRING);
		$this->addType('sourceCount', Types::INTEGER);
		$this->addType('reportFileId', Types::BIGINT);
		$this->addType('errorCode', Types::STRING);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('updatedAt', Types::BIGINT);
	}

	public function isActive(): bool {
		return in_array($this->getStatus(), self::ACTIVE_STATUSES, true);
	}

	/**
	 * @return list<string>
	 */
	public function getQueryList(): array {
		$queries = json_decode($this->getQueries() ?? '[]', true);
		return is_array($queries) ? array_values(array_filter($queries, 'is_string')) : [];
	}

	/**
	 * @return AssistantResearchJob
	 */
	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return [
			'id' => $this->getId(),
			'session_id' => $this->getSessionId(),
			'prompt' => $this->getPrompt(),
			'title' => $this->getTitle(),
			'status' => $this->getStatus(),
			'queries' => $this->getQueryList(),
			'source_count' => $this->getSourceCount(),
			'report_file_id' => $this->getReportFileId(),
			'error_code' => $this->getErrorCode(),
			'created_at' => $this->getCreatedAt(),
			'updated_at' => $this->getUpdatedAt(),
		];
	}
}
