<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ResearchJob;
use OCA\Assistant\Db\ResearchJobMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use Psr\Log\LoggerInterface;

/**
 * Runs a research in the background: plans search queries, reads the matching files and writes a report
 * with numbered sources to the user's Assistant folder. Every step is a normal task processing task run
 * as the user, so only files the user can read are used.
 */
class ResearchRunner {
	public const REPORT_FOLDER = 'Research';
	// defaults of the app config values research_max_steps, research_max_files and research_max_duration
	public const DEFAULT_MAX_STEPS = 5;
	public const DEFAULT_MAX_FILES = 8;
	public const DEFAULT_MAX_DURATION = 30 * 60;
	// the app ID of the chat tasks of a research, which asks the chat model twice: to plan and to write
	public const TASK_APP_ID = Application::APP_ID . ':research';
	public const MODEL_CALLS = 2;
	// characters read from each file
	private const MAX_EXCERPT_LENGTH = 6000;
	private const MIN_KEYWORD_LENGTH = 3;
	private const READABLE_MIME_TYPES = [
		'text/plain',
		'text/markdown',
		'text/rtf',
		'application/pdf',
		'application/msword',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.oasis.opendocument.text',
	];

	private const PLAN_INSTRUCTIONS = 'You plan a research in the files of a user. Reply only with JSON in this form: '
		. '{"title": "<short title of the report>", "queries": ["<search query>"]}. '
		. 'Give between 1 and %d short search queries of a few keywords each that find the documents the request needs. '
		. 'Write the title in the language of the request.';
	private const WRITE_INSTRUCTIONS = 'You write a research report in Markdown for the request of the user, '
		. 'using only the numbered sources given with it, which are excerpts of the user\'s files. '
		. 'Start with a title and a short summary, then structure the report with sections. '
		. 'Cite the sources by their number in square brackets, like [1], and only cite the given sources. '
		. 'If the sources do not cover a part of the request, say so instead of making something up. '
		. 'Do not add a list of the sources, it is added automatically. Write in the language of the request.';

	public function __construct(
		private ResearchJobMapper $researchJobMapper,
		private ChatService $chatService,
		private AssistantService $assistantService,
		private TaskProcessingService $taskProcessingService,
		private NotificationService $notificationService,
		private IRootFolder $rootFolder,
		private IAppConfig $appConfig,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
		private IFactory $l10nFactory,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	public function run(int $jobId): void {
		try {
			$job = $this->researchJobMapper->findById($jobId);
		} catch (DoesNotExistException) {
			// deleted with its chat session
			return;
		}
		if ($job->getStatus() !== ResearchJob::STATUS_SCHEDULED) {
			return;
		}
		$l10n = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($this->userManager->get($job->getUserId())));
		$deadline = $this->timeFactory->now()->getTimestamp() + $this->getLimit('research_max_duration', self::DEFAULT_MAX_DURATION);
		try {
			$this->advance($job, ResearchJob::STATUS_PLANNING, $deadline);
			[$title, $queries] = $this->plan($job);
			$job->setTitle($title);
			$job->setQueries(json_encode($queries, JSON_THROW_ON_ERROR));

			$this->advance($job, ResearchJob::STATUS_SEARCHING, $deadline);
			$sources = $this->gather($job, $queries, $deadline);
			$job->setSourceCount(count($sources));
			if ($sources === []) {
				throw new ResearchEndedException(ResearchJob::ERROR_NO_SOURCES);
			}

			$this->advance($job, ResearchJob::STATUS_WRITING, $deadline);
			$report = $this->write($job, $sources);

			$this->checkActive($job, $deadline);
			$file = $this->saveReport($job, $report, $sources, $l10n);
			$job->setReportFileId($file->getId());
			$this->advance($job, ResearchJob::STATUS_SUCCEEDED, $deadline);
		} catch (ResearchEndedException $e) {
			if ($e->errorCode !== null) {
				$this->fail($job, $e->errorCode, $l10n);
			}
			return;
		} catch (\Exception $e) {
			$this->logger->error('Research ' . $jobId . ' of user ' . $job->getUserId() . ' failed', ['exception' => $e]);
			$this->fail($job, null, $l10n);
			return;
		}
		$link = $this->urlGenerator->linkToRouteAbsolute('files.View.showFile', ['fileid' => $file->getId()]);
		$this->finish($job, $l10n->t('The report is ready: [%1$s](%2$s)', [$file->getName(), $link]));
	}

