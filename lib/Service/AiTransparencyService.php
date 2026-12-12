<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Server;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\ITaskType;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\ContextAgentInteraction;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use OCP\TaskProcessing\TaskTypes\TextToText;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use OCP\TaskProcessing\TaskTypes\TextToTextChatWithTools;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Tells users and administrators where AI tasks are processed and how they are doing
 *
 * Where a provider processes data is derived from its ID: the providers of the known
 * self-hosted apps (Local large language model, Local Whisper…) are self-hosted, the
 * providers of the OpenAI and LocalAI integration send data to the URL of the service
 * they belong to, and everything else is reported as unknown rather than guessed.
 *
 * @psalm-type AssistantDataProcessingLocation = 'local'|'external'|'unknown'
 */
class AiTransparencyService {

	public const LOCATION_LOCAL = 'local';
	public const LOCATION_EXTERNAL = 'external';
	public const LOCATION_UNKNOWN = 'unknown';

	public const RECENT_TASKS_LIMIT = 10;
	public const USAGE_PERIODS = [7, 30];

	private const OPENAI_APP_ID = 'integration_openai';
	private const OPENAI_DEFAULT_URL = 'https://api.openai.com/v1';

	/**
	 * Apps whose providers run on the Nextcloud server or as an ExApp on infrastructure
	 * the administrator operates. Matched against the start of the provider ID.
	 */
	private const SELF_HOSTED_PROVIDER_APPS = [
		'llm2',
		'stt_whisper2',
		'stt_whisper',
		'text2image_stablediffusion2',
		'text2image_stablediffusion',
		'translate2',
		'context_chat',
		'context_agent',
		Application::APP_ID,
	];

	/**
	 * Providers that hand the data on to the providers of other task types. They are only
	 * as local as the providers they use.
	 */
	private const DELEGATING_PROVIDERS = [
		'context_agent:agent' => [TextToTextChatWithTools::ID],
		'context_agent:agent_multimodal' => ['core:text2text:multimodal-chatwithtools'],
		// the default configuration of the Context Chat backend uses the Nextcloud text generation provider
		'context_chat' => [TextToText::ID],
		Application::APP_ID . '-audio2audio:chat' => [AudioToText::ID, TextToTextChat::ID, 'core:text2speech'],
		Application::APP_ID . '-audio2audio:translate' => [AudioToText::ID, TextToTextTranslate::ID, 'core:text2speech'],
		Application::APP_ID . '-contextagent:audio-interaction' => [AudioToText::ID, ContextAgentInteraction::ID, 'core:text2speech'],
		Application::APP_ID . '-text2sticker' => [TextToImage::ID],
		Application::APP_ID . '-image2text:translate' => ['core:image2text:ocr', TextToTextTranslate::ID],
	];

	/**
	 * Listed first, in this order, as these are what people use the assistant for
	 */
	private const MAIN_TASK_TYPES = [
		ContextAgentInteraction::ID,
		TextToTextChat::ID,
		TextToText::ID,
		TextToTextSummary::ID,
		TextToTextTranslate::ID,
		TextToImage::ID,
		AudioToText::ID,
	];

	/** @var array<string, string>|null */
	private ?array $openAiServiceUrls = null;
	/** @var array<string, string> */
	private array $unavailableTaskTypeNames = [];

