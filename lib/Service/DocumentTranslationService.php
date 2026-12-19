<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use DOMDocument;
use DOMText;
use DOMXPath;
use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\BackgroundJob\TranslateDocumentJob;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\SystemTag\TagNotFoundException;
use OCP\TaskProcessing\Exception\Exception as TaskProcessingException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use Psr\Log\LoggerInterface;
use RuntimeException;
use ZipArchive;

/**
 * Translates .docx and .odt documents paragraph by paragraph into a new file next to the original.
 *
 * Paragraph and run properties are kept, but each paragraph gets the formatting of its longest
 * text run: inline formatting inside a paragraph (e.g. a bold word) is not carried over.
 */
class DocumentTranslationService {

	public const MAX_CHARACTERS = 100_000;
	// protects against ZIP bombs before the XML is loaded into memory
	private const MAX_XML_SIZE = 20 * 1024 * 1024;
	// paragraphs are sent in groups so the provider gets some context and fewer tasks are needed
	private const BATCH_CHARACTERS = 2000;
	private const BATCH_SEPARATOR = "\n\n";

	private const FORMATS = [
		'docx' => [
			'xmlFile' => 'word/document.xml',
			'namespaces' => [
				'w' => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
			],
			// text boxes are skipped
			'paragraphs' => '//w:body//w:p[not(ancestor::w:txbxContent)]',
			'texts' => './/w:t[not(ancestor::w:txbxContent)]/text()',
		],
		'odt' => [
			'xmlFile' => 'content.xml',
			'namespaces' => [
				'office' => 'urn:oasis:names:tc:opendocument:xmlns:office:1.0',
				'text' => 'urn:oasis:names:tc:opendocument:xmlns:text:1.0',
				'draw' => 'urn:oasis:names:tc:opendocument:xmlns:drawing:1.0',
			],
			// frames (text boxes), footnotes, comments and deleted tracked changes are skipped
			'paragraphs' => '//office:text//*[self::text:p or self::text:h]'
				. '[not(ancestor::draw:frame or ancestor::text:note or ancestor::office:annotation or ancestor::text:tracked-changes)]',
			'texts' => './/text()[not(ancestor::draw:frame or ancestor::text:note or ancestor::office:annotation)]',
		],
	];