	/**
	 * Moves the job to its next step, unless it was stopped, deleted or ran out of time
	 */
	private function advance(ResearchJob $job, string $status, int $deadline): void {
		$this->checkActive($job, $deadline);
		$job->setStatus($status);
		$job->setUpdatedAt($this->timeFactory->now()->getTimestamp());
		$this->researchJobMapper->update($job);
	}

	private function checkActive(ResearchJob $job, int $deadline): void {
		try {
			$stored = $this->researchJobMapper->findById($job->getId());
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			// deleted with its chat session
			throw new ResearchEndedException();
		}
		if ($stored->getStatus() === ResearchJob::STATUS_STOPPED) {
			// the stop request already answered in the chat
			throw new ResearchEndedException();
		}
		if ($this->timeFactory->now()->getTimestamp() > $deadline) {
			throw new ResearchEndedException(ResearchJob::ERROR_TIME_LIMIT);
		}
	}

	/**
	 * @return array{0: string, 1: non-empty-list<string>}
	 */
	private function plan(ResearchJob $job): array {
		$maxSteps = $this->getLimit('research_max_steps', self::DEFAULT_MAX_STEPS);
		$output = $this->runChatTask($job, sprintf(self::PLAN_INSTRUCTIONS, $maxSteps), $job->getPrompt());
		// models like to wrap JSON in a code block
		$start = strpos($output, '{');
		$end = strrpos($output, '}');
		$plan = $start !== false && $end !== false ? json_decode(substr($output, $start, $end - $start + 1), true) : null;

		$title = is_array($plan) && is_string($plan['title'] ?? null) ? trim($plan['title']) : '';
		$queries = is_array($plan) && is_array($plan['queries'] ?? null) ? $plan['queries'] : [];
		$queries = array_slice(array_values(array_unique(array_filter(array_map(
			static fn ($query) => is_string($query) ? trim($query) : '',
			$queries,
		)))), 0, $maxSteps);
		return [
			mb_substr($title !== '' ? $title : $this->chatService->truncateTitle($job->getPrompt()), 0, 256),
			$queries !== [] ? $queries : [$job->getPrompt()],
		];
	}

	/**
	 * Finds the files matching the queries and reads their text
	 *
	 * @param list<string> $queries
	 * @return list<array{file: File, text: string}>
	 */
	private function gather(ResearchJob $job, array $queries, int $deadline): array {
		$maxFiles = $this->getLimit('research_max_files', self::DEFAULT_MAX_FILES);
		$reportFolderPath = $this->assistantService->getAssistantDataSubfolder($job->getUserId(), self::REPORT_FOLDER)->getPath() . '/';
		$sources = [];
		foreach ($queries as $query) {
			$this->checkActive($job, $deadline);
			foreach ($this->searchFiles($job->getUserId(), $query) as $file) {
				if (count($sources) >= $maxFiles) {
					return array_values($sources);
				}
				// earlier reports are not sources
				if (isset($sources[$file->getId()]) || str_starts_with($file->getPath(), $reportFolderPath)) {
					continue;
				}
				try {
					$text = trim($this->assistantService->parseTextFromFile($job->getUserId(), fileId: $file->getId()));
				} catch (\Exception $e) {
					$this->logger->debug('Research could not read file ' . $file->getId(), ['exception' => $e]);
					continue;
				}
				if ($text !== '') {
					$sources[$file->getId()] = ['file' => $file, 'text' => mb_substr($text, 0, self::MAX_EXCERPT_LENGTH)];
				}
			}
		}
		return array_values($sources);
	}

