<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Migration;

use OCA\Assistant\Migration\CreateAiTag;
use OCA\Assistant\Service\SystemTagService;
use OCP\Migration\IOutput;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagNotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CreateAiTagTest extends TestCase {

	private ISystemTagManager&MockObject $systemTagManager;
	private IOutput&MockObject $output;
	private CreateAiTag $repairStep;

	protected function setUp(): void {
		parent::setUp();

		$this->systemTagManager = $this->createMock(ISystemTagManager::class);
		$this->output = $this->createMock(IOutput::class);
		$this->repairStep = new CreateAiTag($this->systemTagManager);
	}

	public function testTagIsCreatedWhenMissing(): void {
		$this->systemTagManager->method('getTag')
			->with(SystemTagService::AI_TAG_NAME, true, true)
			->willThrowException(new TagNotFoundException());
		$this->systemTagManager->expects($this->once())
			->method('createTag')
			->with(SystemTagService::AI_TAG_NAME, true, true);

		$this->repairStep->run($this->output);
	}

	public function testExistingTagIsKept(): void {
		$this->systemTagManager->method('getTag')
			->willReturn($this->createMock(ISystemTag::class));
		$this->systemTagManager->expects($this->never())->method('createTag');

		$this->repairStep->run($this->output);
	}

	public function testCreationRaceIsTolerated(): void {
		$this->systemTagManager->method('getTag')
			->willThrowException(new TagNotFoundException());
		$this->systemTagManager->method('createTag')
			->willThrowException(new TagAlreadyExistsException());

		$this->repairStep->run($this->output);
		$this->addToAssertionCount(1);
	}
}
