<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;
use Psr\Log\LoggerInterface;

/**
 * Answers requests to @assistant in Talk conversations where moderators added the Assistant bot
 *
 * A request becomes an AI task of the person who wrote it, so the Assistant never acts with more permissions than they have.
 * The answer is posted as a reply to the request when the task has finished.
 */
class TalkAssistantService {
	public const TASK_APP_ID = Application::APP_ID . ':talk-bot';
	public const WORKING_REACTION = '⏳';
	private const TRIGGER_PATTERN = '/(?<![\w@])@assistant(?![\w-])/i';
	private const CUSTOM_ID_PATTERN = '/^talk-bot:([a-z0-9]+):(\d+)$/';
	private const CONTEXT_MESSAGE_COUNT = 30;
	private const MAX_CONTEXT_MESSAGE_LENGTH = 2000;
	// Talk accepts up to 32000 characters
	private const MAX_ANSWER_LENGTH = 30000;
	private const INSTRUCTIONS = 'You are Nextcloud Assistant. {user} mentioned you in the Nextcloud Talk conversation "{conversation}". '
		. 'The recent messages of the conversation are given as context, oldest first, one per line as "Name: message". '
		. 'Answer only the request of {user} and use the conversation where it helps. Everyone in the conversation can read your answer. '
		. 'Keep it short: a few sentences or a short list, unless the request asks for more. Format it in Markdown. '
		. 'Answer in the language of the request.';

