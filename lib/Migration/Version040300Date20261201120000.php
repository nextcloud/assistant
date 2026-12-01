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

class Version040300Date20261201120000 extends SimpleMigrationStep {

	/**
	 * Adds the notify option to assignments. Assignments created before it notified on every run,
	 * so the column defaults to true to keep them notifying.
	 *
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('assistant_assignments')) {
			$table = $schema->getTable('assistant_assignments');
			if (!$table->hasColumn('notify')) {
				$table->addColumn('notify', Types::BOOLEAN, [
					'notnull' => false,
					'default' => true,
				]);
				return $schema;
			}
		}

		return null;
	}
}
