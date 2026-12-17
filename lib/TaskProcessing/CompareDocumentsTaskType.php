<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\TaskProcessing;

use OCA\Assistant\AppInfo\Application;
use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\IInternalTaskType;
use OCP\TaskProcessing\ShapeDescriptor;

/**
 * Compares documents in a chat session, started by the "Compare with AI" file action
 */
class CompareDocumentsTaskType implements IInternalTaskType {
	public const ID = Application::APP_ID . ':compare-documents';

	public function __construct(
		private IL10N $l,
	) {
	}

	public function getName(): string {
		return $this->l->t('Compare documents');
	}

	public function getDescription(): string {
		return $this->l->t('Compare documents by aspects, with quotes from each document');
	}

	public function getId(): string {
		return self::ID;
	}

	/**
	 * @return ShapeDescriptor[]
	 */
	public function getInputShape(): array {
		return [
			'files' => new ShapeDescriptor(
				$this->l->t('Documents'),
				$this->l->t('The documents to compare'),
				EShapeType::ListOfFiles,
			),
			'aspects' => new ShapeDescriptor(
				$this->l->t('Aspects'),
				$this->l->t('What to compare the documents by'),
				EShapeType::ListOfTexts,
			),
		];
	}

	/**
	 * @return ShapeDescriptor[]
	 */
	public function getOutputShape(): array {
		return [
			'output' => new ShapeDescriptor(
				$this->l->t('Comparison'),
				$this->l->t('A table with one row per document, backed by quotes'),
				EShapeType::Text,
			),
		];
	}
}
