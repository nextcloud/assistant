<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Service\AiTransparencyService;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\TaskProcessing\Exception\Exception as TaskProcessingException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\IProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AiTransparencyServiceTest extends TestCase {

	private ITaskProcessingManager&MockObject $taskProcessingManager;
	private IAppConfig&MockObject $appConfig;
	/** @var array<string, IProvider> */
	private array $preferredProviders = [];
	private AiTransparencyService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->taskProcessingManager = $this->createMock(ITaskProcessingManager::class);
		$this->taskProcessingManager->method('getPreferredProvider')
			->willReturnCallback(function (string $taskTypeId): IProvider {
				if (!isset($this->preferredProviders[$taskTypeId])) {
					throw new TaskProcessingException('No matching provider found');
				}
				return $this->preferredProviders[$taskTypeId];
			});
		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->service = new AiTransparencyService(
			$this->taskProcessingManager,
			$this->createMock(IDBConnection::class),
			$this->appConfig,
			$this->createMock(IAppManager::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(SessionMapper::class),
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	/**
	 * @param array<string, array{0: string, 1: string}> $providers task type ID => [provider ID, provider name]
	 * @param array<string, string> $openAiConfig
	 */
	private function setUpProviders(array $providers, array $openAiConfig = []): void {
		$taskTypes = [];
		foreach ($providers as $taskTypeId => [$providerId, $providerName]) {
			$provider = $this->createMock(IProvider::class);
			$provider->method('getId')->willReturn($providerId);
			$provider->method('getName')->willReturn($providerName);
			$this->preferredProviders[$taskTypeId] = $provider;
			$taskTypes[$taskTypeId] = ['name' => 'Name of ' . $taskTypeId];
		}
		$this->taskProcessingManager->method('getAvailableTaskTypes')->willReturn($taskTypes);
		$this->appConfig->method('getValueString')
			->willReturnCallback(static fn (string $app, string $key, string $default = '') => $app === 'integration_openai' ? ($openAiConfig[$key] ?? $default) : $default);
	}

	/**
	 * @return array<string, array{location: string, hosts: list<string>, via: list<string>}>
	 */
	private function getLocations(): array {
		$locations = [];
		foreach ($this->service->getDataProcessing('alice') as $row) {
			$locations[$row['taskTypeId']] = ['location' => $row['location'], 'hosts' => $row['hosts'], 'via' => $row['via']];
		}
		return $locations;
	}

	public function testKnownSelfHostedProvidersAreLocal(): void {
		$this->setUpProviders([
			'core:text2text' => ['llm2:text2text', 'Local Large language Model: llama3'],
			'core:audio2text' => ['stt_whisper2:large-v3', 'Local Whisper'],
			'core:text2text:translate' => ['translate2', 'Local Machine Translation'],
			'core:text2image' => ['text2image_stablediffusion2:sdxl_turbo', 'Local Stable Diffusion'],
		]);

		foreach ($this->getLocations() as $taskTypeId => $location) {
			$this->assertSame(AiTransparencyService::LOCATION_LOCAL, $location['location'], $taskTypeId);
		}
	}

	public function testUnknownProvidersAreNotGuessed(): void {
		$this->setUpProviders([
			'core:text2text' => ['some_other_app-text2text', 'Some provider'],
			'core:text2image' => ['llm2text', 'Looks like llm2 but is not'],
		]);

		$locations = $this->getLocations();
		$this->assertSame(AiTransparencyService::LOCATION_UNKNOWN, $locations['core:text2text']['location']);
		$this->assertSame(AiTransparencyService::LOCATION_UNKNOWN, $locations['core:text2image']['location']);
	}

	public function testOpenAiServicesAreClassifiedByTheirUrl(): void {
		$this->setUpProviders([
			'core:text2text' => ['integration_openai-1-gpt-4o-mini-text2text', 'gpt-4o-mini (OpenAI)'],
			'core:text2text:summary' => ['integration_openai-2-llama3-text2text:summary', 'llama3 (Ollama)'],
			'core:text2text:headline' => ['integration_openai-3-mistral-text2text:headline', 'mistral (Mistral)'],
			'core:text2text:topics' => ['integration_openai-4-x-text2text:topics', 'x (removed service)'],
		], [
			'services' => json_encode([
				['id' => '1', 'url' => ''],
				['id' => '2', 'url' => 'http://ollama:11434/v1'],
				['id' => '3', 'url' => 'https://api.mistral.ai/v1'],
			]),
		]);

		$locations = $this->getLocations();
		$this->assertSame(['location' => 'external', 'hosts' => ['api.openai.com'], 'via' => []], $locations['core:text2text']);
		$this->assertSame(['location' => 'local', 'hosts' => ['ollama'], 'via' => []], $locations['core:text2text:summary']);
		$this->assertSame(['location' => 'external', 'hosts' => ['api.mistral.ai'], 'via' => []], $locations['core:text2text:headline']);
		$this->assertSame(['location' => 'unknown', 'hosts' => [], 'via' => []], $locations['core:text2text:topics']);
	}

	public function testOpenAiSingleServiceUrlOfOlderVersions(): void {
		$this->setUpProviders([
			'core:text2text' => ['integration_openai-text2text', 'LocalAI'],
		], [
			'url' => 'http://192.168.1.20:8080/v1',
		]);

		$this->assertSame(['location' => 'local', 'hosts' => ['192.168.1.20'], 'via' => []], $this->getLocations()['core:text2text']);
	}

	public function testDelegatingProvidersAreAsLocalAsTheProvidersTheyUse(): void {
		$this->setUpProviders([
			'core:contextagent:interaction' => ['context_agent:agent', 'ContextAgent Provider'],
			'core:text2text:chatwithtools' => ['integration_openai-1-gpt-4o-text2text:chatwithtools', 'gpt-4o (OpenAI)'],
			'assistant:text2sticker' => ['assistant-text2sticker', 'Assistant'],
		], [
			'services' => json_encode([['id' => '1', 'url' => 'https://api.openai.com/v1']]),
		]);

		$locations = $this->getLocations();
		$this->assertSame(['location' => 'external', 'hosts' => ['api.openai.com'], 'via' => ['gpt-4o (OpenAI)']], $locations['core:contextagent:interaction']);
		// no image generation provider: the sticker provider itself runs in Nextcloud
		$this->assertSame(['location' => 'local', 'hosts' => [], 'via' => []], $locations['assistant:text2sticker']);
	}
}