	public function __construct(
		private ITaskProcessingManager $taskProcessingManager,
		private IDBConnection $db,
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private IURLGenerator $urlGenerator,
		private ITimeFactory $timeFactory,
		private SessionMapper $sessionMapper,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The AI task types a user can use, with the provider that handles each of them and where it processes the data
	 *
	 * @return list<array{taskTypeId: string, name: string, provider: string, location: AssistantDataProcessingLocation, hosts: list<string>, via: list<string>}>
	 */
	public function getDataProcessing(?string $userId): array {
		$taskTypes = $this->taskProcessingManager->getAvailableTaskTypes(false, $userId);
		$rows = [];
		foreach ($taskTypes as $taskTypeId => $taskType) {
			try {
				$provider = $this->taskProcessingManager->getPreferredProvider($taskTypeId);
			} catch (Throwable) {
				continue;
			}
			$where = $this->getProviderLocation($provider->getId(), array_keys($taskTypes));
			$rows[] = [
				'taskTypeId' => $taskTypeId,
				'name' => $taskType['name'],
				'provider' => $provider->getName(),
				'location' => $where['location'],
				'hosts' => $where['hosts'],
				'via' => $where['via'],
			];
		}
		usort($rows, static function (array $a, array $b): int {
			$aIndex = array_search($a['taskTypeId'], self::MAIN_TASK_TYPES, true);
			$bIndex = array_search($b['taskTypeId'], self::MAIN_TASK_TYPES, true);
			if ($aIndex !== false || $bIndex !== false) {
				return ($aIndex === false ? PHP_INT_MAX : $aIndex) <=> ($bIndex === false ? PHP_INT_MAX : $bIndex);
			}
			return strcasecmp($a['name'], $b['name']);
		});
		return $rows;
	}

	/**
	 * @param list<string> $availableTaskTypeIds
	 * @param list<string> $seenProviderIds providers already looked at, to stop delegation loops
	 * @return array{location: AssistantDataProcessingLocation, hosts: list<string>, via: list<string>}
	 */
	private function getProviderLocation(string $providerId, array $availableTaskTypeIds, array $seenProviderIds = []): array {
		$seenProviderIds[] = $providerId;
		if ($this->providerBelongsTo($providerId, self::OPENAI_APP_ID)) {
			$url = $this->getOpenAiServiceUrl($providerId);
			$result = $url === null
				? ['location' => self::LOCATION_UNKNOWN, 'hosts' => [], 'via' => []]
				: $this->getUrlLocation($url);
		} else {
			$isSelfHosted = false;
			foreach (self::SELF_HOSTED_PROVIDER_APPS as $appId) {
				if ($this->providerBelongsTo($providerId, $appId)) {
					$isSelfHosted = true;
					break;
				}
			}
			$result = ['location' => $isSelfHosted ? self::LOCATION_LOCAL : self::LOCATION_UNKNOWN, 'hosts' => [], 'via' => []];
		}

		foreach ($this->getDelegatedTaskTypes($providerId) as $taskTypeId) {
			if (!in_array($taskTypeId, $availableTaskTypeIds, true)) {
				continue;
			}
			try {
				$delegate = $this->taskProcessingManager->getPreferredProvider($taskTypeId);
			} catch (Throwable) {
				continue;
			}
			if (in_array($delegate->getId(), $seenProviderIds, true)) {
				continue;
			}
			$delegateResult = $this->getProviderLocation($delegate->getId(), $availableTaskTypeIds, $seenProviderIds);
			$result['location'] = $this->leastLocal($result['location'], $delegateResult['location']);
			$result['hosts'] = array_values(array_unique(array_merge($result['hosts'], $delegateResult['hosts'])));
			$result['via'] = array_values(array_unique(array_merge($result['via'], [$delegate->getName()], $delegateResult['via'])));
		}
		return $result;
	}

	/**
	 * @return list<string>
	 */
	private function getDelegatedTaskTypes(string $providerId): array {
		if (isset(self::DELEGATING_PROVIDERS[$providerId])) {
			return self::DELEGATING_PROVIDERS[$providerId];
		}
		if ($this->providerBelongsTo($providerId, 'context_chat')) {
			return self::DELEGATING_PROVIDERS['context_chat'];
		}
		return [];
	}

	private function providerBelongsTo(string $providerId, string $appId): bool {
		if ($providerId === $appId) {
			return true;
		}
		foreach ([':', '-', '_'] as $separator) {
			if (str_starts_with($providerId, $appId . $separator)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param AssistantDataProcessingLocation $a
	 * @param AssistantDataProcessingLocation $b
	 * @return AssistantDataProcessingLocation
	 */
	private function leastLocal(string $a, string $b): string {
		$order = [self::LOCATION_LOCAL => 0, self::LOCATION_UNKNOWN => 1, self::LOCATION_EXTERNAL => 2];
		return $order[$a] >= $order[$b] ? $a : $b;
	}

	/**
	 * The URL of the OpenAI-compatible service a provider of the OpenAI and LocalAI integration talks to
	 *
	 * Recent versions of the integration support several services and put the service ID into the
	 * provider ID; older versions have one service URL. An empty URL means the OpenAI API.
	 */
	private function getOpenAiServiceUrl(string $providerId): ?string {
		if ($this->openAiServiceUrls === null) {
			$this->openAiServiceUrls = [];
			try {
				$services = $this->appConfig->getValueString(self::OPENAI_APP_ID, 'services', '', lazy: true);
				if ($services !== '') {
					$decoded = json_decode($services, true);
					foreach (is_array($decoded) ? $decoded : [] as $service) {
						if (is_array($service) && isset($service['id']) && (is_string($service['id']) || is_int($service['id']))) {
							$url = isset($service['url']) && is_string($service['url']) ? $service['url'] : '';
							$this->openAiServiceUrls[(string)$service['id']] = $url !== '' ? $url : self::OPENAI_DEFAULT_URL;
						}
					}
				} else {
					$url = $this->appConfig->getValueString(self::OPENAI_APP_ID, 'url', '', lazy: true);
					$this->openAiServiceUrls[''] = $url !== '' ? $url : self::OPENAI_DEFAULT_URL;
				}
			} catch (Throwable $e) {
				$this->logger->debug('Could not read the service URL of the OpenAI integration', ['exception' => $e]);
			}
		}
		if (isset($this->openAiServiceUrls[''])) {
			return $this->openAiServiceUrls[''];
		}
		foreach ($this->openAiServiceUrls as $serviceId => $url) {
			if (str_starts_with($providerId, self::OPENAI_APP_ID . '-' . $serviceId . '-')) {
				return $url;
			}
		}
		return null;
	}

	/**
	 * A service on this machine or in a private network is self-hosted, anything else is external
	 *
	 * @return array{location: AssistantDataProcessingLocation, hosts: list<string>, via: list<string>}
	 */
	private function getUrlLocation(string $url): array {
		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host) || $host === '') {
			return ['location' => self::LOCATION_UNKNOWN, 'hosts' => [], 'via' => []];
		}
		$host = strtolower(trim($host, '[]'));
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			$isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
			$location = $isPublic ? self::LOCATION_EXTERNAL : self::LOCATION_LOCAL;
		} else {
			$isLocalName = !str_contains($host, '.') || $host === 'localhost';
			foreach (['.localhost', '.local', '.internal', '.lan', '.home.arpa'] as $suffix) {
				$isLocalName = $isLocalName || str_ends_with($host, $suffix);
			}
			$location = $isLocalName ? self::LOCATION_LOCAL : self::LOCATION_EXTERNAL;
		}
		return ['location' => $location, 'hosts' => [$host], 'via' => []];
	}

	/**
	 * The most recent AI tasks of a user, with a link to the result where the assistant can show it
	 *
	 * Reads the task table directly to get only a few columns of the latest tasks instead of
	 * loading every task of the user with its input and output.
	 *
	 * @return list<array{id: int, taskTypeId: string, name: string, status: int, scheduledAt: ?int, endedAt: ?int, app: string, link: ?string}>
	 */
	public function getRecentUserTasks(string $userId, int $limit = self::RECENT_TASKS_LIMIT): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'type', 'status', 'app_id', 'custom_id', 'scheduled_at', 'ended_at')
			->from('taskprocessing_tasks')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$taskTypes = $this->taskProcessingManager->getAvailableTaskTypes(true, $userId);

