<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\Listener\GroupDeletedListener;
use OCA\Assistant\Service\AgentsService;
use OCP\DB\Exception;
use OCP\EventDispatcher\GenericEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * When a group is deleted, its entries in the agent ACLs must be cleaned up:
 * they would otherwise block saving the agents in the admin settings and a
 * new group with the same id would inherit the access.
 */
class GroupDeletedListenerTest extends TestCase {

	private AgentsService&MockObject $agentsService;
	private LoggerInterface&MockObject $logger;
	private GroupDeletedListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->agentsService = $this->createMock(AgentsService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new GroupDeletedListener(
			$this->agentsService,
			$this->logger,
		);
	}

	private function handleEvent(string $gid): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGid')->willReturn($gid);
		$this->listener->handle(new GroupDeletedEvent($group));
	}

	public function testTheGroupAclEntriesAreDeleted(): void {
		$this->agentsService->expects($this->once())
			->method('deleteAgentAclEntries')
			->with(AgentsService::ACL_TYPE_GROUP, 'group1');

		$this->handleEvent('group1');
	}

	public function testAnErrorIsLoggedAndSwallowed(): void {
		$this->agentsService->expects($this->once())
			->method('deleteAgentAclEntries')
			->willThrowException(new Exception('DB error'));
		$this->logger->expects($this->once())->method('error');

		$this->handleEvent('group1');
	}

	public function testOtherEventsAreIgnored(): void {
		$this->agentsService->expects($this->never())->method('deleteAgentAclEntries');

		$this->listener->handle(new GenericEvent());
	}
}