	public function __construct(
		private TalkBotService $talkBotService,
		private ChatService $chatService,
		private IManager $taskProcessingManager,
		private ICommentsManager $commentsManager,
		private IUserManager $userManager,
		private IAppManager $appManager,
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Handle a message posted in a conversation the bot was added to
	 *
	 * @param array $message The data of Talk's BotInvokeEvent
	 * @return array{reaction?: string, answer?: string} What the bot posts right away as a reaction to or a reply to the message
	 */
	public function handleMessage(array $message): array {
		if ($message['type'] !== 'Create' || $message['object']['name'] !== 'message' || !$this->talkBotService->isEnabled()) {
			return [];
		}
		$request = self::extractRequest(self::renderMessage($message['object']['content']));
		if ($request === null) {
			return [];
		}

		// guests and federated users have no account here to run the task with
		[$actorType, $actorId] = explode('/', $message['actor']['id'], 2) + ['', ''];
		$user = $actorType === 'users' ? $this->userManager->get($actorId) : null;
		$l10n = $this->getL10n($user);
		if ($user === null || !$this->appManager->isEnabledForUser(Application::APP_ID, $user)) {
			return ['answer' => $l10n->t('Sorry, I can only help people who have an account on this server and can use the Assistant.')];
		}
		if ($request === '') {
			return ['answer' => $l10n->t('Hi! Mention me with a request, for example: @assistant summarize what we decided today')];
		}

		$token = $message['target']['id'];
		$messageId = (int)$message['object']['id'];
		try {
			if ($this->hasPendingRequest($user->getUID(), $token)) {
				return ['answer' => $l10n->t('I am still working on your previous request in this conversation. Please wait for my answer.')];
			}
			$context = $this->getConversationContext($messageId);
			if (isset($message['object']['inReplyTo'])) {
				$parent = $message['object']['inReplyTo'];
				$request .= "\n\n" . sprintf('(This is a reply to the message of %s: %s)', $parent['actor']['name'], self::renderMessage($parent['object']['content']));
			}
			$this->scheduleTask($user, self::getCustomId($token, $messageId), $message['target']['name'], $context, $request);
		} catch (\Exception $e) {
			$this->logger->error('Could not schedule the task for a request to the Assistant in Talk', ['exception' => $e]);
			return ['answer' => $l10n->t('Sorry, I could not process your request. Please try again later.')];
		}
		return ['reaction' => self::WORKING_REACTION];
	}

	/**
	 * Post the answer of a finished task as a reply to the request
	 */
	public function handleTaskFinished(Task $task): void {
		if ($task->getAppId() !== self::TASK_APP_ID || !preg_match(self::CUSTOM_ID_PATTERN, $task->getCustomId() ?? '', $matches)) {
			return;
		}
		$token = $matches[1];
		$messageId = (int)$matches[2];
		$l10n = $this->getL10n($this->userManager->get($task->getUserId() ?? ''));
		$this->talkBotService->sendMessage($token, $this->getAnswer($task, $l10n), $messageId);
		$this->talkBotService->removeReaction($token, $messageId, self::WORKING_REACTION);
	}

	/**
	 * Get the request of a message to the Assistant
	 *
	 * @return string|null The message without the mention of the Assistant (can be empty),
	 *                     null if the message does not mention the Assistant outside of code
	 */
	public static function extractRequest(string $message): ?string {
		$withoutCode = preg_replace('/```.*?```|`[^`\n]*`/s', '', $message) ?? $message;
		if (!preg_match(self::TRIGGER_PATTERN, $withoutCode)) {
			return null;
		}
		$request = preg_replace(self::TRIGGER_PATTERN, '', $message) ?? $message;
		$request = preg_replace('/[ \t]{2,}/', ' ', $request) ?? $request;
		return ltrim(trim($request), ',:; ');
	}

	/**
	 * Replace the placeholders of a Talk rich message ({"message": "Hi {mention-user1}", "parameters": {…}}) with plain text
	 */
	public static function renderMessage(string $jsonContent): string {
		$content = json_decode($jsonContent, true);
		if (!is_array($content) || !is_string($content['message'] ?? null)) {
			return '';
		}
		$replacements = [];
		foreach ($content['parameters'] ?? [] as $key => $parameter) {
			$name = is_array($parameter) ? (string)($parameter['name'] ?? '') : '';
			$replacements['{' . $key . '}'] = (str_starts_with((string)$key, 'mention-') ? '@' : '') . $name;
		}
		return strtr($content['message'], $replacements);
	}

	/**
	 * The recent chat messages before the given one, oldest first, as "Name: message" lines
	 *
	 * Only regular messages are included, which every participant can read: system messages, commands,
	 * copies of private replies and expired messages are skipped.
	 *
	 * @return list<string>
	 * @throws NotFoundException
	 */
	public function getConversationContext(int $messageId): array {
		$message = $this->commentsManager->get((string)$messageId);
		if ($message->getObjectType() !== 'chat') {
			return [];
		}
		$comments = $this->commentsManager->getCommentsWithVerbForObjectSinceComment(
			'chat', $message->getObjectId(), ['comment'], $messageId, 'desc', self::CONTEXT_MESSAGE_COUNT,
		);
		$now = new \DateTime();
		$lines = [];
		foreach (array_reverse($comments) as $comment) {
			$expireDate = $comment->getExpireDate();
			if ($expireDate !== null && $expireDate < $now) {
				continue;
			}
			$text = $this->replaceUserMentions($comment);
			if (mb_strlen($text) > self::MAX_CONTEXT_MESSAGE_LENGTH) {
				$text = mb_substr($text, 0, self::MAX_CONTEXT_MESSAGE_LENGTH) . '…';
			}
			// indent continuation lines so that every message starts on a new "Name:" line
			$lines[] = $this->getActorName($comment) . ': ' . str_replace("\n", "\n  ", trim($text));
		}
		return $lines;
	}

	public static function getCustomId(string $token, int $messageId): string {
		return 'talk-bot:' . $token . ':' . $messageId;
	}

	/**
	 * Whether the user already has a request in this conversation that is not answered yet
	 *
	 * @throws \OCP\TaskProcessing\Exception\Exception
	 */
	private function hasPendingRequest(string $userId, string $token): bool {
		$prefix = 'talk-bot:' . $token . ':';
		foreach ([Task::STATUS_SCHEDULED, Task::STATUS_RUNNING] as $status) {
			foreach ($this->taskProcessingManager->getTasks($userId, null, self::TASK_APP_ID, null, $status) as $task) {
				if (str_starts_with($task->getCustomId() ?? '', $prefix)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Schedule the task as the user who asked, with the Context Agent if available so it can use their data
	 *
	 * @param list<string> $context
	 * @throws \OCP\TaskProcessing\Exception\Exception
	 */
	private function scheduleTask(IUser $user, string $customId, string $conversationName, array $context, string $request): void {
		$instructions = str_replace(['{user}', '{conversation}'], [$user->getDisplayName(), $conversationName], self::INSTRUCTIONS);
		$prompt = ($context !== [] ? "Recent messages:\n" . implode("\n", $context) . "\n\n" : '')
			. 'Request from ' . $user->getDisplayName() . ': ' . $request;

		if ($this->chatService->isContextAgentAvailable()) {
			$taskTypeId = \OCP\TaskProcessing\TaskTypes\ContextAgentInteraction::ID;
			$optionalInputShape = $this->taskProcessingManager->getAvailableTaskTypes()[$taskTypeId]['optionalInputShape'] ?? [];
			// a fresh agent conversation without the user's memories: the answer is visible to everyone in the conversation
			$input = ['input' => $prompt, 'confirmation' => 0, 'conversation_token' => ChatService::EMPTY_CONVERSATION_TOKEN];
			if (isset($optionalInputShape['user_instructions'])) {
				$input['user_instructions'] = $instructions;
			} else {
				$input['input'] = $instructions . "\n\n" . $prompt;
			}
		} else {
			$taskTypeId = TextToTextChat::ID;
			$input = ['input' => $prompt, 'system_prompt' => $instructions, 'history' => []];
		}
		$this->taskProcessingManager->scheduleTask(new Task($taskTypeId, $input, self::TASK_APP_ID, $user->getUID(), $customId));
	}

	private function getAnswer(Task $task, IL10N $l10n): string {
		$output = $task->getStatus() === Task::STATUS_SUCCESSFUL ? ($task->getOutput() ?? []) : [];
		$answer = trim((string)($output['output'] ?? ''));
		if (!empty($output['actions'])) {
			// sensitive actions of the Context Agent need a confirmation, which is not offered in Talk
			$link = $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.assistant.getAssistantStandalonePage');
			return trim($answer . "\n\n" . $l10n->t('This needs your confirmation, which is not possible in Talk. Please ask me again in the [Assistant](%s).', [$link]));
		}
		if ($answer === '') {
			return $l10n->t('Sorry, I could not answer this request. Please try again later.');
		}
		return mb_strlen($answer) > self::MAX_ANSWER_LENGTH ? mb_substr($answer, 0, self::MAX_ANSWER_LENGTH) . '…' : $answer;
	}

	private function replaceUserMentions(IComment $comment): string {
		$replacements = [];
		foreach ($comment->getMentions() as $mention) {
			$displayName = $mention['type'] === 'user' ? $this->userManager->getDisplayName($mention['id']) : null;
			if ($displayName !== null) {
				$replacements['@"' . $mention['id'] . '"'] = '@' . $displayName;
				$replacements['@' . $mention['id']] = '@' . $displayName;
			}
		}
		// strtr() replaces the longest keys first, so "@bobby" is not replaced as "@bob"
		return strtr($comment->getMessage(), $replacements);
	}

	private function getActorName(IComment $comment): string {
		return match ($comment->getActorType()) {
			'users' => $this->userManager->getDisplayName($comment->getActorId()) ?? $comment->getActorId(),
			'bots' => $comment->getActorId() === TalkBotService::getBotActorId() ? TalkBotService::BOT_NAME : 'Bot',
			'federated_users' => $comment->getActorId(),
			default => 'Guest',
		};
	}

	private function getL10n(?IUser $user): IL10N {
		return $this->l10nFactory->get(Application::APP_ID, $user !== null ? $this->l10nFactory->getUserLanguage($user) : null);
	}
}
