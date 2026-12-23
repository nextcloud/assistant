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

	private function makeAgent(string $userId = self::USER, bool $isScopeSet = true): PersonalAgent {
		$agent = new PersonalAgent();
		$agent->setId(self::AGENT_ID);
		$agent->setUserId($userId);
		$agent->setIsScopeSet($isScopeSet);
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
				$this->assertFalse($agent->getIsScopeSet());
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

	public function testEverythingIsInScopeUntilTheScopeIsSet(): void {
		$this->givenAgent($this->makeAgent(isScopeSet: false));
		$this->agentScopeMapper->expects($this->never())->method('getByAgentIdAndApp');

		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'deck', 'board:1'));
		$this->assertTrue($this->service->isInScope(self::USER, self::AGENT_ID, 'mail', null));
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

	public function testAPathOfFoldersThatDoNotExistYetEndsAtTheUserFolder(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$this->userFolder->method('get')->willThrowException(new FilesNotFoundException());
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('folder:1', $entry->getItemId());
				return $entry;
			});

		$this->service->addToScope(self::USER, self::AGENT_ID, 'files', 'path:/new/plan.md');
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
			'isScopeSet' => true,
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

	public function testAddingToAScopeThatIsNotSetStartsFromThatEntryAlone(): void {
		$agent = $this->makeAgent(isScopeSet: false);
		$this->givenAgent($agent);
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID);
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('deck', $entry->getApp());
				$this->assertSame('board:1', $entry->getItemId());
				return $entry;
			});
		$this->personalAgentMapper->expects($this->once())->method('markScopeSet')->with(self::AGENT_ID)->willReturn(true);

		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
		$this->assertTrue($agent->getIsScopeSet());
	}

	public function testAddingWhileAnotherRequestSetsTheScopeKeepsItsEntries(): void {
		$this->givenAgent($this->makeAgent(isScopeSet: false));
		$this->personalAgentMapper->method('markScopeSet')->willReturn(false);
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

	public function testAddingAFileAddsTheFolderItIsIn(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$this->userFolder->method('getFirstNodeById')->with(12)->willReturn($this->makeFile(12, '/user1/files/Projects/x.txt', $projects));
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('folder:10', $entry->getItemId());
				return $entry;
			});

		$this->service->addToScope(self::USER, self::AGENT_ID, 'files', 'file:12');
	}

	public function testAddingAPathThatDoesNotExistYetAddsTheClosestFolder(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('files', []);
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$this->userFolder->method('get')->willReturnCallback(function (string $path) use ($projects): Node {
			if ($path === '/Projects') {
				return $projects;
			}
			throw new FilesNotFoundException();
		});
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('folder:10', $entry->getItemId());
				return $entry;
			});

		$this->service->addToScope(self::USER, self::AGENT_ID, 'files', 'path:/Projects/new/plan.md');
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

	public function testARequestForAFileIsDescribedByTheFolderItGrants(): void {
		$projects = $this->makeFolder(10, '/user1/files/Projects', $this->userFolder);
		$this->userFolder->method('getFirstNodeById')->with(12)->willReturn($this->makeFile(12, '/user1/files/Projects/x.txt', $projects));
		$this->userFolder->method('getRelativePath')->with('/user1/files/Projects')->willReturn('/Projects');

		$this->assertSame(
			['app' => 'files', 'appName' => 'Files', 'itemId' => 'file:12', 'folder' => '/Projects'],
			$this->service->describeRequest(self::USER, 'files', 'file:12'),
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
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r']],
			['name' => 'request_access', 'args' => ['app' => 'Deck!', 'reason' => 'malformed']],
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
			['name' => 'request_access', 'args' => ['app' => 'files', 'item' => 'file:404', 'reason' => 'r']],
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r']],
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
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r']],
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:2', 'reason' => 'r']],
		]);
	}

	public function testConfirmedAccessDoesNotNarrowAScopeThatIsNotSet(): void {
		// while the scope is not set everything is in scope, adding would narrow it to this item
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent(isScopeSet: false));
		$this->agentScopeMapper->expects($this->never())->method('deleteByAgentId');
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->service->grantRequestedAccess(self::USER, [
			['name' => 'request_access', 'args' => ['app' => 'deck', 'item' => 'board:1', 'reason' => 'r']],
		]);
	}

	public function testACreatedItemIsAddedToAScopeThatIsSet(): void {
		$agent = $this->makeAgent();
		$this->personalAgentMapper->method('getByUserId')->willReturn($agent);
		$this->givenAgent($agent);
		$this->givenScope('deck', ['board:1']);
		$this->agentScopeMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(function (AgentScope $entry) {
				$this->assertSame('board:12', $entry->getItemId());
				return $entry;
			});

		$this->service->addCreatedItem(self::USER, 'deck', 'board:12');
	}

	public function testACreatedItemDoesNotSetTheScope(): void {
		// while the scope is not set everything is in scope, adding would narrow it to this item
		$this->personalAgentMapper->method('getByUserId')->willReturn($this->makeAgent(isScopeSet: false));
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

	public function testTheAgentMayCreateInAnAppWithSomeOfItsItemsInScope(): void {
		$this->givenAgent($this->makeAgent());
		$this->givenScope('deck', ['board:1']);

		$this->assertTrue($this->service->mayCreateIn(self::USER, self::AGENT_ID, 'deck'));
	}

	public function testTheAgentMayNotCreateInAnAppLeftOutOfTheScope(): void {
		$this->givenAgent($this->makeAgent());

		$this->assertFalse($this->service->mayCreateIn(self::USER, self::AGENT_ID, 'deck'));
	}

	public function testTheAgentMayCreateAnywhereWhileTheScopeIsNotSet(): void {
		$this->givenAgent($this->makeAgent(isScopeSet: false));
		$this->agentScopeMapper->expects($this->never())->method('getByAgentIdAndApp');

		$this->assertTrue($this->service->mayCreateIn(self::USER, self::AGENT_ID, 'deck'));
	}

	public function testAddingToTheScopeOfAnotherUserIsRejected(): void {
		$this->givenAgent($this->makeAgent('other'));
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->expectException(NotFoundException::class);
		$this->service->addToScope(self::USER, self::AGENT_ID, 'deck', 'board:1');
	}

	public function testRemovingFromAScopeThatIsNotSetIsRejected(): void {
		$this->givenAgent($this->makeAgent(isScopeSet: false));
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

	public function testSetScopeReplacesTheEntriesWithoutDuplicatesAndMarksTheScopeSet(): void {
		$this->givenAgent($this->makeAgent());
		$this->personalAgentMapper->expects($this->once())->method('setScopeSet')->with(self::AGENT_ID);
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID);
		$inserted = [];
		$this->agentScopeMapper->method('insert')->willReturnCallback(function (AgentScope $entry) use (&$inserted) {
			$inserted[] = [$entry->getApp(), $entry->getItemId()];
			return $entry;
		});

		$replaced = $this->service->setScope(self::USER, self::AGENT_ID, [
			['app' => 'mail', 'itemId' => null],
			['app' => 'deck', 'itemId' => 'board:1'],
			['app' => 'deck', 'itemId' => 'board:1'],
		]);

		$this->assertTrue($replaced);
		$this->assertSame([['mail', null], ['deck', 'board:1']], $inserted);
	}

	public function testSetScopeOnlyIfUnsetSetsTheFirstScope(): void {
		$this->givenAgent($this->makeAgent(isScopeSet: false));
		$this->personalAgentMapper->expects($this->once())->method('markScopeSet')->with(self::AGENT_ID)->willReturn(true);
		$this->personalAgentMapper->expects($this->never())->method('setScopeSet');
		$this->agentScopeMapper->expects($this->once())->method('deleteByAgentId')->with(self::AGENT_ID);
		$this->agentScopeMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->assertTrue($this->service->setScope(self::USER, self::AGENT_ID, [['app' => 'files', 'itemId' => null]], true));
	}

	public function testSetScopeOnlyIfUnsetKeepsAScopeSetMeanwhile(): void {
		// read as unset, but another request set the scope before this one got to it
		$this->givenAgent($this->makeAgent(isScopeSet: false));
		$this->personalAgentMapper->method('markScopeSet')->willReturn(false);
		$this->agentScopeMapper->expects($this->never())->method('deleteByAgentId');
		$this->agentScopeMapper->expects($this->never())->method('insert');

		$this->assertFalse($this->service->setScope(self::USER, self::AGENT_ID, [['app' => 'files', 'itemId' => null]], true));
	}
}
