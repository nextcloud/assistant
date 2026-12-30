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
	/** @var ?int */
	protected $isUnrestricted;

	public static $columns = [
		'id',
		'user_id',
		'is_unrestricted',
	];
	public static $fields = [
		'id',
		'userId',
		'isUnrestricted',
	];

	public function __construct() {
		$this->addType('userId', Types::STRING);
		$this->addType('isUnrestricted', Types::SMALLINT);
	}

	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return [
			'id' => $this->getId(),
			'user_id' => $this->getUserId(),
			'is_unrestricted' => $this->getIsUnrestricted(),
		];
	}

	/**
	 * @param ?bool $value null while the user has not chosen yet
	 */
	public function setIsUnrestricted(?bool $value): void {
		$this->setter('isUnrestricted', [$value === null ? null : (int)$value]);
	}

	/**
	 * @return ?bool null while the user has not chosen yet; the agent may access everything until then
	 */
	public function getIsUnrestricted(): ?bool {
		$value = $this->getter('isUnrestricted');
		return $value === null ? null : $value === 1;
	}

	/**
	 * Whether the agent may only access its scope
	 */
	public function isLimited(): bool {
		return $this->getIsUnrestricted() === false;
	}
}
