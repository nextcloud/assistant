<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests;

use OCA\Assistant\Db\AgentMapper;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AgentMapperTest extends TestCase {

	/**
	 * @dataProvider evaluateAclDataProvider
	 * @param list<array{type: string, target: string}> $entries
	 * @param list<string> $groupIds
	 */
	public function testEvaluateAcl(array $entries, bool $restricted, string $userId, array $groupIds, bool $expected) {
		self::assertEquals($expected, AgentMapper::evaluateAcl($entries, $restricted, $userId, $groupIds));
	}

	public static function evaluateAclDataProvider(): array {
		$userEntry = ['type' => 'user', 'target' => 'alice'];
		$groupEntry = ['type' => 'group', 'target' => 'devs'];
		return [
			// an empty access list grants access to everybody
			[[], false, 'alice', [], true],
			// ...unless the agent is restricted: then nobody has access
			[[], true, 'alice', ['devs'], false],
			// a non-empty access list grants access to the listed users
			[[$userEntry], false, 'alice', [], true],
			[[$userEntry], true, 'alice', [], true],
			// ...and to the users of the listed groups
			[[$groupEntry], false, 'alice', ['others'], false],
			[[$groupEntry], true, 'alice', ['others', 'devs'], true],
			// a user who is not listed has no access
			[[$userEntry, $groupEntry], false, 'bob', ['others'], false],
		];
	}

	/**
	 * The access check must fail closed when the agent row is gone, e.g. the
	 * agent was deleted while a Talk handler was still running with the
	 * loaded agent: an empty access list of a missing agent must not be read
	 * as "every user has access".
	 */
	public function testCanUserAccessDeniesAccessWhenTheAgentRowIsMissing(): void {
		/** @var IResult&MockObject $aclResult */
		$aclResult = $this->createMock(IResult::class);
		$aclResult->method('fetchAssociative')->willReturn(false);
		/** @var IResult&MockObject $restrictedResult */
		$restrictedResult = $this->createMock(IResult::class);
		$restrictedResult->method('fetchOne')->willReturn(false);

		/** @var IQueryBuilder&MockObject $queryBuilder */
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$queryBuilder->method('select')->willReturnSelf();
		$queryBuilder->method('from')->willReturnSelf();
		$queryBuilder->method('where')->willReturnSelf();
		$queryBuilder->method('orderBy')->willReturnSelf();
		$queryBuilder->method('createPositionalParameter')->willReturnArgument(0);
		$queryBuilder->method('executeQuery')->willReturnOnConsecutiveCalls($aclResult, $restrictedResult);

		/** @var IDBConnection&MockObject $db */
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($queryBuilder);

		$mapper = new AgentMapper($db);
		self::assertFalse($mapper->canUserAccess(1, 'alice', ['devs']));
	}
}
