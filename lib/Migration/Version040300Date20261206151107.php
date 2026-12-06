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

class Version040300Date20261206151107 extends SimpleMigrationStep {

	/**
	 * Adds the paused state to assignments. A paused assignment does not run on its schedule.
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
			if (!$table->hasColumn('paused')) {
				$table->addColumn('paused', Types::BOOLEAN, [
					'notnull' => false,
					'default' => false,
				]);
				return $schema;
			}
		}

		return null;
	}
}
