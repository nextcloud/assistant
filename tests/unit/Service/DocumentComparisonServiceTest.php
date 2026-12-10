<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Db\ChattyLLM\Message;
use OCA\Assistant\Db\ChattyLLM\Session;
use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\ChatService;
use OCA\Assistant\Service\DocumentComparisonService;
use OCA\Assistant\Service\TaskProcessingService;
use OCA\Assistant\TaskProcessing\CompareDocumentsTaskType;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class DocumentComparisonServiceTest extends TestCase {
	private const OFFER = "Offer A\nTotal price:   EUR 1,200 net.\nDelivery within 3 weeks.";

	private Folder&MockObject $userFolder;
	private AssistantService&MockObject $assistantService;
	private TaskProcessingService&MockObject $taskProcessingService;
	private IManager&MockObject $taskProcessingManager;
	private ChatService&MockObject $chatService;
	private DocumentComparisonService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->userFolder = $this->createMock(Folder::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);
		$this->assistantService = $this->createMock(AssistantService::class);
		$this->taskProcessingService = $this->createMock(TaskProcessingService::class);
		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->chatService = $this->createMock(ChatService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l10n);

		$this->service = new DocumentComparisonService(
			$rootFolder,
			$this->assistantService,
			$this->taskProcessingService,
			$this->taskProcessingManager,
			$this->chatService,
			$this->createMock(IUserManager::class),
			$l10n,
			$l10nFactory,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function mockDocument(int $id, string $name, string $mimeType = 'application/pdf', int $size = 1000, bool $readable = true): File&MockObject {
		$document = $this->createMock(File::class);
		$document->method('getId')->willReturn($id);
		$document->method('getName')->willReturn($name);
		$document->method('getMimeType')->willReturn($mimeType);
		$document->method('getSize')->willReturn($size);
		$document->method('isReadable')->willReturn($readable);
		return $document;
	}

	/**
	 * @param array<int, File> $documents
	 */
	private function mockUserFiles(array $documents): void {
		$this->userFolder->method('getFirstNodeById')->willReturnCallback(static fn (int $id) => $documents[$id] ?? null);
	}

	public function testVerifyAnswerKeepsOnlyQuotesThatOccurInTheDocument(): void {
		$answer = "Here you go:\n```json\n" . json_encode([
			// whitespace differs from the document, the key case too
			'price' => ['value' => 'EUR 1,200', 'quote' => "Total price: EUR 1,200\nnet"],
			'Delivery time' => ['value' => '3 weeks', 'quote' => 'Delivery in three weeks'],
			'Warranty' => ['value' => null, 'quote' => null],
			'Payment' => ['value' => '30 days', 'quote' => 'net'],
		]) . "\n```";

		$result = $this->service->verifyAnswer($answer, ['Price', 'Delivery time', 'Warranty', 'Payment', 'Assembly'], self::OFFER);

		self::assertSame([
			'Price' => ['value' => 'EUR 1,200', 'quote' => 'Total price: EUR 1,200 net'],
			'Delivery time' => null,
			'Warranty' => null,
			// too short to prove anything
			'Payment' => null,
			'Assembly' => null,
		], $result);
	}

	public function testVerifyAnswerRejectsAnAnswerWithoutJson(): void {
		$this->expectException(\RuntimeException::class);
		$this->service->verifyAnswer('The price is EUR 1,200.', ['Price'], self::OFFER);
	}

	public function testCompareRendersVerifiedValuesWithTheirQuotes(): void {
		$offerA = $this->mockDocument(1, 'Offer A.pdf');
		$offerB = $this->mockDocument(2, 'Offer | B.md', 'text/markdown');
		$scan = $this->mockDocument(3, 'Scan.pdf');
		$broken = $this->mockDocument(4, 'Broken.pdf');
		$this->assistantService->method('parseTextFromFile')->willReturnCallback(static fn (string $userId, ?string $filePath, int $fileId) => [
			1 => self::OFFER,
			2 => "Offer B\nPrice: EUR 990 | net",
			3 => " \n ",
			4 => 'Broken offer',
		][$fileId]);
		$this->taskProcessingService->method('runTaskProcessingTask')->willReturnCallback(static function (Task $task) {
			self::assertSame(TextToText::ID, $task->getTaskTypeId());
			self::assertSame('alice', $task->getUserId());
			$prompt = $task->getInput()['input'];
			if (str_contains($prompt, 'Broken offer')) {
				throw new \RuntimeException('provider failure');
			}
			return ['output' => str_contains($prompt, 'Offer B')
				? '{"Price": {"value": "EUR 990", "quote": "Price: EUR 990 | net"}, "Delivery": {"value": "2 weeks", "quote": "Delivery in 2 weeks"}}'
				: '{"Price": {"value": "EUR 1,200", "quote": "EUR 1,200 net"}, "Delivery": {"value": "3 weeks", "quote": "Delivery within 3 weeks"}}'];
		});
		$progress = [];

		$output = $this->service->compare('alice', [$offerA, $offerB, $scan, $broken], ['Price', 'Delivery'], static function (float $value) use (&$progress) {
			$progress[] = $value;
			return true;
		});

		self::assertSame(implode("\n", [
			'| Document | Price | Delivery |',
			'| --- | --- | --- |',
			'| Offer A.pdf | EUR 1,200 [1] | 3 weeks [2] |',
			'| Offer \| B.md | EUR 990 [3] | *Not found in the document* |',
			'| Scan.pdf | *No text found* | *No text found* |',
			'| Broken.pdf | *Could not be analysed* | *Could not be analysed* |',
			'',
			'**Quotes**',
			'',
			'1. Offer A.pdf: “EUR 1,200 net”',
			'2. Offer A.pdf: “Delivery within 3 weeks”',
			'3. Offer \| B.md: “Price: EUR 990 | net”',
		]), $output);
		self::assertSame([0.25, 0.5, 0.75, 1.0], $progress);
	}

	public static function dataInvalidDocuments(): array {
		return [
			'one document' => [[1], 'Select between 2 and 10 documents to compare'],
			'the same document twice' => [[1, 1], 'Select between 2 and 10 documents to compare'],
			'eleven documents' => [range(1, 11), 'Select between 2 and 10 documents to compare'],
			'not found' => [[1, 99], 'File not found'],
			'not readable' => [[1, 3], 'File not found'],
			'unsupported type' => [[1, 4], '“photo.jpg” cannot be compared, only PDF, Word, OpenDocument, text and Markdown files are supported'],
			'too large' => [[1, 5], '“huge.pdf” is too large to be compared'],
		];
	}

	/**
	 * @dataProvider dataInvalidDocuments
	 */
	public function testStartComparisonRefusesInvalidDocuments(array $fileIds, string $error): void {
		$this->mockUserFiles([
			1 => $this->mockDocument(1, 'offer.pdf'),
			3 => $this->mockDocument(3, 'secret.pdf', readable: false),
			4 => $this->mockDocument(4, 'photo.jpg', 'image/jpeg'),
			5 => $this->mockDocument(5, 'huge.pdf', size: DocumentComparisonService::MAX_FILE_SIZE + 1),
		]);
		$this->chatService->expects(self::never())->method('createChatSession');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage($error);
		$this->service->startComparison('alice', $fileIds, ['Price']);
	}

	public function testAspectSuggestionRefusesDocumentsWithoutText(): void {
		$this->mockUserFiles([1 => $this->mockDocument(1, 'offer.pdf'), 2 => $this->mockDocument(2, 'scan.pdf')]);
		$this->assistantService->method('parseTextFromFile')->willReturnCallback(static fn (string $userId, ?string $filePath, int $fileId) => $fileId === 2 ? " \n" : self::OFFER);
		$this->taskProcessingManager->expects(self::never())->method('scheduleTask');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('“scan.pdf” contains no text. Scanned documents cannot be compared.');
		$this->service->scheduleAspectSuggestion('alice', [1, 2]);
	}

	public function testAspectSuggestionSchedulesATextTask(): void {
		$this->mockUserFiles([1 => $this->mockDocument(1, 'a.pdf'), 2 => $this->mockDocument(2, 'b.pdf')]);
		$this->assistantService->method('parseTextFromFile')->willReturn(self::OFFER);
		$this->taskProcessingManager->expects(self::once())->method('scheduleTask')->willReturnCallback(static function (Task $task) {
			self::assertSame(TextToText::ID, $task->getTaskTypeId());
			self::assertSame('alice', $task->getUserId());
			self::assertStringContainsString(self::OFFER, $task->getInput()['input']);
			$task->setId(42);
		});

		self::assertSame(42, $this->service->scheduleAspectSuggestion('alice', [1, 2]));
	}

	public function testStartComparisonPostsTheQuestionAndSchedulesTheComparisonForTheSession(): void {
		$this->mockUserFiles([1 => $this->mockDocument(1, 'a.pdf'), 2 => $this->mockDocument(2, 'b.pdf')]);
		$session = new Session();
		$session->setId(7);
		$this->chatService->method('createChatSession')->with('alice')->willReturn($session);
		$this->chatService->expects(self::once())->method('createMessage')
			->with('alice', 7, Message::ROLE_HUMAN, 'Compare a.pdf, b.pdf by: Price, Delivery time', null, null, true);
		$this->taskProcessingManager->expects(self::once())->method('scheduleTask')->willReturnCallback(static function (Task $task) {
			self::assertSame(CompareDocumentsTaskType::ID, $task->getTaskTypeId());
			self::assertSame(['files' => [1, 2], 'aspects' => ['Price', 'Delivery time']], $task->getInput());
			self::assertSame('assistant:chatty-llm', $task->getAppId());
			self::assertSame('chatty-llm:7', $task->getCustomId());
		});
		$this->chatService->expects(self::never())->method('deleteSession');

		self::assertSame(7, $this->service->startComparison('alice', [1, 2], [' Price ', '', 'Delivery  time', 'Price']));
	}

	public function testStartComparisonDeletesTheSessionIfTheTaskCannotBeScheduled(): void {
		$this->mockUserFiles([1 => $this->mockDocument(1, 'a.pdf'), 2 => $this->mockDocument(2, 'b.pdf')]);
		$session = new Session();
		$session->setId(7);
		$this->chatService->method('createChatSession')->willReturn($session);
		$this->taskProcessingManager->method('scheduleTask')->willThrowException(new \OCP\TaskProcessing\Exception\Exception('no provider'));
		$this->chatService->expects(self::once())->method('deleteSession')->with('alice', 7);

		$this->expectException(\OCP\TaskProcessing\Exception\Exception::class);
		$this->service->startComparison('alice', [1, 2], ['Price']);
	}

	public function testStartComparisonRefusesTooManyAspects(): void {
		$this->chatService->expects(self::never())->method('createChatSession');

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('Enter between 1 and 8 aspects to compare');
		$this->service->startComparison('alice', [1, 2], array_map(static fn (int $i) => 'Aspect ' . $i, range(1, 9)));
	}
}
