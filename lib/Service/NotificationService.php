<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use DateTime;
use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IURLGenerator;
use OCP\Notification\IManager as INotificationManager;
use OCP\TaskProcessing\Task;

class NotificationService {

	public function __construct(
		private INotificationManager $notificationManager,
		private IURLGenerator $url,
		private AssignmentMapper $assignmentMapper,
	) {
	}

	/**
	 * Send a success or failure task result notification
	 *
	 * @param Task $task
	 * @param string|null $customTarget optional notification link target
	 * @param string|null $actionLabel optional label for the notification action button
	 * @param string|null $resultPreview
	 * @return void
	 */
	public function sendNotification(Task $task, ?string $customTarget = null, ?string $actionLabel = null, ?string $resultPreview = null): void {
		$manager = $this->notificationManager;
		$notification = $manager->createNotification();

		$chatSessionId = $this->getChatMessageSessionId($task);

		$params = [
			'appId' => $task->getAppId(),
			'id' => $task->getId(),
			'target' => $customTarget,
			'actionLabel' => $actionLabel,
			'result' => $resultPreview,
		];
		if ($chatSessionId === null) {
			// chat notifications never render the task input and it can be
			// large enough to overflow the notifications table column
			$params['inputs'] = $task->getInput();
		}
		$params['taskTypeId'] = $task->getTaskTypeId();
		if ($chatSessionId !== null) {
			$params['sessionId'] = (string)$chatSessionId;
		}

		$taskSuccessful = $task->getStatus() === Task::STATUS_SUCCESSFUL;

		if ($chatSessionId !== null) {
			$subject = $taskSuccessful
				? 'chat_success'
				: 'chat_failure';
		} else {
			$subject = $taskSuccessful
				? 'success'
				: 'failure';
		}

		// chat conversations must navigate to the session, not open the task
		// result modal: the frontend notification action interceptor cancels
		// WEB actions for notifications with the object type "task"
		$objectType = $chatSessionId !== null
			? 'chat'
			: ($customTarget === null
				? 'task'
				: 'task-with-custom-target');

		$notification->setApp(Application::APP_ID)
			->setUser($task->getUserId())
			->setDateTime(new DateTime())
			->setObject($objectType, (string)($task->getId() ?? 0))
			->setSubject($subject, $params);

		$manager->notify($notification);
	}

	private function getDefaultTarget(int $taskId): string {
		return $this->url->linkToRouteAbsolute(Application::APP_ID . '.assistant.getAssistantTaskResultPage', ['taskId' => $taskId]);
	}

	/**
	 * Chat message generation tasks share their appId with title generation tasks,
	 * only message tasks (including regenerations) use a "chatty-llm:" prefixed customId
	 */
	private function getChatMessageSessionId(Task $task): ?int {
		if ($task->getAppId() !== Application::APP_ID . ':chatty-llm') {
			return null;
		}
		if (preg_match('/^chatty-llm:(\d+)/', $task->getCustomId() ?? '', $matches)) {
			return (int)$matches[1];
		}
		return null;
	}

	public function sendFileActionNotification(
		string $userId, string $taskTypeId, int $taskId,
		int $sourceFileId, string $sourceFileName, string $sourceFilePath,
		?int $targetFileId = null, ?string $targetFileName = null, ?string $targetFilePath = null,
	): void {
		$manager = $this->notificationManager;
		$notification = $manager->createNotification();

		$params = [
			'source_file_id' => $sourceFileId,
			'source_file_name' => $sourceFileName,
			'source_file_path' => $sourceFilePath,
			'target_file_id' => $targetFileId,
			'target_file_name' => $targetFileName,
			'target_file_path' => $targetFilePath,
			'task_type_id' => $taskTypeId,
			'task_id' => $taskId,
			'target' => $this->getDefaultTarget($taskId),
		];
		$taskSuccessful = $targetFileId !== null && $targetFileName !== null;

		$subject = $taskSuccessful
			? 'file_action_success'
			: 'file_action_failure';

		$notification->setApp(Application::APP_ID)
			->setUser($userId)
			->setDateTime(new DateTime())
			->setObject('task', (string)$taskId)
			->setSubject($subject, $params);

		$manager->notify($notification);
	}

