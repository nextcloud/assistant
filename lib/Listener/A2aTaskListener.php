<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\A2a\A2aTaskService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use Psr\Log\LoggerInterface;

/**
 * Records the state of an A2A task once the chat task that generates its reply finished.
 * Runs after {@see ChattyLLMTaskListener}, which stores the reply the state is derived from.
 *
 * @template-implements IEventListener<TaskSuccessfulEvent|TaskFailedEvent>
 */
class A2aTaskListener implements IEventListener {

	public function __construct(
		private A2aTaskService $a2aTaskService,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof TaskSuccessfulEvent) && !($event instanceof TaskFailedEvent)) {
			return;
		}
		$task = $event->getTask();
		if ($task->getAppId() !== Application::APP_ID . ':chatty-llm') {
			return;
		}
		// the event is dispatched in the task processing worker, an exception here would stop the worker
		try {
			$this->a2aTaskService->onChatTaskFinished($task);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to update the A2A task of a chat task', ['exception' => $e, 'taskId' => $task->getId()]);
		}
	}
}
