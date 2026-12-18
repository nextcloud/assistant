<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCP\IL10N;

/**
 * Shared data for agency actions: display names and icons for the sensitive
 * actions the Context Agent can request confirmation for, and the formatting
 * of the confirmation message posted to Talk.
 */
class AgencyActionService {

	/** @var array<string, array<string, array{title: string, icon: string}>> The action data, cached per language code */
	private array $actionDataCache = [];

	public function __construct(
		private IL10N $l10n,
	) {
	}

	/**
	 * The action data, translated with the given l10n:
	 * a background worker formats the Talk confirmations with the language
	 * of the human requester, not with its own one.
	 */
	private function getActionData(?IL10N $l10n = null): array {
		$l10n ??= $this->l10n;
		$languageCode = $l10n->getLanguageCode();
		if (!isset($this->actionDataCache[$languageCode])) {
			$this->actionDataCache[$languageCode] = $this->makeActionData($l10n);
		}
		return $this->actionDataCache[$languageCode];
	}

	/**
	 * The icon names must have an entry in the actionIcons map of
	 * src/components/ChattyLLM/AgencyAction.vue, otherwise the frontend
	 * falls back to the tools icon
	 */
	private function makeActionData(IL10N $l10n): array {
		return [
			// talk
			'send_message_to_conversation' => [
				'title' => $l10n->t('Send a message to a Talk conversation'),
				'icon' => 'Send',
			],
			'create_public_conversation' => [
				'title' => $l10n->t('Create a conversation'),
				'icon' => 'ChatPlus',
			],
			// mail
			'send_email' => [
				'title' => $l10n->t('Send an email'),
				'icon' => 'EmailPlus',
			],
			// calendar
			'schedule_event' => [
				'title' => $l10n->t('Schedule a calendar event'),
				'icon' => 'CalendarPlus',
			],
			'add_task' => [
				'title' => $l10n->t('Add a calendar task'),
				'icon' => 'CalendarCheck',
			],
			// deck
			'add_card' => [
				'title' => $l10n->t('Create a Deck card'),
				'icon' => 'CardPlus',
			],
			'upload_file' => [
				'title' => $l10n->t('Upload file'),
				'icon' => 'Upload',
			],
			'create_folder' => [
				'title' => $l10n->t('Create folder'),
				'icon' => 'FolderPlus',
			],
			'move_file' => [
				'title' => $l10n->t('Move file'),
				'icon' => 'FileMove',
			],
			'copy_file' => [
				'title' => $l10n->t('Copy file'),
				'icon' => 'FileCopy',
			],
			'delete_file' => [
				'title' => $l10n->t('Delete file'),
				'icon' => 'Delete',
			],
			'create_bookmark' => [
				'title' => $l10n->t('Create bookmark'),
				'icon' => 'BookmarkPlus',
			],
			'update_bookmark' => [
				'title' => $l10n->t('Update bookmark'),
				'icon' => 'BookmarkEdit',
			],
			'delete_bookmark' => [
				'title' => $l10n->t('Delete bookmark'),
				'icon' => 'BookmarkRemove',
			],
			'create_bookmark_folder' => [
				'title' => $l10n->t('Create bookmark folder'),
				'icon' => 'FolderPlus',
			],
			'create_circle' => [
				'title' => $l10n->t('Create team'),
				'icon' => 'AccountGroupPlus',
			],
			'add_member_to_circle' => [
				'title' => $l10n->t('Add member to team'),
				'icon' => 'AccountPlus',
			],
			'remove_member_from_circle' => [
				'title' => $l10n->t('Remove member from team'),
				'icon' => 'AccountRemove',
			],
			'update_circle' => [
				'title' => $l10n->t('Update team'),
				'icon' => 'AccountGroupEdit',
			],
			'delete_circle' => [
				'title' => $l10n->t('Delete team'),
				'icon' => 'AccountGroupRemove',
			],
			'share_with_circle' => [
				'title' => $l10n->t('Share with team'),
				'icon' => 'ShareVariant',
			],
			'create_form' => [
				'title' => $l10n->t('Create form'),
				'icon' => 'FormTextbox',
			],
			'add_question_to_form' => [
				'title' => $l10n->t('Add question to form'),
				'icon' => 'CommentPlus',
			],
			'delete_form' => [
				'title' => $l10n->t('Delete form'),
				'icon' => 'Delete',
			],
			'update_form_settings' => [
				'title' => $l10n->t('Update form settings'),
				'icon' => 'Cog',
			],
			'share_with_user' => [
				'title' => $l10n->t('Share with user'),
				'icon' => 'AccountShare',
			],
			'share_with_group' => [
				'title' => $l10n->t('Share with group'),
				'icon' => 'AccountGroup',
			],
			'update_share_permissions' => [
				'title' => $l10n->t('Update share permissions'),
				'icon' => 'LockOpen',
			],
			'delete_share' => [
				'title' => $l10n->t('Delete share'),
				'icon' => 'Delete',
			],
			// agent scope
			'request_access' => [
				'title' => $l10n->t('Give the assistant access'),
				'icon' => 'LockOpen',
			],
		];
	}

