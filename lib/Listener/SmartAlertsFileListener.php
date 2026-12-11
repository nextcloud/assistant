<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\SmartAlertsService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use Psr\Log\LoggerInterface;

/**
 * Queues the smart alert checks of created and changed files
 *
 * @template-implements IEventListener<NodeCreatedEvent|NodeWrittenEvent>
 */
class SmartAlertsFileListener implements IEventListener {

	public function __construct(
		private SmartAlertsService $smartAlertsService,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof NodeCreatedEvent && !$event instanceof NodeWrittenEvent) {
			return;
		}
		try {
			$this->smartAlertsService->queueCheck($event->getNode());
		} catch (\Throwable $e) {
			// never let an alert break the upload
			$this->logger->warning('Smart alerts: could not queue the check of a file', ['exception' => $e]);
		}
	}
}
