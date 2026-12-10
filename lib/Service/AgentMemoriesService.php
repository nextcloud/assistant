<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use InvalidArgumentException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use RuntimeException;

/**
 * @psalm-import-type AssistantMemoryFolderPage from \OCA\Assistant\ResponseDefinitions
 */
class AgentMemoriesService {

	// must match MEMORIES_RELATIVE_FOLDER_PATH in context_agent
	public const MEMORIES_FOLDER_PATH = 'Context Agent/Memories';
	// must match MAX_MEMORY_FOLDER_DEPTH in context_agent
	private const MAX_FOLDER_DEPTH = 2;
	private const MEMORY_FILE_EXTENSIONS = ['md', 'markdown'];
	public const PAGE_SIZE = 20;

	public function __construct(
		private AssistantService $assistantService,
	) {
	}

	/**
	 * List one level of the memories folder: its subfolders, then its memory files, each newest first.
	 * Subfolders deeper than the Context Agent reads are left out.
	 *
	 * @param string $path folder path relative to the memories folder, '' for the memories folder itself
	 * @return AssistantMemoryFolderPage entry paths are relative to the memories folder
	 * @throws InvalidArgumentException if the path is not a folder path the Context Agent reads
	 * @throws NotFoundException if the folder does not exist or is not a folder
	 * @throws NotPermittedException if the memories folder cannot be created or read
	 * @throws RuntimeException if the memories path or its parent exists but is not a folder
	 * @throws \OC\User\NoUserException if the user does not exist
	 */
	public function listMemoryFolder(string $userId, string $path, int $offset, int $limit): array {
		$parts = $path === '' ? [] : explode('/', $path);
		if (count($parts) > self::MAX_FOLDER_DEPTH) {
			throw new InvalidArgumentException('Memory folder path is too deep: ' . $path);
		}
		foreach ($parts as $part) {
			if ($part === '' || $part === '.' || $part === '..') {
				throw new InvalidArgumentException('Invalid memory folder path: ' . $path);
			}
		}

		$folder = $this->getMemoriesFolder($userId);
		if ($path !== '') {
			$folder = $folder->get($path);
			if (!$folder instanceof Folder) {
				throw new NotFoundException('Not a memory folder: ' . $path);
			}
		}

		$folders = [];
		$files = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof Folder) {
				if (count($parts) < self::MAX_FOLDER_DEPTH) {
					$folders[] = $node;
				}
			} elseif ($node instanceof File
				&& in_array(strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION)), self::MEMORY_FILE_EXTENSIONS, true)) {
				$files[] = $node;
			}
		}
		$newestFirst = static fn (Node $a, Node $b): int => ($b->getMTime() <=> $a->getMTime())
			?: strnatcasecmp($a->getName(), $b->getName());
		usort($folders, $newestFirst);
		usort($files, $newestFirst);
		$nodes = array_merge($folders, $files);

		$prefix = $path === '' ? '' : $path . '/';
		return [
			'entries' => array_map(static fn (Node $node): array => [
				'name' => $node->getName(),
				'path' => $prefix . $node->getName(),
				'type' => $node instanceof Folder ? 'folder' : 'file',
				'fileId' => $node->getId(),
			], array_slice($nodes, max(0, $offset), max(0, $limit))),
			'total' => count($nodes),
		];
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
