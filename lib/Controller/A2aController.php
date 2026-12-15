<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\Service\A2a\A2aException;
use OCA\Assistant\Service\A2a\A2aTaskService;
use OCA\Assistant\Service\A2a\AgentCardService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use Psr\Log\LoggerInterface;

/**
 * The Agent2Agent (A2A) protocol server, JSON-RPC binding.
 *
 * Remote agents authenticate as the user they act for, with an app password. The endpoints are
 * plain app routes rather than OCS ones because A2A clients do not send the OCS-APIRequest header.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class A2aController extends Controller {

	public const VERSION_HEADER = 'A2A-Version';
	/** A blocking SendMessage holds a PHP worker until the reply is there, so it is limited more strictly than the other methods */
	public const SEND_MESSAGE_LIMIT = 20;
	public const SEND_MESSAGE_LIMIT_PERIOD = 60;

	public function __construct(
		string $appName,
		IRequest $request,
		private AgentCardService $agentCardService,
		private A2aTaskService $a2aTaskService,
		private ITimeFactory $timeFactory,
		private ISession $session,
		private IUserSession $userSession,
		private ILimiter $limiter,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The public agent card, also served at /.well-known/agent-card.json
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function getAgentCard(): JSONResponse {
		if (!$this->agentCardService->isEnabled()) {
			return new JSONResponse(['message' => 'The Agent2Agent protocol is not enabled'], Http::STATUS_NOT_FOUND);
		}
		return new JSONResponse($this->agentCardService->getAgentCard());
	}

	/**
	 * The JSON-RPC endpoint, all A2A methods are posted here
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function rpc(): JSONResponse {
		$id = null;
		try {
			if (!$this->agentCardService->isEnabled()) {
				throw A2aException::unsupportedOperation('the Agent2Agent protocol is not enabled on this instance');
			}
			if ($this->userId === null) {
				return new JSONResponse(['message' => 'Not logged in'], Http::STATUS_UNAUTHORIZED);
			}
			$this->checkVersion();

			$request = $this->parseRequest($this->getRequestBody());
			$id = $request['id'];
			$result = $this->dispatch($request['method'], $request['params']);
			return $this->success($id, $result);
		} catch (A2aException $e) {
			return $this->error($id, $e);
		} catch (IRateLimitExceededException $e) {
			return new JSONResponse(['message' => 'Rate limit exceeded'], Http::STATUS_TOO_MANY_REQUESTS);
		} catch (\Throwable $e) {
			$this->logger->error('Unexpected error in the A2A endpoint', ['exception' => $e]);
			return $this->error($id, A2aException::internal($e));
		}
	}

	/**
	 * A file referenced by a file part: an input file of the user or an output file of one of their tasks
	 *
	 * @param int $fileId The file ID
	 * @param int|null $ocpTaskId The task processing task that produced the file, for output files
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function getFile(int $fileId, ?int $ocpTaskId = null): DataDownloadResponse|JSONResponse {
		if (!$this->agentCardService->isEnabled() || $this->userId === null) {
			return new JSONResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
		}
		$file = $this->a2aTaskService->getFile($this->userId, $fileId, $ocpTaskId);
		if ($file === null) {
			return new JSONResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
		}
		try {
			return new DataDownloadResponse($file->getContent(), $file->getName(), $file->getMimeType());
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to read a file of an A2A task', ['exception' => $e, 'fileId' => $fileId]);
			return new JSONResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * @return mixed The JSON-RPC result
	 * @throws A2aException
	 * @throws IRateLimitExceededException
	 */
	private function dispatch(string $method, array $params): mixed {
		switch ($method) {
			case 'SendMessage':
				$user = $this->userSession->getUser();
				if ($user !== null) {
					$this->limiter->registerUserRequest('a2a-send-message', self::SEND_MESSAGE_LIMIT, self::SEND_MESSAGE_LIMIT_PERIOD, $user);
				}
				// a blocking call waits for the reply, do not hold the PHP session meanwhile
				$this->session->close();
				$task = $this->a2aTaskService->sendMessage($this->userId, $params);
				$configuration = is_array($params['configuration'] ?? null) ? $params['configuration'] : [];
				return ['task' => $this->a2aTaskService->serializeTask($task, $this->historyLength($configuration))];
			case 'GetTask':
				$task = $this->a2aTaskService->getTask($this->userId, $this->requiredId($params));
				return $this->a2aTaskService->serializeTask($task, $this->historyLength($params));
			case 'ListTasks':
				$page = $this->a2aTaskService->listTasks($this->userId, $params);
				$historyLength = $this->historyLength($params);
				$includeArtifacts = ($params['includeArtifacts'] ?? false) === true;
				$page['tasks'] = array_map(
					fn ($task) => $this->a2aTaskService->serializeTask($task, $historyLength, $includeArtifacts),
					$page['tasks'],
				);
				return $page;
			case 'CancelTask':
				$task = $this->a2aTaskService->cancelTask($this->userId, $this->requiredId($params));
				return $this->a2aTaskService->serializeTask($task);
			case 'GetExtendedAgentCard':
				return $this->agentCardService->getExtendedAgentCard($this->userId);
			case 'SendStreamingMessage':
			case 'SubscribeToTask':
				throw A2aException::unsupportedOperation('streaming is not supported, use SendMessage and GetTask');
			case 'CreateTaskPushNotificationConfig':
			case 'GetTaskPushNotificationConfig':
			case 'ListTaskPushNotificationConfigs':
			case 'DeleteTaskPushNotificationConfig':
				throw A2aException::pushNotificationNotSupported();
			default:
				throw A2aException::methodNotFound($method);
		}
	}

	/**
	 * @throws A2aException
	 */
	private function checkVersion(): void {
		$version = trim($this->request->getHeader(self::VERSION_HEADER));
		if ($version === '') {
			$version = trim((string)$this->request->getParam(self::VERSION_HEADER, ''));
		}
		// Major.Minor, a patch version is ignored
		if (!preg_match('/^(\d+)\.(\d+)(?:\.\d+)?$/', $version, $matches)
			|| $matches[1] !== explode('.', AgentCardService::PROTOCOL_VERSION)[0]) {
			throw A2aException::versionNotSupported($version, AgentCardService::PROTOCOL_VERSION);
		}
	}

	/**
	 * @return array{id: int|string|null, method: string, params: array<string, mixed>}
	 * @throws A2aException
	 */
	private function parseRequest(string $body): array {
		try {
			$request = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw A2aException::parseError($e->getMessage());
		}
		if (!is_array($request) || array_is_list($request)) {
			throw A2aException::invalidRequest('a single JSON-RPC request object is expected, batches are not supported');
		}
		if (($request['jsonrpc'] ?? null) !== '2.0') {
			throw A2aException::invalidRequest('"jsonrpc" must be "2.0"');
		}
		$id = $request['id'] ?? null;
		if ($id !== null && !is_int($id) && !is_string($id)) {
			throw A2aException::invalidRequest('"id" must be a string, a number or null');
		}
		$method = $request['method'] ?? null;
		if (!is_string($method) || $method === '') {
			throw A2aException::invalidRequest('"method" must be a string');
		}
		$params = $request['params'] ?? [];
		if (!is_array($params)) {
			throw A2aException::invalidRequest('"params" must be an object');
		}
		return ['id' => $id, 'method' => $method, 'params' => $params];
	}

	/**
	 * @throws A2aException
	 */
	private function requiredId(array $params): string {
		$id = $params['id'] ?? null;
		if (!is_string($id) || $id === '') {
			throw A2aException::invalidParams('"id" is required');
		}
		return $id;
	}

	/**
	 * @throws A2aException
	 */
	private function historyLength(array $params): ?int {
		if (!isset($params['historyLength'])) {
			return null;
		}
		if (!is_int($params['historyLength']) || $params['historyLength'] < 0) {
			throw A2aException::invalidParams('"historyLength" must be a non-negative integer');
		}
		return $params['historyLength'];
	}

	private function success(int|string|null $id, mixed $result): JSONResponse {
		return new JSONResponse([
			'jsonrpc' => '2.0',
			'id' => $id,
			'result' => $result,
		]);
	}

	private function error(int|string|null $id, A2aException $e): JSONResponse {
		return new JSONResponse([
			'jsonrpc' => '2.0',
			'id' => $id,
			'error' => $e->toJsonRpcError($this->a2aTaskService->formatTimestamp($this->timeFactory->now()->getTimestamp())),
		]);
	}

	protected function getRequestBody(): string {
		$body = file_get_contents('php://input');
		return $body === false ? '' : $body;
	}
}
