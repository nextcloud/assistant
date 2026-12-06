<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use Psr\Log\LoggerInterface;
use RuntimeException;

class AgentMemoriesService {

	// must match MEMORIES_RELATIVE_FOLDER_PATH in context_agent
	public const MEMORIES_FOLDER_PATH = 'Context Agent/Memories';
	// must match MAX_MEMORY_FOLDER_DEPTH in context_agent
	private const MAX_FOLDER_DEPTH = 2;
	private const MEMORY_FILE_EXTENSIONS = ['md', 'markdown'];

	public function __construct(
		private AssistantService $assistantService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * List the memory files the Context Agent can see for a user, sorted by path.
	 *
	 * @return list<array{path: string, fileId: int, mtime: int}> path is relative to the memories folder
	 * @throws NotFoundException if the memories folder cannot be resolved
	 * @throws NotPermittedException if the memories folder cannot be created or read
	 * @throws RuntimeException if the memories path or its parent exists but is not a folder
	 * @throws \OC\User\NoUserException if the user does not exist
	 */
	public function listMemories(string $userId): array {
		$memories = $this->listMemoriesInFolder($this->getMemoriesFolder($userId), '', 0);
		usort($memories, static fn (array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));
		return $memories;
	}

	/**
	 * @return list<array{path: string, fileId: int, mtime: int}>
	 */
	private function listMemoriesInFolder(Folder $folder, string $prefix, int $depth): array {
		try {
			$nodes = $folder->getDirectoryListing();
		} catch (\Exception $e) {
			if ($depth === 0) {
				throw $e;
			}
			// an unreadable subfolder must not hide the memories in the other folders
			$this->logger->warning('Could not list the agent memories in a folder', ['exception' => $e, 'path' => $folder->getPath()]);
			return [];
		}

		$memories = [];
		foreach ($nodes as $node) {
			$path = $prefix . $node->getName();
			if ($node instanceof Folder) {
				if ($depth < self::MAX_FOLDER_DEPTH) {
					array_push($memories, ...$this->listMemoriesInFolder($node, $path . '/', $depth + 1));
				}
			} elseif ($node instanceof File
				&& in_array(strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION)), self::MEMORY_FILE_EXTENSIONS, true)) {
				$memories[] = ['path' => $path, 'fileId' => $node->getId(), 'mtime' => $node->getMTime()];
			}
		}
		return $memories;
	}

	/**
	 * Delete a memory file of the user. It goes to the trash bin if that is enabled.
	 * Only files inside the user's memories folder can be deleted.
	 *
	 * @throws NotFoundException if the file is not a memory of the user
	 * @throws NotPermittedException if the file cannot be deleted
	 * @throws RuntimeException if the memories path or its parent exists but is not a folder
	 * @throws \OC\User\NoUserException if the user does not exist
	 */
	public function deleteMemory(string $userId, int $fileId): void {
		$folder = $this->getMemoriesFolder($userId);
		// only finds the file if it is inside the user's memories folder
		$node = $folder->getFirstNodeById($fileId);
		if (!$node instanceof File
			|| !in_array(strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION)), self::MEMORY_FILE_EXTENSIONS, true)) {
			throw new NotFoundException('Memory not found');
		}
		$node->delete();
	}

	/**
	 * Ensures the memories folder exists at "{Assistant}/Context Agent/Memories" in the user's storage.
	 *
	 * @throws NotFoundException if the user folder or the assistant data folder cannot be resolved
	 * @throws NotPermittedException if the memories folder cannot be created
	 * @throws RuntimeException if the memories path or its parent exists but is not a folder
	 * @throws \OC\User\NoUserException if the user does not exist
	 */
	public function getMemoriesFolder(string $userId): Folder {
		return $this->assistantService->getAssistantDataSubfolder($userId, self::MEMORIES_FOLDER_PATH);
	}
}
