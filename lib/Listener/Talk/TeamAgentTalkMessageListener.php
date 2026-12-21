<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener\Talk;

use OCA\Assistant\Service\TeamAgentTalkService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<\OCA\Talk\Events\ChatMessageSentEvent|\OCA\Talk\Events\SystemMessageSentEvent>
 *
 * Handles messages sent by users in Talk conversations with team agents:
 * - chat messages (mentions in group rooms, direct messages in 1-1
 *   conversations) come as ChatMessageSentEvent
 * - file shares (voice messages, attachments) come as SystemMessageSentEvent:
 *   they are "file_shared" system messages
 *
 * The team agent answer is generated in a classic Assistant chat session
 * and posts back in the 1-1 Talk conversation with the human user.
 *
 * @psalm-suppress InvalidTemplateParam, ImplementedParamTypeMismatch
 */
class TeamAgentTalkMessageListener implements IEventListener {

	public function __construct(
		private TeamAgentTalkService $teamAgentTalkService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function handle(Event $event): void {
		if ($event instanceof \OCA\Talk\Events\ChatMessageSentEvent
			|| $event instanceof \OCA\Talk\Events\SystemMessageSentEvent) {
			$room = $event->getRoom();
			$comment = $event->getComment();
		} else {
			return;
		}
		try {
			$this->teamAgentTalkService->handleIncomingTalkMessage($room, $comment);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to react to a Talk message for a team agent', ['exception' => $e]);
		}
	}
}
