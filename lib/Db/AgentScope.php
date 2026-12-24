<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * One entry of an agent's scope: a whole app (no item id) or one container item of it
 *
 * @method int getAgentId()
 * @method void setAgentId(int $agentId)
 * @method string getApp()
 * @method void setApp(string $app)
 * @method string|null getItemId()
 * @method void setItemId(?string $itemId)
 */
class AgentScope extends Entity implements \JsonSerializable {
	/** @var int */
	protected $agentId;
	/** @var string */
	protected $app;
	/** @var ?string */
	protected $itemId;

	public static $columns = [
		'id',
		'agent_id',
		'app',
		'item_id',
	];
	public static $fields = [
		'id',
		'agentId',
		'app',
		'itemId',
	];

	public function __construct() {
		$this->addType('agentId', Types::BIGINT);
		$this->addType('app', Types::STRING);
		$this->addType('itemId', Types::STRING);
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return [
			'id' => $this->getId(),
			'agent_id' => $this->getAgentId(),
			'app' => $this->getApp(),
			'item_id' => $this->getItemId(),
		];
	}
}
