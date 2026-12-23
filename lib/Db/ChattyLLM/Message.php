<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db\ChattyLLM;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * @method \int getSessionId()
 * @method \void setSessionId(int $sessionId)
 * @method \string getRole()
 * @method \void setRole(string $role)
 * @method \string getContent()
 * @method \void setContent(string $content)
 * @method \int getTimestamp()
 * @method \void setTimestamp(int $timestamp)
 * @method \int getOcpTaskId()
 * @method \void setOcpTaskId(int $ocpTaskId)
 * @method \string|null getSources()
 * @method \void setSources(?string $sources)
 * @method \string|null getAttachments()
 * @method \void setAttachments(?string $reasoning)
 * @method \string|null getReasoning()
 * @method \void setReasoning(?string $reasoning)
 * @method \string|null getProviderName()
 * @method \void setProviderName(?string $providerName)
 */
class Message extends Entity implements \JsonSerializable {
	public const ROLE_HUMAN = 'human';

	public const ROLE_ASSISTANT = 'assistant';
	public const ROLE_SYSTEM = 'system';

	/** @var int */
	protected $sessionId;
	/** @var string */
	protected $role;
	/** @var string */
	protected $content;
	/** @var int */
	protected $timestamp;
	/** @var int */
	protected $ocpTaskId;
	/** @var ?string */
	protected $sources;
	/** @var ?string */
	protected $attachments;
	/** @var string */
	protected $reasoning;
	/** @var ?string name of the provider that generated an answer, null if unknown */
	protected $providerName;

	public static $columns = [
		'id',
		'session_id',
		'role',
		'content',
		'timestamp',
		'ocp_task_id',
		'sources',
		'attachments',
		'reasoning',
		'provider_name',
	];
	public static $fields = [
		'id',
		'sessionId',
		'role',
		'content',
		'timestamp',
		'ocpTaskId',
		'sources',
		'attachments',
		'reasoning',
		'providerName',
	];

	public function __construct() {
		$this->addType('sessionId', Types::INTEGER);
		$this->addType('role', Types::STRING);
		$this->addType('content', Types::STRING);
		$this->addType('timestamp', Types::INTEGER);
		$this->addType('ocpTaskId', Types::INTEGER);
		$this->addType('sources', Types::STRING);
		$this->addType('attachments', Types::STRING);
		$this->addType('reasoning', Types::STRING);
		$this->addType('providerName', Types::STRING);
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return [
			'id' => $this->id,
			'session_id' => $this->sessionId,
			'role' => $this->role,
			'content' => $this->content,
			'timestamp' => $this->timestamp,
			'ocp_task_id' => $this->ocpTaskId,
			'sources' => $this->sources,
			'reasoning' => $this->reasoning,
			'provider_name' => $this->providerName,
			'attachments' => $this->attachments === null
				? []
				: (json_decode($this->attachments, true) ?: []),
		];
	}
}
