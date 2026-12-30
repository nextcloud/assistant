<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use DateTime;
use Html2Text\Html2Text;
use OC\User\NoUserException;
use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Db\TaskNotification;
use OCA\Assistant\Db\TaskNotificationMapper;
use OCA\Assistant\ResponseDefinitions;
use OCA\Assistant\Service\NotFoundException as AssistantNotFoundException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\Constants;
use OCP\DB\Exception;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\Lock\LockedException;
use OCP\PreConditionNotMetException;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\SystemTag\TagNotFoundException;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Exception\Exception as TaskProcessingException;
use OCP\TaskProcessing\Exception\NotFoundException;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\ContextWrite;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use OCP\TaskProcessing\TaskTypes\TextToText;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use OCP\TaskProcessing\TaskTypes\TextToTextHeadline;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use OCP\TaskProcessing\TaskTypes\TextToTextTopics;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use Parsedown;
use PhpOffice\PhpWord\IOFactory;
use Psr\Log\LoggerInterface;
use RtfHtmlPhp\Document;
use RtfHtmlPhp\Html\HtmlFormatter;
use RuntimeException;
use Smalot\PdfParser\Parser;

/**
 * @psalm-import-type AssistantTaskProcessingTaskType from ResponseDefinitions
 */
class AssistantService {

	private const DEBUG = false;

	private const TASK_TYPE_PRIORITIES = [
		'chatty-llm' => 1,
		'assignments' => 1,
		TextToText::ID => 2,
		'context_chat:context_chat' => 3,
		'legacy:TextProcessing:OCA\ContextChat\TextProcessing\ContextChatTaskType' => 3,
		'context_chat:context_chat_search' => 4,
		AudioToText::ID => 10,
		'core:audio2text:subtitles' => 11,
		TextToTextTranslate::ID => 20,
		ContextWrite::ID => 21,
		TextToImage::ID => 22,
		TextToTextSummary::ID => 23,
		TextToTextHeadline::ID => 24,
		TextToTextTopics::ID => 25,
	];

	public array $informationSources;

