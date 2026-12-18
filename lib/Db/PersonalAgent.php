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
 * The agent a user chats with in the Assistant, owning its scope.
 * Not a team agent (a separate bot account), and not called "UserAgent"
 * to avoid confusion with the HTTP User-Agent header.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 */
class PersonalAgent extends Entity implements \JsonSerializable {
	protected $userId;
	/** @var int */
	protected $isScopeSet = 0;

	public static $columns = [
		'id',
		'user_id',
		'is_scope_set',
	];
	public static $fields = [
		'id',
		'userId',
		'isScopeSet',
	];

	public function __construct() {
		$this->addType('userId', Types::STRING);
		$this->addType('isScopeSet', Types::SMALLINT);
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return [
			'id' => $this->getId(),
			'user_id' => $this->getUserId(),
			'is_scope_set' => $this->getIsScopeSet(),
		];
	}

	public function setIsScopeSet(bool $value): void {
		$this->setter('isScopeSet', [$value ? 1 : 0]);
	}

	public function getIsScopeSet(): bool {
		return $this->getter('isScopeSet') === 1;
	}
}
