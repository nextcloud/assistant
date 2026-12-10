<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\TalkCallSummaryService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;

/**
 * @template-implements IEventListener<Event>
 */
class TalkCallSummaryListener implements IEventListener {

	public function __construct(
		private TalkCallSummaryService $talkCallSummaryService,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof TaskSuccessfulEvent) {
			return;
		}
		$this->talkCallSummaryService->handleTaskSuccessful($event->getTask());
	}
}
