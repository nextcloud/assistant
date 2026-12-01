<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\A2a\AgentCardService;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\ChatService;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class AgentCardServiceTest extends TestCase {

	private IAppConfig&MockObject $appConfig;
	private ChatService&MockObject $chatService;
	private AgentSkillsService&MockObject $agentSkillsService;
	private AgentCardService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->with(Application::APP_ID)->willReturn('4.3.0');
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->with('assistant.a2a.rpc')->willReturn('https://nc.example/apps/assistant/a2a');
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(fn (string $path) => 'https://nc.example' . $path);
		$urlGenerator->method('imagePath')->willReturn('/apps/assistant/img/app.svg');
		$defaults = $this->createMock(Defaults::class);
		$defaults->method('getEntity')->willReturn('Example Org');
		$defaults->method('getBaseUrl')->willReturn('https://nc.example');
		$this->chatService = $this->createMock(ChatService::class);
		$this->agentSkillsService = $this->createMock(AgentSkillsService::class);

		$this->service = new AgentCardService(
			$this->appConfig,
			$appManager,
			$urlGenerator,
			$defaults,
			$this->chatService,
			$this->agentSkillsService,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testDisabledByDefault(): void {
		$this->appConfig->method('getValueString')->willReturnArgument(2);
		$this->assertFalse($this->service->isEnabled());
	}

	public function testAgentCardWithoutContextAgent(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(false);
		$this->chatService->method('isMultimodalChatAvailable')->willReturn(false);
		$this->chatService->method('isMultimodalContextAgentAvailable')->willReturn(false);
		$this->chatService->method('isContextAgentAudioAvailable')->willReturn(false);

		$card = $this->service->getAgentCard();

		$this->assertSame('Nextcloud Assistant', $card['name']);
		$this->assertSame('4.3.0', $card['version']);
		$this->assertSame(['organization' => 'Example Org', 'url' => 'https://nc.example'], $card['provider']);
		$this->assertSame([
			['url' => 'https://nc.example/apps/assistant/a2a', 'protocolBinding' => 'JSONRPC', 'protocolVersion' => '1.0'],
		], $card['supportedInterfaces']);
		$this->assertSame(['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => true], $card['capabilities']);
		$this->assertSame(['text/plain', 'text/markdown'], $card['defaultInputModes']);
		$this->assertCount(1, $card['skills']);
		$this->assertSame(AgentCardService::CHAT_SKILL_ID, $card['skills'][0]['id']);
		$this->assertNotContains('agent', $card['skills'][0]['tags']);
		$this->assertStringNotContainsString('Context Agent', $card['description']);
		$this->assertSame('Bearer', $card['securitySchemes']['bearer']['httpAuthSecurityScheme']['scheme']);
		$this->assertSame([['schemes' => ['bearer' => ['list' => []]]], ['schemes' => ['basic' => ['list' => []]]]], $card['securityRequirements']);
	}

	public function testAgentCardWithContextAgentAcceptsFiles(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->chatService->method('isMultimodalContextAgentAvailable')->willReturn(true);
		$this->chatService->method('isContextAgentAudioAvailable')->willReturn(true);

		$card = $this->service->getAgentCard();

		$this->assertContains('image/png', $card['defaultInputModes']);
		$this->assertContains('application/pdf', $card['defaultInputModes']);
		$this->assertContains('audio/mpeg', $card['defaultInputModes']);
		$this->assertContains('agent', $card['skills'][0]['tags']);
		$this->assertStringContainsString('TASK_STATE_INPUT_REQUIRED', $card['description']);
	}

	public function testExtendedAgentCardAddsTheSkillsOfTheUser(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->agentSkillsService->method('listSkills')->with('alice')->willReturn([
			['name' => 'release-notes', 'description' => 'Write release notes'],
		]);

		$card = $this->service->getExtendedAgentCard('alice');

		$this->assertCount(2, $card['skills']);
		$this->assertSame([
			'id' => 'skill:release-notes',
			'name' => 'release-notes',
			'description' => 'Write release notes',
			'tags' => ['skill', 'context-agent'],
		], $card['skills'][1]);
	}

	public function testExtendedAgentCardWithoutContextAgentHasNoUserSkills(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(false);
		$this->agentSkillsService->expects($this->never())->method('listSkills');

		$this->assertCount(1, $this->service->getExtendedAgentCard('alice')['skills']);
	}
}