	public function __construct(
		private ITaskProcessingManager $taskProcessingManager,
		private TaskNotificationMapper $taskNotificationMapper,
		private NotificationService $notificationService,
		private PreviewService $previewService,
		private LoggerInterface $logger,
		private IRootFolder $rootFolder,
		private IL10N $l10n,
		private ITempManager $tempManager,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IShareManager $shareManager,
		private SystemTagService $systemTagService,
	) {
		$this->informationSources = [
			'add_card' => $this->l10n->t('Nextcloud Deck'),
			'add_card_comment' => $this->l10n->t('Nextcloud Deck'),
			'add_card_label' => $this->l10n->t('Nextcloud Deck'),
			'add_member_to_circle' => $this->l10n->t('Nextcloud Teams'),
			'add_question_to_form' => $this->l10n->t('Nextcloud Forms'),
			'add_reaction' => $this->l10n->t('Nextcloud Talk'),
			'add_task' => $this->l10n->t('Nextcloud Tasks'),
			'add_zammad_internal_note' => $this->l10n->t('Zammad'),
			'apply_brand_guidelines' => $this->l10n->t('Slide deck branding'),
			'archive_card' => $this->l10n->t('Nextcloud Deck'),
			'ask_context_chat' => $this->l10n->t('Ask your data'),
			'assign_card_to_user' => $this->l10n->t('Nextcloud Deck'),
			'close_poll' => $this->l10n->t('Nextcloud Talk'),
			'complete_task' => $this->l10n->t('Complete calendar task'),
			'contains_personal_data' => $this->l10n->t('Text Anonymizer'),
			'convert_file' => $this->l10n->t('Nextcloud Files'),
			'copy_file' => $this->l10n->t('Copy file'),
			'create_board' => $this->l10n->t('Nextcloud Deck'),
			'create_bookmark' => $this->l10n->t('Create bookmark'),
			'create_bookmark_folder' => $this->l10n->t('Create bookmark folder'),
			'create_circle' => $this->l10n->t('Nextcloud Teams'),
			'create_collective' => $this->l10n->t('Nextcloud Collectives'),
			'create_column' => $this->l10n->t('Nextcloud Tables'),
			'create_folder' => $this->l10n->t('Create folder'),
			'create_form' => $this->l10n->t('Create form'),
			'create_page' => $this->l10n->t('Nextcloud Collectives'),
			'create_poll' => $this->l10n->t('Nextcloud Talk'),
			'create_public_conversation' => $this->l10n->t('Nextcloud Talk'),
			'create_public_sharing_link' => $this->l10n->t('Nextcloud Files'),
			'create_recipe' => $this->l10n->t('Nextcloud Cookbook'),
			'create_row' => $this->l10n->t('Nextcloud Tables'),
			'create_scheduled_task' => $this->l10n->t('Assistant scheduled tasks'),
			'create_stack' => $this->l10n->t('Nextcloud Deck'),
			'create_table' => $this->l10n->t('Nextcloud Tables'),
			'create_work_package' => $this->l10n->t('OpenProject'),
			'delete_bookmark' => $this->l10n->t('Delete bookmark'),
			'delete_card' => $this->l10n->t('Nextcloud Deck'),
			'delete_card_comment' => $this->l10n->t('Nextcloud Deck'),
			'delete_circle' => $this->l10n->t('Nextcloud Teams'),
			'delete_column' => $this->l10n->t('Nextcloud Tables'),
			'delete_file' => $this->l10n->t('Delete file'),
			'delete_form' => $this->l10n->t('Delete form'),
			'delete_memory' => $this->l10n->t('Assistant memories'),
			'delete_memory_folder' => $this->l10n->t('Assistant memories'),
			'delete_page_permanently' => $this->l10n->t('Nextcloud Collectives'),
			'delete_recipe' => $this->l10n->t('Nextcloud Cookbook'),
			'delete_row' => $this->l10n->t('Nextcloud Tables'),
			'delete_scheduled_task' => $this->l10n->t('Assistant scheduled tasks'),
			'delete_share' => $this->l10n->t('Delete share'),
			'delete_stack' => $this->l10n->t('Nextcloud Deck'),
			'delete_table' => $this->l10n->t('Nextcloud Tables'),
			'delete_task' => $this->l10n->t('Delete calendar task'),
			'duckduckgo_results_json' => $this->l10n->t('DuckDuckGo web search'),
			'edit_image' => $this->l10n->t('Assistant image generation'),
			'extract_brand_guidelines' => $this->l10n->t('Slide deck branding'),
			'find_details_of_current_user' => $this->l10n->t('Nextcloud user profile'),
			'find_free_time_slot_in_calendar' => $this->l10n->t('Nextcloud Calendar'),
			'find_person_in_contacts' => $this->l10n->t('Nextcloud Contacts'),
			'find_person_in_users' => $this->l10n->t('Nextcloud User Search'),
			'find_similar_zammad_tickets' => $this->l10n->t('Zammad'),
			'find_text_in_file' => $this->l10n->t('Nextcloud Files'),
			'generate_document' => $this->l10n->t('Assistant document generation'),
			'generate_image' => $this->l10n->t('Assistant image generation'),
			'get_circle_details' => $this->l10n->t('Nextcloud Teams'),
			'get_coordinates_for_address' => $this->l10n->t('OpenStreetMap'),
			'get_current_datetime' => $this->l10n->t('Date and time'),
			'get_current_weather_for_coordinates' => $this->l10n->t('Norwegian Meteorological Institute weather forecast'),
			'get_file_content' => $this->l10n->t('Nextcloud Files'),
			'get_file_content_by_file_link' => $this->l10n->t('Get file content by link'),
			'get_file_id_by_path' => $this->l10n->t('Nextcloud Files'),
			'get_file_path_by_id' => $this->l10n->t('Nextcloud Files'),
			'get_file_tree' => $this->l10n->t('Nextcloud Files'),
			'get_folder_tree' => $this->l10n->t('Nextcloud Files'),
			'get_form_details' => $this->l10n->t('Get form details'),
			'get_form_responses' => $this->l10n->t('Get form responses'),
			'get_mail' => $this->l10n->t('Nextcloud Mail'),
			'get_mail_account_list' => $this->l10n->t('Nextcloud Mail'),
			'get_mail_folder_list' => $this->l10n->t('Nextcloud Mail'),
			'get_osm_link' => $this->l10n->t('OpenStreetMap'),
			'get_osm_route' => $this->l10n->t('OpenStreetMap'),
			'get_page' => $this->l10n->t('Nextcloud Collectives'),
			'get_page_content' => $this->l10n->t('Nextcloud Collectives'),
			'get_poll' => $this->l10n->t('Nextcloud Talk'),
			'get_public_transport_route_for_coordinates' => $this->l10n->t('HERE Public transport API'),
			'get_recipe_details' => $this->l10n->t('Nextcloud Cookbook'),
			'get_redacted_file_content' => $this->l10n->t('Text Anonymizer'),
			'get_redacted_file_content_by_file_link' => $this->l10n->t('Text Anonymizer'),
			'get_share_info' => $this->l10n->t('Get share info'),
			'get_thread' => $this->l10n->t('Nextcloud Talk'),
			'get_zammad_ticket' => $this->l10n->t('Zammad'),
			'list_assignees' => $this->l10n->t('OpenProject'),
			'list_board_cards' => $this->l10n->t('Nextcloud Deck'),
			'list_boards' => $this->l10n->t('Nextcloud Deck'),
			'list_bookmark_folders' => $this->l10n->t('List bookmark folders'),
			'list_bookmark_tags' => $this->l10n->t('List bookmark tags'),
			'list_bookmarks' => $this->l10n->t('List bookmarks'),
			'list_calendars' => $this->l10n->t('Nextcloud Calendar'),
			'list_card_comments' => $this->l10n->t('Nextcloud Deck'),
			'list_circle_members' => $this->l10n->t('Nextcloud Teams'),
			'list_circles' => $this->l10n->t('Nextcloud Teams'),
			'list_collective_pages' => $this->l10n->t('Nextcloud Collectives'),
			'list_collectives' => $this->l10n->t('Nextcloud Collectives'),
			'list_columns' => $this->l10n->t('Nextcloud Tables'),
			'list_context_chat_providers' => $this->l10n->t('Ask your data'),
			'list_decks' => $this->l10n->t('Nextcloud Deck'),
			'list_forms' => $this->l10n->t('List forms'),
			'list_mails' => $this->l10n->t('Nextcloud Mail'),
			'list_memory_tree' => $this->l10n->t('Assistant memories'),
			'list_messages_in_conversation' => $this->l10n->t('Nextcloud Talk'),
			'list_page_trash' => $this->l10n->t('Nextcloud Collectives'),
			'list_participants' => $this->l10n->t('Nextcloud Talk'),
			'list_projects' => $this->l10n->t('OpenProject'),
			'list_reactions' => $this->l10n->t('Nextcloud Talk'),
			'list_recipe_categories' => $this->l10n->t('Nextcloud Cookbook'),
			'list_recipes' => $this->l10n->t('Nextcloud Cookbook'),
			'list_rows' => $this->l10n->t('Nextcloud Tables'),
			'list_scheduled_tasks' => $this->l10n->t('Assistant scheduled tasks'),
			'list_shared_items' => $this->l10n->t('Nextcloud Talk'),
			'list_shared_items_overview' => $this->l10n->t('Nextcloud Talk'),
			'list_shares' => $this->l10n->t('List shares'),
			'list_tables' => $this->l10n->t('Nextcloud Tables'),
			'list_talk_conversations' => $this->l10n->t('Nextcloud Talk'),
			'list_tasks' => $this->l10n->t('List calendar tasks'),
			'list_threads' => $this->l10n->t('Nextcloud Talk'),
			'list_user_groups' => $this->l10n->t('List user groups'),
			'list_zammad_tickets' => $this->l10n->t('Zammad'),
			'load_memory' => $this->l10n->t('Assistant memories'),
			'load_skill' => $this->l10n->t('Assistant skills'),
			'move_card' => $this->l10n->t('Nextcloud Deck'),
			'move_file' => $this->l10n->t('Move file'),
			'move_page' => $this->l10n->t('Nextcloud Collectives'),
			'parse_nextcloud_url' => $this->l10n->t('Nextcloud links'),
			'redact_personal_data' => $this->l10n->t('Text Anonymizer'),
			'remove_card_label' => $this->l10n->t('Nextcloud Deck'),
			'remove_member_from_circle' => $this->l10n->t('Nextcloud Teams'),
			'remove_reaction' => $this->l10n->t('Nextcloud Talk'),
			'rename_page' => $this->l10n->t('Nextcloud Collectives'),
			'rename_stack' => $this->l10n->t('Nextcloud Deck'),
			'reply_to_message' => $this->l10n->t('Nextcloud Talk'),
			'restore_page' => $this->l10n->t('Nextcloud Collectives'),
			'schedule_event' => $this->l10n->t('Nextcloud Calendar'),
			'search_bookmarks' => $this->l10n->t('Search bookmarks'),
			'search_calendar_events' => $this->l10n->t('Nextcloud Calendar'),
			'search_context_chat' => $this->l10n->t('Ask your data'),
			'search_memories' => $this->l10n->t('Assistant memories'),
			'search_recipes' => $this->l10n->t('Nextcloud Cookbook'),
			'send_email' => $this->l10n->t('Nextcloud Mail'),
			'send_message_to_conversation' => $this->l10n->t('Nextcloud Talk'),
			'set_page_emoji' => $this->l10n->t('Nextcloud Collectives'),
			'share_board' => $this->l10n->t('Nextcloud Deck'),
			'share_file_to_conversation' => $this->l10n->t('Nextcloud Talk'),
			'share_with_circle' => $this->l10n->t('Nextcloud Teams'),
			'share_with_group' => $this->l10n->t('Share with group'),
			'share_with_user' => $this->l10n->t('Share with user'),
			'store_memory' => $this->l10n->t('Assistant memories'),
			'store_skill' => $this->l10n->t('Assistant skills'),
			'transcribe_file' => $this->l10n->t('Assistant audio transcription'),
			'trash_collective' => $this->l10n->t('Nextcloud Collectives'),
			'trash_page' => $this->l10n->t('Nextcloud Collectives'),
			'unarchive_card' => $this->l10n->t('Nextcloud Deck'),
			'unassign_user_from_card' => $this->l10n->t('Nextcloud Deck'),
			'unshare_board' => $this->l10n->t('Nextcloud Deck'),
			'update_bookmark' => $this->l10n->t('Update bookmark'),
			'update_card' => $this->l10n->t('Nextcloud Deck'),
			'update_card_comment' => $this->l10n->t('Nextcloud Deck'),
			'update_circle' => $this->l10n->t('Nextcloud Teams'),
			'update_column' => $this->l10n->t('Nextcloud Tables'),
			'update_form_settings' => $this->l10n->t('Update form settings'),
			'update_page_content' => $this->l10n->t('Nextcloud Collectives'),
			'update_row' => $this->l10n->t('Nextcloud Tables'),
			'update_scheduled_task' => $this->l10n->t('Assistant scheduled tasks'),
			'update_share_permissions' => $this->l10n->t('Update share permissions'),
			'update_table' => $this->l10n->t('Nextcloud Tables'),
			'update_task' => $this->l10n->t('Update calendar task'),
			'upload_file' => $this->l10n->t('Upload file'),
			'vote_on_poll' => $this->l10n->t('Nextcloud Talk'),
			'web_fetch' => $this->l10n->t('Web access'),
			'youtube_search' => $this->l10n->t('YouTube video search'),
		];
	}

