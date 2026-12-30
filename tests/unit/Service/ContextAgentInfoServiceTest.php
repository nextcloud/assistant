<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\AppAPI\PublicFunctions;
use OCA\Assistant\Service\ContextAgentInfoService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ContextAgentInfoServiceTest extends TestCase {

	private IAppManager&MockObject $appManager;
	private ContainerInterface&MockObject $container;
	private ContextAgentInfoService $service;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		// the app_api app is not always installed
		if (!class_exists(PublicFunctions::class)) {
			require_once __DIR__ . '/../../stubs/oca_appapi_publicfunctions.php';
		}
	}

	protected function setUp(): void {
		parent::setUp();
		$this->appManager = $this->createMock(IAppManager::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->service = new ContextAgentInfoService($this->appManager, $this->container, $this->createMock(LoggerInterface::class));
	}

	private function givenContextAgent(?array $exApp): void {
		$this->appManager->method('isEnabledForUser')->with('app_api')->willReturn(true);
		$publicFunctions = $this->createMock(PublicFunctions::class);
		$publicFunctions->method('getExApp')->with('context_agent')->willReturn($exApp);
		$this->container->method('get')->with(PublicFunctions::class)->willReturn($publicFunctions);
	}

	/**
	 * @return array<string, array{?array, bool, bool}>
	 */
	public static function exAppProvider(): array {
		$exApp = static fn (string $version, bool $enabled = true): array => ['appid' => 'context_agent', 'version' => $version, 'name' => 'Context Agent', 'enabled' => $enabled];
		return [
			'not installed' => [null, false, false],
			'disabled' => [$exApp('2.14.0', false), false, false],
			'before the MCP server' => [$exApp('2.0.9'), false, false],
			'before the scope' => [$exApp('2.13.0'), true, false],
			'first with the scope' => [$exApp('2.14.0'), true, true],
			'newer' => [$exApp('3.0.0'), true, true],
		];
	}

	#[DataProvider('exAppProvider')]
	public function testFeaturesDependOnTheInstalledVersion(?array $exApp, bool $hasMcpServer, bool $enforcesScope): void {
		$this->givenContextAgent($exApp);

		$this->assertSame($hasMcpServer, $this->service->hasMcpServer());
		$this->assertSame($enforcesScope, $this->service->enforcesScope());
	}

	public function testNothingIsSupportedWithoutAppApi(): void {
		$this->appManager->method('isEnabledForUser')->with('app_api')->willReturn(false);
		$this->container->expects($this->never())->method('get');

		$this->assertFalse($this->service->enforcesScope());
	}

	public function testNothingIsSupportedWhenTheLookupFails(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->container->method('get')->willThrowException(new \RuntimeException('broken'));

		$this->assertFalse($this->service->enforcesScope());
	}
}
