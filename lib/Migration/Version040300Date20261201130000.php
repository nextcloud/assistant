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

class Version040300Date20261201130000 extends SimpleMigrationStep {

	/**
	 * Adds the table of the tasks exposed through the Agent2Agent (A2A) protocol and marks the
	 * chat sessions started by remote agents with an origin.
	 *
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if ($schema->hasTable('assistant_chat_sns')) {
			$table = $schema->getTable('assistant_chat_sns');
			if (!$table->hasColumn('origin')) {
				$table->addColumn('origin', Types::STRING, [
					'notnull' => false,
					'length' => 32,
				]);
				$changed = true;
			}
		}

		if (!$schema->hasTable('assistant_a2a_tasks')) {
			$table = $schema->createTable('assistant_a2a_tasks');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			// the task ID handed to the remote agent, a UUID
			$table->addColumn('task_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			// the chat session, the A2A context
			$table->addColumn('session_id', Types::BIGINT, [
				'notnull' => true,
			]);
			// the task processing task that is currently generating the reply, a confirmation starts a new one
			$table->addColumn('ocp_task_id', Types::BIGINT, [
				'notnull' => false,
			]);
			// the first chat message that belongs to this task, the ones before it belong to earlier tasks of the session
			$table->addColumn('first_message_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('state', Types::STRING, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('state_timestamp', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('created_at', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['task_id'], 'assistant_a2a_task_id');
			$table->addIndex(['user_id', 'state_timestamp'], 'assistant_a2a_user_ts');
			$table->addIndex(['user_id', 'session_id'], 'assistant_a2a_user_sn');
			$table->addIndex(['ocp_task_id'], 'assistant_a2a_ocp_task');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
