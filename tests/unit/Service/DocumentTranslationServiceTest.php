<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use DOMDocument;
use DOMText;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\DocumentTranslationService;
use OCA\Assistant\Service\SystemTagService;
use OCA\Assistant\Service\TaskProcessingService;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ZipArchive;

class DocumentTranslationServiceTest extends TestCase {

	private const DOCX_NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
	private const ODT_NS = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
		. ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
		. ' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
		. ' xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0"';

	private TaskProcessingService&MockObject $taskProcessingService;
	private IRootFolder&MockObject $rootFolder;
	private IJobList&MockObject $jobList;
	private DocumentTranslationService $service;
	/** @var list<string> inputs of the translation tasks */
	private array $taskInputs = [];
	/** @var list<string> temporary files to delete */
	private array $tempFiles = [];

	protected function setUp(): void {
		parent::setUp();
		$this->taskProcessingService = $this->createMock(TaskProcessingService::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->jobList = $this->createMock(IJobList::class);

		$taskProcessingManager = $this->createMock(IManager::class);
		$taskProcessingManager->method('getAvailableTaskTypes')->willReturn([
			TextToTextTranslate::ID => [
				'inputShapeEnumValues' => ['target_language' => [new ShapeEnumValue('German', 'de'), new ShapeEnumValue('French', 'fr')]],
				'inputShapeDefaults' => ['origin_language' => 'detect_language'],
			],
		]);
		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturnCallback(function (): string {
			return $this->tempFiles[] = tempnam(sys_get_temp_dir(), 'assistant-test');
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->service = new DocumentTranslationService(
			$this->rootFolder,
			$taskProcessingManager,
			$this->taskProcessingService,
			$this->createMock(SystemTagService::class),
			$this->jobList,
			$tempManager,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	protected function tearDown(): void {
		array_map(unlink(...), $this->tempFiles);
		parent::tearDown();
	}

	/**
	 * Let the fake provider prefix each line of the input with "DE:"
	 */
	private function givenTranslationsPerLine(): void {
		$this->taskProcessingService->method('runTaskProcessingTask')->willReturnCallback(function (Task $task): array {
			$this->taskInputs[] = $task->getInput()['input'];
			return ['output' => preg_replace('/^(?=.)/m', 'DE:', $task->getInput()['input'])];
		});
	}

	/**
	 * @return list<string>
	 */
	private function getParagraphTexts(string $xml, string $format): array {
		$dom = new DOMDocument();
		$dom->loadXML($xml);
		return array_map(
			static fn (array $texts) => implode('|', array_map(static fn (DOMText $text) => $text->data, $texts)),
			DocumentTranslationService::getParagraphs($dom, $format),
		);
	}

	public function testGetParagraphsOfDocxSkipsTextBoxesAndParagraphsWithoutWords(): void {
		$xml = '<w:document ' . self::DOCX_NS . '><w:body>'
			. '<w:p><w:r><w:t>Title</w:t></w:r></w:p>'
			. '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">Bold </w:t></w:r><w:r><w:t>and plain</w:t></w:r></w:p>'
			. '<w:p></w:p>'
			. '<w:p><w:r><w:t>2026</w:t></w:r></w:p>'
			. '<w:p><w:r><w:t>Text with a box</w:t></w:r><w:r><w:drawing><w:txbxContent><w:p><w:r><w:t>In the box</w:t></w:r></w:p></w:txbxContent></w:drawing></w:r></w:p>'
			. '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Cell</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
			. '</w:body></w:document>';

		$this->assertSame(['Title', 'Bold |and plain', 'Text with a box', 'Cell'], $this->getParagraphTexts($xml, 'docx'));
	}

	public function testGetParagraphsOfOdtSkipsNotesFramesAndDeletedChanges(): void {
		$xml = '<office:document-content ' . self::ODT_NS . '><office:body><office:text>'
			. '<text:tracked-changes><text:changed-region><text:deletion><text:p>Deleted</text:p></text:deletion></text:changed-region></text:tracked-changes>'
			. '<text:h text:outline-level="1">Heading</text:h>'
			. '<text:p><text:span>Bold</text:span> and plain<text:note><text:note-citation>1</text:note-citation><text:note-body><text:p>Footnote</text:p></text:note-body></text:note></text:p>'
			. '<text:p><draw:frame><draw:text-box><text:p>In the frame</text:p></draw:text-box></draw:frame></text:p>'
			. '<table:table><table:table-row><table:table-cell><text:p>Cell</text:p></table:table-cell></table:table-row></table:table>'
			. '<text:list><text:list-item><text:p>Item</text:p></text:list-item></text:list>'
			. '</office:text></office:body></office:document-content>';

		$this->assertSame(['Heading', 'Bold| and plain', 'Cell', 'Item'], $this->getParagraphTexts($xml, 'odt'));
	}

	public function testTranslateTextsSendsParagraphsTogetherAndKeepsTheirOrder(): void {
		$this->givenTranslationsPerLine();

		$this->assertSame(
			['DE:One', 'DE:Two', 'DE:Three'],
			$this->service->translateTexts('alice', ['One', 'Two', 'Three'], 'detect_language', 'de'),
		);
		$this->assertSame(["One\n\nTwo\n\nThree"], $this->taskInputs);
	}

	public function testTranslateTextsSplitsLongDocumentsIntoBatches(): void {
		$this->givenTranslationsPerLine();
		$long = str_repeat('a', 1500);

		$this->assertSame(
			['DE:' . $long, 'DE:' . $long, 'DE:Short'],
			$this->service->translateTexts('alice', [$long, $long, 'Short'], 'detect_language', 'de'),
		);
		$this->assertSame([$long, $long . "\n\nShort"], $this->taskInputs);
	}

	public function testTranslateTextsTranslatesParagraphsOneByOneWhenTheProviderMergesThem(): void {
		$this->taskProcessingService->method('runTaskProcessingTask')->willReturnCallback(function (Task $task): array {
			$this->taskInputs[] = $task->getInput()['input'];
			return ['output' => 'DE:' . str_replace("\n\n", ' ', $task->getInput()['input'])];
		});

		$this->assertSame(
			['DE:One', 'DE:Two'],
			$this->service->translateTexts('alice', ['One', 'Two'], 'detect_language', 'de'),
		);
		$this->assertSame(["One\n\nTwo", 'One', 'Two'], $this->taskInputs);
	}

	public function testTranslateDocumentWritesTheTranslationIntoTheLongestRunOfACopy(): void {
		$this->givenTranslationsPerLine();
		$documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<w:document ' . self::DOCX_NS . '><w:body>'
			. '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Title</w:t></w:r></w:p>'
			. '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">Note: </w:t></w:r><w:r><w:t>read this first.</w:t></w:r></w:p>'
			. '</w:body></w:document>';
		[$file, $folder] = $this->givenDocument('Report.docx', ['word/document.xml' => $documentXml, 'word/styles.xml' => '<styles/>']);

		$written = null;
		$folder->method('getNonExistingName')->with('Report (DE).docx')->willReturn('Report (DE).docx');
		$folder->expects($this->once())->method('newFile')->willReturnCallback(function (string $name, $stream) use (&$written): File {
			$written = stream_get_contents($stream);
			return $this->createMock(File::class);
		});

		$this->service->translateDocument('alice', $file, 'de');

		$zip = $this->openZip($written);
		$this->assertSame('<styles/>', $zip->getFromName('word/styles.xml'));
		$this->assertSame(
			'<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>DE:Title</w:t></w:r></w:p>'
			. '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve"></w:t></w:r><w:r><w:t>DE:Note: read this first.</w:t></w:r></w:p>',
			preg_replace('/^.*<w:body>|<\/w:body>.*$/s', '', $zip->getFromName('word/document.xml')),
		);
	}

	public function testScheduleTranslationRejectsTooLongDocuments(): void {
		$paragraph = '<w:p><w:r><w:t>' . str_repeat('word ', 1000) . '</w:t></w:r></w:p>';
		$documentXml = '<w:document ' . self::DOCX_NS . '><w:body>' . str_repeat($paragraph, 21) . '</w:body></w:document>';
		[, $folder] = $this->givenDocument('Long.docx', ['word/document.xml' => $documentXml], 42);
		$folder->method('isCreatable')->willReturn(true);

		$this->jobList->expects($this->never())->method('add');
		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('This document is too long to be translated');
		$this->service->scheduleTranslation('alice', 42, 'de');
	}

	public function testScheduleTranslationRejectsUnsupportedLanguages(): void {
		$this->givenDocument('Report.odt', ['content.xml' => '<office:document-content ' . self::ODT_NS . '/>'], 42);

		$this->jobList->expects($this->never())->method('add');
		$this->expectException(BadRequestException::class);
		$this->service->scheduleTranslation('alice', 42, 'xx');
	}

	public function testScheduleTranslationQueuesTheJob(): void {
		[, $folder] = $this->givenDocument('Report.odt', ['content.xml' => '<office:document-content ' . self::ODT_NS . '/>'], 42);
		$folder->method('isCreatable')->willReturn(true);

		$this->jobList->expects($this->once())->method('add')
			->with($this->anything(), ['userId' => 'alice', 'fileId' => 42, 'targetLanguage' => 'fr']);
		$this->service->scheduleTranslation('alice', 42, 'fr');
	}

	/**
	 * @param array<string, string> $entries
	 * @return array{0: File&MockObject, 1: Folder&MockObject}
	 */
	private function givenDocument(string $name, array $entries, int $fileId = 1): array {
		$path = $this->tempFiles[] = tempnam(sys_get_temp_dir(), 'assistant-test');
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		foreach ($entries as $entryName => $content) {
			$zip->addFromString($entryName, $content);
		}
		$zip->close();

		$folder = $this->createMock(Folder::class);
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getExtension')->willReturn(pathinfo($name, PATHINFO_EXTENSION));
		$file->method('isReadable')->willReturn(true);
		$file->method('getParent')->willReturn($folder);
		$file->method('fopen')->willReturnCallback(static fn () => fopen($path, 'rb'));

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->with($fileId)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);
		return [$file, $folder];
	}

	private function openZip(?string $content): ZipArchive {
		$this->assertNotNull($content);
		$path = $this->tempFiles[] = tempnam(sys_get_temp_dir(), 'assistant-test');
		file_put_contents($path, $content);
		$zip = new ZipArchive();
		$zip->open($path);
		return $zip;
	}
}
