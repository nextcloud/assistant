<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use JsonException;
use OCA\Assistant\AppInfo\Application;
use OCP\Security\ICrypto;
use OCP\TaskProcessing\Exception\Exception as TaskProcessingException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;

/**
 * Redaction of personal data as a fixed step around an LLM step, by the Text Anonymizer app
 *
 * Automated workflows (trigger tasks) redact the content they hand to the agent before the agent
 * sees it, instead of leaving it to the model to call a redaction tool. The reversible mode of
 * Text Anonymizer replaces each piece of personal data with a numbered placeholder, e.g. <PERSON_1>,
 * and returns the mapping from the placeholders to the original values. Assistant keeps that
 * mapping, encrypted, for the one run it belongs to, and puts the original values back into the
 * result of the LLM step. The mapping never reaches the model.
 *
 * The redaction task holds the original text as its input and the mapping in its output, so it is
 * deleted from TaskProcessing once the caller has saved its result: takeResult() leaves a successful
 * task in place, and the caller calls deleteTask() after it stored the sealed mapping with its run.
 * Until then, a run that stops in between can take the result again from the same task.
 */
class PiiRedactionService {

	public const TASK_TYPE_ID = 'text_anonymizer:redact_pii';
	/** Prefix of the custom id of the redaction tasks, followed by the key of the run they belong to */
	public const CUSTOM_ID_PREFIX = 'pii-redaction:';
	/**
	 * The language value that makes Text Anonymizer take the language of the text itself.
	 * Older versions do not offer it and would analyze every text as English.
	 */
	public const LANGUAGE_AUTO = 'auto';