	/**
	 * Get notification request for a task
	 *
	 * @param int $taskId
	 * @param string $userId
	 * @throws Exception
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws MultipleObjectsReturnedException
	 */
	public function getNotifyWhenReady(int $taskId, string $userId): array {
		try {
			$task = $this->taskProcessingManager->getTask($taskId);
		} catch (NotFoundException $e) {
			// task may already be deleted, return an empty notification
			return (new TaskNotification())->jsonSerialize();
		} catch (TaskProcessingException $e) {
			$this->logger->debug('Task request error : ' . $e->getMessage());
			throw new InternalException('Internal server error.', 0, $e);
		}

		if ($task->getUserId() !== $userId) {
			$this->logger->info('A user attempted viewing notifications of another user\'s task');
			throw new UnauthorizedException('Unauthorized');
		}

		$notification = $this->taskNotificationMapper->getByTaskId($taskId) ?: new TaskNotification();
		return $notification->jsonSerialize();
	}

	/**
	 * Notify when image generation is ready
	 *
	 * @param int $taskId
	 * @param string $userId
	 * @throws AssistantNotFoundException
	 * @throws Exception
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws MultipleObjectsReturnedException
	 */
	public function notifyWhenReady(int $taskId, string $userId): void {
		try {
			$task = $this->taskProcessingManager->getTask($taskId);
		} catch (NotFoundException $e) {
			$this->logger->debug('Task request error: ' . $e->getMessage());
			throw new AssistantNotFoundException('Task not found');
		} catch (TaskProcessingException $e) {
			$this->logger->debug('Task request error : ' . $e->getMessage());
			throw new InternalException('Internal server error.', 0, $e);
		}

		if ($task->getUserId() !== $userId) {
			$this->logger->info('A user attempted enabling notifications of another user\'s task');
			throw new UnauthorizedException('Unauthorized');
		}

		// No notification is ever sent for a redaction task, see NotificationService::sendNotification()
		if (PiiRedactionService::isRedactionTask($task)) {
			return;
		}

		// Just in case check if the task is already ready and, if so, notify the user immediately so that the result is not lost:
		if ($task->getStatus() === Task::STATUS_SUCCESSFUL || $task->getStatus() === Task::STATUS_FAILED) {
			$this->notificationService->sendNotification($task);
		} else {
			$this->taskNotificationMapper->createTaskNotification($taskId);
		}
	}

