<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\Events\GenerateSecurePasswordEvent;

/**
 * Provisioning of the Nextcloud user account backing an agent
 */
class AgentUserService {

	private const PASSWORD_LENGTH = 40;
	/** The display name column of the default database backend is limited to 64 characters */
	private const MAX_DISPLAY_NAME_LENGTH = 64;

	public function __construct(
		private IUserManager $userManager,
		private IEventDispatcher $eventDispatcher,
		private IL10N $l10n,
	) {
	}

	/**
	 * Create the NC user used by an agent, if it does not exist yet.
	 * The user gets a random password that is never shown or stored,
	 * so the account cannot be used to log in.
	 *
	 * @return IUser
	 * @throws AgentUserException if the user id is not available or creation failed
	 */
	public function createAgentUser(string $name, string $userId): IUser {
		$userId = trim(mb_strtolower($userId));
		if (!preg_match('/^[a-z0-9_\.\-@]+$/', $userId)) {
			throw new AgentUserException($this->l10n->t('Invalid agent user id. Allowed characters: lowercase letters, digits, dot, dash, underscore and @'));
		}
		if ($this->userManager->userExists($userId)) {
			throw new AgentUserException($this->l10n->t('The user id "%s" already exists. Please choose another one.', [$userId]));
		}
		if (mb_strlen($name) > self::MAX_DISPLAY_NAME_LENGTH) {
			// the account creation must fail before the user is created, so
			// the admin can retry with a shorter name and the same id
			throw new AgentUserException($this->l10n->t('The display name is too long'));
		}

		// a password policy app provides a compliant password through the event;
		// the fallback must never be shown or stored anyway, the account cannot be used to log in
		$event = new GenerateSecurePasswordEvent();
		$this->eventDispatcher->dispatchTyped($event);
		$password = $event->getPassword() ?? bin2hex(random_bytes(self::PASSWORD_LENGTH));
		try {
			$user = $this->userManager->createUser($userId, $password);
			$user->setDisplayName($name);
		} catch (\Exception $e) {
			// do not leave a half-created account behind: the admin must be
			// able to retry with a shorter name or another id
			$this->deleteAgentUser($userId);
			throw new AgentUserException($this->l10n->t('Failed to create the agent user "%s"', [$userId]) . ': ' . $e->getMessage(), previous: $e);
		}
		return $user;
	}

	/**
	 * Delete the NC user backing an agent, when it exists.
	 * Used when an agent creation failed after its user account was created,
	 * to not leave an orphan account behind.
	 */
	public function deleteAgentUser(string $userId): void {
		$user = $this->userManager->get(trim(mb_strtolower($userId)));
		if ($user !== null) {
			$user->delete();
		}
	}
}
