<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\TalkAssistantService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;

/**
 * @template-implements IEventListener<Event>
 */
class TalkBotTaskListener implements IEventListener {

	public function __construct(
		private TalkAssistantService $talkAssistantService,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof TaskSuccessfulEvent && !$event instanceof TaskFailedEvent) {
			return;
		}
		$this->talkAssistantService->handleTaskFinished($event->getTask());
	}
}
