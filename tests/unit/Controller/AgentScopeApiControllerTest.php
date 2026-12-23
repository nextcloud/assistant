<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Controller;

use OCA\Assistant\Controller\AgentScopeApiController;
use OCA\Assistant\Db\PersonalAgent;
use OCA\Assistant\Service\AgentScopeService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\NotFoundException;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class AgentScopeApiControllerTest extends TestCase {

	private AgentScopeService&MockObject $agentScopeService;
	private ISession&MockObject $session;

	protected function setUp(): void {
		parent::setUp();
		$this->agentScopeService = $this->createMock(AgentScopeService::class);
		$this->session = $this->createMock(ISession::class);
	}

	private function makeController(?string $userId = 'user1', ?string $exAppId = null): AgentScopeApiController {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name) => $name === 'ex-app-id' ? ($exAppId ?? '') : '');
		return new AgentScopeApiController(
			'assistant',
			$request,
			$l10n,
			$this->agentScopeService,
			$this->session,
			$userId,
		);
	}

	private function givenExAppRequest(): void {
		$this->session->method('get')->with('app_api')->willReturn(true);
	}

	public function testGetAgentReturnsTheAgentOfTheUser(): void {
		$agent = new PersonalAgent();
		$agent->setId(7);
		$agent->setUserId('user1');
		$agent->setIsScopeSet(false);
		$this->agentScopeService->method('getOrCreateAgent')->with('user1')->willReturn($agent);

		$response = $this->makeController()->getAgent();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['agent' => ['id' => 7, 'isScopeSet' => false]], $response->getData());
	}

	public function testUnauthenticatedRequestsAreRejected(): void {
		$this->agentScopeService->expects($this->never())->method($this->anything());
		$controller = $this->makeController(null);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->getAgent()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->isInScope(7, 'deck', 'board:1')->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->addToScope(7, 'deck', 'board:1')->getStatus());
	}

	public function testExAppsCannotChangeTheScope(): void {
		$this->givenExAppRequest();
		$this->agentScopeService->expects($this->never())->method('addToScope');
		$this->agentScopeService->expects($this->never())->method('removeFromScope');
		$this->agentScopeService->expects($this->never())->method('setScope');
		$controller = $this->makeController();

		$this->assertSame(Http::STATUS_FORBIDDEN, $controller->addToScope(7, 'deck', 'board:1')->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $controller->removeFromScope(7, 'deck', 'board:1')->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $controller->setScope(7, [])->getStatus());
	}

	public function testUserAddsToTheScopeAndGetsTheNewScope(): void {
		$scope = ['isScopeSet' => true, 'entries' => [['app' => 'deck', 'itemId' => 'board:1']]];
		$this->agentScopeService->expects($this->once())->method('addToScope')->with('user1', 7, 'deck', 'board:1');
		$this->agentScopeService->method('getScope')->with('user1', 7)->willReturn($scope);

		$response = $this->makeController()->addToScope(7, 'deck', 'board:1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($scope, $response->getData());
	}

	public function testCheckReturnsWhetherTheItemIsInScope(): void {
		$this->agentScopeService->method('isInScope')->with('user1', 7, 'files', 'path:/Projects/x.md')->willReturn(true);

		$response = $this->makeController()->isInScope(7, 'files', 'path:/Projects/x.md');

		$this->assertSame(['inScope' => true], $response->getData());
	}

	public function testAttachedFilesAreParsedFromTheList(): void {
		$this->agentScopeService->expects($this->once())
			->method('isInScope')
			->with('user1', 7, 'files', 'path:/Other/notes.md', [21, 35])
			->willReturn(true);

		$response = $this->makeController()->isInScope(7, 'files', 'path:/Other/notes.md', '21,x,35,');

		$this->assertSame(['inScope' => true], $response->getData());
	}

	public function testCheckForANewItemAsksWhetherTheAgentMayCreateInTheApp(): void {
		$this->agentScopeService->expects($this->never())->method('isInScope');
		$this->agentScopeService->method('mayCreateIn')->with('user1', 7, 'deck')->willReturn(false);

		$response = $this->makeController()->isInScope(7, 'deck', newItem: true);

		$this->assertSame(['inScope' => false], $response->getData());
	}

	public function testCheckForANewItemWithAnItemIdIsABadRequest(): void {
		$this->agentScopeService->expects($this->never())->method('mayCreateIn');

		$response = $this->makeController()->isInScope(7, 'deck', 'board:1', newItem: true);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testAgentOfAnotherUserIsNotFound(): void {
		$this->agentScopeService->method('isInScope')->willThrowException(new NotFoundException('Agent not found'));

		$response = $this->makeController()->isInScope(8, 'deck', 'board:1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testInvalidItemIsABadRequest(): void {
		$this->agentScopeService->method('addToScope')->willThrowException(new BadRequestException('Invalid item id'));

		$response = $this->makeController()->addToScope(7, 'deck', 'nonsense');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testMalformedScopeEntriesAreABadRequest(): void {
		$this->agentScopeService->expects($this->never())->method('setScope');

		$response = $this->makeController()->setScope(7, [['itemId' => 'board:1']]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testTheContextAgentAddsTheItemsItCreated(): void {
		$this->agentScopeService->expects($this->once())->method('addCreatedItem')->with('user1', 'deck', 'board:12');

		$response = $this->makeController('user1', 'context_agent')->addCreatedItem('deck', 'board:12');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testOtherExAppsCannotAddCreatedItems(): void {
		$this->agentScopeService->expects($this->never())->method('addCreatedItem');

		$response = $this->makeController('user1', 'some_other_app')->addCreatedItem('deck', 'board:12');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testSetScopePassesEntriesWithoutItemIdAsWholeApps(): void {
		$this->agentScopeService->expects($this->once())
			->method('setScope')
			->with('user1', 7, [['app' => 'files', 'itemId' => null], ['app' => 'deck', 'itemId' => 'board:1']], false);
		$this->agentScopeService->method('getScope')->willReturn(['isScopeSet' => true, 'entries' => []]);

		$response = $this->makeController()->setScope(7, [['app' => 'files'], ['app' => 'deck', 'itemId' => 'board:1']]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testSetScopePassesOnlyIfUnset(): void {
		$this->agentScopeService->expects($this->once())
			->method('setScope')
			->with('user1', 7, [['app' => 'files', 'itemId' => null]], true)
			->willReturn(false);
		$this->agentScopeService->method('getScope')->willReturn(['isScopeSet' => true, 'entries' => []]);

		$response = $this->makeController()->setScope(7, [['app' => 'files']], true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}
}
