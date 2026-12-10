<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\BackgroundJob\RunResearchJob;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\ResearchJob;
use OCA\Assistant\Db\ResearchJobMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;

/**
 * Researches a request in the user's files in the background, started from a chat session
 */
class ResearchService {
	use TTransactional;

	public const MAX_ACTIVE_JOBS = 3;

	public function __construct(
		private ResearchJobMapper $researchJobMapper,
		private SessionMapper $sessionMapper,
		private ChatService $chatService,
		private IManager $taskProcessingManager,
		private IJobList $jobList,
		private IL10N $l10n,
		private ITimeFactory $timeFactory,
		private IDBConnection $db,
		private IAppConfig $appConfig,
		private TaskRuntimeEstimator $taskRuntimeEstimator,
	) {
	}

	public function isAvailable(): bool {
		return in_array(TextToTextChat::ID, $this->taskProcessingManager->getAvailableTaskTypeIds(), true);
	}

	/**
	 * Estimates a research before it is started: the number of files it reads at most, and the seconds it takes,
	 * from how long the chat model takes on this server, or null if that is not known
	 *
	 * @return array{max_files: int, duration: ?int}
	 * @throws InternalException
	 */
	public function estimate(): array {
		try {
			$modelCallDuration = $this->taskRuntimeEstimator->estimate(TextToTextChat::ID, ResearchRunner::TASK_APP_ID);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		return [
			'max_files' => max(1, $this->appConfig->getValueInt(Application::APP_ID, 'research_max_files', ResearchRunner::DEFAULT_MAX_FILES, lazy: true)),
			'duration' => $modelCallDuration !== null ? $modelCallDuration * ResearchRunner::MODEL_CALLS : null,
		];
	}

	/**
	 * Adds the request to the chat session and queues the research, see ResearchRunner
	 *
	 * @return array{job: ResearchJob, messages: list<Message>}
	 * @throws BadRequestException
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function start(?string $userId, int $sessionId, string $prompt): array {
		if ($userId === null) {
			throw new UnauthorizedException();
		}
		$prompt = trim($prompt);
		if ($prompt === '') {
			throw new BadRequestException($this->l10n->t('Describe what to research'));
		}
		if (!$this->isAvailable()) {
			throw new BadRequestException($this->l10n->t('Research needs a chat provider, ask your administrator to install one'));
		}
		try {
			if (!$this->sessionMapper->exists($userId, $sessionId)) {
				throw new NotFoundException($this->l10n->t('Session not found'));
			}
			if ($this->researchJobMapper->countActive($userId) >= self::MAX_ACTIVE_JOBS) {
				throw new BadRequestException($this->l10n->t('You can run up to %d researches at the same time', [self::MAX_ACTIVE_JOBS]));
			}
			$firstMessage = $this->chatService->getSessionMessages($userId, $sessionId, 2) === [];
			return $this->atomic(function () use ($userId, $sessionId, $prompt, $firstMessage): array {
				$request = $this->chatService->createMessage($userId, $sessionId, Message::ROLE_HUMAN, $prompt, firstHumanMessage: $firstMessage);
				$now = $this->timeFactory->now()->getTimestamp();
				$job = new ResearchJob();
				$job->setUserId($userId);
				$job->setSessionId($sessionId);
				$job->setPrompt($prompt);
				$job->setStatus(ResearchJob::STATUS_SCHEDULED);
				$job->setSourceCount(0);
				$job->setCreatedAt($now);
				$job->setUpdatedAt($now);
				$this->researchJobMapper->insert($job);
				$this->jobList->add(RunResearchJob::class, ['jobId' => $job->getId()]);
				$reply = $this->chatService->createMessage(
					$userId, $sessionId, Message::ROLE_ASSISTANT,
					$this->l10n->t('I am researching this in your files. You can close this page, you will get a notification when the report is ready.'),
				);
				return ['job' => $job, 'messages' => [$request, $reply]];
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * Stops an active research, it ends after its current step without a report
	 *
	 * @return array{job: ResearchJob, message: ?Message}
	 * @throws InternalException
	 * @throws NotFoundException
	 * @throws UnauthorizedException
	 */
	public function stop(?string $userId, int $jobId): array {
		if ($userId === null) {
			throw new UnauthorizedException();
		}
		try {
			$job = $this->researchJobMapper->find($userId, $jobId);
			if (!$job->isActive()) {
				return ['job' => $job, 'message' => null];
			}
			$job->setStatus(ResearchJob::STATUS_STOPPED);
			$job->setUpdatedAt($this->timeFactory->now()->getTimestamp());
			$this->researchJobMapper->update($job);
			$message = $this->chatService->createMessage($userId, $job->getSessionId(), Message::ROLE_ASSISTANT, $this->l10n->t('Research stopped.'));
			return ['job' => $job, 'message' => $message];
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($this->l10n->t('Research not found'), previous: $e);
		} catch (Exception|MultipleObjectsReturnedException|BadRequestException $e) {
			throw new InternalException(previous: $e);
		}
	}
}