	public function __construct(
		private IRootFolder $rootFolder,
		private IManager $taskProcessingManager,
		private TaskProcessingService $taskProcessingService,
		private SystemTagService $systemTagService,
		private IJobList $jobList,
		private ITempManager $tempManager,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Check that the document can be translated and queue its translation
	 *
	 * @throws BadRequestException
	 */
	public function scheduleTranslation(string $userId, int $fileId, string $targetLanguage): void {
		$file = $this->getSourceFile($userId, $fileId);
		$this->getOriginLanguage($userId, $targetLanguage);
		if (!$file->getParent()->isCreatable()) {
			throw new BadRequestException($this->l10n->t('The translated document cannot be saved in this folder'));
		}
		$this->openDocument($file)['zip']->close();
		$this->jobList->add(TranslateDocumentJob::class, [
			'userId' => $userId,
			'fileId' => $fileId,
			'targetLanguage' => $targetLanguage,
		]);
	}

	/**
	 * @throws BadRequestException
	 */
	public function getSourceFile(string $userId, int $fileId): File {
		$file = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
		if (!$file instanceof File || !$file->isReadable()) {
			throw new BadRequestException($this->l10n->t('File not found'));
		}
		if (!isset(self::FORMATS[strtolower($file->getExtension())])) {
			throw new BadRequestException($this->l10n->t('Only .docx and .odt documents can be translated'));
		}
		return $file;
	}

	/**
	 * Create a translated copy of the document in the same folder
	 *
	 * @return File The translated document
	 * @throws BadRequestException
	 * @throws RuntimeException
	 */
	public function translateDocument(string $userId, File $file, string $targetLanguage): File {
		$originLanguage = $this->getOriginLanguage($userId, $targetLanguage);
		['zip' => $zip, 'xmlFile' => $xmlFile, 'dom' => $dom, 'paragraphs' => $paragraphs] = $this->openDocument($file);

		$translations = $this->translateTexts(
			$userId,
			array_map(self::getParagraphText(...), $paragraphs),
			$originLanguage,
			$targetLanguage,
		);
		foreach ($paragraphs as $i => $texts) {
			self::setParagraphText($texts, $translations[$i]);
		}

		$xml = $dom->saveXML();
		$tempPath = $zip->filename;
		if ($xml === false || !$zip->addFromString($xmlFile, $xml) || !$zip->close()) {
			throw new RuntimeException('Could not write the translated document');
		}

		$folder = $file->getParent();
		$targetName = pathinfo($file->getName(), PATHINFO_FILENAME)
			. ' (' . strtoupper(str_replace('_', '-', $targetLanguage)) . ').'
			. $file->getExtension();
		$stream = fopen($tempPath, 'rb');
		if ($stream === false) {
			throw new RuntimeException('Could not read the translated document');
		}
		$targetFile = $folder->newFile($folder->getNonExistingName($targetName), $stream);
		try {
			$this->systemTagService->assignAiTagToFile((string)$targetFile->getId());
		} catch (TagNotFoundException $e) {
			$this->logger->warning('Could not assign the AI tag to the translated document', ['exception' => $e]);
		}
		return $targetFile;
	}

	/**
	 * Translate texts in batches, keeping their order
	 *
	 * @param list<string> $texts
	 * @return list<string>
	 * @throws RuntimeException
	 */
	public function translateTexts(string $userId, array $texts, string $originLanguage, string $targetLanguage): array {
		$translations = [];
		foreach (self::getBatches($texts) as $batch) {
			$output = trim($this->translate($userId, implode(self::BATCH_SEPARATOR, $batch), $originLanguage, $targetLanguage));
			$parts = count($batch) === 1 ? [$output] : preg_split('/\n\s*\n/u', $output);
			if ($parts === false || count($parts) !== count($batch)) {
				// the provider merged or split paragraphs: translate them one by one to map them back reliably
				$parts = array_map(fn (string $text) => trim($this->translate($userId, $text, $originLanguage, $targetLanguage)), $batch);
			}
			array_push($translations, ...$parts);
		}
		return $translations;
	}

	/**
	 * Get the text nodes of each paragraph that contains text to translate
	 *
	 * @return list<list<DOMText>>
	 */
	public static function getParagraphs(DOMDocument $dom, string $format): array {
		$xpath = new DOMXPath($dom);
		foreach (self::FORMATS[$format]['namespaces'] as $prefix => $namespace) {
			$xpath->registerNamespace($prefix, $namespace);
		}
		$paragraphs = [];
		foreach ($xpath->query(self::FORMATS[$format]['paragraphs']) ?: [] as $paragraph) {
			$texts = [];
			foreach ($xpath->query(self::FORMATS[$format]['texts'], $paragraph) ?: [] as $text) {
				if ($text instanceof DOMText) {
					$texts[] = $text;
				}
			}
			// skip empty paragraphs and the ones with only numbers or symbols
			if (preg_match('/\p{L}/u', self::getParagraphText($texts)) === 1) {
				$paragraphs[] = $texts;
			}
		}
		return $paragraphs;
	}

	/**
	 * @param list<DOMText> $texts
	 */
	private static function getParagraphText(array $texts): string {
		$text = implode('', array_map(static fn (DOMText $text) => $text->data, $texts));
		return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
	}

	/**
	 * Put the whole text in the longest text node so the paragraph keeps its dominant formatting
	 *
	 * @param list<DOMText> $texts
	 */
	private static function setParagraphText(array $texts, string $text): void {
		$main = $texts[0];
		foreach ($texts as $node) {
			if (mb_strlen($node->data) > mb_strlen($main->data)) {
				$main = $node;
			}
		}
		foreach ($texts as $node) {
			$node->data = $node === $main ? $text : '';
		}
	}

	/**
	 * @param list<string> $texts
	 * @return list<list<string>>
	 */
	private static function getBatches(array $texts): array {
		$batches = [];
		$batch = [];
		$length = 0;
		foreach ($texts as $text) {
			if ($batch !== [] && $length + mb_strlen($text) > self::BATCH_CHARACTERS) {
				$batches[] = $batch;
				$batch = [];
				$length = 0;
			}
			$batch[] = $text;
			$length += mb_strlen($text);
		}
		if ($batch !== []) {
			$batches[] = $batch;
		}
		return $batches;
	}

	/**
	 * @throws RuntimeException
	 */
	private function translate(string $userId, string $text, string $originLanguage, string $targetLanguage): string {
		$task = new Task(
			TextToTextTranslate::ID,
			[
				'input' => $text,
				'origin_language' => $originLanguage,
				'target_language' => $targetLanguage,
			],
			Application::APP_ID . ':internal',
			$userId,
		);
		try {
			$output = $this->taskProcessingService->runTaskProcessingTask($task)['output'] ?? null;
		} catch (TaskProcessingException $e) {
			throw new RuntimeException('The translation task failed: ' . $e->getMessage(), 0, $e);
		}
		if (!is_string($output)) {
			throw new RuntimeException('The translation task returned no text');
		}
		return $output;
	}

	/**
	 * Check the target language and get the origin language to use
	 *
	 * @throws BadRequestException
	 */
	private function getOriginLanguage(string $userId, string $targetLanguage): string {
		$taskType = $this->taskProcessingManager->getAvailableTaskTypes(userId: $userId)[TextToTextTranslate::ID] ?? null;
		if ($taskType === null) {
			throw new BadRequestException($this->l10n->t('Translation is not available'));
		}
		$targetLanguages = array_map(
			static fn (ShapeEnumValue $value) => $value->getValue(),
			$taskType['inputShapeEnumValues']['target_language'] ?? [],
		);
		if (!in_array($targetLanguage, $targetLanguages, true)) {
			throw new BadRequestException($this->l10n->t('This language is not supported'));
		}
		return (string)($taskType['inputShapeDefaults']['origin_language'] ?? 'detect_language');
	}

	/**
	 * Open a temporary copy of the document
	 *
	 * @return array{zip: ZipArchive, xmlFile: string, dom: DOMDocument, paragraphs: list<list<DOMText>>}
	 * @throws BadRequestException
	 */
	private function openDocument(File $file): array {
		$format = strtolower($file->getExtension());
		$xmlFile = self::FORMATS[$format]['xmlFile'];
		$tempPath = $this->tempManager->getTemporaryFile('.' . $format);
		$source = $file->fopen('rb');
		$target = $tempPath === false ? false : fopen($tempPath, 'wb');
		if ($source === false || $target === false || stream_copy_to_stream($source, $target) === false) {
			throw new BadRequestException($this->l10n->t('The document could not be read'));
		}
		fclose($source);
		fclose($target);

		$zip = new ZipArchive();
		$xmlSize = $zip->open($tempPath) === true ? ($zip->statName($xmlFile)['size'] ?? null) : null;
		if ($xmlSize === null) {
			throw new BadRequestException($this->l10n->t('The document could not be read'));
		}
		if ($xmlSize > self::MAX_XML_SIZE) {
			throw $this->getTooLongException();
		}
		$dom = new DOMDocument();
		$xml = $zip->getFromName($xmlFile);
		if ($xml === false || !$dom->loadXML($xml, LIBXML_NONET)) {
			throw new BadRequestException($this->l10n->t('The document could not be read'));
		}

		$paragraphs = self::getParagraphs($dom, $format);
		$length = array_sum(array_map(static fn (array $texts) => mb_strlen(self::getParagraphText($texts)), $paragraphs));
		if ($length > self::MAX_CHARACTERS) {
			throw $this->getTooLongException();
		}
		return ['zip' => $zip, 'xmlFile' => $xmlFile, 'dom' => $dom, 'paragraphs' => $paragraphs];
	}

	private function getTooLongException(): BadRequestException {
		return new BadRequestException($this->l10n->t('This document is too long to be translated. Documents can have up to %1$s characters.', [self::MAX_CHARACTERS]));
	}
}
