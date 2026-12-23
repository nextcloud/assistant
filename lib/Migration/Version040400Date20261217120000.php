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

class Version040400Date20261217120000 extends SimpleMigrationStep {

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

		if (!$schema->hasTable('assistant_personal_agents')) {
			$table = $schema->createTable('assistant_personal_agents');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			// 1: the agent may access everything, 0: only its scope;
			// null: the user has not chosen yet, until then it may access everything
			$table->addColumn('is_unrestricted', Types::SMALLINT, [
				'notnull' => false,
			]);
			$table->setPrimaryKey(['id']);
			// one agent per user for now
			$table->addUniqueIndex(['user_id'], 'assistant_pers_agents_user');
			$schemaChanged = true;
		}

		if (!$schema->hasTable('assistant_agent_scope')) {
			$table = $schema->createTable('assistant_agent_scope');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('agent_id', Types::BIGINT, [
				'notnull' => true,
				'length' => 20,
				'unsigned' => true,
			]);
			$table->addColumn('app', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			// e.g. "board:12", "folder:345"; null means the whole app
			// (not an empty string: Oracle stores it as null)
			$table->addColumn('item_id', Types::STRING, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['agent_id', 'app'], 'assistant_agent_scope_app');
			$schemaChanged = true;
		}

		return $schemaChanged ? $schema : null;
	}
}
