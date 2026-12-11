<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Assistant\Service\AgentMemoriesService;
use OCA\Assistant\Service\AssistantService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\StorageNotAvailableException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AgentMemoriesServiceTest extends TestCase {

	private AssistantService&MockObject $assistantService;
	private LoggerInterface&MockObject $logger;
	private AgentMemoriesService $service;
	private int $nextFileId = 1;

	protected function setUp(): void {
		parent::setUp();
		$this->assistantService = $this->createMock(AssistantService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new AgentMemoriesService($this->assistantService, $this->logger);
	}

	/**
	 * @param list<Node> $children
	 */
	private function folder(string $name, array $children = [], int $mtime = 0): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn($name);
		$folder->method('getId')->willReturn($this->nextFileId++);
		$folder->method('getMTime')->willReturn($mtime);
		$folder->method('getDirectoryListing')->willReturn($children);
		return $folder;
	}

	private function file(string $name, int $mtime = 0): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getId')->willReturn($this->nextFileId++);
		$file->method('getMTime')->willReturn($mtime);
		return $file;
	}

	private function givenMemoriesFolder(Folder $folder): void {
		$this->assistantService->method('getAssistantDataSubfolder')
			->with('alice', AgentMemoriesService::MEMORIES_FOLDER_PATH)
			->willReturn($folder);
	}

	public function testListMemoriesOfEmptyFolder(): void {
		$this->givenMemoriesFolder($this->folder('Memories'));

		$this->assertSame([], $this->service->listMemories('alice'));
	}

	public function testListMemoriesReturnsMarkdownFilesUpToMaxDepthSortedByPath(): void {
		$general = $this->file('general_notes.md');
		$career = $this->file('career_plans.md');
		$alpha = $this->file('alpha_project.markdown');
		$reading = $this->file('reading_list.md');
		$upperCase = $this->file('upper_case_extension.MD');

		$this->givenMemoriesFolder($this->folder('Memories', [
			$this->folder('work', [
				$career,
				$this->folder('projects', [
					$alpha,
					$this->folder('too', [$this->file('deep.md')]),
				]),
			]),
			$general,
			$this->file('notes.txt'),
			$upperCase,
			$this->folder('Personal', [$reading]),
		]));

		$this->assertSame([
			['path' => 'general_notes.md', 'fileId' => $general->getId()],
			['path' => 'Personal/reading_list.md', 'fileId' => $reading->getId()],
			['path' => 'upper_case_extension.MD', 'fileId' => $upperCase->getId()],
			['path' => 'work/career_plans.md', 'fileId' => $career->getId()],
			['path' => 'work/projects/alpha_project.markdown', 'fileId' => $alpha->getId()],
		], $this->service->listMemories('alice'));
	}

	public function testListMemoriesSkipsUnreadableSubfolder(): void {
		$general = $this->file('general_notes.md');
		$reading = $this->file('reading_list.md');
		$broken = $this->createMock(Folder::class);
		$broken->method('getName')->willReturn('broken');
		$broken->method('getDirectoryListing')->willThrowException(new StorageNotAvailableException());

		$this->givenMemoriesFolder($this->folder('Memories', [
			$broken,
			$general,
			$this->folder('Personal', [$reading]),
		]));
		$this->logger->expects($this->once())->method('warning');

		$this->assertSame([
			['path' => 'general_notes.md', 'fileId' => $general->getId()],
			['path' => 'Personal/reading_list.md', 'fileId' => $reading->getId()],
		], $this->service->listMemories('alice'));
	}

	public function testListMemoriesThrowsWhenMemoriesFolderIsUnreadable(): void {
		$root = $this->createMock(Folder::class);
		$root->method('getDirectoryListing')->willThrowException(new StorageNotAvailableException());
		$this->givenMemoriesFolder($root);

		$this->expectException(StorageNotAvailableException::class);
		$this->service->listMemories('alice');
	}

	public function testListsEmptyFolder(): void {
		$this->givenMemoriesFolder($this->folder('Memories'));

		$this->assertSame(['entries' => [], 'total' => 0], $this->service->listMemoryFolder('alice', '', 0, 20));
	}

	public function testListsFoldersThenMemoryFilesNewestFirst(): void {
		$journal = $this->folder('journal', [], 300);
		$settings = $this->folder('settings', [], 100);
		$old = $this->file('old.md', 100);
		$new = $this->file('new.markdown', 200);
		$upperCase = $this->file('upper.MD', 200);

		$this->givenMemoriesFolder($this->folder('Memories', [
			$settings,
			$old,
			$this->file('notes.txt', 500),
			$upperCase,
			$journal,
			$new,
		]));

		$this->assertSame([
			'entries' => [
				['name' => 'journal', 'path' => 'journal', 'type' => 'folder', 'fileId' => $journal->getId()],
				['name' => 'settings', 'path' => 'settings', 'type' => 'folder', 'fileId' => $settings->getId()],
				['name' => 'new.markdown', 'path' => 'new.markdown', 'type' => 'file', 'fileId' => $new->getId()],
				['name' => 'upper.MD', 'path' => 'upper.MD', 'type' => 'file', 'fileId' => $upperCase->getId()],
				['name' => 'old.md', 'path' => 'old.md', 'type' => 'file', 'fileId' => $old->getId()],
			],
			'total' => 5,
		], $this->service->listMemoryFolder('alice', '', 0, 20));
	}

	public function testPagesThroughEntries(): void {
		$files = [];
		for ($i = 1; $i <= 5; $i++) {
			$files[] = $this->file("day-$i.md", $i);
		}
		$this->givenMemoriesFolder($this->folder('Memories', $files));

		$page = $this->service->listMemoryFolder('alice', '', 2, 2);

		$this->assertSame(['day-3.md', 'day-2.md'], array_column($page['entries'], 'name'));
		$this->assertSame(5, $page['total']);
	}

	public function testListsSubfolderWithPathsRelativeToMemoriesFolder(): void {
		$entry = $this->file('2026-12-01-digest.md');
		$month = $this->folder('2026-12', [$entry]);
		$journal = $this->folder('journal', [$month]);
		$root = $this->folder('Memories', [$journal]);
		$root->method('get')->with('journal')->willReturn($journal);
		$this->givenMemoriesFolder($root);

		$this->assertSame([
			'entries' => [
				['name' => '2026-12', 'path' => 'journal/2026-12', 'type' => 'folder', 'fileId' => $month->getId()],
			],
			'total' => 1,
		], $this->service->listMemoryFolder('alice', 'journal', 0, 20));
	}

	public function testLeavesOutFoldersAtTheDeepestLevelTheAgentReads(): void {
		$entry = $this->file('2026-12-01-digest.md');
		$month = $this->folder('2026-12', [$this->folder('too-deep', [$this->file('deep.md')]), $entry]);
		$root = $this->folder('Memories');
		$root->method('get')->with('journal/2026-12')->willReturn($month);
		$this->givenMemoriesFolder($root);

		$this->assertSame([
			'entries' => [
				['name' => '2026-12-01-digest.md', 'path' => 'journal/2026-12/2026-12-01-digest.md', 'type' => 'file', 'fileId' => $entry->getId()],
			],
			'total' => 1,
		], $this->service->listMemoryFolder('alice', 'journal/2026-12', 0, 20));
	}

	/**
	 * @return list<array{string}>
	 */
	public static function invalidPaths(): array {
		return [['a/b/c'], ['..'], ['journal/..'], ['./journal'], ['/journal'], ['journal/']];
	}

	/**
	 * @dataProvider invalidPaths
	 */
	public function testRejectsPathsTheAgentDoesNotRead(string $path): void {
		$this->assistantService->expects($this->never())->method('getAssistantDataSubfolder');

		$this->expectException(InvalidArgumentException::class);
		$this->service->listMemoryFolder('alice', $path, 0, 20);
	}

	public function testRejectsFilePath(): void {
		$root = $this->folder('Memories');
		$root->method('get')->with('notes.md')->willReturn($this->file('notes.md'));
		$this->givenMemoriesFolder($root);

		$this->expectException(NotFoundException::class);
		$this->service->listMemoryFolder('alice', 'notes.md', 0, 20);
	}
}
