<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit;

use OCP\Util;

/**
 * Resets the static script state of \OCP\Util between tests.
 *
 * \OCP\Util::resetStaticProperties() is only available in newer Nextcloud
 * versions. In older ones, the static script properties are reset via
 * reflection.
 */
trait ResetUtilStaticPropertiesTrait {
	public static function resetUtilStaticProperties(): void {
		if (method_exists(Util::class, 'resetStaticProperties')) {
			Util::resetStaticProperties();
			return;
		}

		foreach (['scriptsInit', 'scripts', 'scriptDeps'] as $propertyName) {
			$property = new \ReflectionProperty(Util::class, $propertyName);
			$property->setValue(null, []);
		}
	}
}
