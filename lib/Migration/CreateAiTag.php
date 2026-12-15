<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Migration;

use OCA\Assistant\Service\SystemTagService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagNotFoundException;

/**
 * Create the "Generated using AI" system tag upfront.
 *
 * Repair steps run from the CLI context, where tag creation is always
 * allowed, so the tag exists even when tag creation is restricted to admins
 * or the assistant runs without a user context (e.g. through HaRP).
 */
class CreateAiTag implements IRepairStep {

	public function __construct(
		private ISystemTagManager $systemTagManager,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Create the "Generated using AI" system tag';
	}

	#[\Override]
	public function run(IOutput $output): void {
		try {
			$this->systemTagManager->getTag(SystemTagService::AI_TAG_NAME, true, true);
			$output->info('The "Generated using AI" system tag already exists');
		} catch (TagNotFoundException) {
			try {
				$this->systemTagManager->createTag(SystemTagService::AI_TAG_NAME, true, true);
				$output->info('Created the "Generated using AI" system tag');
			} catch (TagAlreadyExistsException) {
				$output->info('The "Generated using AI" system tag already exists');
			}
		}
	}
}
