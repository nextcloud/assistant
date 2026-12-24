<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Settings;

use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Db\PersonalAgent;
use OCA\Assistant\Service\AgentMemoriesService;
use OCA\Assistant\Service\AgentScopeService;
use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\ContextAgentInfoService;
use OCA\Assistant\Service\McpServersService;
use OCA\Assistant\Settings\Personal;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PersonalTest extends TestCase {

	private const USER_ID = 'alice';

	private AgentSkillsService&MockObject $agentSkillsService;
	private AgentMemoriesService&MockObject $agentMemoriesService;
	private ChatService&MockObject $chatService;
	private McpServersService&MockObject $mcpServersService;
	private ContextAgentInfoService&MockObject $contextAgentInfoService;
	private AgentScopeService&MockObject $agentScopeService;
	private AssistantService&MockObject $assistantService;
	/** @var array<string, mixed> */
	private array $initialState = [];
	private Personal $personal;

	protected function setUp(): void {
		parent::setUp();

		$this->agentSkillsService = $this->createMock(AgentSkillsService::class);
		$this->agentMemoriesService = $this->createMock(AgentMemoriesService::class);
		$this->chatService = $this->createMock(ChatService::class);
		$this->mcpServersService = $this->createMock(McpServersService::class);
		$this->contextAgentInfoService = $this->createMock(ContextAgentInfoService::class);
		$this->agentScopeService = $this->createMock(AgentScopeService::class);
		$this->assistantService = $this->createMock(AssistantService::class);

		$initialStateService = $this->createMock(IInitialState::class);
		$initialStateService->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $data): void {
				$this->initialState[$key] = $data;
			});

		// getUserFolder() returns an IUserFolder since Nextcloud 36
		$userFolder = $this->createMock(interface_exists('OCP\\Files\\IUserFolder') ? 'OCP\\Files\\IUserFolder' : Folder::class);
		$userFolder->method('getRelativePath')
			->willReturnCallback(fn (string $path): string => substr($path, strlen('/' . self::USER_ID . '/files')));
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with(self::USER_ID)->willReturn($userFolder);

		$this->personal = new Personal(
			$this->createMock(IConfig::class),
			$this->createMock(IAppConfig::class),
			$initialStateService,
			self::USER_ID,
			$this->createMock(ITaskProcessingManager::class),
			$this->createMock(SessionMapper::class),
			$this->agentSkillsService,
			$this->agentMemoriesService,
			$this->chatService,
			$this->mcpServersService,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IURLGenerator::class),
			$this->agentScopeService,
			$this->assistantService,
			$rootFolder,
			$this->contextAgentInfoService,
		);
	}

	private function folder(int $id): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		return $folder;
	}

	public function testAgentContentIsFalseWithoutContextAgent(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(false);
		$this->agentSkillsService->expects($this->never())->method('listSkillsBySource');
		$this->agentMemoriesService->expects($this->never())->method('listMemories');

		$this->personal->getForm();

		$this->assertFalse($this->initialState['agentContent']);
	}

	public function testAgentScopeIsFalseWithoutContextAgent(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(false);
		$this->agentScopeService->expects($this->never())->method('getOrCreateAgent');

		$this->personal->getForm();

		$this->assertFalse($this->initialState['agentScope']);
	}

	public function testAgentScopeIsFalseWhenTheContextAgentDoesNotEnforceIt(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->contextAgentInfoService->method('enforcesScope')->willReturn(false);
		$this->agentScopeService->expects($this->never())->method('getOrCreateAgent');

		$this->personal->getForm();

		$this->assertFalse($this->initialState['agentScope']);
	}

	public function testAgentScopeListsTheScopeAppsAndAssistantFolder(): void {
		$agent = new PersonalAgent();
		$agent->setId(7);
		$this->contextAgentInfoService->method('enforcesScope')->willReturn(true);
		$scope = ['isUnrestricted' => false, 'entries' => [['app' => 'deck', 'itemId' => 'board:1', 'name' => null]]];
		$apps = [['id' => 'files', 'name' => 'Files', 'itemType' => 'folder']];
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->agentScopeService->method('getOrCreateAgent')->with(self::USER_ID)->willReturn($agent);
		$this->agentScopeService->method('getScope')->with(self::USER_ID, 7)->willReturn($scope);
		$this->agentScopeService->method('getAvailableApps')->willReturn($apps);
		$dataFolder = $this->folder(30);
		$dataFolder->method('getPath')->willReturn('/' . self::USER_ID . '/files/Assistant');
		$this->assistantService->method('getAssistantDataFolder')->willReturn($dataFolder);

		$this->personal->getForm();

		$this->assertSame([
			'agentId' => 7,
			'isUnrestricted' => false,
			'entries' => $scope['entries'],
			'apps' => $apps,
			'assistantFolder' => '/Assistant',
		], $this->initialState['agentScope']);
	}

	public function testAReadOnlyAssistantFolderIsNotReplacedByOpeningTheSettings(): void {
		$agent = new PersonalAgent();
		$agent->setId(7);
		$this->contextAgentInfoService->method('enforcesScope')->willReturn(true);
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->agentScopeService->method('getOrCreateAgent')->willReturn($agent);
		$this->agentScopeService->method('getScope')->willReturn(['isUnrestricted' => false, 'entries' => []]);
		$dataFolder = $this->folder(30);
		$dataFolder->method('getPath')->willReturn('/' . self::USER_ID . '/files/Assistant');
		$this->assistantService->method('getExistingAssistantDataFolder')->with(self::USER_ID)->willReturn($dataFolder);
		$this->assistantService->expects($this->never())->method('getAssistantDataFolder');

		$this->personal->getForm();

		$this->assertSame('/Assistant', $this->initialState['agentScope']['assistantFolder']);
	}

	public function testAnAssistantFolderInsideAnotherFolderIsShownWithItsWholePath(): void {
		$agent = new PersonalAgent();
		$agent->setId(7);
		$this->contextAgentInfoService->method('enforcesScope')->willReturn(true);
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->agentScopeService->method('getOrCreateAgent')->willReturn($agent);
		$this->agentScopeService->method('getScope')->willReturn(['isUnrestricted' => false, 'entries' => []]);
		$dataFolder = $this->folder(30);
		$dataFolder->method('getName')->willReturn('Assistant');
		$dataFolder->method('getPath')->willReturn('/' . self::USER_ID . '/files/Projects/Assistant');
		$this->assistantService->method('getExistingAssistantDataFolder')->willReturn($dataFolder);

		$this->personal->getForm();

		$this->assertSame('/Projects/Assistant', $this->initialState['agentScope']['assistantFolder']);
	}

	public function testAgentContentListsSkillsAndMemories(): void {
		$skills = [
			'user' => [['name' => 'mine', 'description' => 'My skill', 'fileId' => 11]],
			'global' => [['name' => 'shared', 'description' => 'Shared skill']],
		];
		$memories = [['path' => 'work/plans.md', 'fileId' => 21]];

		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->agentSkillsService->method('listSkillsBySource')->with(self::USER_ID)->willReturn($skills);
		$this->agentSkillsService->method('getSkillsFolder')->with(self::USER_ID)->willReturn($this->folder(10));
		$this->agentMemoriesService->method('listMemories')->with(self::USER_ID)->willReturn($memories);
		$this->agentMemoriesService->method('getMemoriesFolder')->with(self::USER_ID)->willReturn($this->folder(20));

		$this->personal->getForm();

		$this->assertSame([
			'skills' => $skills,
			'skillsFolderId' => 10,
			'memories' => $memories,
			'memoriesFolderId' => 20,
		], $this->initialState['agentContent']);
	}

	public function testAgentContentKeepsMemoriesWhenSkillsFail(): void {
		$memories = [['path' => 'notes.md', 'fileId' => 21]];

		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->agentSkillsService->method('listSkillsBySource')->willThrowException(new \RuntimeException('broken'));
		$this->agentMemoriesService->method('listMemories')->willReturn($memories);
		$this->agentMemoriesService->method('getMemoriesFolder')->willReturn($this->folder(20));

		$this->personal->getForm();

		$this->assertSame([
			'skills' => null,
			'skillsFolderId' => null,
			'memories' => $memories,
			'memoriesFolderId' => 20,
		], $this->initialState['agentContent']);
	}

	public function testAgentContentKeepsSkillsWhenMemoriesFail(): void {
		$skills = ['user' => [], 'global' => [['name' => 'shared', 'description' => 'Shared skill']]];

		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->agentSkillsService->method('listSkillsBySource')->willReturn($skills);
		$this->agentSkillsService->method('getSkillsFolder')->willReturn($this->folder(10));
		$this->agentMemoriesService->method('listMemories')->willThrowException(new \RuntimeException('broken'));

		$this->personal->getForm();

		$this->assertSame([
			'skills' => $skills,
			'skillsFolderId' => 10,
			'memories' => null,
			'memoriesFolderId' => null,
		], $this->initialState['agentContent']);
	}

	public function testMcpServersAreFalseWithoutContextAgentAndServers(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(false);
		$this->mcpServersService->method('isEnabled')->willReturn(true);
		$this->mcpServersService->method('listServers')->with(self::USER_ID)->willReturn([]);

		$this->personal->getForm();

		$this->assertFalse($this->initialState['mcpServers']);
	}

	public function testMcpServersAreFalseWhenDisabledWithoutServers(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->mcpServersService->method('isEnabled')->willReturn(false);
		$this->mcpServersService->method('listServers')->with(self::USER_ID)->willReturn([]);

		$this->personal->getForm();

		$this->assertFalse($this->initialState['mcpServers']);
	}

	public function testMcpServersAreListedWithoutContextAgent(): void {
		$servers = [['id' => 'abc', 'name' => 'GitHub', 'url' => 'https://api.githubcopilot.com/mcp/', 'enabled' => true, 'headers' => ['Authorization'], 'preset' => null, 'blocked' => null]];
		$presets = [['id' => 'def', 'name' => 'Wiki', 'url' => 'https://wiki.example/mcp', 'header' => null, 'prefix' => '']];

		$this->chatService->method('isContextAgentAvailable')->willReturn(false);
		$this->mcpServersService->method('isEnabled')->willReturn(true);
		$this->mcpServersService->method('onlyPresets')->willReturn(true);
		$this->mcpServersService->method('listPresets')->willReturn($presets);
		$this->mcpServersService->method('listServers')->with(self::USER_ID)->willReturn($servers);

		$this->personal->getForm();

		$this->assertSame([
			'enabled' => true,
			'agentAvailable' => false,
			'onlyPresets' => true,
			'presets' => $presets,
			'servers' => $servers,
			'maxServers' => McpServersService::MAX_SERVERS,
		], $this->initialState['mcpServers']);
	}

	public function testMcpServersAreListedWhenDisabled(): void {
		$servers = [['id' => 'abc', 'name' => 'GitHub', 'url' => 'https://api.githubcopilot.com/mcp/', 'enabled' => true, 'headers' => [], 'preset' => null, 'blocked' => null]];

		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->mcpServersService->method('isEnabled')->willReturn(false);
		$this->mcpServersService->method('listServers')->with(self::USER_ID)->willReturn($servers);

		$this->personal->getForm();

		$this->assertSame([
			'enabled' => false,
			'agentAvailable' => true,
			'onlyPresets' => false,
			'presets' => [],
			'servers' => $servers,
			'maxServers' => McpServersService::MAX_SERVERS,
		], $this->initialState['mcpServers']);
	}

	public function testContextAgentMcpUrlIsNullWithoutContextAgent(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(false);
		$this->contextAgentInfoService->method('hasMcpServer')->willReturn(true);

		$this->personal->getForm();

		$this->assertNull($this->initialState['contextAgentMcpUrl']);
	}

	public function testContextAgentMcpUrlIsNullWhenItsVersionHasNoMcpServer(): void {
		$this->chatService->method('isContextAgentAvailable')->willReturn(true);
		$this->contextAgentInfoService->method('hasMcpServer')->willReturn(false);

		$this->personal->getForm();

		$this->assertNull($this->initialState['contextAgentMcpUrl']);
	}
}