	public function getActionTitle(string $toolName, ?IL10N $l10n = null): ?string {
		return $this->getActionData($l10n)[$toolName]['title'] ?? null;
	}

	public function getActionIcon(string $toolName): ?string {
		return $this->getActionData()[$toolName]['icon'] ?? null;
	}

	/**
	 * Convert the pending actions JSON of a generation task output into a
	 * natural language confirmation message for Talk.
	 *
	 * Returns null when the actions JSON is empty or cannot be decoded;
	 * callers fall back to posting the raw string in that case.
	 */
	public function formatConfirmationMessage(string $pendingActions, ?IL10N $l10n = null): ?string {
		$l10n ??= $this->l10n;
		$actions = json_decode($pendingActions, true);
		if (!is_array($actions) || $actions === []) {
			return null;
		}

		$formattedActions = [];
		foreach ($actions as $action) {
			$formatted = $this->formatAction($action, $l10n);
			if ($formatted !== null) {
				$formattedActions[] = $formatted;
			}
		}
		if ($formattedActions === []) {
			return null;
		}

		$blocks = [];
		foreach ($formattedActions as $index => $action) {
			$lines = [];
			if ($action['title'] !== null) {
				$prefix = count($formattedActions) > 1 ? ($index + 1) . '. ' : '';
				$lines[] = $prefix . '**' . $action['title'] . '**';
			}
			$blocks[] = implode("\n", array_merge($lines, $action['paramLines']));
		}

		if (count($formattedActions) === 1) {
			return $l10n->t('I want to perform a sensitive action:') . "\n\n" . $blocks[0];
		}

		return $l10n->t('I want to perform the following sensitive actions:')
			. "\n\n" . implode("\n\n", $blocks);
	}

	/**
	 * @return array{title: ?string, paramLines: string[]}|null null when the action has neither a name nor arguments
	 */
	private function formatAction(mixed $action, IL10N $l10n): ?array {
		if (!is_array($action)) {
			return null;
		}
		$title = $this->getActionDisplayTitle($action, $l10n);
		$paramLines = [];
		foreach ($action['args'] ?? [] as $argName => $argValue) {
			$paramLines[] = '* ' . str_replace('_', ' ', (string)$argName) . ': ' . $this->formatParamValue($argValue);
		}
		if ($title === null && $paramLines === []) {
			return null;
		}
		return ['title' => $title, 'paramLines' => $paramLines];
	}

	private function getActionDisplayTitle(array $action, IL10N $l10n): ?string {
		$toolName = $action['name'] ?? '';
		if (!is_string($toolName) || $toolName === '') {
			return null;
		}
		return $this->getActionTitle($toolName, $l10n) ?? $this->prettifyToolName($toolName);
	}

	private function prettifyToolName(string $toolName): string {
		return ucfirst(str_replace('_', ' ', $toolName));
	}

	private function formatParamValue(mixed $value): string {
		if (is_array($value)) {
			if (array_is_list($value) && array_reduce($value, fn ($ok, $v) => $ok && (is_string($v) || is_numeric($v)), true)) {
				// a plain list of values is rendered as a comma-separated list
				return implode(', ', array_map(fn ($v) => $this->formatParamValue($v), $value));
			}
			return json_encode($value) ?: '';
		}
		if (is_bool($value)) {
			return $value ? 'true' : 'false';
		}
		if ($value === null) {
			return '';
		}
		// newlines would break the single markdown list item structure
		return trim(str_replace(["\r", "\n"], ' ', (string)$value));
	}
}
