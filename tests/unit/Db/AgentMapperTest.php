<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests;

use OCA\Assistant\Db\AgentMapper;

class AgentMapperTest extends \PHPUnit\Framework\TestCase {

	/**
	 * @dataProvider evaluateAclDataProvider
	 * @param list<array{type: string, target: string}> $entries
	 * @param list<string> $groupIds
	 */
	public function testEvaluateAcl(array $entries, bool $restricted, string $userId, array $groupIds, bool $expected) {
		self::assertEquals($expected, AgentMapper::evaluateAcl($entries, $restricted, $userId, $groupIds));
	}

	public function evaluateAclDataProvider(): array {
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
}