	/**
	 * Cancel notification when task is finished
	 *
	 * @param int $taskId
	 * @param string $userId
	 * @throws Exception
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws MultipleObjectsReturnedException
	 */
	public function cancelNotifyWhenReady(int $taskId, string $userId): void {
		try {
			$task = $this->taskProcessingManager->getTask($taskId);
		} catch (NotFoundException $e) {
			// task may be already deleted, so delete any dangling notifications
			$this->taskNotificationMapper->deleteByTaskId($taskId);
			return;
		} catch (TaskProcessingException $e) {
			$this->logger->debug('Task request error : ' . $e->getMessage());
			throw new InternalException('Internal server error.', 0, $e);
		}

		if ($task->getUserId() !== $userId) {
			$this->logger->info('A user attempted deleting notifications of another user\'s task');
			throw new UnauthorizedException('Unauthorized');
		}

		$this->taskNotificationMapper->deleteByTaskId($taskId);
	}

	public function isAudioChatAvailable(): bool {
		$availableTaskTypes = $this->taskProcessingManager->getAvailableTaskTypes();
		$ttsAvailable = false;
		// see https://github.com/vimeo/psalm/issues/7980
		if (class_exists('OCP\\TaskProcessing\\TaskTypes\\TextToSpeech')) {
			$ttsAvailable = array_key_exists(\OCP\TaskProcessing\TaskTypes\TextToSpeech::ID, $availableTaskTypes);
		}
		$audioToAudioAvailable = false;
		if (class_exists('OCP\\TaskProcessing\\TaskTypes\\AudioToAudioChat')) {
			$audioToAudioAvailable = array_key_exists(\OCP\TaskProcessing\TaskTypes\AudioToAudioChat::ID, $availableTaskTypes);
		}
		// we have at least the simple audio chat task type and the 3 sub task types available
		return $audioToAudioAvailable
			&& $ttsAvailable
			&& array_key_exists(AudioToText::ID, $availableTaskTypes)
			&& array_key_exists(TextToTextChat::ID, $availableTaskTypes);
	}

	/**
	 * Get category information for a task type
	 *
	 * @param string $typeId The task type ID
	 * @return array{id: string, name: string}
	 */
	private function getCategory(string $typeId): array {
		$categoryId = 'other';
		$categoryName = $this->l10n->t('Other');
		if (str_starts_with($typeId, 'chatty')) {
			$categoryId = 'chat';
			$categoryName = $this->l10n->t('Chat with AI');
		} elseif (str_starts_with($typeId, 'assignments')) {
			$categoryId = 'assignments';
			$categoryName = $this->l10n->t('Scheduled tasks');
		} elseif (str_starts_with($typeId, 'context_chat')) {
			$categoryId = 'context';
			$categoryName = $this->l10n->t('Ask your data');
		} elseif (str_contains($typeId, 'translate')) {
			$categoryId = 'translate';
			$categoryName = $this->l10n->t('Translate');
		} elseif (str_starts_with($typeId, 'richdocuments')) {
			$categoryId = 'generate';
			$categoryName = $this->l10n->t('Generate file');
		} elseif (str_contains($typeId, 'image') || str_contains($typeId, 'sticker')) {
			$categoryId = 'image';
			$categoryName = $this->l10n->t('Work with images');
		} elseif (str_contains($typeId, 'audio') || str_contains($typeId, 'speech')) {
			$categoryId = 'audio';
			$categoryName = $this->l10n->t('Work with media');
		} elseif (str_contains($typeId, 'text')) {
			$categoryId = 'text';
			$categoryName = $this->l10n->t('Work with text');
		}

		return [
			'id' => $categoryId,
			'name' => $categoryName,
		];
	}

