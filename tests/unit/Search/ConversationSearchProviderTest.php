<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Search;

use OCA\Assistant\Db\ChattyLLM\MessageMapper;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Db\ChattyLLM\SessionMapper;
use OCA\Assistant\Search\ConversationSearchProvider;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IFilter;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ConversationSearchProviderTest extends TestCase {
	private SessionMapper&MockObject $sessionMapper;
	private MessageMapper&MockObject $messageMapper;
	private ConversationSearchProvider $provider;
	private IUser&MockObject $user;

	protected function setUp(): void {
		parent::setUp();
		$this->sessionMapper = $this->createMock(SessionMapper::class);
		$this->messageMapper = $this->createMock(MessageMapper::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->willReturn('/apps/assistant/img/app-dark.svg');
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params) => 'https://cloud.example/apps/assistant/?sessionId=' . $params['sessionId'],
		);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$l10n->method('l')->willReturn('December 1, 2026');
		$this->provider = new ConversationSearchProvider(
			$this->sessionMapper,
			$this->messageMapper,
			$urlGenerator,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
	}

	private function makeQuery(string $term, int $limit = 5, int|string|null $cursor = null, array $filters = []): ISearchQuery&MockObject {
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getTerm')->willReturn($term);
		$query->method('getLimit')->willReturn($limit);
		$query->method('getCursor')->willReturn($cursor);
		$query->method('getFilter')->willReturnCallback(function (string $name) use ($filters) {
			if (!isset($filters[$name])) {
				return null;
			}
			$filter = $this->createMock(IFilter::class);
			$filter->method('get')->willReturn($filters[$name]);
			return $filter;
		});
		return $query;
	}

	private function makeSession(int $id, ?string $title): Session {
		$session = new Session();
		$session->setId($id);
		$session->setUserId('alice');
		$session->setTitle($title);
		$session->setTimestamp(1_764_547_200);
		return $session;
	}

	public static function dataTooShortTerm(): array {
		return [
			'empty' => [''],
			'whitespace only' => ['   '],
			'one character' => ['a'],
			'two characters' => ['ab'],
			'two characters with surrounding whitespace' => ['  ab  '],
			'two multibyte characters' => ['éé'],
		];
	}

	/**
	 * @dataProvider dataTooShortTerm
	 */
	public function testTooShortTermDoesNotSearch(string $term): void {
		$this->sessionMapper->expects(self::never())->method('searchUserSessionIds');
		$result = $this->provider->search($this->user, $this->makeQuery($term))->jsonSerialize();
		self::assertSame([], $result['entries']);
		self::assertFalse($result['isPaginated']);
	}

	public function testThreeCharacterTermIsSearched(): void {
		$this->sessionMapper->expects(self::once())
			->method('searchUserSessionIds')
			->with('alice', 'tax', null, null, 5, 0)
			->willReturn([]);
		$this->sessionMapper->method('getUserSessionsByIds')->willReturn([]);
		$this->messageMapper->method('getMessageContentsByIds')->willReturn([]);
		$result = $this->provider->search($this->user, $this->makeQuery(' tax '))->jsonSerialize();
		self::assertSame([], $result['entries']);
	}

	public function testSearchReturnsSessionsWithSnippets(): void {
		$this->sessionMapper->expects(self::once())
			->method('searchUserSessionIds')
			->with('alice', 'budget', null, null, 5, 0)
			->willReturn([7 => null, 3 => 42]);
		// the mapper does not keep the order of the search
		$this->sessionMapper->method('getUserSessionsByIds')
			->with('alice', [7, 3])
			->willReturn([$this->makeSession(3, '  '), $this->makeSession(7, 'Q4 budget summary')]);
		$this->messageMapper->method('getMessageContentsByIds')
			->with([42])
			->willReturn([42 => str_repeat('word ', 20) . 'the **budget** is fine | over plan' . str_repeat(' more', 40)]);

		$entries = $this->provider->search($this->user, $this->makeQuery(' budget '))->jsonSerialize()['entries'];

		self::assertCount(2, $entries);
		$first = $entries[0]->jsonSerialize();
		self::assertSame('Q4 budget summary', $first['title']);
		// title match only: the date is shown
		self::assertSame('December 1, 2026', $first['subline']);
		self::assertSame('https://cloud.example/apps/assistant/?sessionId=7', $first['resourceUrl']);

		$second = $entries[1]->jsonSerialize();
		self::assertSame('Untitled conversation', $second['title']);
		self::assertStringStartsWith('…', $second['subline']);
		self::assertStringEndsWith('…', $second['subline']);
		self::assertStringContainsString('the budget is fine over plan', $second['subline']);
	}

	public function testSnippetWithTermContainingStrippedCharacters(): void {
		$this->sessionMapper->method('searchUserSessionIds')
			->willReturn([7 => 42]);
		$this->sessionMapper->method('getUserSessionsByIds')
			->willReturn([$this->makeSession(7, 'Budget')]);
		$this->messageMapper->method('getMessageContentsByIds')
			->willReturn([42 => str_repeat('word ', 20) . 'the **budget** is fine | over plan' . str_repeat(' more', 40)]);

		$entries = $this->provider->search($this->user, $this->makeQuery(' **budget** '))->jsonSerialize()['entries'];

		// the snippet is anchored on the match, not the start of the message
		$subline = $entries[0]->jsonSerialize()['subline'];
		self::assertStringStartsWith('…', $subline);
		self::assertStringContainsString('budget is fine over plan', $subline);
	}

	public function testSnippetFallsBackToTheStartOfTheMessageWhenTheMatchIsNotFound(): void {
		$this->sessionMapper->method('searchUserSessionIds')
			->willReturn([7 => 42]);
		$this->sessionMapper->method('getUserSessionsByIds')
			->willReturn([$this->makeSession(7, 'Café')]);
		$this->messageMapper->method('getMessageContentsByIds')
			->willReturn([42 => 'The café is open. ' . str_repeat('word ', 40)]);

		// the database matched the term through its accent-insensitive collation,
		// but PHP cannot locate it in the raw or the flattened content
		$entries = $this->provider->search($this->user, $this->makeQuery('cafe'))->jsonSerialize()['entries'];

		// the snippet falls back to the start of the message
		self::assertStringStartsWith('The café is open.', $entries[0]->jsonSerialize()['subline']);
	}

	public function testPaginationAndDateFilters(): void {
		$since = new \DateTimeImmutable('2026-12-01T00:00:00Z');
		$until = new \DateTimeImmutable('2026-12-31T00:00:00Z');
		$this->sessionMapper->expects(self::once())
			->method('searchUserSessionIds')
			->with('alice', 'plan', $since->getTimestamp(), $until->getTimestamp(), 2, 4)
			->willReturn([5 => null, 4 => 33]);
		$this->sessionMapper->method('getUserSessionsByIds')
			->willReturn([$this->makeSession(4, 'Plan B'), $this->makeSession(5, 'Plan A')]);
		$this->messageMapper->method('getMessageContentsByIds')->willReturn([]);

		$result = $this->provider->search($this->user, $this->makeQuery('plan', 2, '4', ['since' => $since, 'until' => $until]))->jsonSerialize();

		self::assertTrue($result['isPaginated']);
		self::assertSame(6, $result['cursor']);
		self::assertSame(['Plan A', 'Plan B'], array_map(static fn ($entry) => $entry->jsonSerialize()['title'], $result['entries']));
	}
}