	/**
	 * Searches the names of the user's documents for the keywords of the query, the files matching the most keywords first
	 *
	 * @return list<File>
	 */
	private function searchFiles(string $userId, string $query): array {
		$keywords = array_unique(array_filter(
			preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [],
			static fn (string $keyword) => mb_strlen($keyword) >= self::MIN_KEYWORD_LENGTH,
		));
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$files = [];
		$matches = [];
		foreach ($keywords as $keyword) {
			foreach ($userFolder->search($keyword) as $node) {
				if ($node instanceof File && in_array($node->getMimetype(), self::READABLE_MIME_TYPES, true)) {
					$files[$node->getId()] = $node;
					$matches[$node->getId()] = ($matches[$node->getId()] ?? 0) + 1;
				}
			}
		}
		arsort($matches);
		return array_map(static fn (int $fileId) => $files[$fileId], array_keys($matches));
	}

	/**
	 * @param list<array{file: File, text: string}> $sources
	 */
	private function write(ResearchJob $job, array $sources): string {
		$input = 'Request: ' . $job->getPrompt() . "\n\nSources:";
		foreach ($sources as $index => $source) {
			$input .= "\n\n[" . ($index + 1) . '] ' . $source['file']->getName() . "\n" . $source['text'];
		}
		$report = $this->runChatTask($job, self::WRITE_INSTRUCTIONS, $input);
		if ($report === '') {
			throw new \RuntimeException('The report is empty');
		}
		return $report;
	}

	/**
	 * Saves the report with a list of links to its sources, which the model cannot make up
	 *
	 * @param list<array{file: File, text: string}> $sources
	 */
	private function saveReport(ResearchJob $job, string $report, array $sources, IL10N $l10n): File {
		$report .= "\n\n## " . $l10n->t('Sources') . "\n";
		foreach ($sources as $index => $source) {
			$link = $this->urlGenerator->linkToRouteAbsolute('files.View.showFile', ['fileid' => $source['file']->getId()]);
			$report .= "\n" . ($index + 1) . '. [' . $source['file']->getName() . '](' . $link . ')';
		}
		$folder = $this->assistantService->getAssistantDataSubfolder($job->getUserId(), self::REPORT_FOLDER);
		$name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', (string)$job->getTitle()) ?? '');
		if ($name === '' || $name[0] === '.') {
			$name = $l10n->t('Research report');
		}
		return $folder->newFile($folder->getNonExistingName(mb_substr($name, 0, 100) . '.md'), $report . "\n");
	}

	private function runChatTask(ResearchJob $job, string $instructions, string $input): string {
		$task = new Task(
			TextToTextChat::ID,
			['system_prompt' => $instructions, 'input' => $input, 'history' => []],
			self::TASK_APP_ID,
			$job->getUserId(),
			'research:' . $job->getId(),
		);
		$output = $this->taskProcessingService->runTaskProcessingTask($task);
		return trim((string)($output['output'] ?? ''));
	}

	/**
	 * @param ResearchJob::ERROR_*|null $errorCode
	 */
	private function fail(ResearchJob $job, ?string $errorCode, IL10N $l10n): void {
		$job->setStatus(ResearchJob::STATUS_FAILED);
		$job->setErrorCode($errorCode);
		$job->setUpdatedAt($this->timeFactory->now()->getTimestamp());
		$this->researchJobMapper->update($job);
		$this->finish($job, match ($errorCode) {
			ResearchJob::ERROR_NO_SOURCES => $l10n->t('I could not find any of your files that match this request, so there is no report.'),
			ResearchJob::ERROR_TIME_LIMIT => $l10n->t('The research took too long and was stopped.'),
			null => $l10n->t('The research failed. Reach out to your system administrator if this issue persists.'),
		});
	}

	/**
	 * Answers in the chat and notifies the user, who might have closed the page
	 */
	private function finish(ResearchJob $job, string $message): void {
		try {
			$this->chatService->createMessage($job->getUserId(), $job->getSessionId(), Message::ROLE_ASSISTANT, $message);
		} catch (BadRequestException|InternalException|NotFoundException|UnauthorizedException $e) {
			$this->logger->warning('Could not add the result of research ' . $job->getId() . ' to the chat', ['exception' => $e]);
		}
		$this->notificationService->sendResearchNotification($job);
	}

	private function getLimit(string $key, int $default): int {
		return max(1, $this->appConfig->getValueInt(Application::APP_ID, $key, $default, lazy: true));
	}
}
