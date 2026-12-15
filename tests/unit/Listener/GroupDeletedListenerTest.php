<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\GroupDeletedListener;
use OCA\Assistant\Service\TeamAgentsService;
use OCP\DB\Exception;
use OCP\EventDispatcher\GenericEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * When a group is deleted, its entries in the team agent ACLs must be cleaned up:
 * they would otherwise block saving the team agents in the admin settings and a
 * new group with the same id would inherit the access.
 */
class GroupDeletedListenerTest extends TestCase {

	private TeamAgentsService&MockObject $teamAgentsService;
	private LoggerInterface&MockObject $logger;
	private GroupDeletedListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->teamAgentsService = $this->createMock(TeamAgentsService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new GroupDeletedListener(
			$this->teamAgentsService,
			$this->logger,
		);
	}

	private function handleEvent(string $gid): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGid')->willReturn($gid);
		$this->listener->handle(new GroupDeletedEvent($group));
	}

	public function testTheGroupAclEntriesAreDeleted(): void {
		$this->teamAgentsService->expects($this->once())
			->method('deleteTeamAgentAclEntries')
			->with(TeamAgentsService::ACL_TYPE_GROUP, 'group1');

		$this->handleEvent('group1');
	}

	public function testAnErrorIsLoggedAndSwallowed(): void {
		$this->teamAgentsService->expects($this->once())
			->method('deleteTeamAgentAclEntries')
			->willThrowException(new Exception('DB error'));
		$this->logger->expects($this->once())->method('error');

		$this->handleEvent('group1');
	}

	public function testOtherEventsAreIgnored(): void {
		$this->teamAgentsService->expects($this->never())->method('deleteTeamAgentAclEntries');

		$this->listener->handle(new GenericEvent());
	}
}
