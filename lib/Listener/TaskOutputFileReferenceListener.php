<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * @implements IEventListener<RenderReferenceEvent>
 */
class TaskOutputFileReferenceListener implements IEventListener {
	public function __construct(
		private IAppManager $appManager,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof RenderReferenceEvent) {
			return;
		}

		// the app may be restricted to some groups, in that case
		// do not load any assistant script for this user
		if (!$this->appManager->isEnabledForUser(Application::APP_ID)) {
			return;
		}

		Util::addScript(Application::APP_ID, Application::APP_ID . '-taskOutputFileReference');
	}
}
