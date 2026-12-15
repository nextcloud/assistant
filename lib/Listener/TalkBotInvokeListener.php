<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\Service\TalkAssistantService;
use OCA\Assistant\Service\TalkBotService;
use OCA\Talk\Events\BotInvokeEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * @template-implements IEventListener<Event>
 */
class TalkBotInvokeListener implements IEventListener {

	public function __construct(
		private TalkAssistantService $talkAssistantService,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BotInvokeEvent || $event->getBotUrl() !== TalkBotService::BOT_URL) {
			return;
		}
		$response = $this->talkAssistantService->handleMessage($event->getMessage());
		if (isset($response['reaction'])) {
			$event->addReaction($response['reaction']);
		}
		if (isset($response['answer'])) {
			$event->addAnswer($response['answer'], true);
		}
	}
}