	/**
	 * @return array<AssistantTaskProcessingTaskType>
	 */
	public function getAvailableTaskTypes(): array {
		$availableTaskTypes = $this->taskProcessingManager->getAvailableTaskTypes();
		/** @var array<AssistantTaskProcessingTaskType> $types */
		$types = [];
		if (self::DEBUG) {
			$types[] = [
				'name' => 'input list',
				'description' => 'plop',
				'id' => 'core:inputList',
				'priority' => 0,
				'category' => $this->getCategory('core:inputList'),
				'inputShape' => [
					'textList' => new ShapeDescriptor(
						'Input text list',
						'plop',
						EShapeType::ListOfTexts,
					),
					'fileList' => new ShapeDescriptor(
						'Input file list',
						'plop',
						EShapeType::ListOfFiles,
					),
					'imageList' => new ShapeDescriptor(
						'Input image list',
						'plop',
						EShapeType::ListOfImages,
					),
					'audioList' => new ShapeDescriptor(
						'Input audio list',
						'plop',
						EShapeType::ListOfAudios,
					),
				],
				'inputShapeEnumValues' => [],
				'inputShapeDefaults' => [],
				'outputShape' => [
					'fileList' => new ShapeDescriptor(
						'Output file list',
						'plop',
						EShapeType::ListOfFiles,
					),
					'imageList' => new ShapeDescriptor(
						'Output image list',
						'plop',
						EShapeType::ListOfImages,
					),
					'image' => new ShapeDescriptor(
						'Output image',
						'plop',
						EShapeType::Image,
					),
				],
				'outputShapeEnumValues' => [],
				'optionalInputShape' => [],
				'optionalInputShapeEnumValues' => [],
				'optionalInputShapeDefaults' => [],
				'optionalOutputShape' => [],
				'optionalOutputShapeEnumValues' => [],
			];
		}
		/** @var string $typeId */
		foreach ($availableTaskTypes as $typeId => $taskTypeArray) {
			$preferredProviderName = null;
			try {
				$preferredProviderName = $this->taskProcessingManager->getPreferredProvider($typeId)->getName();
			} catch (TaskProcessingException $e) {
				$this->logger->debug('Could not get preferred provider for task type ' . $typeId . ': ' . $e->getMessage());
			} catch (\Throwable $e) {
				$this->logger->debug('Unexpected error while getting preferred provider for task type ' . $typeId . ': ' . $e->getMessage());
			}
			// skip chat, chat with tools and ContextAgent task types (not directly useful to the end user)
			if (!self::DEBUG) {
				// this appeared in 33, this is true if the task type class extends the IInternalTaskType
				/**
				 * @psalm-suppress InvalidArrayOffset,TypeDoesNotContainType
				 */
				if ($taskTypeArray['isInternal'] ?? false) {
					continue;
				}
				// see https://github.com/vimeo/psalm/issues/7980
				if (class_exists('OCP\\TaskProcessing\\TaskTypes\\TextToTextChatWithTools')) {
					if ($typeId === \OCP\TaskProcessing\TaskTypes\TextToTextChatWithTools::ID) {
						continue;
					}
				}
				if (class_exists('OCP\\TaskProcessing\\TaskTypes\\ContextAgentInteraction')) {
					if ($typeId === \OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID) {
						continue;
					}
				}
				if (class_exists('OCP\\TaskProcessing\\TaskTypes\\ContextAgentAudioInteraction')) {
					if ($typeId === \OCP\TaskProcessing\TaskTypes\ContextAgentAudioInteraction::ID) {
						continue;
					}
				}
				if (class_exists('OCP\\TaskProcessing\\TaskTypes\\AudioToAudioChat')) {
					if ($typeId === \OCP\TaskProcessing\TaskTypes\AudioToAudioChat::ID) {
						continue;
					}
				}
			}
			if ($typeId === TextToTextChat::ID) {
				// add the chattyUI virtual task type
				$types[] = [
					'id' => 'chatty-llm',
					'name' => $this->l10n->t('Chat with AI'),
					'description' => $this->l10n->t('Chat with an AI model.'),
					'category' => $this->getCategory('chatty-llm'),
					'inputShape' => [],
					'inputShapeEnumValues' => [],
					'inputShapeDefaults' => [],
					'outputShape' => [],
					'optionalInputShape' => [],
					'optionalInputShapeEnumValues' => [],
					'optionalInputShapeDefaults' => [],
					'optionalOutputShape' => [],
					'priority' => self::TASK_TYPE_PRIORITIES['chatty-llm'] ?? 1000,
					'preferredProviderName' => $preferredProviderName,
				];
				// add the chattyUI assignments virtual task type
				$types[] = [
					'id' => 'assignments',
					'name' => $this->l10n->t('Scheduled tasks'),
					'description' => $this->l10n->t('Scheduled tasks'),
					'category' => $this->getCategory('assignments'),
					'inputShape' => [],
					'inputShapeEnumValues' => [],
					'inputShapeDefaults' => [],
					'outputShape' => [],
					'optionalInputShape' => [],
					'optionalInputShapeEnumValues' => [],
					'optionalInputShapeDefaults' => [],
					'optionalOutputShape' => [],
					'priority' => self::TASK_TYPE_PRIORITIES['assignments'] ?? 1000,
					'preferredProviderName' => $preferredProviderName,
				];
				// do not add the raw TextToTextChat type
				if (!self::DEBUG) {
					continue;
				}
			}
			$taskTypeArray['id'] = $typeId;
			$taskTypeArray['priority'] = self::TASK_TYPE_PRIORITIES[$typeId] ?? 1000;
			$taskTypeArray['category'] = $this->getCategory($typeId);
			$taskTypeArray['preferredProviderName'] = $preferredProviderName;

			$taskTypeArray['name'] = $this->getTaskTypeName($typeId) ?? $taskTypeArray['name'];
			if ($typeId === TextToText::ID) {
				$taskTypeArray['description'] = $this->l10n->t('Send a request to the Assistant, for example: write a first draft of a presentation, give me suggestions for a presentation, write a draft reply to my colleague.');
			} elseif ($typeId === AudioToText::ID) {
				$taskTypeArray['description'] = $this->l10n->t('Transcribe the things said in an audio or video file');
				if (isset($taskTypeArray['inputShape']['input'])) {
					$taskTypeArray['inputShape']['input'] = new ShapeDescriptor(
						$this->l10n->t('Media input'),
						$this->l10n->t('The audio or video file to transcribe'),
						$taskTypeArray['inputShape']['input']->getShapeType(),
					);
				}
			}
			$types[] = $taskTypeArray;
		}
		return $types;
	}

	/**
	 * Get the name the Assistant shows for a task type
	 *
	 * @param string $typeId
	 * @return string|null null if the task type is unknown
	 */
	public function getTaskTypeName(string $typeId): ?string {
		return match ($typeId) {
			TextToText::ID => $this->l10n->t('Generate text'),
			AudioToText::ID => $this->l10n->t('Transcribe media'),
			'context_chat:context_chat' => $this->l10n->t('Ask your data'),
			'context_chat:context_chat_search' => $this->l10n->t('Search your data'),
			default => $this->taskProcessingManager->getAvailableTaskTypes()[$typeId]['name'] ?? null,
		};
	}

	/**
	 * @param string $userId
	 * @param string|null $taskTypeId
	 * @return array
	 * @throws NotFoundException
	 * @throws TaskProcessingException
	 */
	public function getUserTasks(string $userId, ?string $taskTypeId = null): array {
		return $this->taskProcessingManager->getUserTasks($userId, $taskTypeId);
	}

	/**
	 * @param string $userId
	 * @param string $tempFileLocation
	 * @param string|null $filename
	 * @return array
	 * @throws NotPermittedException
	 * @throws InvalidPathException
	 * @throws \OCP\Files\NotFoundException
	 */
	public function storeInputFile(string $userId, string $tempFileLocation, ?string $filename = null): array {
		$assistantDataFolder = $this->getAssistantDataFolder($userId);

		$formattedDate = (new DateTime())->format('Y-m-d_H.i.s');
		$targetFileName = $filename === null
			? $formattedDate
			: ($formattedDate . ' ' . str_replace(':', '.', $filename));
		$targetFile = $assistantDataFolder->newFile($targetFileName, fopen($tempFileLocation, 'rb'));

		return [
			'fileId' => $targetFile->getId(),
			'filePath' => $targetFile->getPath(),
		];
	}

