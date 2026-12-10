<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\AgentUserException;
use OCA\Assistant\Service\AgentUserService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\Events\GenerateSecurePasswordEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class AgentUserServiceTest extends TestCase {

	private IUserManager&MockObject $userManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	private AgentUserService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->userManager = $this->createMock(IUserManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => str_replace('%s', (string)($parameters[0] ?? ''), $text)
		);
		$this->service = new AgentUserService($this->userManager, $this->eventDispatcher, $l10n);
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

		$user = $this->service->createAgentUser('My Agent', 'my_agent');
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

		$this->service->createAgentUser('My Agent', 'my_agent');
	}

	public function testRejectsInvalidUserIds(): void {
		$this->userManager->expects($this->never())->method('createUser');
		$this->expectException(AgentUserException::class);
		$this->service->createAgentUser('Agent', 'invalid uid!');
	}

	public function testRejectsExistingUserIds(): void {
		$this->userManager->method('userExists')->willReturn(true);
		$this->userManager->expects($this->never())->method('createUser');
		$this->expectException(AgentUserException::class);
		$this->service->createAgentUser('Agent', 'admin');
	}
}
