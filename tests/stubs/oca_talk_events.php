<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Talk\Events;

use OCP\EventDispatcher\Event;

class BotInstallEvent extends Event {
	public function __construct(string $name, string $secret, string $url, string $description = '', ?int $features = null) {
	}
}

class BotUninstallEvent extends Event {
	public function __construct(string $secret, string $url) {
	}
}

class BotInvokeEvent extends Event {
	public function getBotUrl(): string {
	}

	public function getMessage(): array {
	}

	public function addReaction(string $emoji): void {
	}

	public function addAnswer(string $message, bool|int $reply = false, bool $silent = false, string $referenceId = '', bool $thread = false, ?string $threadTitle = null): void {
	}
}