	/**
	 * Get a folder inside the user's assistant data folder, creating it (and its parents) if needed
	 *
	 * @param string $userId
	 * @param string $relativePath Path relative to the assistant data folder, e.g. "Context Agent/Skills"
	 * @return Folder
	 * @throws NotPermittedException if a folder cannot be created
	 * @throws \OCP\Files\NotFoundException
	 * @throws PreConditionNotMetException
	 * @throws NoUserException
	 * @throws RuntimeException if a node on the path exists but is not a folder
	 */
	public function getAssistantDataSubfolder(string $userId, string $relativePath): Folder {
		$folder = $this->getAssistantDataFolder($userId);
		foreach (explode('/', trim($relativePath, '/')) as $segment) {
			if ($folder->nodeExists($segment)) {
				$node = $folder->get($segment);
				if (!$node instanceof Folder) {
					throw new RuntimeException('Path exists but is not a folder: ' . $node->getPath());
				}
				$folder = $node;
			} else {
				$folder = $folder->newFolder($segment);
			}
		}
		return $folder;
	}

	/**
	 * @param string $userId
	 * @return Folder
	 * @throws NotPermittedException
	 * @throws \OCP\Files\NotFoundException
	 * @throws PreConditionNotMetException
	 * @throws NoUserException
	 */
	public function getAssistantDataFolder(string $userId): Folder {
		$userFolder = $this->rootFolder->getUserFolder($userId);

		$defaultFolderName = $this->appConfig->getValueString(Application::APP_ID, 'default_data_folder', Application::ASSISTANT_DATA_FOLDER_NAME, lazy: true);
		if ($defaultFolderName === '') {
			$defaultFolderName = Application::ASSISTANT_DATA_FOLDER_NAME;
		}
		$dataFolderName = $this->config->getUserValue($userId, Application::APP_ID, 'data_folder', '');
		if ($dataFolderName === '') {
			// No folder stored for this user. If they already have one under the built-in
			// name, from before an administrator set a default, keep using it: applying the
			// default here would start a second folder and leave their existing output behind.
			$dataFolderName = $userFolder->nodeExists(Application::ASSISTANT_DATA_FOLDER_NAME)
				? Application::ASSISTANT_DATA_FOLDER_NAME
				: $defaultFolderName;
		}
		if ($userFolder->nodeExists($dataFolderName)) {
			$dataFolderNode = $userFolder->get($dataFolderName);
			if ($dataFolderNode instanceof Folder && $dataFolderNode->isCreatable()) {
				return $dataFolderNode;
			}
		}
		// it does not exist or is not a folder or does not have write permissions: we create one
		$dataFolder = $this->createAssistantDataFolder($userId, $dataFolderName);
		$dataFolderName = $dataFolder->getName();
		$this->config->setUserValue($userId, Application::APP_ID, 'data_folder', $dataFolderName);
		return $dataFolder;
	}

	/**
	 * @param string $userId
	 * @param string $baseName
	 * @param int $try
	 * @return Folder
	 * @throws NoUserException
	 * @throws NotPermittedException
	 */
	private function createAssistantDataFolder(string $userId, string $baseName, int $try = 0): Folder {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		if ($try === 0) {
			$folderPath = $baseName;
		} else {
			$folderPath = $baseName . ' ' . $try;
		}

		if ($userFolder->nodeExists($folderPath)) {
			if ($try > 3) {
				// give up
				throw new RuntimeException('Could not create the assistant data folder');
			}
			return $this->createAssistantDataFolder($userId, $baseName, $try + 1);
		}

		return $userFolder->newFolder($folderPath);
	}

	/**
	 * @param string $userId
	 * @param int $fileId
	 * @return File|null
	 * @throws NoUserException
	 * @throws NotPermittedException
	 */
	public function getUserFile(string $userId, int $fileId): ?File {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$file = $userFolder->getFirstNodeById($fileId);
		if ($file instanceof File) {
			$owner = $file->getOwner();
			if ($owner !== null && $owner->getUID() === $userId) {
				return $file;
			}
		}
		return null;
	}

	/**
	 * @param string $userId
	 * @param int $fileId
	 * @return array|null
	 * @throws InvalidPathException
	 * @throws NoUserException
	 * @throws NotPermittedException
	 * @throws \OCP\Files\NotFoundException
	 */
	public function getUserFileInfo(string $userId, int $fileId): ?array {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$file = $userFolder->getFirstNodeById($fileId);
		if ($file instanceof File) {
			$owner = $file->getOwner();
			return [
				'name' => $file->getName(),
				'path' => $file->getPath(),
				'owner' => $owner->getUID(),
				'size' => $file->getSize(),
				'mimetype' => $file->getMimeType(),
			];
		}
		return null;
	}

	/**
	 * @param string $userId
	 * @param int $ocpTaskId
	 * @param int $fileId
	 * @return File
	 * @throws AssistantNotFoundException
	 * @throws UnauthorizedException
	 * @throws NotFoundException
	 * @throws TaskProcessingException
	 */
	public function getTaskOutputFile(string $userId, int $ocpTaskId, int $fileId): File {
		$task = $this->taskProcessingManager->getTask($ocpTaskId);
		if ($task->getUserId() !== $userId) {
			$this->logger->info('A user attempted getting a file of another user\'s task');
			throw new UnauthorizedException('Unauthorized');
		}
		// avoiding this is useful for testing with fake task types
		if (!self::DEBUG) {
			$taskFileIds = $this->extractFileIdsFromTask($task);
			if (!in_array($fileId, $taskFileIds, true)) {
				throw new AssistantNotFoundException('Not found');
			}
		}

		// A task file is either one of the user's files or an output file in appdata
		$node = PreviewService::getReadableFile($this->rootFolder->getUserFolder($userId)->getById($fileId));
		if ($node === null) {
			$node = $this->rootFolder->getFirstNodeByIdInPath($fileId, '/' . $this->rootFolder->getAppDataDirectoryName() . '/');
			if (!$node instanceof File) {
				throw new \OCP\TaskProcessing\Exception\NotFoundException('Node is not a file');
			}
		} elseif (!PreviewService::canSeeContent($node)) {
			throw new AssistantNotFoundException('Not found');
		}
		return $node;
	}

	/**
	 * @param string $userId
	 * @param int $ocpTaskId
	 * @param int $fileId
	 * @return array|null
	 * @throws AssistantNotFoundException
	 * @throws UnauthorizedException
	 * @throws NotFoundException
	 * @throws TaskProcessingException
	 */
	public function getTaskOutputFileInfo(string $userId, int $ocpTaskId, int $fileId): ?array {
		$file = $this->getTaskOutputFile($userId, $ocpTaskId, $fileId);
		return [
			'name' => $file->getName(),
			'size' => $file->getSize(),
		];
	}

