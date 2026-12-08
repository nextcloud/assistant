<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\BackgroundJob\RunAssignmentsJob;
use OCA\Assistant\Db\Assignment;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class AssignmentsService {
	use TTransactional;

	// the length of the title column of the chat sessions, the title is stored on the assignment's session
	private const MAX_TITLE_LENGTH = 256;

	public function __construct(
		private AssignmentMapper $assignmentMapper,
		private SessionMapper $sessionMapper,
		private ChatService $chatService,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
		private IJobList $jobList,
		private IL10N $l10n,
		private IDateTimeZone $dateTimeZone,
		private IUserManager $userManager,
		private IDBConnection $db,
	) {
	}

	/**
	 * Creates the assignment, its chat session and the user's background job, all or nothing
	 *
	 * @return array{assignment: Assignment, sessionId: int}
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws BadRequestException
	 */
	public function createAssignment(?string $userId, string $title, string $prompt, int $startsAt, string $recurrence, ?string $timezone, bool $notify = false): array {
		if ($userId === null) {
			throw new UnauthorizedException();
		}
		$title = trim($title);
		if ($title === '') {
			throw new BadRequestException('The title must not be empty');
		}
		if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
			throw new BadRequestException('The title must be at most ' . self::MAX_TITLE_LENGTH . ' characters');
		}
		$now = $this->timeFactory->now()->getTimestamp();
		$assignment = new Assignment();
		$assignment->setUserId($userId);
		$assignment->setPrompt($prompt);
		$assignment->setStartsAt($startsAt);
		$assignment->setLastRunAt(0);
		$assignment->setNotify($notify);
		$assignment->setCreatedAt($now);
		$assignment->setUpdatedAt($now);
		if ($timezone === null) {
			$timezone = $this->dateTimeZone->getTimeZone(userId: $userId)->getName();
		}
		try {
			$assignment->setTimezone($timezone);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestException($e->getMessage(), previous: $e);
		}
		// set after the start and the timezone, the rule is checked against them
		try {
			$assignment->setRecurrence($recurrence);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestException($e->getMessage(), previous: $e);
		}
		try {
			$sessionId = $this->atomic(function () use ($userId, $title, $assignment): int {
				$this->assignmentMapper->insert($assignment);
				$session = $this->chatService->createChatSession($userId, title: $title);
				$session->setAssignmentId($assignment->getId());
				$this->sessionMapper->update($session);
				if (!$this->jobList->has(RunAssignmentsJob::class, ['userId' => $userId])) {
					$this->jobList->add(RunAssignmentsJob::class, ['userId' => $userId]);
				}
				return $session->getId();
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		return ['assignment' => $assignment, 'sessionId' => $sessionId];
	}

	/**
	 * Deletes the assignment with its chat session and the session's messages, which hold the results of its runs
	 *
	 * @throws InternalException
	 */
	public function deleteAssignment(Assignment $assignment): void {
		$userId = $assignment->getUserId();
		try {
			$sessionIds = $this->sessionMapper->getUserSessionIdsForAssignment($userId, $assignment->getId());
			if ($sessionIds === []) {
				$this->assignmentMapper->delete($assignment);
				return;
			}
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		try {
			// deleting the sessions also deletes their assignment, in the same transaction
			$this->chatService->deleteSessions($userId, $sessionIds);
		} catch (UnauthorizedException $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws InternalException
	 */
	public function deleteAllForUser(string $userId): void {
		try {
			$this->assignmentMapper->deleteAllForUser($userId);
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
		if ($this->jobList->has(RunAssignmentsJob::class, ['userId' => $userId])) {
			$this->jobList->remove(RunAssignmentsJob::class, ['userId' => $userId]);
		}
	}

	/**
	 * @throws InternalException|UnauthorizedException
	 */
	public function runDueAssignmentsForUser(?string $userId): void {
		if ($userId === null) {
			throw new UnauthorizedException();
		}
		if ($this->userManager->get($userId) === null) {
			$this->deleteAllForUser($userId);
			return;
		}
		try {
			foreach ($this->assignmentMapper->findDueAssignmentsForUser($userId) as $assignment) {
				if ($assignment === null) {
					continue;
				}
				$this->scheduleAssignmentRun($userId, $assignment->getId());
			}
		} catch (Exception $e) {
			throw new InternalException(previous: $e);
		}
	}

	/**
	 * @throws UnauthorizedException
	 */
	public function scheduleAssignmentRun(?string $userId, int $assignmentId): void {
		if ($userId === null) {
			throw new UnauthorizedException();
		}
		try {
			try {
				$session = $this->sessionMapper->getUserSessionForAssignment($userId, $assignmentId);
			} catch (DoesNotExistException $e) {
				throw new NotFoundException(previous: $e);
			} catch (MultipleObjectsReturnedException $e) {
				throw new InternalException(previous: $e);
			}
			if ($session->getAgencyPendingActions() !== null) {
				$this->logger->debug('Skipping assignment run as the last run still has pending actions');
				return;
			}
			$assignment = $this->assignmentMapper->find($userId, $assignmentId);
			$assignment->setLastRunAt($this->timeFactory->now()->getTimestamp());
			$this->assignmentMapper->update($assignment);
			$this->chatService->createMessage($userId, $session->getId(), Message::ROLE_HUMAN, $assignment->getPrompt());
			$this->chatService->scheduleAssignmentMessageGeneration($userId, $session->getId());
		} catch (BadRequestException|InternalException|DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error('Error while running assignment ' . $assignmentId . ' for user ' . $userId, ['exception' => $e]);
			if (isset($session)) {
				try {
					$this->chatService->createMessage(
						$userId,
						$session->getId(),
						Message::ROLE_ASSISTANT,
						$this->l10n->t('An error occurred while scheduling this assignment run. Reach out to your system administrator if this issue persists.'),
					);
				} catch (BadRequestException|InternalException|NotFoundException|UnauthorizedException $e) {
					$this->logger->error('Error while creating error message for assignment ' . $assignmentId . ' for user ' . $userId, ['exception' => $e]);
				}
			}
		} catch (NotFoundException $e) {
			try {
				$assignment = $this->assignmentMapper->find($userId, $assignmentId);
				$this->assignmentMapper->delete($assignment);
			} catch (Exception|MultipleObjectsReturnedException $e) {
				$this->logger->error('Error while deleting assignment ' . $assignmentId . ' for user ' . $userId, ['exception' => $e]);
			} catch (DoesNotExistException $e) {
				// pass
			}
		}
	}
}
