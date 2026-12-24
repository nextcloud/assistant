<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\TaskProcessing;

use OCA\Assistant\Service\TaskProcessingService;
use OCA\Assistant\TaskProcessing\AudioToAudioTranslateProvider;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\Exception as TaskProcessingException;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\ShapeEnumValue;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToSpeech;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class AudioToAudioTranslateProviderTest extends TestCase {

	private TaskProcessingService&MockObject $taskProcessingService;
	private AudioToAudioTranslateProvider $provider;

	protected function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->taskProcessingService = $this->createMock(TaskProcessingService::class);

		$this->provider = new AudioToAudioTranslateProvider(
			$l10n,
			$this->taskProcessingService,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IFactory::class),
			$this->createMock(IUserManager::class),
		);
	}

	/**
	 * @param array<string, IProvider> $providers available providers by task type ID
	 */
	private function setAvailableProviders(array $providers): void {
		$this->taskProcessingService->method('getPreferredProvider')
			->willReturnCallback(static function (string $taskTypeId) use ($providers): IProvider {
				if (!isset($providers[$taskTypeId])) {
					throw new TaskProcessingException('No matching provider found');
				}
				return $providers[$taskTypeId];
			});
	}

	/**
	 * @return array<string, IProvider>
	 */
	private function createAllProviders(): array {
		$translateProvider = $this->createMock(IProvider::class);
		$languages = [new ShapeEnumValue('English', 'en'), new ShapeEnumValue('German', 'de')];
		$translateProvider->method('getInputShapeEnumValues')->willReturn([
			'origin_language' => $languages,
			'target_language' => $languages,
		]);
		$translateProvider->method('getInputShapeDefaults')->willReturn(['origin_language' => 'en']);
		$translateProvider->method('getOptionalInputShape')->willReturn([
			'model' => new ShapeDescriptor('Model', 'Translation model', EShapeType::Enum),
		]);
		$translateProvider->method('getOptionalInputShapeEnumValues')->willReturn([
			'model' => [new ShapeEnumValue('Translation model', 'translate-1')],
		]);
		$translateProvider->method('getOptionalInputShapeDefaults')->willReturn(['model' => 'translate-1']);

		$ttsProvider = $this->createMock(IProvider::class);
		$ttsProvider->method('getOptionalInputShape')->willReturn([
			'model' => new ShapeDescriptor('Model', 'Speech model', EShapeType::Enum),
			'voice' => new ShapeDescriptor('Voice', 'Speech voice', EShapeType::Enum),
			'speed' => new ShapeDescriptor('Speed', 'Speech speed', EShapeType::Number),
		]);
		$ttsProvider->method('getOptionalInputShapeEnumValues')->willReturn([
			'model' => [new ShapeEnumValue('Speech model', 'tts-1')],
			'voice' => [new ShapeEnumValue('Alloy', 'alloy')],
		]);
		$ttsProvider->method('getOptionalInputShapeDefaults')->willReturn([
			'model' => 'tts-1',
			'voice' => 'alloy',
			'speed' => 1,
		]);

		return [
			AudioToText::ID => $this->createMock(IProvider::class),
			TextToTextTranslate::ID => $translateProvider,
			TextToSpeech::ID => $ttsProvider,
		];
	}

	public static function shapeGetterAndMissingDependencyProvider(): array {
		$cases = [];
		foreach (['getOptionalInputShape', 'getOptionalInputShapeEnumValues', 'getOptionalInputShapeDefaults'] as $getter) {
			foreach ([AudioToText::ID, TextToTextTranslate::ID, TextToSpeech::ID] as $missingTaskTypeId) {
				$cases[$getter . ' without ' . $missingTaskTypeId] = [$getter, $missingTaskTypeId];
			}
		}
		foreach (['getInputShapeEnumValues', 'getInputShapeDefaults'] as $getter) {
			$cases[$getter . ' without ' . TextToTextTranslate::ID] = [$getter, TextToTextTranslate::ID];
		}
		return $cases;
	}

	#[DataProvider('shapeGetterAndMissingDependencyProvider')]
	public function testShapeGetterThrowsNamingTheMissingDependency(string $getter, string $missingTaskTypeId): void {
		$providers = $this->createAllProviders();
		unset($providers[$missingTaskTypeId]);
		$this->setAvailableProviders($providers);

		$this->expectException(TaskProcessingException::class);
		$this->expectExceptionMessage('Failed to get a provider for the ' . $missingTaskTypeId . ' task type');

		$this->provider->$getter();
	}

	public function testShapesWithAllDependencies(): void {
		$this->setAvailableProviders($this->createAllProviders());

		$this->assertSame(['origin_language', 'target_language'], array_keys($this->provider->getInputShapeEnumValues()));
		$this->assertSame(['origin_language' => 'en'], $this->provider->getInputShapeDefaults());
		$this->assertSame(
			['translation_model', 'speech_model', 'speech_voice', 'speech_speed'],
			array_keys($this->provider->getOptionalInputShape()),
		);
		$this->assertSame(
			['translation_model', 'speech_model', 'speech_voice'],
			array_keys($this->provider->getOptionalInputShapeEnumValues()),
		);
		$this->assertSame(
			['translation_model' => 'translate-1', 'speech_model' => 'tts-1', 'speech_voice' => 'alloy', 'speech_speed' => 1],
			$this->provider->getOptionalInputShapeDefaults(),
		);
	}
}
