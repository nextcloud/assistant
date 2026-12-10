<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\BackgroundJob\MeetingPrepJob;
use OCA\Assistant\Db\ChattyLLM\Message;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Psr\Log\LoggerInterface;

/**
 * Shortly before a calendar event with other attendees, writes a brief into a new chat conversation and notifies the user
 *
 * The brief lists the event details and recent material the user shares with the attendees (files and Talk messages),
 * plus a short AI summary based only on that material.
 */
class MeetingPrepService {
	public const ENABLED_CONFIG_KEY = 'meeting_prep_enabled';
	public const MINUTES_CONFIG_KEY = 'meeting_prep_minutes';
	public const MINUTES_OPTIONS = ['5', '10', '15'];
	public const DEFAULT_MINUTES = '10';
	// start times of the events the user was prepared for, keyed by event, so that nobody is notified twice
	private const PREPARED_CONFIG_KEY = 'meeting_prep_prepared';
	private const MAX_FILES = 5;
	private const MAX_MESSAGES = 6;
	private const MAX_MESSAGE_LENGTH = 200;
	private const MESSAGE_MAX_AGE = '-14 days';

	public function __construct(
		private IConfig $config,
		private IJobList $jobList,
		private ICalendarManager $calendarManager,
		private IUserManager $userManager,
		private IShareManager $shareManager,
		private ICommentsManager $commentsManager,
		private IDBConnection $db,
		private IAppManager $appManager,
		private ITaskProcessingManager $taskProcessingManager,
		private ChatService $chatService,
		private NotificationService $notificationService,
		private IFactory $l10nFactory,
		private IDateTimeFormatter $dateTimeFormatter,
		private IDateTimeZone $dateTimeZone,
		private IURLGenerator $urlGenerator,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	public function isEnabled(string $userId): bool {
		return $this->config->getUserValue($userId, Application::APP_ID, self::ENABLED_CONFIG_KEY, '0') === '1';
	}

	/**
	 * The job removes itself once the user opts out
	 */
	public function scheduleJob(string $userId): void {
		if (!$this->jobList->has(MeetingPrepJob::class, ['userId' => $userId])) {
			$this->jobList->add(MeetingPrepJob::class, ['userId' => $userId]);
		}
	}

	public function prepareUpcomingMeetings(IUser $user): void {
		$userId = $user->getUID();
		$minutes = (int)$this->config->getUserValue($userId, Application::APP_ID, self::MINUTES_CONFIG_KEY, self::DEFAULT_MINUTES);
		$now = $this->timeFactory->now();
		$query = $this->calendarManager->newQuery('principals/users/' . $userId);
		$query->addType('VEVENT');
		$query->setTimerangeStart($now);
		$query->setTimerangeEnd($now->modify('+' . $minutes . ' minutes'));

		$prepared = $this->getPreparedEvents($userId, $now->getTimestamp());
		foreach ($this->calendarManager->searchForPrincipal($query) as $result) {
			foreach ($result['objects'] as $event) {
				$start = $event['DTSTART'][0] ?? null;
				if (!$start instanceof \DateTimeInterface
					|| $start < $now
					|| (string)($event['DTSTART'][1]['VALUE'] ?? '') === 'DATE'
					|| ($event['STATUS'][0] ?? '') === 'CANCELLED') {
					continue;
				}
				$key = $result['calendar-uri'] . '/' . $result['uri'] . '/' . $start->getTimestamp();
				$participants = $this->getParticipants($user, $event);
				if (isset($prepared[$key]) || $participants === []) {
					continue;
				}
				// remember the event first: a failing brief must not notify again at the next run
				$prepared[$key] = $start->getTimestamp();
				$this->config->setUserValue($userId, Application::APP_ID, self::PREPARED_CONFIG_KEY, json_encode($prepared, JSON_THROW_ON_ERROR));
				try {
					$this->prepareMeeting($user, $event, $start, $participants);
				} catch (\Throwable $e) {
					$this->logger->warning('Failed to prepare the user ' . $userId . ' for a meeting', ['exception' => $e]);
				}
			}
		}
	}

	/**
	 * @return array<string, int> the events that have not started yet
	 */
	private function getPreparedEvents(string $userId, int $now): array {
		$prepared = json_decode($this->config->getUserValue($userId, Application::APP_ID, self::PREPARED_CONFIG_KEY, '{}'), true);
		return is_array($prepared) ? array_filter($prepared, static fn ($start): bool => is_int($start) && $start >= $now) : [];
	}

	/**
	 * The organizer and attendees other than the user, empty if there are none or the user declined
	 *
	 * @return array<string, array{name: string, userId: ?string}> keyed by email address
	 */
	private function getParticipants(IUser $user, array $event): array {
		$ownEmail = strtolower((string)$user->getEMailAddress());
		$people = array_merge(isset($event['ORGANIZER']) ? [$event['ORGANIZER']] : [], $event['ATTENDEE'] ?? []);
		$participants = [];
		foreach ($people as [$address, $parameters]) {
			$email = strtolower((string)preg_replace('/^mailto:/i', '', (string)$address));
			$accounts = $email !== '' ? $this->userManager->getByEmail($email) : [];
			$account = count($accounts) === 1 ? reset($accounts) : null;
			if ($email === $ownEmail || $account?->getUID() === $user->getUID()) {
				if (strtoupper((string)($parameters['PARTSTAT'] ?? '')) === 'DECLINED') {
					return [];
				}
				continue;
			}
			$participants[$email] = [
				'name' => $account?->getDisplayName() ?? ((string)($parameters['CN'] ?? '') ?: $email),
				'userId' => $account?->getUID(),
			];
		}
		return $participants;
	}

	/**
	 * @param array<string, array{name: string, userId: ?string}> $participants
	 */
	private function prepareMeeting(IUser $user, array $event, \DateTimeInterface $start, array $participants): void {
		$userId = $user->getUID();
		$l = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($user));
		$title = trim((string)($event['SUMMARY'][0] ?? '')) ?: $l->t('Untitled meeting');
		$timeZone = $this->dateTimeZone->getTimeZone($start->getTimestamp(), $userId);
		$time = $this->dateTimeFormatter->formatTime($start->getTimestamp(), 'short', $timeZone, $l);
		$participantIds = array_values(array_filter(array_column($participants, 'userId')));

		$details = [
			'**' . self::escape($title) . '**',
			$l->t('Starts at %1$s', [$time]),
		];
		$location = trim((string)($event['LOCATION'][0] ?? ''));
		if ($location !== '') {
			$details[] = $l->t('Location: %1$s', [$location]);
		}
		$details[] = $l->t('Attendees: %1$s', [implode(', ', array_column($participants, 'name'))]);

		$material = [];
		$files = $this->getSharedFiles($userId, $participantIds);
		if ($files !== []) {
			$material[] = '**' . $l->t('Shared files') . "**\n" . implode("\n", array_map(fn (Node $node): string => '- ['
				. self::escape($node->getName()) . ']('
				. $this->urlGenerator->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $node->getId()]) . ') · '
				. $l->t('changed %1$s', [$this->dateTimeFormatter->formatDate($node->getMTime(), 'medium', $timeZone, $l)]), $files));
		}
		$messages = $this->getTalkMessages($user, $participantIds);
		if ($messages !== []) {
			$material[] = '**' . $l->t('Recent Talk messages') . "**\n" . implode("\n", array_map(fn (IComment $message): string => '- '
				. self::escape($this->userManager->getDisplayName($message->getActorId()) ?? $message->getActorId()) . ': '
				. self::escape(str_replace("\n", ' ', mb_strimwidth($message->getMessage(), 0, self::MAX_MESSAGE_LENGTH, '…'))), $messages));
		}

		$summary = $material === [] ? null : $this->summarize($user, $title, implode("\n", $details) . "\n\n" . implode("\n\n", $material));
		$brief = implode("\n\n", array_filter([
			implode("  \n", $details),
			$summary,
			...($material ?: [$l->t('No shared files or recent messages with the attendees.')]),
		]));

		// the brief is also part of the instructions: the Context Agent does not get the messages of the conversation
		$session = $this->chatService->createChatSession($userId, null, $this->chatService->truncateTitle($l->t('Prepare: %1$s', [$title])),
			"You prepared the user for an upcoming meeting with this brief:\n\n" . $brief);
		$this->chatService->createMessage($userId, $session->getId(), Message::ROLE_ASSISTANT, $brief);
		$this->notificationService->sendMeetingPrepNotification($userId, $session->getId(), $title, $time);
	}

	/**
	 * Files the user shared with the participants or received from them, the most recently changed first
	 *
	 * @param list<string> $participantIds
	 * @return list<Node>
	 */
	private function getSharedFiles(string $userId, array $participantIds): array {
		if ($participantIds === []) {
			return [];
		}
		$shares = [
			...array_filter($this->shareManager->getSharesBy($userId, IShare::TYPE_USER, null, false, -1),
				static fn (IShare $share): bool => in_array($share->getSharedWith(), $participantIds, true)),
			...array_filter($this->shareManager->getSharedWith($userId, IShare::TYPE_USER, null, -1),
				static fn (IShare $share): bool => in_array($share->getShareOwner(), $participantIds, true)
					|| in_array($share->getSharedBy(), $participantIds, true)),
		];
		$nodes = [];
		foreach ($shares as $share) {
			try {
				$node = $share->getNode();
				$nodes[$node->getId()] = $node;
			} catch (NotFoundException) {
				continue;
			}
		}
		usort($nodes, static fn (Node $a, Node $b): int => $b->getMTime() <=> $a->getMTime());
		return array_slice($nodes, 0, self::MAX_FILES);
	}

	/**
	 * Recent messages of the user and the participants in the Talk conversations they are in together, oldest first
	 *
	 * @param list<string> $participantIds
	 * @return list<IComment>
	 */
	private function getTalkMessages(IUser $user, array $participantIds): array {
		if ($participantIds === [] || !$this->appManager->isEnabledForUser('spreed', $user)) {
			return [];
		}
		try {
			// Talk has no public API to list conversations: find the shared ones in its attendees table
			$qb = $this->db->getQueryBuilder();
			$qb->selectDistinct('u.room_id')
				->from('talk_attendees', 'u')
				->innerJoin('u', 'talk_attendees', 'p', $qb->expr()->eq('p.room_id', 'u.room_id'))
				->where($qb->expr()->eq('u.actor_type', $qb->createNamedParameter('users')))
				->andWhere($qb->expr()->eq('u.actor_id', $qb->createNamedParameter($user->getUID())))
				->andWhere($qb->expr()->eq('p.actor_type', $qb->createNamedParameter('users')))
				->andWhere($qb->expr()->in('p.actor_id', $qb->createNamedParameter($participantIds, IQueryBuilder::PARAM_STR_ARRAY)))
				->setMaxResults(100);
			$roomIds = array_map('strval', $qb->executeQuery()->fetchFirstColumn());
			if ($roomIds === []) {
				return [];
			}
			// Talk stores chat messages as comments on the conversation
			$comments = $this->commentsManager->searchForObjects('', 'chat', $roomIds, 'comment', 0, self::MAX_MESSAGES * 5);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to read the Talk messages with the meeting attendees', ['exception' => $e]);
			return [];
		}
		$authors = [...$participantIds, $user->getUID()];
		$now = $this->timeFactory->getDateTime();
		$oldest = $this->timeFactory->getDateTime(self::MESSAGE_MAX_AGE);
		$messages = array_filter($comments, static fn (IComment $comment): bool => $comment->getActorType() === 'users'
			&& in_array($comment->getActorId(), $authors, true)
			&& $comment->getCreationDateTime() >= $oldest
			&& ($comment->getExpireDate() === null || $comment->getExpireDate() > $now));
		return array_reverse(array_slice(array_values($messages), 0, self::MAX_MESSAGES));
	}

	private function summarize(IUser $user, string $title, string $material): ?string {
		if (!isset($this->taskProcessingManager->getAvailableTaskTypes()[TextToText::ID])) {
			return null;
		}
		$prompt = 'In 2 to 3 sentences, prepare ' . $user->getDisplayName() . ' for the meeting "' . $title . '": '
			. 'summarize what was recently shared and discussed with the attendees. Use only the material below and '
			. 'do not mention anything that is not in it. Do not add an introduction or any other remarks. '
			. $this->chatService->getUserLanguageInstructions($user) . "\n\n" . $material;
		try {
			$task = $this->taskProcessingManager->runTask(new Task(TextToText::ID, ['input' => $prompt], Application::APP_ID . ':meeting-prep', $user->getUID()));
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to summarize the meeting material', ['exception' => $e]);
			return null;
		}
		$output = trim((string)($task->getOutput()['output'] ?? ''));
		return $task->getStatus() === Task::STATUS_SUCCESSFUL && $output !== '' ? $output : null;
	}

	/**
	 * Escape the characters that would turn text from other people into Markdown formatting or links
	 */
	private static function escape(string $text): string {
		return addcslashes($text, '\\`*_[]<>');
	}
}
