<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\BackgroundJob;

use OCA\Assistant\BackgroundJob\TeamAgentPresenceJob;
use OCA\Assistant\Db\TeamAgent;
use OCA\Assistant\Service\TeamAgentsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\User\Events\UserLiveStatusEvent;
use OCP\UserStatus\IUserStatus;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TeamAgentPresenceJobTest extends TestCase {

	private TeamAgentsService&MockObject $teamAgentsService;
	private IUserManager&MockObject $userManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	private LoggerInterface&MockObject $logger;
	private TeamAgentPresenceJob $job;

	protected function setUp(): void {
		parent::setUp();
		$this->teamAgentsService = $this->createMock(TeamAgentsService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->job = new TeamAgentPresenceJob(
			$this->createMock(ITimeFactory::class),
			$this->teamAgentsService,
			$this->userManager,
			$this->eventDispatcher,
			$this->logger,
		);
	}

	private function createTeamAgent(string $userId): TeamAgent {
		$teamAgent = new TeamAgent();
		$teamAgent->setId(1);
		$teamAgent->setUserId($userId);
		return $teamAgent;
	}

	private function runJob(): void {
		$this->invokePrivate($this->job, 'run', [null]);
	}

	public function testDispatchesALiveStatusEventForEveryTeamAgentUser(): void {
		$this->teamAgentsService->method('getAllTeamAgents')
			->willReturn([
				$this->createTeamAgent('bob'),
				$this->createTeamAgent('agent2'),
			]);
		$bob = $this->createMock(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$agent2 = $this->createMock(IUser::class);
		$agent2->method('getUID')->willReturn('agent2');
		$this->userManager->method('get')
			->willReturnCallback(static fn (string $userId) => $userId === 'bob' ? $bob : $agent2);

		$events = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(static function (object $event) use (&$events) {
				$events[] = $event;
			});

		$this->runJob();

		$this->assertCount(2, $events);
		$this->assertInstanceOf(UserLiveStatusEvent::class, $events[0]);
		$this->assertSame('bob', $events[0]->getUser()->getUID());
		$this->assertSame(IUserStatus::ONLINE, $events[0]->getStatus());
		$this->assertSame('agent2', $events[1]->getUser()->getUID());
	}

	public function testSkipsTeamAgentUsersThatDoNotExistAnymore(): void {
		$this->teamAgentsService->method('getAllTeamAgents')
			->willReturn([$this->createTeamAgent('ghost')]);
		$this->userManager->method('get')->with('ghost')->willReturn(null);
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->runJob();
	}

	public function testKeepsGoingWhenTheTeamAgentListCannotBeLoaded(): void {
		$this->teamAgentsService->method('getAllTeamAgents')
			->willThrowException(new \Exception('db down'));
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');
		$this->logger->expects($this->once())->method('warning');

		$this->runJob();
	}

	public function testKeepsGoingWhenADispatchFails(): void {
		$this->teamAgentsService->method('getAllTeamAgents')
			->willReturn([
				$this->createTeamAgent('bob'),
				$this->createTeamAgent('agent2'),
			]);
		$bob = $this->createMock(IUser::class);
		$agent2 = $this->createMock(IUser::class);
		$agent2->method('getUID')->willReturn('agent2');
		$this->userManager->method('get')
			->willReturnCallback(static fn (string $userId) => $userId === 'bob' ? $bob : $agent2);

		$this->eventDispatcher->expects($this->exactly(2))
			->method('dispatchTyped')
			->willReturnCallback(static function (object $event) use ($bob): void {
				if ($event->getUser() === $bob) {
					throw new \Exception('dispatch failed');
				}
			});
		$this->logger->expects($this->once())->method('warning');

		$this->runJob();
	}
}
