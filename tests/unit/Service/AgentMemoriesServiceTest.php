<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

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
	private function folder(string $name, array $children = []): Folder&MockObject {
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn($name);
		$folder->method('getDirectoryListing')->willReturn($children);
		return $folder;
	}

	private function file(string $name): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$fileId = $this->nextFileId++;
		$file->method('getId')->willReturn($fileId);
		$file->method('getMTime')->willReturn(1000 + $fileId);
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
			['path' => 'general_notes.md', 'fileId' => $general->getId(), 'mtime' => 1000 + $general->getId()],
			['path' => 'Personal/reading_list.md', 'fileId' => $reading->getId(), 'mtime' => 1000 + $reading->getId()],
			['path' => 'upper_case_extension.MD', 'fileId' => $upperCase->getId(), 'mtime' => 1000 + $upperCase->getId()],
			['path' => 'work/career_plans.md', 'fileId' => $career->getId(), 'mtime' => 1000 + $career->getId()],
			['path' => 'work/projects/alpha_project.markdown', 'fileId' => $alpha->getId(), 'mtime' => 1000 + $alpha->getId()],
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
			['path' => 'general_notes.md', 'fileId' => $general->getId(), 'mtime' => 1000 + $general->getId()],
			['path' => 'Personal/reading_list.md', 'fileId' => $reading->getId(), 'mtime' => 1000 + $reading->getId()],
		], $this->service->listMemories('alice'));
	}

	public function testListMemoriesThrowsWhenMemoriesFolderIsUnreadable(): void {
		$root = $this->createMock(Folder::class);
		$root->method('getDirectoryListing')->willThrowException(new StorageNotAvailableException());
		$this->givenMemoriesFolder($root);

		$this->expectException(StorageNotAvailableException::class);
		$this->service->listMemories('alice');
	}

	public function testDeleteMemoryDeletesFileInMemoriesFolder(): void {
		$memory = $this->file('travel.md');
		$memory->expects($this->once())->method('delete');
		$folder = $this->folder('Memories');
		$folder->method('getFirstNodeById')->with($memory->getId())->willReturn($memory);
		$this->givenMemoriesFolder($folder);

		$this->service->deleteMemory('alice', $memory->getId());
	}

	public function testDeleteMemoryRefusesFilesOutsideMemoriesFolder(): void {
		$folder = $this->folder('Memories');
		// the file is not inside the user's memories folder, e.g. a file of another user
		$folder->method('getFirstNodeById')->with(42)->willReturn(null);
		$this->givenMemoriesFolder($folder);

		$this->expectException(NotFoundException::class);
		$this->service->deleteMemory('alice', 42);
	}

	public function testDeleteMemoryRefusesNonMemoryFiles(): void {
		$notes = $this->file('notes.txt');
		$notes->expects($this->never())->method('delete');
		$folder = $this->folder('Memories');
		$folder->method('getFirstNodeById')->with($notes->getId())->willReturn($notes);
		$this->givenMemoriesFolder($folder);

		$this->expectException(NotFoundException::class);
		$this->service->deleteMemory('alice', $notes->getId());
	}
}
