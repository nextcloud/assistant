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

class Version040300Date20261210150000 extends SimpleMigrationStep {

	/**
	 * Adds the research jobs, started from a chat session and run in the background
	 *
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('assistant_research')) {
			return null;
		}

		$table = $schema->createTable('assistant_research');
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'unsigned' => true,
		]);
		$table->addColumn('user_id', Types::STRING, [
			'notnull' => true,
			'length' => 256,
		]);
		$table->addColumn('session_id', Types::BIGINT, [
			'notnull' => true,
			'unsigned' => true,
		]);
		$table->addColumn('prompt', Types::TEXT, [
			'notnull' => true,
		]);
		$table->addColumn('title', Types::STRING, [
			'notnull' => false,
			'length' => 256,
		]);
		$table->addColumn('status', Types::STRING, [
			'notnull' => true,
			'length' => 16,
		]);
		// JSON list of the planned search queries
		$table->addColumn('queries', Types::TEXT, [
			'notnull' => false,
		]);
		$table->addColumn('source_count', Types::INTEGER, [
			'notnull' => true,
			'default' => 0,
		]);
		$table->addColumn('report_file_id', Types::BIGINT, [
			'notnull' => false,
			'unsigned' => true,
		]);
		$table->addColumn('error_code', Types::STRING, [
			'notnull' => false,
			'length' => 32,
		]);
		$table->addColumn('created_at', Types::BIGINT, [
			'notnull' => true,
			'unsigned' => true,
		]);
		$table->addColumn('updated_at', Types::BIGINT, [
			'notnull' => true,
			'unsigned' => true,
		]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id', 'session_id'], 'assistant_research_uid_sid');
		return $schema;
	}
}
