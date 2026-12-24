<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\TeamAgentUserException;
use OCA\Assistant\Service\TeamAgentUserService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\Events\GenerateSecurePasswordEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TeamAgentUserServiceTest extends TestCase {

	private IUserManager&MockObject $userManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	private LoggerInterface&MockObject $logger;
	private TeamAgentUserService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->userManager = $this->createMock(IUserManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => str_replace('%s', (string)($parameters[0] ?? ''), $text)
		);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new TeamAgentUserService($this->userManager, $this->eventDispatcher, $l10n, $this->logger);
	}

	public function testCreatesUserWithRandomPasswordAndDisplayName(): void {
		$this->userManager->method('userExists')->willReturn(false);
		$this->userManager->expects($this->once())
			->method('createUser')
			->with('my_agent', $this->callback(static function (string $password) {
				return strlen($password) >= 32 && ctype_alnum($password);
			}))
			->willReturnCallback(function (string $userId, string $password) {
				$user = $this->createConfiguredMock(IUser::class, ['getUID' => $userId]);
				return $user;
			});

		$user = $this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
		$this->assertSame('my_agent', $user->getUID());
	}

	/**
	 * The password policy apps provide a compliant password through the
	 * GenerateSecurePasswordEvent: the user creation fails otherwise on
	 * instances whose policy rejects plain lowercase hex passwords.
	 */
	public function testUsesThePasswordProvidedByThePasswordPolicy(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(static function (GenerateSecurePasswordEvent $event) {
				$event->setPassword('Policy compliant!');
				return true;
			}));
		$this->userManager->method('userExists')->willReturn(false);
		$this->userManager->expects($this->once())
			->method('createUser')
			->with('my_agent', 'Policy compliant!')
			->willReturnCallback(function (string $userId, string $password) {
				$user = $this->createConfiguredMock(IUser::class, ['getUID' => $userId]);
				return $user;
			});

		$this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
	}

	public function testRejectsInvalidUserIds(): void {
		$this->userManager->expects($this->never())->method('createUser');
		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser('TeamAgent', 'invalid uid!');
	}

	public function testRejectsExistingUserIds(): void {
		$this->userManager->method('userExists')->willReturn(true);
		$this->userManager->expects($this->never())->method('createUser');
		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser('TeamAgent', 'admin');
	}

	/**
	 * The display name is validated before the account is created: the
	 * default database backend only rejects it when the display name is
	 * stored, which would fail the team agent creation with a 500 and leave an
	 * id that cannot be reused for a retry.
	 */
	public function testRejectsTooLongDisplayNamesBeforeCreatingTheAccount(): void {
		$this->userManager->expects($this->never())->method('createUser');
		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser(str_repeat('a', 65), 'my_agent');
	}

	/**
	 * When the display name cannot be stored (e.g. a backend rejecting it),
	 * the just-created account is deleted so a retry does not fail with
	 * "the user id already exists".
	 */
	public function testDeletesTheAccountWhenTheDisplayNameCannotBeStored(): void {
		$this->userManager->method('userExists')->willReturn(false);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('my_agent');
		$user->expects($this->once())->method('setDisplayName')
			->willThrowException(new \Exception('display name too long for the backend'));
		$this->userManager->method('createUser')->willReturn($user);
		$this->userManager->expects($this->never())->method('get');
		$user->expects($this->once())->method('delete');

		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
	}

	/**
	 * A user backend can also fail with an \Error (e.g. a TypeError).
	 */
	public function testDeletesTheAccountWhenStoringTheDisplayNameThrowsAnError(): void {
		$this->userManager->method('userExists')->willReturn(false);
		$user = $this->createMock(IUser::class);
		$user->method('setDisplayName')->willThrowException(new \TypeError('backend error'));
		$this->userManager->method('createUser')->willReturn($user);
		$this->userManager->expects($this->never())->method('get');
		$user->expects($this->once())->method('delete');

		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
	}

	/**
	 * A failed rollback is logged and does not hide the original failure.
	 */
	public function testReportsTheDisplayNameFailureWhenTheRollbackFails(): void {
		$this->userManager->method('userExists')->willReturn(false);
		$displayNameError = new \Exception('display name error');
		$deleteError = new \Exception('delete error');
		$user = $this->createMock(IUser::class);
		$user->method('setDisplayName')->willThrowException($displayNameError);
		$user->method('delete')->willThrowException($deleteError);
		$this->userManager->method('createUser')->willReturn($user);
		$this->logger->expects($this->once())->method('error')
			->with($this->anything(), ['exception' => $deleteError]);

		try {
			$this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
			$this->fail('The display name failure must be reported');
		} catch (TeamAgentUserException $e) {
			$this->assertSame($displayNameError, $e->getPrevious());
		}
	}

	/**
	 * An account with the same login can be created by someone else between
	 * the userExists() check and createUser(): that account is not deleted.
	 */
	public function testKeepsAnAccountCreatedConcurrentlyWithTheSameLogin(): void {
		$this->userManager->method('userExists')->willReturn(false);
		$this->userManager->method('createUser')
			->willThrowException(new \InvalidArgumentException('The Login is already being used'));
		$this->userManager->expects($this->never())->method('get');

		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
	}

	/**
	 * An event listener can fail with an \Error after the account was stored:
	 * the failure is reported and no account is looked up by login.
	 */
	public function testReportsAnErrorThrownWhileCreatingTheAccount(): void {
		$this->userManager->method('userExists')->willReturn(false);
		$this->userManager->method('createUser')->willThrowException(new \TypeError('listener error'));
		$this->userManager->expects($this->never())->method('get');

		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
	}

	public function testFailsWhenNoBackendCreatedTheAccount(): void {
		$this->userManager->method('userExists')->willReturn(false);
		$this->userManager->method('createUser')->willReturn(false);
		$this->userManager->expects($this->never())->method('get');

		$this->expectException(TeamAgentUserException::class);
		$this->service->createTeamAgentUser('My TeamAgent', 'my_agent');
	}
}
