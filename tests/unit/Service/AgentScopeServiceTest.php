<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\AgentScope;
use OCA\Assistant\Db\AgentScopeMapper;
use OCA\Assistant\Db\PersonalAgent;
use OCA\Assistant\Db\PersonalAgentMapper;
use OCA\Assistant\Service\AgentScopeService;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\InternalException;
use OCA\Assistant\Service\NotFoundException;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException as FilesNotFoundException;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class AgentScopeServiceTest extends TestCase {

	private const USER = 'user1';
	private const AGENT_ID = 7;

	private PersonalAgentMapper&MockObject $personalAgentMapper;
	private AgentScopeMapper&MockObject $agentScopeMapper;
	private IRootFolder&MockObject $rootFolder;
	private AssistantService&MockObject $assistantService;
	private Folder&MockObject $userFolder;
	private IAppManager&MockObject $appManager;
	private IDBConnection&MockObject $db;
	private AgentScopeService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->personalAgentMapper = $this->createMock(PersonalAgentMapper::class);
		$this->agentScopeMapper = $this->createMock(AgentScopeMapper::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->assistantService = $this->createMock(AssistantService::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->db = $this->createMock(IDBConnection::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		// getUserFolder() returns an IUserFolder since Nextcloud 36
		$this->userFolder = $this->createMock(interface_exists('OCP\\Files\\IUserFolder') ? 'OCP\\Files\\IUserFolder' : Folder::class);
		$this->userFolder->method('getId')->willReturn(1);
		$this->userFolder->method('getPath')->willReturn('/user1/files');
		$this->rootFolder->method('getUserFolder')->with(self::USER)->willReturn($this->userFolder);

		$this->service = new AgentScopeService(
			$this->personalAgentMapper,
			$this->agentScopeMapper,
			$this->rootFolder,
			$this->assistantService,
			$this->db,
			$this->appManager,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function makeAgent(string $userId = self::USER, ?bool $isUnrestricted = false): PersonalAgent {
		$agent = new PersonalAgent();
		$agent->setId(self::AGENT_ID);
		$agent->setUserId($userId);
		$agent->setIsUnrestricted($isUnrestricted);
		return $agent;
	}

	private function givenAgent(PersonalAgent $agent): void {
		$this->personalAgentMapper->method('getById')->with(self::AGENT_ID)->willReturn($agent);
	}

	/**
	 * @param list<?string> $itemIds null for the app entry
	 */
	private function givenScope(string $app, array $itemIds): void {
		$entries = array_map(static function (?string $itemId) use ($app) {
			$entry = new AgentScope();
			$entry->setAgentId(self::AGENT_ID);
			$entry->setApp($app);
			$entry->setItemId($itemId);
			return $entry;
		}, $itemIds);
		$this->agentScopeMapper->method('getByAgentIdAndApp')->with(self::AGENT_ID, $app)->willReturn($entries);
	}

	private function makeFolder(int $id, string $path, Folder $parent): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn($id);
		$folder->method('getPath')->willReturn($path);
		$folder->method('getParent')->willReturn($parent);
		return $folder;
	}

	private function makeFile(int $id, string $path, Folder $parent): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn($path);
		$file->method('getParent')->willReturn($parent);
		return $file;
	}

	private function givenNoAssistantFolderMatch(): void {
		$dataFolder = $this->createMock(Folder::class);
		$dataFolder->method('getId')->willReturn(999);
		$dataFolder->method('isSubNode')->willReturn(false);
		$this->assistantService->method('getExistingAssistantDataFolder')->willReturn($dataFolder);
	}

	public function testGetOrCreateAgentReturnsTheExistingAgent(): void {
		$agent = $this->makeAgent();
		$this->personalAgentMapper->method('getByUserId')->with(self::USER)->willReturn($agent);
		$this->personalAgentMapper->expects($this->never())->method('insert');

		$this->assertSame($agent, $this->service->getOrCreateAgent(self::USER));
	}

	public function testGetOrCreateAgentCreatesAnAgentWithTheScopeNotSet(): void {
		$this->personalAgentMapper->method('getByUserId')->willThrowException(new DoesNotExistException(''));
		$this->personalAgentMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (PersonalAgent $agent) {
				$this->assertSame(self::USER, $agent->getUserId());
				$this->assertNull($agent->getIsUnrestricted());
				return $agent;
			});

		$this->service->getOrCreateAgent(self::USER);
	}

	public function testGetOrCreateAgentReturnsTheAgentCreatedByAParallelRequest(): void {
		$agent = $this->makeAgent();
		$this->personalAgentMapper->method('getByUserId')
			->willReturnOnConsecutiveCalls($this->throwException(new DoesNotExistException('')), $agent);
		$violation = $this->createMock(Exception::class);
		$violation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->personalAgentMapper->method('insert')->willThrowException($violation);

		$this->assertSame($agent, $this->service->getOrCreateAgent(self::USER));
	}

	public function testAgentOfAnotherUserIsNotFound(): void {
		$this->givenAgent($this->makeAgent('other'));

		$this->expectException(NotFoundException::class);
		$this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
	}

	public function testMissingAgentIsNotFound(): void {
		$this->personalAgentMapper->method('getById')->willThrowException(new DoesNotExistException(''));

		$this->expectException(NotFoundException::class);
		$this->service->getScope(self::USER, self::AGENT_ID);
	}

	public static function notLimitedProvider(): array {
		return [
			'not chosen yet' => [null],
			'everything chosen' => [true],
		];
	}

	/**
	 * @dataProvider notLimitedProvider
	 */
	public function testEverythingIsInScopeUnlessTheUserLimitedTheAgent(?bool $isUnrestricted): void {
		$this->givenAgent($this->makeAgent(isUnrestricted: $isUnrestricted));
		$this->agentScopeMapper->expects($this->never())->method('getByAgentIdAndApp');

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'board:1'));
		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'mail', null));
		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'new'));
	}

	public function testAppEntryCoversAllItemsOfTheApp(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', [null]);

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'board:1'));
		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', null));
	}

	public function testItemEntriesCoverOnlyThoseItems(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', ['board:1']);

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'board:1'));
		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'board:2'));
	}

	public function testWholeAppIsNotInScopeThroughItsItems(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', ['board:1']);

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', null));
	}

	public function testAppWithoutEntriesIsNotInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('spreed', []);

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'spreed', 'conversation:abc'));
	}

	public static function invalidEntryProvider(): array {
		return [
			'app with a slash' => ['de/ck', 'board:1'],
			'empty app' => ['', null],
			'item id without type' => ['deck', '1'],
			'item id without value' => ['deck', 'board:'],
		];
	}

	/**
	 * @dataProvider invalidEntryProvider
	 */
	public function testInvalidEntriesAreRejected(string $app, ?string $itemId): void {
		$this->expectException(BadRequestException::class);
		$this->service->isInScope(self::USER, self::AGENT_ID, $app, $itemId);
	}

	public function testFileInsideAScopedFolderIsInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:10']);
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$sub = $this->makeFolder(11, '/user1/files/Projects/Sub', $projects);
		$file = $this->makeFile(12, '/user1/files/Projects/Sub/x.txt', $sub);
		$this->userFolder->method('getFirstNodeById')->with(12)->willReturn($file);
		$this->assistantService->expects($this->never())->method('getExistingAssistantDataFolder');

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'file:12'));
	}

	public function testFileOutsideTheScopedFoldersIsNotInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:10']);
		$other = $this->makeFolder(20, '/user1/files/Other', $this->userFolder);
		$file = $this->makeFile(21, '/user1/files/Other/x.txt', $other);
		$this->userFolder->method('getFirstNodeById')->with(21)->willReturn($file);
		$this->givenNoAssistantFolderMatch();

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'file:21'));
	}

	public function testAFileAttachedToTheMessageIsInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$other = $this->makeFolder(20, '/user1/files/Other', $this->userFolder);
		$file = $this->makeFile(21, '/user1/files/Other/notes.md', $other);
		$this->userFolder->method('get')->with('/Other/notes.md')->willReturn($file);
		$this->assistantService->expects($this->never())->method('getExistingAssistantDataFolder');

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:/Other/notes.md', [21]));
	}

	public function testAnAttachmentDoesNotOpenUpTheFolderAroundIt(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$other = $this->makeFolder(20, '/user1/files/Other', $this->userFolder);
		$sibling = $this->makeFile(22, '/user1/files/Other/secret.md', $other);
		$this->userFolder->method('getFirstNodeById')->with(22)->willReturn($sibling);
		$this->givenNoAssistantFolderMatch();

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'file:22', [21]));
	}

	public function testFileInTheAssistantFolderIsAlwaysInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$dataFolder = $this->makeFolder(30, '/user1/files/Assistant', $this->userFolder);
		$file = $this->makeFile(31, '/user1/files/Assistant/upload.png', $dataFolder);
		$dataFolder->method('isSubNode')->with($file)->willReturn(true);
		$this->userFolder->method('getFirstNodeById')->with(31)->willReturn($file);
		$this->assistantService->method('getExistingAssistantDataFolder')->with(self::USER)->willReturn($dataFolder);

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'file:31'));
	}

	public function testPathThatDoesNotExistYetIsCheckedByTheClosestExistingFolder(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:10']);
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$this->userFolder->method('get')->willReturnCallback(function (string $path) use ($projects): Node {
			if ($path === '/Projects') {
				return $projects;
			}
			throw new FilesNotFoundException();
		});

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:/Projects/new/report.md'));
	}

	public function testTheRootPathIsTheUserFolder(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:1']);
		$this->userFolder->expects($this->never())->method('get');

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:/'));
	}

	public function testAPathOfFoldersThatDoNotExistYetIsCheckedByTheUserFolder(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:1']);
		$this->userFolder->method('get')->willThrowException(new FilesNotFoundException());

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:/new/plan.md'));
	}

	public function testAPathBelowAFileIsNotInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['file:12']);
		$file = $this->makeFile(12, '/user1/files/plan.pdf', $this->userFolder);
		$this->userFolder->method('get')->willReturnCallback(
			static fn (string $path) => $path === '/plan.pdf' ? $file : throw new FilesNotFoundException());

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:/plan.pdf'));
		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:/plan.pdf/new.txt'));
	}

	public function testALongPathCanBeChecked(): void {
		$path = '/' . str_repeat('Документы/', 100) . 'план.md';
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:20']);
		$folder = $this->makeFolder(20, '/user1/files/Документы', $this->userFolder);
		$file = $this->makeFile(30, '/user1/files' . $path, $folder);
		$this->userFolder->method('get')->with($path)->willReturn($file);

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:' . $path));
	}

	public function testPathWithParentReferencesIsNotInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:10']);
		$this->userFolder->expects($this->never())->method('get');

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'path:/Projects/../Private/x.txt'));
	}

	public function testUnknownFileIsNotInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:10']);
		$this->userFolder->method('getFirstNodeById')->willReturn(null);

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'file:404'));
	}

	public function testOnlyEnabledAppsCanBeAddedWhileFilesCalendarsAndMcpAlwaysCan(): void {
		$this->appManager->method('isEnabledForUser')->willReturnCallback(static fn (string $app) => $app === 'deck');

		$apps = $this->service->getAvailableApps(self::USER);

		$this->assertSame(['files', 'deck', 'calendar', 'mcp'], array_column($apps, 'id'));
		$this->assertSame('board', $apps[1]['itemType']);
		$this->assertNull($apps[3]['itemType']);
	}

	public function testScopeListsFoldersWithTheirPath(): void {
		$this->givenAgent($this->makeAgent());
		$folderEntry = new AgentScope();
		$folderEntry->setApp('files');
		$folderEntry->setItemId('folder:10');
		$boardEntry = new AgentScope();
		$boardEntry->setApp('deck');
		$boardEntry->setItemId('board:1');
		$this->agentScopeMapper->method('getByAgentId')->willReturn([$boardEntry, $folderEntry]);
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$this->userFolder->method('getFirstNodeById')->with(10)->willReturn($projects);
		$this->userFolder->method('getRelativePath')->with('/user1/files/Projects')->willReturn('/Projects');

		$this->assertSame([
			'isUnrestricted' => false,
			'entries' => [
				['app' => 'deck', 'itemId' => 'board:1', 'name' => null, 'missing' => false],
				['app' => 'files', 'itemId' => 'folder:10', 'name' => '/Projects', 'missing' => false],
			],
		], $this->service->getScope(self::USER, self::AGENT_ID));
	}

	public function testAFolderThatIsGoneIsReportedAsMissing(): void {
		$this->givenAgent($this->makeAgent());
		$entry = new AgentScope();
		$entry->setApp('files');
		$entry->setItemId('folder:10');
		$this->agentScopeMapper->method('getByAgentId')->willReturn([$entry]);
		$this->userFolder->method('getFirstNodeById')->with(10)->willReturn(null);

		$this->assertSame(
			[['app' => 'files', 'itemId' => 'folder:10', 'name' => null, 'missing' => true]],
			$this->service->getScope(self::USER, self::AGENT_ID)['entries'],
		);
	}

	public function testAFolderThatCannotBeLookedUpIsNotReportedAsMissing(): void {
		$this->givenAgent($this->makeAgent());
		$entry = new AgentScope();
		$entry->setApp('files');
		$entry->setItemId('folder:10');
		$this->agentScopeMapper->method('getByAgentId')->willReturn([$entry]);
		$this->userFolder->method('getFirstNodeById')->willThrowException(new \RuntimeException('storage unavailable'));

		$this->assertSame(
			[['app' => 'files', 'itemId' => 'folder:10', 'name' => null, 'missing' => false]],
			$this->service->getScope(self::USER, self::AGENT_ID)['entries'],
		);
	}

	public function testAddingBeforeTheUserHasChosenLimitsTheAgentToThatEntry(): void {
		$agent = $this->makeAgent(isUnrestricted: null);
		$this->givenAgent($agent);
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID);
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('deck', $entry->getApp());
				$this->assertSame('board:1', $entry->getItemId());
				return $entry;
			});
		$this->personalAgentMapper->expects($this->once())->method('setUnrestrictedIfUnset')->with(self::AGENT_ID, false)->willReturn(true);

		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
		$this->assertFalse($agent->getIsUnrestricted());
	}

	public function testAddingWhileAnotherRequestSetsTheScopeKeepsItsEntries(): void {
		$this->givenAgent($this->makeAgent(isUnrestricted: null));
		$this->personalAgentMapper->method('setUnrestrictedIfUnset')->willReturn(false);
		$this->agentScopeMapper->expects($this->never())->method('deleteByAgentId');
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('deck', $entry->getApp());
				$this->assertSame('board:1', $entry->getItemId());
				return $entry;
			});

		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
	}

	public function testAddingAWholeAppReplacesItsItems(): void {
		$this->givenAgent($this->makeAgent());
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID, 'deck');
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('deck', $entry->getApp());
				$this->assertNull($entry->getItemId());
				return $entry;
			});

		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', null);
	}

	public function testAddingAnItemAlreadyCoveredAddsNothing(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', [null]);
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
	}

	public function testAddingAFileInsteadOfAFolderIsRejected(): void {
		$this->givenAgent($this->makeAgent());
		$this->userFolder->method('getFirstNodeById')->willReturn($this->makeFile(12, '/user1/files/x.txt', $this->userFolder));
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addToScope(self::USER, self::AGENT_ID, 'files', 'folder:12');
	}

	public static function fileItemProvider(): array {
		return [
			'by id' => ['file:12'],
			'by path' => ['path:/plan.pdf'],
		];
	}

	/**
	 * @dataProvider fileItemProvider
	 */
	public function testAddingAFileAddsOnlyThatFile(string $itemId): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$file = $this->makeFile(12, '/user1/files/plan.pdf', $this->userFolder);
		$this->userFolder->method('getFirstNodeById')->with(12)->willReturn($file);
		$this->userFolder->method('get')->with('/plan.pdf')->willReturn($file);
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('file:12', $entry->getItemId());
				return $entry;
			});

		$this->service->addToScope(self::USER, self::AGENT_ID, 'files', $itemId);
	}

	public function testAddingAPathThatDoesNotExistIsRejected(): void {
		$this->givenAgent($this->makeAgent());
		$this->userFolder->method('get')->willThrowException(new FilesNotFoundException());
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addToScope(self::USER, self::AGENT_ID, 'files', 'path:/new/plan.md');
	}

	public function testAFileOutsideTheScopeDoesNotCreateTheAssistantFolder(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$file = $this->makeFile(21, '/user1/files/x.txt', $this->userFolder);
		$this->userFolder->method('getFirstNodeById')->with(21)->willReturn($file);
		$this->assistantService->method('getExistingAssistantDataFolder')->willReturn(null);
		$this->assistantService->expects($this->never())->method('getAssistantDataFolder');

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'files', 'file:21'));
	}

	public function testARequestForAFileIsDescribedByThatFile(): void {
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$this->userFolder->method('getFirstNodeById')->with(12)->willReturn($this->makeFile(12, '/user1/files/Projects/x.txt', $projects));
		$this->userFolder->method('getRelativePath')->with('/user1/files/Projects/x.txt')->willReturn('/Projects/x.txt');

		$this->assertSame(
			['app' => 'files', 'appName' => 'Files', 'itemId' => 'file:12', 'file' => '/Projects/x.txt', 'folder' => null],
			$this->service->describeRequest(self::USER, 'files', 'file:12'),
		);
	}

	public function testARequestForAFolderIsDescribedByThatFolder(): void {
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$this->userFolder->method('get')->with('/Projects')->willReturn($projects);
		$this->userFolder->method('getRelativePath')->with('/user1/files/Projects')->willReturn('/Projects');

		$this->assertSame(
			['app' => 'files', 'appName' => 'Files', 'itemId' => 'path:/Projects', 'file' => null, 'folder' => '/Projects'],
			$this->service->describeRequest(self::USER, 'files', 'path:/Projects'),
		);
	}

	public function testOnlyTheAccessRequestsAmongTheConfirmedActionsAreGranted(): void {
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent());
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', []);
		$inserted = [];
		$this->agentScopeMapper->method('insert')->willReturnCallback(function (AgentScope $entry) use (&$inserted) {
			$inserted[] = [$entry->getApp(), $entry->getItemId()];
			return $entry;
		});

		$this->service->grantRequestedAccess(self::USER, [
			['name' => 'add_card', 'args' => ['board_id' => 2]],
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r'], 'scopeItem' => 'board:1'],
			['name' => 'request_access', 'args' => ['app' => 'Deck!', 'reason' => 'malformed']],
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:7', 'reason' => 'not resolved']],
			'not an action',
		]);

		$this->assertSame([['deck', 'board:1']], $inserted);
	}

	public function testAccessThatCannotBeGrantedAnyMoreIsSkipped(): void {
		// file 404 was deleted before the user confirmed; the agent's next check tells it
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent());
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', []);
		$inserted = [];
		$this->agentScopeMapper->method('insert')->willReturnCallback(function (AgentScope $entry) use (&$inserted) {
			$inserted[] = [$entry->getApp(), $entry->getItemId()];
			return $entry;
		});

		$this->service->grantRequestedAccess(self::USER, [
			['name' => 'request_access', 'args' => ['app' => 'files', 'item' => 'file:404', 'reason' => 'r'], 'scopeItem' => 'file:404'],
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r'], 'scopeItem' => 'board:1'],
		]);

		$this->assertSame([['deck', 'board:1']], $inserted);
	}

	public function testAccessThatCannotBeStoredRollsBackTheOtherGrants(): void {
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent());
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', []);
		$this->agentScopeMapper->method('insert')->willReturnCallback(function (AgentScope $entry) {
			if ($entry->getItemId() === 'board:2') {
				throw new \OCP\DB\Exception('database gone');
			}
			return $entry;
		});
		// the failing grant's own transaction and the one around all grants
		$this->db->expects($this->exactly(2))->method('rollBack');

		$this->expectException(InternalException::class);
		$this->service->grantRequestedAccess(self::USER, [
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r'], 'scopeItem' => 'board:1'],
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:2', 'reason' => 'r'], 'scopeItem' => 'board:2'],
		]);
	}

	public function testConfirmedAccessDoesNotLimitTheAgent(): void {
		// an agent that is not limited has the access already, adding would limit it to this item
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent(isUnrestricted: null));
		$this->agentScopeMapper->expects($this->never())->method('deleteByAgentId');
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->service->grantRequestedAccess(self::USER, [
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r'], 'scopeItem' => 'board:1'],
		]);
	}

	public function testAConfirmedPathGrantsTheFolderItLedToWhenTheAgentAsked(): void {
		// another folder is at the path by now
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent());
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$this->userFolder->method('get')->willReturn($this->makeFolder(77, '/user1/files/Projects', $this->userFolder));
		$this->userFolder->method('getFirstNodeById')->with(10)->willReturn($this->makeFolder(10, '/user1/files/Old projects', $this->userFolder));
		$inserted = [];
		$this->agentScopeMapper->method('insert')->willReturnCallback(function (AgentScope $entry) use (&$inserted) {
			$inserted[] = $entry->getItemId();
			return $entry;
		});

		$this->service->grantRequestedAccess(self::USER, [
			['name' => 'request_access', 'args' => ['app' => 'files', 'item' => 'path:/Projects', 'reason' => 'r'], 'scopeItem' => 'folder:10'],
		]);

		$this->assertSame(['folder:10'], $inserted);
	}

	public function testRequestsAreStoredWithTheItemTheyStandFor(): void {
		$this->userFolder->method('get')->willReturnCallback(fn (string $path) => $path === '/Projects'
			? $this->makeFolder(10, '/user1/files/Projects', $this->userFolder)
			: throw new FilesNotFoundException());
		$request = static fn (array $args, array $more = []): array => ['name' => 'request_access', 'args' => $args] + $more;

		$resolved = json_decode($this->service->resolveRequestedAccess(self::USER, json_encode([
			$request(['app' => 'files', 'item' => 'path:/Projects']),
			$request(['app' => 'deck', 'item' => 'board:1']),
			$request(['app' => 'deck']),
			// what the agent claims is not trusted
			$request(['app' => 'files', 'item' => 'path:/gone.md'], ['scopeItem' => 'folder:1']),
			['name' => 'add_card', 'args' => new \stdClass()],
		])));

		$this->assertSame('folder:10', $resolved[0]->scopeItem);
		$this->assertSame('board:1', $resolved[1]->scopeItem);
		$this->assertNull($resolved[2]->scopeItem);
		$this->assertObjectNotHasProperty('scopeItem', $resolved[3]);
		$this->assertEquals((object)['name' => 'add_card', 'args' => new \stdClass()], $resolved[4]);
	}

	public function testActionsWithoutRequestsAreStoredAsTheAgentSentThem(): void {
		foreach (['[{"name": "add_card", "args": {}}]', 'not json'] as $actions) {
			$this->assertSame($actions, $this->service->resolveRequestedAccess(self::USER, $actions));
		}
	}

	public function testACreatedItemIsAddedToTheScopeOfALimitedAgent(): void {
		$agent = $this->makeAgent();
		$this->personalAgentMapper->method('getByUserId')->willReturn($agent);
		$this->givenAgent($agent);
		$this->givenScope('deck', ['new']);
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('board:12', $entry->getItemId());
				return $entry;
			});

		$this->service->addCreatedItem(self::USER, 'deck', 'board:12');
	}

	public function testACreatedItemDoesNotLimitTheAgent(): void {
		// an agent that is not limited has the access already, adding would limit it to this item
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent(isUnrestricted: null));
		$this->agentScopeMapper->expects($this->never())->method('insert');
		$this->personalAgentMapper->expects($this->never())->method('update');

		$this->service->addCreatedItem(self::USER, 'deck', 'board:12');
	}

	public function testACreatedItemOfAnotherKindIsRejected(): void {
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent());
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addCreatedItem(self::USER, 'files', 'path:/');
	}

	public function testACreatedItemInAnAppLeftOutOfTheScopeIsRejected(): void {
		$agent = $this->makeAgent();
		$this->personalAgentMapper->method('getByUserId')->willReturn($agent);
		$this->givenAgent($agent);
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addCreatedItem(self::USER, 'deck', 'board:12');
	}

	public function testACreatedItemIsRejectedWhenTheAppIsRemovedMeanwhile(): void {
		$agent = $this->makeAgent();
		$this->personalAgentMapper->method('getByUserId')->willReturn($agent);
		$this->givenAgent($agent);
		$newEntry = new AgentScope();
		$newEntry->setAgentId(self::AGENT_ID);
		$newEntry->setApp('deck');
		$newEntry->setItemId('new');
		$entries = [$newEntry];
		// waiting for the lock lets the removal finish first
		$this->personalAgentMapper->expects($this->once())->method('lock')->with(self::AGENT_ID)
			->willReturnCallback(function () use (&$entries): void {
				$entries = [];
			});
		$this->agentScopeMapper->method('getByAgentIdAndApp')->willReturnCallback(function () use (&$entries): array {
			return $entries;
		});
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addCreatedItem(self::USER, 'deck', 'board:12');
	}

	public function testRemovingLocksTheAgentFirst(): void {
		$this->givenAgent($this->makeAgent());
		$locked = false;
		$this->personalAgentMapper->expects($this->once())->method('lock')->with(self::AGENT_ID)
			->willReturnCallback(function () use (&$locked): void {
				$locked = true;
			});
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID, 'deck')
			->willReturnCallback(function () use (&$locked): void {
				$this->assertTrue($locked);
			});

		$this->service->removeFromScope(self::USER, self::AGENT_ID, 'deck', null);
	}

	public function testAddingToTheScopeOfAnotherUserIsRejected(): void {
		$this->givenAgent($this->makeAgent('other'));
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(NotFoundException::class);
		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
	}

	public function testRemovingBeforeTheUserHasChosenIsRejected(): void {
		$this->givenAgent($this->makeAgent(isUnrestricted: null));
		$this->agentScopeMapper->expects($this->never())->method('delete');

		$this->expectException(BadRequestException::class);
		$this->service->removeFromScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
	}

	public function testRemovingAnItemDeletesOnlyThatItem(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', ['board:1', 'board:2']);
		$this->agentScopeMapper->expects($this->once())
			->method('delete')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('board:2', $entry->getItemId());
				return $entry;
			});

		$this->service->removeFromScope(self::USER, self::AGENT_ID, 'deck', 'board:2');
	}

	public function testSetScopeReplacesTheEntriesWithoutDuplicatesAndLimitsTheAgent(): void {
		$this->givenAgent($this->makeAgent());
		$this->personalAgentMapper->expects($this->once())->method('setUnrestricted')->with(self::AGENT_ID, false);
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID);
		$inserted = [];
		$this->agentScopeMapper->method('insert')->willReturnCallback(function (AgentScope $entry) use (&$inserted) {
			$inserted[] = [$entry->getApp(), $entry->getItemId()];
			return $entry;
		});

		$this->service->setScope(self::USER, self::AGENT_ID, [
			['app' => 'mail', 'itemId' => null],
			['app' => 'deck', 'itemId' => 'board:1'],
			['app' => 'deck', 'itemId' => 'board:1'],
		]);

		$this->assertSame([['mail', null], ['deck', 'board:1']], $inserted);
	}

	public function testSetScopeKeepsAnEntryWhoseFolderIsGone(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:20']);
		$this->userFolder->method('getFirstNodeById')->willReturn(null);
		$inserted = [];
		$this->agentScopeMapper->method('insert')->willReturnCallback(function (AgentScope $entry) use (&$inserted) {
			$inserted[] = $entry->getItemId();
			return $entry;
		});

		$this->service->setScope(self::USER, self::AGENT_ID, [['app' => 'files', 'itemId' => 'folder:20']]);

		$this->assertSame(['folder:20'], $inserted);
	}

	public function testSetScopeRejectsANewEntryForAFolderThatDoesNotExist(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['folder:20']);
		$this->userFolder->method('getFirstNodeById')->willReturn(null);
		$this->agentScopeMapper->expects($this->never())->method('deleteByAgentId');

		$this->expectException(BadRequestException::class);
		$this->service->setScope(self::USER, self::AGENT_ID, [
			['app' => 'files', 'itemId' => 'folder:20'],
			['app' => 'files', 'itemId' => 'folder:21'],
		]);
	}

	public function testChoosingEverythingKeepsTheEntries(): void {
		$this->givenAgent($this->makeAgent());
		$this->personalAgentMapper->expects($this->once())->method('setUnrestricted')->with(self::AGENT_ID, true);
		$this->agentScopeMapper->expects($this->never())->method('deleteByAgentId');
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->service->setScope(self::USER, self::AGENT_ID, null, true);
	}

	public function testSetScopeOnlyIfUnsetStoresTheFirstChoice(): void {
		$this->givenAgent($this->makeAgent(isUnrestricted: null));
		$this->personalAgentMapper->expects($this->once())->method('setUnrestrictedIfUnset')->with(self::AGENT_ID, false)->willReturn(true);
		$this->personalAgentMapper->expects($this->never())->method('setUnrestricted');
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID);
		$this->agentScopeMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->service->setScope(self::USER, self::AGENT_ID, [['app' => 'files', 'itemId' => null]], onlyIfUnset: true);
	}

	public function testSetScopeOnlyIfUnsetKeepsAChoiceMadeMeanwhile(): void {
		// read as not chosen, but another request stored a choice before this one got to it
		$this->givenAgent($this->makeAgent(isUnrestricted: null));
		$this->personalAgentMapper->method('setUnrestrictedIfUnset')->willReturn(false);
		$this->agentScopeMapper->expects($this->never())->method('deleteByAgentId');
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->service->setScope(self::USER, self::AGENT_ID, [['app' => 'files', 'itemId' => null]], onlyIfUnset: true);
	}

	public function testAddingWhileEverythingIsAllowedDoesNotLimitTheAgent(): void {
		$agent = $this->makeAgent(isUnrestricted: true);
		$this->givenAgent($agent);
		$this->givenScope('deck', []);
		$this->personalAgentMapper->expects($this->never())->method('setUnrestrictedIfUnset');
		$this->agentScopeMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
		$this->assertTrue($agent->getIsUnrestricted());
	}

	public function testSeveralItemsAreAnsweredInTheirOrder(): void {
		$this->givenAgent($this->makeAgent());
		$this->agentScopeMapper->expects($this->exactly(2))
			->method('getByAgentIdAndApp')
			->willReturnCallback(function (int $agentId, string $app): array {
				$entry = new AgentScope();
				$entry->setApp($app);
				$entry->setItemId($app === 'deck' ? 'board:1' : null);
				return [$entry];
			});

		$this->assertSame([false, true, true, false], $this->service->areInScope(self::USER, self::AGENT_ID, [
			['app' => 'deck', 'itemId' => 'board:2'],
			['app' => 'mail', 'itemId' => null],
			['app' => 'deck', 'itemId' => 'board:1'],
			['app' => 'deck', 'itemId' => null],
		]));
	}

	public function testAFileEntryCoversOnlyThatFile(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', ['file:12']);
		$plan = $this->makeFile(12, '/user1/files/plan.pdf', $this->userFolder);
		$other = $this->makeFile(13, '/user1/files/other.pdf', $this->userFolder);
		$this->userFolder->method('get')->willReturnCallback(static fn (string $path): Node => match ($path) {
			'/plan.pdf' => $plan,
			'/other.pdf' => $other,
			default => throw new FilesNotFoundException(),
		});
		$this->givenNoAssistantFolderMatch();

		$this->assertSame([true, false, false, false], $this->service->areInScope(self::USER, self::AGENT_ID, [
			['app' => 'files', 'itemId' => 'path:/plan.pdf'],
			['app' => 'files', 'itemId' => 'path:/other.pdf'],
			['app' => 'files', 'itemId' => 'path:/new.pdf'],
			['app' => 'files', 'itemId' => 'path:/'],
		]));
	}

	public function testNewItemsCanBeAllowedWithoutOpeningExistingOnes(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', ['new']);

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'new'));
		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'board:1'));
		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', null));
	}

	public function testAnItemInScopeDoesNotAllowNewOnes(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', ['board:1']);

		$this->assertFalse($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'new'));
	}

	public function testAWholeAppInScopeAllowsNewItems(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', [null]);

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'new'));
	}

	public function testAllowingNewItemsStoresThem(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', []);
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('deck', $entry->getApp());
				$this->assertSame('new', $entry->getItemId());
				return $entry;
			});

		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'new');
	}

	public function testNewItemsCannotBeAllowedInAppsTheAgentDoesNotCreateThemIn(): void {
		$this->givenAgent($this->makeAgent());
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addToScope(self::USER, self::AGENT_ID, 'mail', 'new');
	}
}