		$sessionIds = [];
		foreach ($rows as $row) {
			$sessionId = $this->getChatSessionId((string)$row['app_id'], (string)($row['custom_id'] ?? ''));
			if ($sessionId !== null) {
				$sessionIds[] = $sessionId;
			}
		}
		$existingSessionIds = [];
		if ($sessionIds !== []) {
			foreach ($this->sessionMapper->getUserSessionsByIds($userId, array_values(array_unique($sessionIds))) as $session) {
				$existingSessionIds[] = $session->getId();
			}
		}

		$appNames = [];
		$tasks = [];
		foreach ($rows as $row) {
			$id = (int)$row['id'];
			$taskTypeId = (string)$row['type'];
			$appId = (string)$row['app_id'];
			$sessionId = $this->getChatSessionId($appId, (string)($row['custom_id'] ?? ''));
			$link = null;
			if ($sessionId !== null && in_array($sessionId, $existingSessionIds, true)) {
				$link = $this->urlGenerator->linkToRoute('assistant.assistant.getAssistantStandalonePage', ['sessionId' => $sessionId]);
			} elseif ($appId === Application::APP_ID && isset($taskTypes[$taskTypeId])) {
				// the assistant can only show tasks of the task types it can still run
				$link = $this->urlGenerator->linkToRoute('assistant.assistant.getAssistantTaskResultPage', ['taskId' => $id]);
			}
			$appNames[$appId] ??= $this->getAppName($appId);
			$tasks[] = [
				'id' => $id,
				'taskTypeId' => $taskTypeId,
				'name' => $taskTypes[$taskTypeId]['name'] ?? $this->getUnavailableTaskTypeName($taskTypeId),
				'status' => (int)$row['status'],
				'scheduledAt' => $row['scheduled_at'] !== null ? (int)$row['scheduled_at'] : null,
				'endedAt' => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
				'app' => $appNames[$appId],
				'link' => $link,
			];
		}
		return $tasks;
	}

	private function getChatSessionId(string $appId, string $customId): ?int {
		if ($appId !== Application::APP_ID . ':chatty-llm') {
			return null;
		}
		if (preg_match('/^chatty-(?:llm|title):(\d+)$/', $customId, $matches) !== 1) {
			return null;
		}
		return (int)$matches[1];
	}

	private function getAppName(string $appId): string {
		if ($appId === Application::APP_ID . ':chatty-llm') {
			return $this->l10n->t('Chat with AI');
		}
		// app IDs of tasks can have a suffix, like "assistant:internal"
		$baseAppId = explode(':', $appId, 2)[0];
		if ($baseAppId === '') {
			return $appId;
		}
		try {
			$info = $this->appManager->getAppInfo($baseAppId, false, $this->l10n->getLanguageCode());
		} catch (Throwable) {
			$info = null;
		}
		$name = $info['name'] ?? null;
		return is_string($name) && $name !== '' ? $name : $baseAppId;
	}

	/**
	 * The name of a task type that has no provider, if it is one of the task types of the server
	 *
	 * The task processing manager only knows task types that have a provider, but tasks of other
	 * types can still be waiting, for example after a provider app was disabled.
	 */
	private function getUnavailableTaskTypeName(string $taskTypeId): string {
		if (!str_starts_with($taskTypeId, 'core:')) {
			return $taskTypeId;
		}
		if (isset($this->unavailableTaskTypeNames[$taskTypeId])) {
			return $this->unavailableTaskTypeNames[$taskTypeId];
		}
		$this->unavailableTaskTypeNames[$taskTypeId] = $taskTypeId;
		try {
			$directory = dirname((string)(new \ReflectionClass(TextToText::class))->getFileName());
			foreach (glob($directory . '/*.php') ?: [] as $file) {
				$class = 'OCP\\TaskProcessing\\TaskTypes\\' . basename($file, '.php');
				if (class_exists($class) && is_subclass_of($class, ITaskType::class)
					&& defined($class . '::ID') && constant($class . '::ID') === $taskTypeId) {
					/** @var ITaskType $taskType */
					$taskType = Server::get($class);
					$this->unavailableTaskTypeNames[$taskTypeId] = $taskType->getName();
					break;
				}
			}
		} catch (Throwable $e) {
			$this->logger->debug('Could not get the name of task type ' . $taskTypeId, ['exception' => $e]);
		}
		return $this->unavailableTaskTypeNames[$taskTypeId];
	}

	/**
	 * Task counts, waiting times and runtimes per task type over the last days, and the tasks waiting right now
	 *
	 * Uses two aggregate queries on the task table instead of loading tasks.
	 *
	 * @return array{days: int, taskTypes: list<array{taskTypeId: string, name: string, hasProvider: bool, successful: int, failed: int, cancelled: int, waiting: int, running: int, oldestWaitingAt: ?int, averagePickupSeconds: ?float, averageRuntimeSeconds: ?float}>}
	 */
	public function getUsageStats(int $days): array {
		$since = $this->timeFactory->now()->getTimestamp() - $days * 24 * 60 * 60;

		$qb = $this->db->getQueryBuilder();
		$pickup = 'CASE WHEN ' . $qb->getColumnName('started_at') . ' >= ' . $qb->getColumnName('scheduled_at')
			. ' THEN ' . $qb->getColumnName('started_at') . ' - ' . $qb->getColumnName('scheduled_at') . ' END';
		$runtime = 'CASE WHEN ' . $qb->getColumnName('status') . ' = ' . Task::STATUS_SUCCESSFUL
			. ' AND ' . $qb->getColumnName('ended_at') . ' >= ' . $qb->getColumnName('started_at')
			. ' THEN ' . $qb->getColumnName('ended_at') . ' - ' . $qb->getColumnName('started_at') . ' END';
		$qb->select('type', 'status')
			->selectAlias($qb->func()->count('id'), 'task_count')
			->selectAlias($qb->createFunction('AVG(' . $pickup . ')'), 'avg_pickup')
			->selectAlias($qb->createFunction('AVG(' . $runtime . ')'), 'avg_runtime')
			->from('taskprocessing_tasks')
			->where($qb->expr()->gte('scheduled_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->groupBy('type', 'status');
		$result = $qb->executeQuery();
		$periodRows = $result->fetchAll();
		$result->closeCursor();

		// what is waiting or running right now, whenever it was scheduled
		$qb = $this->db->getQueryBuilder();
		$qb->select('type', 'status')
			->selectAlias($qb->func()->count('id'), 'task_count')
			->selectAlias($qb->func()->min('scheduled_at'), 'oldest_scheduled_at')
			->from('taskprocessing_tasks')
			->where($qb->expr()->in('status', $qb->createNamedParameter([Task::STATUS_SCHEDULED, Task::STATUS_RUNNING], IQueryBuilder::PARAM_INT_ARRAY)))
			->groupBy('type', 'status');
		$result = $qb->executeQuery();
		$queueRows = $result->fetchAll();
		$result->closeCursor();

		$taskTypes = $this->taskProcessingManager->getAvailableTaskTypes(true);
		$stats = [];
		// task types without a provider are not listed by the task processing manager
		$pickupSums = [];
		$runtimeSums = [];
		$init = function (string $taskTypeId) use (&$stats, &$pickupSums, &$runtimeSums, $taskTypes): void {
			if (isset($stats[$taskTypeId])) {
				return;
			}
			$stats[$taskTypeId] = [
				'taskTypeId' => $taskTypeId,
				'name' => $taskTypes[$taskTypeId]['name'] ?? $this->getUnavailableTaskTypeName($taskTypeId),
				'hasProvider' => isset($taskTypes[$taskTypeId]),
				'successful' => 0,
				'failed' => 0,
				'cancelled' => 0,
				'waiting' => 0,
				'running' => 0,
				'oldestWaitingAt' => null,
				'averagePickupSeconds' => null,
				'averageRuntimeSeconds' => null,
			];
			$pickupSums[$taskTypeId] = [0.0, 0];
			$runtimeSums[$taskTypeId] = [0.0, 0];
		};

		foreach ($periodRows as $row) {
			$taskTypeId = (string)$row['type'];
			$status = (int)$row['status'];
			$count = (int)$row['task_count'];
			$init($taskTypeId);
			if ($status === Task::STATUS_SUCCESSFUL) {
				$stats[$taskTypeId]['successful'] += $count;
				if ($row['avg_runtime'] !== null) {
					$runtimeSums[$taskTypeId] = [(float)$row['avg_runtime'] * $count, $count];
				}
			} elseif ($status === Task::STATUS_FAILED) {
				$stats[$taskTypeId]['failed'] += $count;
			} elseif ($status === Task::STATUS_CANCELLED) {
				$stats[$taskTypeId]['cancelled'] += $count;
			}
			if ($row['avg_pickup'] !== null && in_array($status, [Task::STATUS_SUCCESSFUL, Task::STATUS_FAILED, Task::STATUS_RUNNING], true)) {
				$pickupSums[$taskTypeId][0] += (float)$row['avg_pickup'] * $count;
				$pickupSums[$taskTypeId][1] += $count;
			}
		}
		foreach ($queueRows as $row) {
			$taskTypeId = (string)$row['type'];
			$init($taskTypeId);
			if ((int)$row['status'] === Task::STATUS_SCHEDULED) {
				$stats[$taskTypeId]['waiting'] = (int)$row['task_count'];
				$stats[$taskTypeId]['oldestWaitingAt'] = $row['oldest_scheduled_at'] !== null ? (int)$row['oldest_scheduled_at'] : null;
			} else {
				$stats[$taskTypeId]['running'] = (int)$row['task_count'];
			}
		}
		foreach ($stats as $taskTypeId => $_) {
			[$pickupSum, $pickupCount] = $pickupSums[$taskTypeId];
			[$runtimeSum, $runtimeCount] = $runtimeSums[$taskTypeId];
			$stats[$taskTypeId]['averagePickupSeconds'] = $pickupCount > 0 ? round($pickupSum / $pickupCount, 1) : null;
			$stats[$taskTypeId]['averageRuntimeSeconds'] = $runtimeCount > 0 ? round($runtimeSum / $runtimeCount, 1) : null;
		}

		$list = array_values($stats);
		usort($list, static function (array $a, array $b): int {
			$aTotal = $a['successful'] + $a['failed'] + $a['cancelled'] + $a['waiting'] + $a['running'];
			$bTotal = $b['successful'] + $b['failed'] + $b['cancelled'] + $b['waiting'] + $b['running'];
			return $bTotal <=> $aTotal ?: strcasecmp($a['name'], $b['name']);
		});
		return ['days' => $days, 'taskTypes' => $list];
	}
}
