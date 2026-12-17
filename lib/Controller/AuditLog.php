<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * @property IEventDispatcher $eventDispatcher
 */
trait AuditLog {
	/**
	 * Log a critical action to the admin audit log
	 *
	 * The `$operation` parameter of `CriticalActionPerformedEvent` only exists since Nextcloud 36;
	 * on Nextcloud 35 the extra constructor argument is silently ignored by PHP. The app's pinned
	 * OCP stubs predate the extra parameter, hence the psalm suppression.
	 */
	private function audit(string $message, array $params, string $operation): void {
		/** @psalm-suppress TooManyArguments */
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			$message,
			$params,
			false,
			$operation,
		));
	}
}
