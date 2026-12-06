<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\TaskProcessing\TextToStickerTaskType;
use OCP\ITempManager;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\ContextAgentInteraction;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use OCP\TaskProcessing\TaskTypes\TextToText;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Setup overview for administrators: which assistant features have a provider, and a quick
 * test of a feature with a real task
 *
 * @psalm-type AssistantSetupFeature = array{id: string, taskTypeId: string, status: 'ready'|'no_provider'|'disabled', provider: ?string, requires: ?string, testable: bool, recommendedApps: list<array{id: string, name: string}>}
 */
class SetupOverviewService {

	public const STATUS_READY = 'ready';
	public const STATUS_NO_PROVIDER = 'no_provider';
	public const STATUS_DISABLED = 'disabled';

	public const TEST_APP_ID = Application::APP_ID . ':setup-test';

	private const CONTEXT_CHAT_TASK_TYPE = 'context_chat:context_chat';

	private const APP_LLM2 = ['id' => 'llm2', 'name' => 'Local large language model'];
	private const APP_OPENAI = ['id' => 'integration_openai', 'name' => 'OpenAI and LocalAI integration'];

	/**
	 * The assistant features in the order they are shown, with the task type they need and the
	 * apps that provide it. App names are product names and are not translated.
	 */
	private const FEATURES = [
		'chat' => ['taskTypeId' => TextToTextChat::ID, 'apps' => [self::APP_LLM2, self::APP_OPENAI]],
		'agent' => ['taskTypeId' => ContextAgentInteraction::ID, 'apps' => [['id' => 'context_agent', 'name' => 'Context Agent']]],
		'text' => ['taskTypeId' => TextToText::ID, 'apps' => [self::APP_LLM2, self::APP_OPENAI]],
		'summary' => ['taskTypeId' => TextToTextSummary::ID, 'apps' => [self::APP_LLM2, self::APP_OPENAI]],
		'translate' => ['taskTypeId' => TextToTextTranslate::ID, 'apps' => [['id' => 'translate2', 'name' => 'Local machine translation'], self::APP_OPENAI]],
		'image' => ['taskTypeId' => TextToImage::ID, 'apps' => [['id' => 'text2image_stablediffusion2', 'name' => 'Local image generation'], self::APP_OPENAI]],
		'sticker' => ['taskTypeId' => TextToStickerTaskType::ID, 'apps' => [['id' => 'text2image_stablediffusion2', 'name' => 'Local image generation'], self::APP_OPENAI]],
		'transcription' => ['taskTypeId' => AudioToText::ID, 'apps' => [['id' => 'stt_whisper2', 'name' => 'Local speech-to-text'], self::APP_OPENAI]],
		'context_chat' => ['taskTypeId' => self::CONTEXT_CHAT_TASK_TYPE, 'apps' => [['id' => 'context_chat', 'name' => 'Context Chat'], ['id' => 'context_chat_backend', 'name' => 'Context Chat Backend']]],
	];

	/**
	 * Features that only work if another one works. The assistant registers the sticker
	 * provider itself, but it needs an image generation provider.
	 */
	private const REQUIRES = [
		'sticker' => 'image',
	];

	/**
	 * Context Chat answers from indexed documents, a test task without any would not tell much
	 */
	private const NOT_TESTABLE = ['context_chat'];