	public function __construct(
		private IManager $taskProcessingManager,
		private ICrypto $crypto,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether Text Anonymizer can redact for this user, in the language of each text
	 *
	 * A version that cannot detect the language of a text is not offered: it would analyze every text as
	 * English, and an automated workflow does not know the language of what it hands over.
	 */
	public function isAvailable(?string $userId): bool {
		$taskType = $this->taskProcessingManager->getAvailableTaskTypes(false, $userId)[self::TASK_TYPE_ID] ?? null;
		if ($taskType === null) {
			return false;
		}
		foreach ($taskType['optionalInputShapeEnumValues']['language'] ?? [] as $enumValue) {
			if ($enumValue->getValue() === self::LANGUAGE_AUTO) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Schedule the reversible redaction of a text
	 *
	 * The language is detected by Text Anonymizer from the text itself, see isAvailable().
	 *
	 * @param string $runKey The key of the run the redaction belongs to, to find it again once the task has finished
	 * @return int The id of the scheduled task
	 * @throws InternalException
	 */
	public function scheduleRedaction(string $userId, string $text, string $runKey): int {
		$task = new Task(
			self::TASK_TYPE_ID,
			['input' => $text, 'mode' => 'reversible', 'language' => self::LANGUAGE_AUTO],
			Application::APP_ID,
			$userId,
			self::CUSTOM_ID_PREFIX . $runKey,
		);
		try {
			$this->taskProcessingManager->scheduleTask($task);
		} catch (TaskProcessingException $e) {
			throw new InternalException('The redaction could not be scheduled: ' . $e->getMessage(), 0, $e);
		}
		$taskId = $task->getId();
		if ($taskId === null) {
			throw new InternalException('The redaction task got no id');
		}
		return $taskId;
	}

	/**
	 * Whether a task is a redaction task scheduled by this service
	 *
	 * Static, so that other services can keep such a task out of their paths, e.g. out of notifications,
	 * without depending on this one.
	 */
	public static function isRedactionTask(Task $task): bool {
		return $task->getTaskTypeId() === self::TASK_TYPE_ID
			&& $task->getAppId() === Application::APP_ID
			&& str_starts_with($task->getCustomId() ?? '', self::CUSTOM_ID_PREFIX);
	}

	/**
	 * The key of the run a redaction task belongs to
	 */
	public function getRunKey(Task $task): string {
		return substr($task->getCustomId() ?? '', strlen(self::CUSTOM_ID_PREFIX));
	}

	/**
	 * Take the result of a successful redaction task
	 *
	 * The task is kept: the caller stores the sealed mapping with its run first and then calls deleteTask(),
	 * so a run that stops in between can take the result again. Taking it again yields the same text and
	 * mapping, sealed anew.
	 *
	 * @return array{text: string, sealedMapping: string} The redacted text, to hand to the LLM step, and the
	 *                                                    encrypted mapping, to keep with the run until it is restored
	 * @throws InternalException If the task is not a redaction task, has not finished yet, or did not succeed or
	 *                           has an invalid output. A task that has not finished is left as it is, so its result
	 *                           can be taken once it is there; one that failed or has an invalid output has no result
	 *                           to keep, so it is deleted right away.
	 */
	public function takeResult(Task $task): array {
		if (!self::isRedactionTask($task)) {
			throw new InternalException('Not a redaction task');
		}
		if (!self::isFinished($task)) {
			throw new InternalException('The redaction task has not finished yet');
		}
		try {
			if ($task->getStatus() !== Task::STATUS_SUCCESSFUL) {
				throw new InternalException('The redaction task did not succeed');
			}
			$output = $task->getOutput() ?? [];
			if (!isset($output['output']) || !is_string($output['output'])) {
				throw new InternalException('The redaction task has no redacted text');
			}
			$mapping = $this->parseMapping($output['mapping'] ?? '{}');
			return [
				'text' => $output['output'],
				'sealedMapping' => $this->crypto->encrypt(json_encode($mapping, JSON_THROW_ON_ERROR)),
			];
		} catch (InternalException $e) {
			$this->deleteTask($task);
			throw $e;
		}
	}

	/**
	 * Whether a task has finished: succeeded, failed or was cancelled
	 */
	private static function isFinished(Task $task): bool {
		return in_array($task->getStatus(), [Task::STATUS_SUCCESSFUL, Task::STATUS_FAILED, Task::STATUS_CANCELLED], true);
	}

	/**
	 * Delete a redaction task once its result is saved, or when it failed: its input holds the original
	 * text and its output the mapping
	 */
	public function deleteTask(Task $task): void {
		if (!self::isRedactionTask($task)) {
			return;
		}
		try {
			$this->taskProcessingManager->deleteTask($task);
		} catch (\Exception $e) {
			// Only the task id and the kind of error: the exception's trace can hold the task, and with it the
			// original text, as an argument
			$this->logger->error('The redaction task ' . $task->getId() . ' could not be deleted (' . get_class($e) . '), it keeps the original text and its mapping until the TaskProcessing cleanup removes it');
		}
	}

	/**
	 * Put the original values back into the result of the LLM step
	 *
	 * Each placeholder is replaced once, longest first, so <PERSON_10> is never read as <PERSON_1>, and a value
	 * put back is never searched for placeholders again. A placeholder the model changed, e.g. dropped its
	 * brackets, stays as the model wrote it.
	 *
	 * @param string $sealedMapping The encrypted mapping that takeResult() returned
	 * @throws InternalException If the mapping cannot be decrypted
	 */
	public function restore(string $text, string $sealedMapping): string {
		try {
			$mapping = $this->parseMapping($this->crypto->decrypt($sealedMapping));
		} catch (\Exception $e) {
			throw new InternalException('The mapping of the redaction could not be read', 0, $e);
		}
		if ($mapping === []) {
			return $text;
		}
		return strtr($text, $mapping);
	}

	/**
	 * @return array<string, string>
	 * @throws InternalException
	 */
	private function parseMapping(mixed $json): array {
		if (!is_string($json)) {
			throw new InternalException('The mapping of the redaction is not a text');
		}
		try {
			$mapping = json_decode($json, true, 2, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new InternalException('The mapping of the redaction is not valid JSON', 0, $e);
		}
		if (!is_array($mapping)) {
			throw new InternalException('The mapping of the redaction is not an object');
		}
		$result = [];
		foreach ($mapping as $placeholder => $value) {
			if (!is_string($placeholder) || $placeholder === '' || !is_string($value)) {
				throw new InternalException('The mapping of the redaction holds an invalid entry');
			}
			$result[$placeholder] = $value;
		}
		return $result;
	}
}
