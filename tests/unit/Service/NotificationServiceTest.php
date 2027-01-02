<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\Assignment;
use OCA\Assistant\Db\AssignmentMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Service\NotificationService;
use OCA\Assistant\Service\PiiRedactionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\TestCase;

class NotificationServiceTest extends TestCase {

	private const TASK_USER = 'notify-test-user';

	/**
	 * Get the service wired to a notification manager mock whose created notification
	 * records everything the service sets on it into the given array
	 *
	 * @param array<string, mixed> $captured filled by reference with the notification fields
	 * @param bool $expectNotify whether exactly one notification is expected to be sent, or none
	 * @return NotificationService
	 */
	private function getService(array &$captured, ?AssignmentMapper $assignmentMapper = null, bool $expectNotify = true): NotificationService {
		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturnCallback(static function (string $app) use ($notification, &$captured): INotification {
			$captured['app'] = $app;
			return $notification;
		});
		$notification->method('setUser')->willReturnCallback(static function (string $user) use ($notification, &$captured): INotification {
			$captured['user'] = $user;
			return $notification;
		});
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnCallback(static function (string $type, string $id) use ($notification, &$captured): INotification {
			$captured['objectType'] = $type;
			$captured['objectId'] = $id;
			return $notification;
		});
		$notification->method('setSubject')->willReturnCallback(static function (string $subject, array $parameters) use ($notification, &$captured): INotification {
			$captured['subject'] = $subject;
			$captured['subjectParameters'] = $parameters;
			return $notification;
		});

		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->expects($expectNotify ? $this->once() : $this->never())
			->method('notify')
			->with($this->identicalTo($notification));

		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturnCallback(static function (string $route, array $args): string {
			return '/absolute/' . $route . '?' . http_build_query($args);
		});

		return new NotificationService($manager, $url, $assignmentMapper ?? $this->createMock(AssignmentMapper::class));
	}

	private function getTask(string $appId, ?string $customId, int $status): Task {
		$task = new Task('core:text2text', ['input' => 'Write a haiku'], $appId, self::TASK_USER, $customId);
		$task->setId(204);
		$task->setStatus($status);
		return $task;
	}

	public function testNoNotificationForARedactionTask(): void {
		// The owner can ask to be notified of any of their tasks; a redaction task would copy the original text
		$captured = [];
		$service = $this->getService($captured, expectNotify: false);
		$task = new Task(PiiRedactionService::TASK_TYPE_ID, ['input' => 'Call Anna Müller.', 'mode' => 'reversible'], Application::APP_ID, self::TASK_USER, PiiRedactionService::CUSTOM_ID_PREFIX . 'run-7');
		$task->setId(205);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$service->sendNotification($task);
		$this->assertSame([], $captured);
	}

