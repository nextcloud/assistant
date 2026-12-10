<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Migration;

use OCA\Assistant\Service\TalkBotService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class UninstallTalkBot implements IRepairStep {

	public function __construct(
		private TalkBotService $talkBotService,
	) {
	}

	public function getName(): string {
		return 'Remove the Assistant Talk bot';
	}

	public function run(IOutput $output): void {
		$this->talkBotService->uninstall();
	}
}
