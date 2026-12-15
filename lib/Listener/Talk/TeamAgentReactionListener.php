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
 * @template-implements IEventListener<\OCA\Talk\Events\ReactionAddedEvent>
 *
 * Handles the reactions of human users on team agent Talk messages:
 * - ⏹️ on the pending "generating an answer" explanation message stops the
 *   current generation
 * - 👍/👎 on confirmation-related messages (sensitive actions of the agency
 *   feature) are sent back to the team agent context as approve/reject signals
 *
 * @psalm-suppress InvalidTemplateParam, ImplementedParamTypeMismatch
 */
class TeamAgentReactionListener implements IEventListener {

	public function __construct(
		private TeamAgentTalkService $teamAgentTalkService,
		private \OCA\Assistant\Service\TeamAgentsService $teamAgentsService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function handle(Event $event): void {
		if (!class_exists('OCA\Talk\Events\ReactionAddedEvent')
			|| !$event instanceof \OCA\Talk\Events\ReactionAddedEvent) {
			return;
		}
		try {
			$reaction = $event->getReaction();
			if ($event->getActorType() !== 'users') {
				return;
			}
			// ignore reactions added by team agent users themselves
			if ($this->teamAgentsService->getTeamAgentByUserId($event->getActorId()) !== null) {
				return;
			}
			$comment = $event->getMessage();
			if ($reaction === TeamAgentTalkService::REACTION_STOP) {
				$this->teamAgentTalkService->handleStopReaction(
					$event->getActorId(),
					$event->getRoom(),
					$comment,
				);
				return;
			}
			$referenceId = $comment->getReferenceId();
			if (!preg_match('/^' . TeamAgentTalkService::CONFIRMATION_REFERENCE_PREFIX . '(\d+)(:[0-9]+)?$/', $referenceId ?? '', $matches)) {
				return;
			}
			if (!in_array($reaction, [TeamAgentTalkService::REACTION_APPROVE, TeamAgentTalkService::REACTION_REJECT], true)) {
				return;
			}
			$this->teamAgentTalkService->handleConfirmationReaction(
				$event->getActorId(),
				(int)$matches[1],
				(int)$comment->getId(),
				$reaction,
				$event->getRoom(),
			);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to react to a Talk reaction for a team agent', ['exception' => $e]);
		}
	}
}
