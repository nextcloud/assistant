<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\NotFoundException;
use OCA\Assistant\Service\SetupOverviewService;
use OCP\ITempManager;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SetupOverviewServiceTest extends TestCase {

	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private AssistantService&MockObject $assistantService;
	private ITempManager&MockObject $tempManager;
	private SetupOverviewService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->taskProcessingManager->method('getPreferredProvider')
			->willReturnCallback(function (string $taskTypeId): IProvider {
				$provider = $this->createMock(IProvider::class);
				$provider->method('getName')->willReturn('Provider of ' . $taskTypeId);
				return $provider;
			});
		$this->assistantService = $this->createMock(AssistantService::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->service = new SetupOverviewService(
			$this->taskProcessingManager,
			$this->assistantService,
			$this->tempManager,
			$this->createMock(LoggerInterface::class),
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $enabled
	 * @param array<string, array<string, mixed>> $disabled
	 */
	private function setUpTaskTypes(array $enabled, array $disabled = []): void {
		$this->taskProcessingManager->method('getAvailableTaskTypes')
			->willReturnCallback(static fn (bool $showDisabled = false) => $showDisabled ? array_merge($enabled, $disabled) : $enabled);
	}

	private static function textTaskType(array $inputShape = ['input' => EShapeType::Text], array $enumValues = [], array $defaults = []): array {
		return [
			'name' => 'Task type',
			'inputShape' => array_map(static fn (EShapeType $type) => new ShapeDescriptor('Name', 'Description', $type), $inputShape),
			'inputShapeEnumValues' => $enumValues,
			'inputShapeDefaults' => $defaults,
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function getFeaturesById(): array {
		$features = [];
		foreach ($this->service->getFeatures() as $feature) {
			$features[$feature['id']] = $feature;
		}
		return $features;
	}

	public function testFeatureStatus(): void {
		$this->setUpTaskTypes([
			'core:text2text:chat' => self::textTaskType(),
			'assistant:text2sticker' => self::textTaskType(),
		], [
			'core:audio2text' => self::textTaskType(),
		]);

		$features = $this->getFeaturesById();
		$this->assertSame('ready', $features['chat']['status']);
		$this->assertSame('Provider of core:text2text:chat', $features['chat']['provider']);
		$this->assertSame('disabled', $features['transcription']['status']);
		$this->assertSame('Provider of core:audio2text', $features['transcription']['provider']);
		$this->assertSame('no_provider', $features['image']['status']);
		$this->assertNull($features['image']['provider']);
		$this->assertSame('integration_openai', $features['image']['recommendedApps'][1]['id']);
		// the assistant provides stickers, but they need image generation
		$this->assertSame('no_provider', $features['sticker']['status']);
		$this->assertSame('image', $features['sticker']['requires']);
		$this->assertFalse($features['context_chat']['testable']);
	}

	public function testStartTestSchedulesATaskWithTestInput(): void {
		$this->setUpTaskTypes([
			'core:text2text:chat' => self::textTaskType(['system_prompt' => EShapeType::Text, 'input' => EShapeType::Text, 'history' => EShapeType::ListOfTexts]),
			'core:text2text:translate' => self::textTaskType(
				['input' => EShapeType::Text, 'origin_language' => EShapeType::Enum, 'target_language' => EShapeType::Enum],
				['origin_language' => [new ShapeEnumValue('Detect', 'detect_language')], 'target_language' => [new ShapeEnumValue('German', 'de'), new ShapeEnumValue('English', 'en')]],
				['origin_language' => 'detect_language'],
			),
		]);
		$scheduled = [];
		$this->taskProcessingManager->method('scheduleTask')
			->willReturnCallback(function (Task $task) use (&$scheduled): void {
				$task->setId(count($scheduled) + 1);
				$scheduled[] = $task;
			});

		$this->assertSame(1, $this->service->startTest('core:text2text:chat', 'admin'));
		$this->assertSame(2, $this->service->startTest('core:text2text:translate', 'admin'));

		$this->assertSame(['system_prompt' => '', 'input' => 'Reply with the single word OK.', 'history' => []], $scheduled[0]->getInput());
		$this->assertSame(SetupOverviewService::TEST_APP_ID, $scheduled[0]->getAppId());
		$this->assertSame('admin', $scheduled[0]->getUserId());
		$this->assertSame(['input' => 'Good morning', 'origin_language' => 'detect_language', 'target_language' => 'de'], $scheduled[1]->getInput());
	}

	public function testOnlyReadyFeaturesCanBeTested(): void {
		$this->setUpTaskTypes([], ['core:text2text:chat' => self::textTaskType()]);
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->service->startTest('core:text2text:chat', 'admin');
	}

	public function testUnknownTaskTypesCannotBeTested(): void {
		$this->setUpTaskTypes(['core:text2text:topics' => self::textTaskType()]);
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->service->startTest('core:text2text:topics', 'admin');
	}

	public function testUnsupportedInputShapesCannotBeTested(): void {
		$this->setUpTaskTypes(['core:text2text:chat' => self::textTaskType(['input' => EShapeType::Text, 'file' => EShapeType::Image])]);
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->service->startTest('core:text2text:chat', 'admin');
	}

	public function testEnumWithoutDefaultAndValuesCannotBeTested(): void {
		$this->setUpTaskTypes(['core:text2text:translate' => self::textTaskType(
			['input' => EShapeType::Text, 'target_language' => EShapeType::Enum],
			['target_language' => []],
		)]);
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->service->startTest('core:text2text:translate', 'admin');
	}

	public function testAudioInputIsOneSecondOfSilence(): void {
		$this->setUpTaskTypes(['core:audio2text' => self::textTaskType(['input' => EShapeType::Audio])]);
		$tempFile = sys_get_temp_dir() . '/setup-overview-test.wav';
		$this->tempManager->method('getTemporaryFile')->willReturn($tempFile);
		$this->assistantService->method('storeInputFile')->willReturn(['fileId' => 42, 'filePath' => 'x']);
		$scheduled = [];
		$this->taskProcessingManager->method('scheduleTask')
			->willReturnCallback(function (Task $task) use (&$scheduled): void {
				$task->setId(1);
				$scheduled[] = $task;
			});

		$this->service->startTest('core:audio2text', 'admin');

		$this->assertSame(['input' => 42], $scheduled[0]->getInput());
		$wav = file_get_contents($tempFile);
		$this->assertSame('RIFF', substr($wav, 0, 4));
		$this->assertSame(44 + 16000 * 2, strlen($wav));
		unlink($tempFile);
	}

	public function testFinishedTestIsReportedAndDeleted(): void {
		$task = new Task('core:text2text:chat', ['input' => 'x'], SetupOverviewService::TEST_APP_ID, 'admin');
		$task->setId(7);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput(['output' => 'OK']);
		$this->taskProcessingManager->method('getUserTask')->with(7, 'admin')->willReturn($task);
		$this->taskProcessingManager->expects($this->once())->method('deleteTask')->with($task);

		$this->assertSame(['status' => 'successful', 'error' => null, 'text' => 'OK', 'files' => 0], $this->service->getTestResult(7, 'admin'));
	}

	public function testRunningTestIsNotDeleted(): void {
		$task = new Task('core:text2text:chat', ['input' => 'x'], SetupOverviewService::TEST_APP_ID, 'admin');
		$task->setStatus(Task::STATUS_RUNNING);
		$this->taskProcessingManager->method('getUserTask')->willReturn($task);
		$this->taskProcessingManager->expects($this->never())->method('deleteTask');

		$this->assertSame('running', $this->service->getTestResult(7, 'admin')['status']);
	}

	public function testOtherTasksAreNotTestResults(): void {
		$task = new Task('core:text2text:chat', ['input' => 'x'], 'assistant', 'admin');
		$this->taskProcessingManager->method('getUserTask')->willReturn($task);
		$this->taskProcessingManager->expects($this->never())->method('deleteTask');

		$this->expectException(NotFoundException::class);
		$this->service->getTestResult(7, 'admin');
	}
}