	public function sendDocumentTranslationNotification(
		string $userId,
		int $sourceFileId, string $sourceFileName, string $sourceFilePath,
		?int $targetFileId = null, ?string $targetFileName = null, ?string $targetFilePath = null,
	): void {
		$manager = $this->notificationManager;
		$notification = $manager->createNotification();

		$params = [
			'source_file_id' => $sourceFileId,
			'source_file_name' => $sourceFileName,
			'source_file_path' => $sourceFilePath,
			'target_file_id' => $targetFileId,
			'target_file_name' => $targetFileName,
			'target_file_path' => $targetFilePath,
		];
		$subject = $targetFileId !== null
			? 'document_translation_success'
			: 'document_translation_failure';

		$notification->setApp(Application::APP_ID)
			->setUser($userId)
			->setDateTime(new DateTime())
			->setObject('file', (string)$sourceFileId)
			->setSubject($subject, $params);

		$manager->notify($notification);
	}

	public function sendNewImageFileNotification(
		string $userId, int $taskId,
		?int $targetDirectoryId = null, ?string $targetDirectoryName = null, ?string $targetDirectoryPath = null,
		?int $targetFileId = null, ?string $targetFileName = null, ?string $targetFilePath = null,
	): void {
		$manager = $this->notificationManager;
		$notification = $manager->createNotification();

		$params = [
			'target_directory_id' => $targetDirectoryId,
			'target_directory_name' => $targetDirectoryName,
			'target_directory_path' => $targetDirectoryPath,
			'target_file_id' => $targetFileId,
			'target_file_name' => $targetFileName,
			'target_file_path' => $targetFilePath,
			'task_id' => $taskId,
			'target' => $this->getDefaultTarget($taskId),
		];
		$taskSuccessful = $targetFileId !== null && $targetFileName !== null;

		$subject = $taskSuccessful
			? 'new_image_file_success'
			: 'new_image_file_failure';

		$notification->setApp(Application::APP_ID)
			->setUser($userId)
			->setDateTime(new DateTime())
			->setObject('task', (string)$taskId)
			->setSubject($subject, $params);

		$manager->notify($notification);
	}

	public function sendAssignmentNotification(?string $userId, Task $task, Session $session): void {
		if ($userId === null) {
			return;
		}
		$taskSuccessful = $task->getStatus() === Task::STATUS_SUCCESSFUL;
		$pendingActions = $session->getAgencyPendingActions();

		$params = [
			'sessionId' => (string)$session->getId(),
			'sessionTitle' => $session->getTitle(),
		];

		$subject = $taskSuccessful
			? ($pendingActions === null
			  ? 'assignment_successful'
			  : 'assignment_approval_pending')
			: 'assignment_failure';

		// successful runs only notify if the assignment asks for it,
		// failed runs and runs waiting for an approval need the user and always notify
		if ($subject === 'assignment_successful' && !$this->shouldNotifyOnSuccess($userId, $session)) {
			return;
		}

		$manager = $this->notificationManager;
		$notification = $manager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($userId)
			->setDateTime(new DateTime())
			->setSubject($subject, $params)
			->setObject('session', (string)$session->getId());

		$manager->notify($notification);
	}

	private function shouldNotifyOnSuccess(string $userId, Session $session): bool {
		$assignmentId = $session->getAssignmentId();
		if ($assignmentId === null) {
			return false;
		}
		try {
			return (bool)$this->assignmentMapper->find($userId, $assignmentId)->getNotify();
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception) {
			// the assignment was deleted while it ran
			return false;
		}
	}
}
