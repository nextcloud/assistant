<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\PiiRedactionService;
use OCP\Security\ICrypto;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class PiiRedactionServiceTest extends TestCase {

	private IManager&MockObject $taskProcessingManager;
	private LoggerInterface&MockObject $logger;
	private PiiRedactionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $value) => 'enc:' . strrev($value));
		$crypto->method('decrypt')->willReturnCallback(fn (string $value) => strrev(substr($value, 4)));
		$this->service = new PiiRedactionService($this->taskProcessingManager, $crypto, $this->logger);
	}

	private function redactionTask(int $status = Task::STATUS_SUCCESSFUL, ?array $output = null, string $runKey = 'run-7'): Task {
		$task = new Task(PiiRedactionService::TASK_TYPE_ID, ['input' => 'x', 'mode' => 'reversible'], Application::APP_ID, 'alice', PiiRedactionService::CUSTOM_ID_PREFIX . $runKey);
		$task->setId(42);
		$task->setStatus($status);
		$task->setOutput($output);
		return $task;
	}

	/**
	 * @param list<string> $languages The values of the language input the provider offers
	 */
	private function offerTaskType(array $languages): void {
		$this->taskProcessingManager->method('getAvailableTaskTypes')
			->with(false, 'alice')
			->willReturn([
				'core:text2text' => [],
				PiiRedactionService::TASK_TYPE_ID => [
					'optionalInputShapeEnumValues' => [
						'language' => array_map(fn (string $value) => new ShapeEnumValue($value, $value), $languages),
					],
				],
			]);
	}

	public function testIsAvailableWhenTheProviderDetectsTheLanguage(): void {
		$this->offerTaskType(['auto', 'en', 'de']);
		$this->assertTrue($this->service->isAvailable('alice'));
	}

	public function testIsNotAvailableWhenTheProviderCannotDetectTheLanguage(): void {
		// Text Anonymizer before automatic detection: every text would be analyzed as English
		$this->offerTaskType(['en', 'de']);
		$this->assertFalse($this->service->isAvailable('alice'));
	}

	public function testIsNotAvailableWithoutTheTaskType(): void {
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn(['core:text2text' => []]);
		$this->assertFalse($this->service->isAvailable('alice'));
	}

	public function testScheduleRedactionSchedulesTheReversibleModeWithAutomaticLanguage(): void {
		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->willReturnCallback(function (Task $task): void {
				$this->assertSame(PiiRedactionService::TASK_TYPE_ID, $task->getTaskTypeId());
				$this->assertSame(['input' => 'Call Anna.', 'mode' => 'reversible', 'language' => 'auto'], $task->getInput());
				$this->assertSame(Application::APP_ID, $task->getAppId());
				$this->assertSame('alice', $task->getUserId());
				$this->assertSame('pii-redaction:run-7', $task->getCustomId());
				$task->setId(42);
			});
		$this->assertSame(42, $this->service->scheduleRedaction('alice', 'Call Anna.', 'run-7'));
	}

	public function testRecognizesItsTasksAndTheirRunKey(): void {
		$task = $this->redactionTask();
		$this->assertTrue($this->service->isRedactionTask($task));
		$this->assertSame('run-7', $this->service->getRunKey($task));

		$other = new Task(PiiRedactionService::TASK_TYPE_ID, ['input' => 'x'], 'other_app', 'alice', 'pii-redaction:run-7');
		$this->assertFalse($this->service->isRedactionTask($other));
	}

	public function testTakeResultSealsTheMappingAndKeepsTheTask(): void {
		$task = $this->redactionTask(output: [
			'output' => 'Call <PERSON_1> at <PHONE_NUMBER_1>.',
			'mapping' => '{"<PERSON_1>": "Anna Müller", "<PHONE_NUMBER_1>": "+49 30 1234567"}',
		]);
		// The caller deletes it once the sealed mapping is stored with its run
		$this->taskProcessingManager->expects($this->never())->method('deleteTask');

		$result = $this->service->takeResult($task);

		$this->assertSame('Call <PERSON_1> at <PHONE_NUMBER_1>.', $result['text']);
		$this->assertStringNotContainsString('Anna', $result['sealedMapping']);
		$this->assertSame(
			'Anna Müller will call back at +49 30 1234567.',
			$this->service->restore('<PERSON_1> will call back at <PHONE_NUMBER_1>.', $result['sealedMapping']),
		);
	}

	public function testTakeResultCanBeTakenAgainAfterAStop(): void {
		$task = $this->redactionTask(output: ['output' => 'Call <PERSON_1>.', 'mapping' => '{"<PERSON_1>": "Anna"}']);
		$first = $this->service->takeResult($task);
		// The run stopped before it stored the result: the task is still there to take it from
		$second = $this->service->takeResult($task);
		$this->assertSame($first['text'], $second['text']);
		$this->assertSame('Hi Anna', $this->service->restore('Hi <PERSON_1>', $second['sealedMapping']));
	}

	public function testDeleteTaskDeletesARedactionTask(): void {
		$task = $this->redactionTask(output: ['output' => 'Call <PERSON_1>.', 'mapping' => '{"<PERSON_1>": "Anna"}']);
		$this->taskProcessingManager->expects($this->once())->method('deleteTask')->with($task);
		$this->service->deleteTask($task);
	}

	public function testTakeResultOfAnotherTaskThrowsAndDeletesNothing(): void {
		$this->taskProcessingManager->expects($this->never())->method('deleteTask');
		$this->expectException(InternalException::class);
		$this->service->takeResult(new Task('core:text2text', ['input' => 'x'], Application::APP_ID, 'alice'));
	}

	public function testTakeResultWithoutMappingRestoresNothing(): void {
		$task = $this->redactionTask(output: ['output' => 'Nothing personal.']);
		$result = $this->service->takeResult($task);
		$this->assertSame('Nothing personal.', $this->service->restore('Nothing personal.', $result['sealedMapping']));
	}

	public function testTakeResultOfAFailedTaskThrowsAndStillDeletesIt(): void {
		$task = $this->redactionTask(status: Task::STATUS_FAILED);
		$this->taskProcessingManager->expects($this->once())->method('deleteTask')->with($task);
		$this->expectException(InternalException::class);
		$this->service->takeResult($task);
	}

	public function testTakeResultWithAnInvalidMappingThrowsAndStillDeletesIt(): void {
		$task = $this->redactionTask(output: ['output' => 'Call <PERSON_1>.', 'mapping' => '{"<PERSON_1>": ["Anna"]}']);
		$this->taskProcessingManager->expects($this->once())->method('deleteTask')->with($task);
		$this->expectException(InternalException::class);
		$this->service->takeResult($task);
	}

	public function testAFailedDeletionIsLoggedWithoutTheContent(): void {
		$task = $this->redactionTask(output: ['output' => 'Call <PERSON_1>.', 'mapping' => '{"<PERSON_1>": "Anna"}']);
		$this->taskProcessingManager->method('deleteTask')->willThrowException(new \OCP\DB\Exception('database is gone'));
		$this->logger->expects($this->once())
			->method('error')
			->willReturnCallback(function (string $message, array $context = []): void {
				$this->assertStringContainsString('42', $message);
				$this->assertStringContainsString('OCP\\DB\\Exception', $message);
				$this->assertStringNotContainsString('Anna', $message);
				// No exception object: its trace can hold the task, and with it the original text
				$this->assertSame([], $context);
			});
		$this->service->deleteTask($task);
	}

	/**
	 * @return list<array{int}>
	 */
	public static function unfinishedStatuses(): array {
		return [[Task::STATUS_SCHEDULED], [Task::STATUS_RUNNING], [Task::STATUS_UNKNOWN]];
	}

	/**
	 * @dataProvider unfinishedStatuses
	 */
	#[DataProvider('unfinishedStatuses')]
	public function testTakeResultOfATaskThatHasNotFinishedKeepsIt(int $status): void {
		$task = $this->redactionTask(status: $status);
		// Its result is still to come: deleting it now would lose it
		$this->taskProcessingManager->expects($this->never())->method('deleteTask');
		$this->expectException(InternalException::class);
		$this->service->takeResult($task);
	}

	public function testTakeResultOfACancelledTaskDeletesIt(): void {
		$task = $this->redactionTask(status: Task::STATUS_CANCELLED);
		$this->taskProcessingManager->expects($this->once())->method('deleteTask')->with($task);
		$this->expectException(InternalException::class);
		$this->service->takeResult($task);
	}

	public function testDeleteTaskLeavesOtherTasksAlone(): void {
		$this->taskProcessingManager->expects($this->never())->method('deleteTask');
		$this->service->deleteTask(new Task('core:text2text', ['input' => 'x'], Application::APP_ID, 'alice'));
	}

	public function testRestoreReplacesTheLongestPlaceholderFirstAndOnlyOnce(): void {
		$mapping = [];
		for ($i = 1; $i <= 10; $i++) {
			$mapping["<PERSON_$i>"] = "Person $i";
		}
		// A value that looks like a placeholder is not replaced again
		$mapping['<PERSON_1>'] = '<PERSON_2>';
		$sealed = $this->service->takeResult($this->redactionTask(output: [
			'output' => '',
			'mapping' => json_encode($mapping),
		]))['sealedMapping'];

		$this->assertSame('<PERSON_2> and Person 10', $this->service->restore('<PERSON_1> and <PERSON_10>', $sealed));
	}

	public function testRestoreLeavesAPlaceholderTheModelChanged(): void {
		$sealed = $this->service->takeResult($this->redactionTask(output: [
			'output' => '',
			'mapping' => '{"<PERSON_1>": "Anna"}',
		]))['sealedMapping'];
		$this->assertSame('PERSON_1 said hi', $this->service->restore('PERSON_1 said hi', $sealed));
	}

	public function testRestoreWithAnUnreadableMappingThrows(): void {
		$this->expectException(InternalException::class);
		$this->service->restore('<PERSON_1>', 'enc:not json');
	}
}
