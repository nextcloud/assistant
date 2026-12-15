<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\AgentSkillsService;
use OCA\Assistant\Service\AssistantService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Skills in a folder shared without download permission, with mocked nodes
 */
class AgentSkillsServiceSharedFileTest extends TestCase {
	private const USER_ID = 'alice';

	private AssistantService&MockObject $assistantService;
	private AgentSkillsService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->assistantService = $this->createMock(AssistantService::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createLocal')->willReturn($this->createMock(ICache::class));
		$this->service = new AgentSkillsService(
			$this->assistantService,
			$this->createMock(IRootFolder::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IFilenameValidator::class),
			$this->createMock(LoggerInterface::class),
			$cacheFactory,
		);
	}

	private function mockStorage(?bool $canSeeContent): IStorage&MockObject {
		if ($canSeeContent === null) {
			$storage = $this->createMock(IStorage::class);
			$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(false);
			return $storage;
		}
		$share = $this->createMock(IShare::class);
		$share->method('canSeeContent')->willReturn($canSeeContent);
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->with(ISharedStorage::class)->willReturn(true);
		$storage->method('getShare')->willReturn($share);
		return $storage;
	}

	/**
	 * @param array<string, ?bool> $skills skill name => whether its share shows the content (null: own file)
	 * @return array<string, File&MockObject> skill name => its SKILL.md
	 */
	private function mockSkillsFolder(array $skills): array {
		$files = [];
		$skillFolders = [];
		foreach ($skills as $name => $canSeeContent) {
			$file = $this->createMock(File::class);
			$file->method('getStorage')->willReturn($this->mockStorage($canSeeContent));
			$file->method('getPath')->willReturn("/alice/files/Assistant/Context Agent/Skills/$name/SKILL.md");
			$file->method('getContent')->willReturn("---\nname: $name\ndescription: The $name skill\n---\nThe body of $name");
			$skillFolder = $this->createMock(Folder::class);
			$skillFolder->method('getName')->willReturn($name);
			$skillFolder->method('get')->with('SKILL.md')->willReturn($file);
			$files[$name] = $file;
			$skillFolders[$name] = $skillFolder;
		}
		$skillsFolder = $this->createMock(Folder::class);
		$skillsFolder->method('getDirectoryListing')->willReturn(array_values($skillFolders));
		$skillsFolder->method('nodeExists')->willReturnCallback(fn (string $name) => isset($skillFolders[$name]));
		$skillsFolder->method('get')->willReturnCallback(fn (string $name) => $skillFolders[$name]);
		$this->assistantService->method('getAssistantDataSubfolder')->willReturn($skillsFolder);
		return $files;
	}

	/**
	 * A SKILL.md from a share without download permission is left out of the list, like a WebDAV GET of it is refused.
	 */
	public function testListSkillsLeavesOutASkillWhoseContentCannotBeSeen(): void {
		$files = $this->mockSkillsFolder(['own' => null, 'shown' => true, 'hidden' => false]);
		$files['hidden']->expects($this->never())->method('getContent');

		$this->assertSame(
			[
				['name' => 'own', 'description' => 'The own skill'],
				['name' => 'shown', 'description' => 'The shown skill'],
			],
			$this->service->listSkills(self::USER_ID),
		);
	}

	public function testLoadSkillReadsASharedSkillWhoseContentCanBeSeen(): void {
		$this->mockSkillsFolder(['shown' => true]);

		$this->assertStringContainsString('The body of shown', $this->service->loadSkill(self::USER_ID, 'shown'));
	}

	/**
	 * A SKILL.md from a share without download permission is not loaded.
	 */
	public function testLoadSkillRefusesASkillWhoseContentCannotBeSeen(): void {
		$files = $this->mockSkillsFolder(['hidden' => false]);
		$files['hidden']->expects($this->never())->method('getContent');

		$this->expectException(NotFoundException::class);
		$this->service->loadSkill(self::USER_ID, 'hidden');
	}
}
