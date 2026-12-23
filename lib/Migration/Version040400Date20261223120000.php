<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Store the name of the provider that generated a chat answer.
 */
class Version040400Date20261223120000 extends SimpleMigrationStep {

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('assistant_chat_msgs')) {
			return null;
		}

		$table = $schema->getTable('assistant_chat_msgs');
		if ($table->hasColumn('provider_name')) {
			return null;
		}

		$table->addColumn('provider_name', Types::STRING, [
			'notnull' => false,
			'default' => null,
			'length' => 255,
		]);

		return $schema;
	}
}
