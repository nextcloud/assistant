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
use Psr\Log\LoggerInterface;

/**
 * Provisioning of the Nextcloud user account backing a team agent
 */
class TeamAgentUserService {

	private const PASSWORD_LENGTH = 40;
	/** The display name column of the default database backend is limited to 64 characters */
	private const MAX_DISPLAY_NAME_LENGTH = 64;

	public function __construct(
		private IUserManager $userManager,
		private IEventDispatcher $eventDispatcher,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Create the NC user used by a team agent, if it does not exist yet.
	 * The user gets a random password that is never shown or stored,
	 * so the account cannot be used to log in.
	 *
	 * @return IUser
	 * @throws TeamAgentUserException if the user id is not available or creation failed
	 */
	public function createTeamAgentUser(string $name, string $userId): IUser {
		$userId = trim(mb_strtolower($userId));
		if (!preg_match('/^[a-z0-9_\.\-@]+$/', $userId)) {
			throw new TeamAgentUserException($this->l10n->t('Invalid team agent user id. Allowed characters: lowercase letters, digits, dot, dash, underscore and @'));
		}
		if ($this->userManager->userExists($userId)) {
			throw new TeamAgentUserException($this->l10n->t('The user id "%s" already exists. Please choose another one.', [$userId]));
		}
		if (mb_strlen($name) > self::MAX_DISPLAY_NAME_LENGTH) {
			// the account creation must fail before the user is created, so
			// the admin can retry with a shorter name and the same id
			throw new TeamAgentUserException($this->l10n->t('The display name is too long'));
		}

		// a password policy app provides a compliant password through the event;
		// the fallback must never be shown or stored anyway, the account cannot be used to log in
		$event = new GenerateSecurePasswordEvent();
		$this->eventDispatcher->dispatchTyped($event);
		$password = $event->getPassword() ?? bin2hex(random_bytes(self::PASSWORD_LENGTH));
		try {
			$user = $this->userManager->createUser($userId, $password);
		} catch (\Throwable $e) {
			// no rollback by login: the account may have been created by someone
			// else since the check above. If createUser() failed after storing
			// the account, it stays and an admin has to delete it
			throw new TeamAgentUserException($this->l10n->t('Failed to create the team agent user "%s"', [$userId]) . ': ' . $e->getMessage(), previous: $e);
		}
		if ($user === false) {
			throw new TeamAgentUserException($this->l10n->t('Failed to create the team agent user "%s"', [$userId]));
		}
		try {
			$user->setDisplayName($name);
		} catch (\Throwable $e) {
			// do not leave a half-created account behind: the admin must be
			// able to retry with a shorter name or another id
			try {
				$user->delete();
			} catch (\Throwable $deleteException) {
				$this->logger->error('Failed to delete the user account of a half-created team agent', ['exception' => $deleteException]);
			}
			throw new TeamAgentUserException($this->l10n->t('Failed to create the team agent user "%s"', [$userId]) . ': ' . $e->getMessage(), previous: $e);
		}
		return $user;
	}

	/**
	 * Delete the NC user backing a team agent, when it exists.
	 * Used when a team agent creation failed after its user account was created,
	 * to not leave an orphan account behind.
	 */
	public function deleteTeamAgentUser(string $userId): void {
		$user = $this->userManager->get(trim(mb_strtolower($userId)));
		if ($user !== null) {
			$user->delete();
		}
	}
}
