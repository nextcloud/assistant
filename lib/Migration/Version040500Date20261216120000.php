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

class Version040500Date20261216120000 extends SimpleMigrationStep {

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$schemaChanged = false;

		if ($schema->hasTable('assistant_chat_msgs')) {
			$table = $schema->getTable('assistant_chat_msgs');
			if (!$table->hasColumn('replacement_task_id')) {
				$table->addColumn('replacement_task_id', Types::BIGINT, [
					'notnull' => false,
					'unsigned' => true,
				]);
				$schemaChanged = true;
			}
			if (!$table->hasIndex('assistant_ch_sid_rtid')) {
				$table->addIndex(['session_id', 'replacement_task_id'], 'assistant_ch_sid_rtid');
				$schemaChanged = true;
			}
		}

		if (!$schema->hasTable('assistant_chat_persist')) {
			$table = $schema->createTable('assistant_chat_persist');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('session_id', Types::BIGINT, [
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('task_id', Types::BIGINT, [
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('status', Types::STRING, [
				'notnull' => true,
				'length' => 16,
				'default' => 'pending',
			]);
			$table->setPrimaryKey(['id']);
			// one persistence per task; the unique index also deduplicates a
			// success event that two task processing workers picked up
			$table->addUniqueIndex(['task_id'], 'assistant_ch_persist_task');
			$table->addIndex(['session_id'], 'assistant_ch_persist_sess');
			$schemaChanged = true;
		}

		return $schemaChanged ? $schema : null;
	}
}