	public function testChatMessageSuccessNotification(): void {
		$captured = [];
		$service = $this->getService($captured);

		$service->sendNotification($this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42', Task::STATUS_SUCCESSFUL));

		$this->assertSame(Application::APP_ID, $captured['app']);
		$this->assertSame(self::TASK_USER, $captured['user']);
		$this->assertSame('chat_success', $captured['subject']);
		// "chat", not "task": the frontend action interceptor must NOT cancel
		// the WEB navigation for chat conversations
		$this->assertSame('chat', $captured['objectType']);
		$this->assertSame('204', $captured['objectId']);
		$params = $captured['subjectParameters'];
		$this->assertSame('42', $params['sessionId']);
		// no prepared URL: the Notifier generates the link when rendering
		$this->assertNull($params['target']);
		$this->assertSame(Application::APP_ID . ':chatty-llm', $params['appId']);
		$this->assertSame(204, $params['id']);
		// the task input is deliberately omitted from chat notifications:
		// it is never rendered and can overflow the notifications table column
		$this->assertArrayNotHasKey('inputs', $params);
	}

	public function testChatMessageFailureNotification(): void {
		$captured = [];
		$service = $this->getService($captured);

		$service->sendNotification($this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42', Task::STATUS_FAILED));

		$this->assertSame('chat_failure', $captured['subject']);
		$params = $captured['subjectParameters'];
		$this->assertSame('42', $params['sessionId']);
		// no prepared URL: the Notifier generates the link when rendering
		$this->assertNull($params['target']);
	}

	public function testChatMessageRegenerationNotification(): void {
		$captured = [];
		$service = $this->getService($captured);

		// regeneration customIds append the query message id to the session id
		$service->sendNotification($this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42:7', Task::STATUS_SUCCESSFUL));

		$this->assertSame('chat_success', $captured['subject']);
		$this->assertSame('42', $captured['subjectParameters']['sessionId']);
	}

	public function testNonChatTaskSuccessNotification(): void {
		$captured = [];
		$service = $this->getService($captured);

		$service->sendNotification($this->getTask(Application::APP_ID, 'some-custom-id', Task::STATUS_SUCCESSFUL));

		$this->assertSame('success', $captured['subject']);
		$this->assertSame('task', $captured['objectType']);
		$params = $captured['subjectParameters'];
		$this->assertArrayNotHasKey('sessionId', $params);
		$this->assertNull($params['target']);
	}

	public function testNonChatTaskFailureNotification(): void {
		$captured = [];
		$service = $this->getService($captured);

		$service->sendNotification($this->getTask(Application::APP_ID, 'some-custom-id', Task::STATUS_FAILED));

		$this->assertSame('failure', $captured['subject']);
		$this->assertArrayNotHasKey('sessionId', $captured['subjectParameters']);
		$this->assertNull($captured['subjectParameters']['target']);
	}

	public function testChatTitleTaskKeepsDefaultNotification(): void {
		$captured = [];
		$service = $this->getService($captured);

		// title generation tasks share the chat appId but must not be treated as chat messages
		$service->sendNotification($this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-title:42', Task::STATUS_SUCCESSFUL));

		$this->assertSame('success', $captured['subject']);
		$this->assertArrayNotHasKey('sessionId', $captured['subjectParameters']);
		$this->assertNull($captured['subjectParameters']['target']);
	}

	private function getAssignmentMapper(bool $notify): AssignmentMapper {
		$assignment = new Assignment();
		$assignment->setNotify($notify);
		$mapper = $this->createMock(AssignmentMapper::class);
		$mapper->method('find')->with(self::TASK_USER, 7)->willReturn($assignment);
		return $mapper;
	}

	private function getAssignmentSession(?string $pendingActions = null): Session {
		$session = new Session();
		$session->setId(42);
		$session->setTitle('Daily news');
		$session->setAssignmentId(7);
		$session->setAgencyPendingActions($pendingActions);
		return $session;
	}

	public function testAssignmentSuccessNotifiesWhenNotifyIsSet(): void {
		$captured = [];
		$service = $this->getService($captured, $this->getAssignmentMapper(true));

		$service->sendAssignmentNotification(self::TASK_USER, $this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42', Task::STATUS_SUCCESSFUL), $this->getAssignmentSession());

		$this->assertSame('assignment_successful', $captured['subject']);
		$this->assertSame('42', $captured['subjectParameters']['sessionId']);
	}

	public function testAssignmentSuccessDoesNotNotifyWhenNotifyIsNotSet(): void {
		$captured = [];
		$service = $this->getService($captured, $this->getAssignmentMapper(false), expectNotify: false);

		$service->sendAssignmentNotification(self::TASK_USER, $this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42', Task::STATUS_SUCCESSFUL), $this->getAssignmentSession());

		$this->assertSame([], $captured);
	}

	public function testAssignmentSuccessDoesNotNotifyForADeletedAssignment(): void {
		$captured = [];
		$mapper = $this->createMock(AssignmentMapper::class);
		$mapper->method('find')->willThrowException(new DoesNotExistException(''));
		$service = $this->getService($captured, $mapper, expectNotify: false);

		$service->sendAssignmentNotification(self::TASK_USER, $this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42', Task::STATUS_SUCCESSFUL), $this->getAssignmentSession());

		$this->assertSame([], $captured);
	}

	public function testAssignmentFailureAlwaysNotifies(): void {
		$captured = [];
		$service = $this->getService($captured, $this->getAssignmentMapper(false));

		$service->sendAssignmentNotification(self::TASK_USER, $this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42', Task::STATUS_FAILED), $this->getAssignmentSession());

		$this->assertSame('assignment_failure', $captured['subject']);
	}

	public function testAssignmentApprovalPendingAlwaysNotifies(): void {
		$captured = [];
		$service = $this->getService($captured, $this->getAssignmentMapper(false));

		$service->sendAssignmentNotification(self::TASK_USER, $this->getTask(Application::APP_ID . ':chatty-llm', 'chatty-llm:42', Task::STATUS_SUCCESSFUL), $this->getAssignmentSession('[{"name":"send_email"}]'));

		$this->assertSame('assignment_approval_pending', $captured['subject']);
	}
}