	public function __construct(
		private ITaskProcessingManager $taskProcessingManager,
		private AssistantService $assistantService,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<AssistantSetupFeature>
	 */
	public function getFeatures(): array {
		$enabled = $this->taskProcessingManager->getAvailableTaskTypes();
		$all = $this->taskProcessingManager->getAvailableTaskTypes(true);

		$features = [];
		foreach (self::FEATURES as $id => $feature) {
			$taskTypeId = $feature['taskTypeId'];
			if (isset($enabled[$taskTypeId])) {
				$status = self::STATUS_READY;
			} elseif (isset($all[$taskTypeId])) {
				$status = self::STATUS_DISABLED;
			} else {
				$status = self::STATUS_NO_PROVIDER;
			}
			$provider = null;
			if ($status !== self::STATUS_NO_PROVIDER) {
				try {
					$provider = $this->taskProcessingManager->getPreferredProvider($taskTypeId)->getName();
				} catch (Throwable) {
				}
			}
			$features[$id] = [
				'id' => $id,
				'taskTypeId' => $taskTypeId,
				'status' => $status,
				'provider' => $provider,
				'requires' => null,
				'testable' => !in_array($id, self::NOT_TESTABLE, true),
				'recommendedApps' => array_map(static fn (array $app) => $app, $feature['apps']),
			];
		}
		foreach (self::REQUIRES as $id => $requiredId) {
			if ($features[$id]['status'] === self::STATUS_READY && $features[$requiredId]['status'] !== self::STATUS_READY) {
				$features[$id]['status'] = self::STATUS_NO_PROVIDER;
				$features[$id]['requires'] = $requiredId;
			}
		}
		return array_values($features);
	}

	/**
	 * Schedule a small real task of a feature's task type for the given administrator
	 *
	 * @return int the ID of the scheduled task
	 * @throws BadRequestException if the task type cannot be tested
	 * @throws \OCP\TaskProcessing\Exception\Exception|\OCP\TaskProcessing\Exception\PreConditionNotMetException|\OCP\TaskProcessing\Exception\ValidationException|\OCP\TaskProcessing\Exception\UnauthorizedException
	 */
	public function startTest(string $taskTypeId, string $userId): int {
		$testable = array_filter(
			$this->getFeatures(),
			static fn (array $feature) => $feature['taskTypeId'] === $taskTypeId && $feature['testable'] && $feature['status'] === self::STATUS_READY,
		);
		$taskTypes = $this->taskProcessingManager->getAvailableTaskTypes(false, $userId);
		if ($testable === [] || !isset($taskTypes[$taskTypeId])) {
			throw new BadRequestException('This feature cannot be tested');
		}

		$input = $this->buildTestInput($taskTypeId, $taskTypes[$taskTypeId], $userId);
		$task = new Task($taskTypeId, $input, self::TEST_APP_ID, $userId, 'setup-test');
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (Throwable $e) {
			$this->deleteTestFiles($input, $userId);
			throw $e;
		}
		return (int)$task->getId();
	}

	/**
	 * The state of a test task. Once it has finished, the task and its test file are deleted.
	 *
	 * @return array{status: 'scheduled'|'running'|'successful'|'failed'|'cancelled', error: ?string, text: ?string, files: int}
	 * @throws NotFoundException if the task is not a test task of this user
	 */
	public function getTestResult(int $taskId, string $userId): array {
		$task = $this->getTestTask($taskId, $userId);
		$status = match ($task->getStatus()) {
			Task::STATUS_SCHEDULED, Task::STATUS_UNKNOWN => 'scheduled',
			Task::STATUS_RUNNING => 'running',
			Task::STATUS_SUCCESSFUL => 'successful',
			Task::STATUS_FAILED => 'failed',
			default => 'cancelled',
		};
		$result = ['status' => $status, 'error' => null, 'text' => null, 'files' => 0];
		if (in_array($status, ['scheduled', 'running'], true)) {
			return $result;
		}

		if ($status === 'failed') {
			$result['error'] = $task->getUserFacingErrorMessage() ?: $task->getErrorMessage();
		}
		foreach ($task->getOutput() ?? [] as $value) {
			if (is_string($value) && $result['text'] === null) {
				$result['text'] = mb_strlen($value) > 200 ? (mb_substr($value, 0, 200) . '…') : $value;
			} elseif (is_int($value)) {
				$result['files']++;
			} elseif (is_array($value)) {
				$result['files'] += count(array_filter($value, 'is_int'));
			}
		}
		$this->cleanUp($task, $userId);
		return $result;
	}

	/**
	 * Cancel a test that takes too long and delete it
	 *
	 * @throws NotFoundException if the task is not a test task of this user
	 */
	public function cancelTest(int $taskId, string $userId): void {
		$task = $this->getTestTask($taskId, $userId);
		try {
			$this->taskProcessingManager->cancelTask($taskId);
		} catch (Throwable $e) {
			$this->logger->debug('Could not cancel the setup test task', ['exception' => $e]);
		}
		$this->cleanUp($task, $userId);
	}

	/**
	 * @throws NotFoundException
	 */
	private function getTestTask(int $taskId, string $userId): Task {
		try {
			$task = $this->taskProcessingManager->getUserTask($taskId, $userId);
		} catch (Throwable) {
			throw new NotFoundException('Test not found');
		}
		if ($task->getAppId() !== self::TEST_APP_ID) {
			throw new NotFoundException('Test not found');
		}
		return $task;
	}

	private function cleanUp(Task $task, string $userId): void {
		$this->deleteTestFiles($task->getInput(), $userId);
		try {
			$this->taskProcessingManager->deleteTask($task);
		} catch (Throwable $e) {
			$this->logger->warning('Could not delete the setup test task', ['exception' => $e]);
		}
	}

	/**
	 * The input of a test task: a short prompt for text slots, a second of silence for audio
	 * slots, the provider's default or first value for enums
	 *
	 * @param array{inputShape: ShapeDescriptor[], inputShapeEnumValues: ShapeEnumValue[][], inputShapeDefaults: array<array-key, numeric|string>, ...} $taskType
	 * @return array<string, mixed>
	 * @throws BadRequestException
	 */
	private function buildTestInput(string $taskTypeId, array $taskType, string $userId): array {
		$input = [];
		foreach ($taskType['inputShape'] as $key => $shape) {
			$default = $taskType['inputShapeDefaults'][$key] ?? null;
			switch ($shape->getShapeType()) {
				case EShapeType::Text:
					$input[$key] = $default ?? $this->getTestText($taskTypeId, (string)$key);
					break;
				case EShapeType::Number:
					$input[$key] = $default ?? ($key === 'numberOfImages' ? 1 : 0);
					break;
				case EShapeType::Enum:
					$values = $taskType['inputShapeEnumValues'][$key] ?? [];
					if ($default === null && $values === []) {
						throw new BadRequestException('This feature cannot be tested');
					}
					$input[$key] = $default ?? $values[0]->getValue();
					break;
				case EShapeType::ListOfTexts:
				case EShapeType::ListOfNumbers:
					$input[$key] = [];
					break;
				case EShapeType::Audio:
					$input[$key] = $this->createSilentAudioFile($userId);
					break;
				default:
					throw new BadRequestException('This feature cannot be tested');
			}
		}
		return $input;
	}

	private function getTestText(string $taskTypeId, string $key): string {
		if ($key !== 'input' && $key !== 'prompt') {
			// system prompts, conversation tokens, tool definitions…
			return '';
		}
		return match ($taskTypeId) {
			TextToImage::ID, TextToStickerTaskType::ID => 'A small red circle on a white background',
			TextToTextTranslate::ID => 'Good morning',
			TextToTextSummary::ID => 'The weather was sunny for most of the week. On Friday it rained, so the team moved the summer party to the following Monday.',
			default => 'Reply with the single word OK.',
		};
	}

	/**
	 * Store one second of silence as a WAV file in the assistant folder of the user
	 */
	private function createSilentAudioFile(string $userId): int {
		$sampleRate = 16000;
		$data = str_repeat("\0\0", $sampleRate);
		$wav = 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVE'
			. 'fmt ' . pack('VvvVVvv', 16, 1, 1, $sampleRate, $sampleRate * 2, 2, 16)
			. 'data' . pack('V', strlen($data)) . $data;
		$tempFile = $this->tempManager->getTemporaryFile('.wav');
		if ($tempFile === false) {
			throw new \RuntimeException('Could not create a temporary file');
		}
		file_put_contents($tempFile, $wav);
		return $this->assistantService->storeInputFile($userId, $tempFile, 'setup-test.wav')['fileId'];
	}

	/**
	 * @param array<array-key, mixed> $input
	 */
	private function deleteTestFiles(array $input, string $userId): void {
		foreach ($input as $value) {
			if (!is_int($value)) {
				continue;
			}
			try {
				$file = $this->assistantService->getUserFile($userId, $value);
				if ($file !== null && str_ends_with($file->getName(), 'setup-test.wav')) {
					$file->delete();
				}
			} catch (Throwable $e) {
				$this->logger->warning('Could not delete the setup test file', ['exception' => $e]);
			}
		}
	}
}