	/**
	 * @param string $userId
	 * @param int $ocpTaskId
	 * @param int $fileId
	 * @return File
	 * @throws AssistantNotFoundException
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws InvalidPathException
	 * @throws LockedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws PreConditionNotMetException
	 * @throws TaskProcessingException
	 * @throws \OCP\Files\NotFoundException
	 */
	private function saveFile(string $userId, int $ocpTaskId, int $fileId): File {
		$taskOutputFile = $this->getTaskOutputFile($userId, $ocpTaskId, $fileId);
		$assistantDataFolder = $this->getAssistantDataFolder($userId);
		$targetFileName = $this->getTargetFileName($taskOutputFile);
		if ($assistantDataFolder->nodeExists($targetFileName)) {
			$existingTarget = $assistantDataFolder->get($targetFileName);
			if ($existingTarget instanceof File) {
				if ($existingTarget->getSize() === $taskOutputFile->getSize()) {
					$file = $existingTarget;
				} else {
					$file = $assistantDataFolder->newFile($targetFileName, $taskOutputFile->fopen('rb'));
				}
			} else {
				throw new InternalException('Impossible to copy output file, a directory with this name already exists');
			}
		} else {
			$file = $assistantDataFolder->newFile($targetFileName, $taskOutputFile->fopen('rb'));
		}

		try {
			$this->systemTagService->assignAiTagToFile((string)$file->getId());
		} catch (TagNotFoundException $e) {
			$this->logger->warning('Could not write AI tag to file', ['target' => $file->getName(), 'exception' => $e]);
		}

		return $file;
	}

	/**
	 * @throws TaskProcessingException
	 * @throws NotPermittedException
	 * @throws NotFoundException
	 * @throws AssistantNotFoundException
	 * @throws UnauthorizedException
	 * @throws LockedException
	 * @throws NoUserException
	 */
	public function saveNewFileMenuActionFile(string $userId, int $ocpTaskId, int $fileId, int $targetDirectoryId): File {
		$taskOutputFile = $this->getTaskOutputFile($userId, $ocpTaskId, $fileId);
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$targetDirectory = $userFolder->getFirstNodeById($targetDirectoryId);
		if (!$targetDirectory instanceof Folder) {
			throw new NotFoundException('Target directory not found: ' . $targetDirectoryId);
		}
		$targetFileName = $this->getTargetFileName($taskOutputFile);
		return $targetDirectory->newFile($targetFileName, $taskOutputFile->fopen('rb'));
	}

	/**
	 * @param string $userId
	 * @param int $ocpTaskId
	 * @param int $fileId
	 * @return string
	 * @throws AssistantNotFoundException
	 * @throws InternalException
	 * @throws UnauthorizedException
	 * @throws InvalidPathException
	 * @throws LockedException
	 * @throws NoUserException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws PreConditionNotMetException
	 * @throws TaskProcessingException
	 * @throws \OCP\Files\NotFoundException
	 */
	public function shareOutputFile(string $userId, int $ocpTaskId, int $fileId): string {
		$fileCopy = $this->saveFile($userId, $ocpTaskId, $fileId);
		$share = $this->shareManager->newShare();
		$share->setNode($fileCopy);
		$share->setPermissions(Constants::PERMISSION_READ);
		$share->setShareType(IShare::TYPE_LINK);
		$share->setSharedBy($userId);
		$share->setLabel('Assistant share');
		$share = $this->shareManager->createShare($share);
		return $share->getToken();
	}

	public function saveOutputFile(string $userId, int $ocpTaskId, int $fileId): array {
		$fileCopy = $this->saveFile($userId, $ocpTaskId, $fileId);
		return [
			'fileId' => $fileCopy->getId(),
			'path' => preg_replace('/^files\//', '/', $fileCopy->getInternalPath()),
			'mime' => $fileCopy->getMimeType(),
		];
	}

	/**
	 * @param File $file
	 * @return string
	 * @throws LockedException
	 * @throws NotPermittedException
	 */
	private function getTargetFileName(File $file): string {
		$head = fread($file->fopen('rb'), 4096);
		$mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head);
		$fileName = $file->getName();

		$extension = $this->getExtensionForMimeType($mimeType);
		if ($extension !== null && !str_ends_with($fileName, $extension)) {
			return $fileName . '.' . $extension;
		}
		return $fileName;
	}

	/**
	 * Get the download name for a task output file, based on the task and file IDs,
	 * keeping the extension of the original file name when there is one
	 * and otherwise deriving one from the detected MIME type.
	 * The generic application/octet-stream MIME type, used when content
	 * detection fails, is treated like an unknown MIME type
	 *
	 * @param File $taskOutputFile
	 * @param int $ocpTaskId The task ID
	 * @param int $fileId The task output file ID
	 * @param string $mimeType The MIME type detected for the file content
	 * @return string
	 */
	public function getTaskOutputFileDownloadName(File $taskOutputFile, int $ocpTaskId, int $fileId, string $mimeType): string {
		$fileName = $ocpTaskId . '-' . $fileId;
		$extension = pathinfo($taskOutputFile->getName(), PATHINFO_EXTENSION);
		if ($extension === '') {
			if ($mimeType !== 'application/octet-stream') {
				$extension = $this->getExtensionForMimeType($mimeType);
				if ($extension !== null) {
					$fileName .= '.' . $extension;
				}
			}
		} else {
			$fileName .= '.' . $extension;
		}
		return $fileName;
	}

	/**
	 * @param string $mimeType
	 * @return string|null The extension for the MIME type or null when unknown
	 */
	private function getExtensionForMimeType(string $mimeType): ?string {
		$mimes = new \Mimey\MimeTypes;
		$extension = $mimes->getExtension($mimeType);
		return is_string($extension) && $extension !== '' ? $extension : null;
	}

	/**
	 * @param Task $task
	 * @return array
	 * @throws NotFoundException
	 */
	private function extractFileIdsFromTask(Task $task): array {
		$ids = [];
		$taskTypes = $this->taskProcessingManager->getAvailableTaskTypes();
		if (!isset($taskTypes[$task->getTaskTypeId()])) {
			throw new \OCP\TaskProcessing\Exception\NotFoundException('Could not find task type');
		}
		$taskType = $taskTypes[$task->getTaskTypeId()];
		foreach ($taskType['inputShape'] + $taskType['optionalInputShape'] as $key => $descriptor) {
			if (in_array(EShapeType::getScalarType($descriptor->getShapeType()), [EShapeType::File, EShapeType::Image, EShapeType::Audio, EShapeType::Video], true)) {
				/** @var int|list<int> $inputSlot */
				$inputSlot = $task->getInput()[$key];
				if (is_array($inputSlot)) {
					$ids = array_merge($ids, $inputSlot);
				} else {
					$ids[] = $inputSlot;
				}
			}
		}
		if ($task->getOutput() !== null) {
			foreach ($taskType['outputShape'] + $taskType['optionalOutputShape'] as $key => $descriptor) {
				if (in_array(EShapeType::getScalarType($descriptor->getShapeType()), [EShapeType::File, EShapeType::Image, EShapeType::Audio, EShapeType::Video], true)) {
					/** @var int|list<int> $outputSlot */
					$outputSlot = $task->getOutput()[$key];
					if (is_array($outputSlot)) {
						$ids = array_merge($ids, $outputSlot);
					} else {
						$ids[] = $outputSlot;
					}
				}
			}
		}
		return $ids;
	}

	/**
	 * @param string $userId
	 * @param int $taskId
	 * @param int $fileId
	 * @return array|null
	 * @throws AssistantNotFoundException
	 * @throws UnauthorizedException
	 * @throws LockedException
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 * @throws TaskProcessingException
	 */
	public function getOutputFilePreviewFile(string $userId, int $taskId, int $fileId, ?int $x = 100, ?int $y = 100): ?array {
		$taskOutputFile = $this->getTaskOutputFile($userId, $taskId, $fileId);
		$head = fread($taskOutputFile->fopen('rb'), 4096);
		$realMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head);
		return $this->previewService->getFilePreviewFile($taskOutputFile, $x, $y, $realMime ?: null);
	}

	/**
	 * Parse text from file (if parsing the file type is supported)
	 * @param string $userId
	 * @param string|null $filePath
	 * @param int|null $fileId
	 * @return string
	 * @throws NotPermittedException
	 * @throws \OCP\Files\NotFoundException
	 */
	public function parseTextFromFile(string $userId, ?string $filePath = null, ?int $fileId = null): string {

		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
		} catch (\OC\User\NoUserException|NotPermittedException $e) {
			throw new \Exception('Could not access user storage.');
		}

		try {
			if ($filePath !== null) {
				$file = $userFolder->get($filePath);
			} else {
				$file = PreviewService::getReadableFile($userFolder->getById($fileId));
			}
		} catch (NotFoundException $e) {
			throw new \Exception('File not found.');
		}

		try {
			if ($file instanceof File) {
				if (!PreviewService::canSeeContent($file)) {
					throw new \Exception('File could not be accessed.');
				}
				$fileContent = $file->getContent();
			} else {
				throw new \Exception('Provided path does not point to a file.');
			}
		} catch (LockedException|GenericFileException|NotPermittedException $e) {
			throw new \Exception('File could not be accessed.');
		}

		$mimeType = $file->getMimeType();

		switch ($mimeType) {
			default:
			case 'text/plain':
				{
					$text = $fileContent;

					break;
				}
			case 'text/markdown':
				{
					$parser = new Parsedown();
					$text = $parser->text($fileContent);
					// Remove HTML tags:
					$text = strip_tags($text);
					break;
				}
			case 'text/rtf':
				{
					$text = $this->parseRtfDocument($fileContent);
					break;
				}
			case 'application/vnd.openxmlformats-officedocument.wordprocessingml.document':
			case 'application/msword':
			case 'application/vnd.oasis.opendocument.text':
				{
					$tempFilePath = $this->tempManager->getTemporaryFile();
					file_put_contents($tempFilePath, $fileContent);
					$text = $this->parseDocument($tempFilePath, $mimeType);
					$this->tempManager->clean();
					break;
				}
			case 'application/pdf':
				{
					$parser = new Parser();
					$pdf = $parser->parseContent($fileContent);
					$text = $pdf->getText();
					// @author Marcel Klehr 2026-06-02
					$text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
					if (!is_string($text)) {
						throw new \Exception('PDF content cannot be extracted');
					}
					break;
				}
		}
		return $text;
	}

	/**
	 * Parse text from doc/docx/odt/rtf file
	 * @param string $filePath
	 * @param string $mimeType
	 * @return string
	 * @throws \Exception
	 */
	private function parseDocument(string $filePath, string $mimeType): string {
		switch ($mimeType) {
			case 'application/vnd.openxmlformats-officedocument.wordprocessingml.document':
				{
					$readerType = 'Word2007';
					break;
				}
			case 'application/msword':
				{
					$readerType = 'MsDoc';
					break;
				}
				// RTF parsing is buggy in phpoffice
				/*
				case 'text/rtf':
					{
						$readerType = 'RTF';
						break;
					}
				*/
			case 'application/vnd.oasis.opendocument.text':
				{
					$readerType = 'ODText';
					break;
				}
			default:
				{
					throw new \Exception('Unsupported file mimetype');
				}
		}

		$phpWord = IOFactory::createReader($readerType);
		$phpWord = $phpWord->load($filePath);
		$sections = $phpWord->getSections();
		$outText = '';
		foreach ($sections as $section) {
			$elements = $section->getElements();
			foreach ($elements as $element) {
				if (method_exists($element, 'getText')) {
					$outText .= $element->getText() . "\n";
				}
			}
		}

		return $outText;
	}

	/**
	 * @param string $content
	 * @return string
	 */
	private function parseRtfDocument(string $content): string {
		// henck/rtf-to-html
		$document = new Document($content);
		$formatter = new HtmlFormatter('UTF-8');
		$htmlText = $formatter->Format($document);

		// html2text/html2text
		$html = new Html2Text($htmlText);
		return $html->getText();
	}
}
