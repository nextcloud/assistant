<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Service;

use OCA\Assistant\AppInfo\Application;
use OCA\Talk\Events\BotInstallEvent;
use OCA\Talk\Events\BotUninstallEvent;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Registers the Assistant as a Talk bot and posts messages as that bot
 *
 * Talk invokes the bot in-process with a BotInvokeEvent (feature "event"), which can only answer synchronously.
 * Answers that are ready later are posted through Talk's bot OCS API, signed with the bot secret (feature "response"):
 * it is the only supported way for an app to post into a conversation asynchronously.
 */
class TalkBotService {
	public const BOT_URL = 'nextcloudapp://' . Application::APP_ID;
	public const BOT_NAME = 'Nextcloud Assistant';
	public const CONFIG_ENABLED = 'talk_bot_enabled';
	private const CONFIG_SECRET = 'talk_bot_secret';
	// Talk's Bot::FEATURE_RESPONSE | Bot::FEATURE_EVENT
	private const BOT_FEATURES = 2 | 4;

	public function __construct(
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private IEventDispatcher $eventDispatcher,
		private IClientService $clientService,
		private IURLGenerator $urlGenerator,
		private ISecureRandom $secureRandom,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	public function isTalkAvailable(): bool {
		return $this->appManager->isEnabledForAnyone('spreed') && class_exists(BotInstallEvent::class);
	}

	/**
	 * Whether the admin allows the Assistant in Talk conversations
	 */
	public function isEnabled(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::CONFIG_ENABLED, '1', lazy: true) === '1';
	}

	/**
	 * The actor ID of the bot's messages in Talk
	 */
	public static function getBotActorId(): string {
		return 'bot-' . sha1(self::BOT_URL);
	}

	/**
	 * Register the bot in Talk, or update its description if it is registered already.
	 * Moderators can then add it to their conversations.
	 */
	public function install(): void {
		if (!$this->isTalkAvailable() || !$this->isEnabled()) {
			return;
		}
		$description = $this->l10n->t('Mention @assistant to ask the Assistant. It answers in the conversation with the permissions of the person who asked. The recent messages of the conversation are sent to the AI provider as context.');
		try {
			$this->eventDispatcher->dispatchTyped(new BotInstallEvent(self::BOT_NAME, $this->getSecret(), self::BOT_URL, $description, self::BOT_FEATURES));
		} catch (\InvalidArgumentException $e) {
			$this->logger->error('Could not register the Assistant as a Talk bot', ['exception' => $e]);
		}
	}

	/**
	 * Remove the bot from Talk and from all conversations
	 */
	public function uninstall(): void {
		if (!class_exists(BotUninstallEvent::class)) {
			return;
		}
		$this->eventDispatcher->dispatchTyped(new BotUninstallEvent($this->getSecret(), self::BOT_URL));
	}

	/**
	 * Post a Markdown message as the bot
	 *
	 * @param string $token Conversation token
	 * @param int $replyTo ID of the message to reply to, 0 for none
	 * @return bool Whether the message was posted
	 */
	public function sendMessage(string $token, string $message, int $replyTo = 0): bool {
		$url = $this->urlGenerator->linkToOCSRouteAbsolute('spreed.Bot.sendMessage', ['apiVersion' => 'v1', 'token' => $token]);
		$body = ['message' => $message];
		if ($replyTo !== 0) {
			$body['replyTo'] = $replyTo;
		}
		return $this->sendSignedRequest('POST', $url, $message, $body);
	}

	/**
	 * Remove a reaction of the bot from a message
	 *
	 * @return bool Whether the reaction was removed
	 */
	public function removeReaction(string $token, int $messageId, string $reaction): bool {
		$url = $this->urlGenerator->linkToOCSRouteAbsolute('spreed.Bot.deleteReaction', ['apiVersion' => 'v1', 'token' => $token, 'messageId' => $messageId]);
		return $this->sendSignedRequest('DELETE', $url, $reaction, ['reaction' => $reaction]);
	}

	/**
	 * @param string $signedValue The value Talk verifies the signature against (the message or the reaction)
	 */
	private function sendSignedRequest(string $method, string $url, string $signedValue, array $body): bool {
		$random = $this->secureRandom->generate(64, ISecureRandom::CHAR_ALPHANUMERIC);
		try {
			$response = $this->clientService->newClient()->request($method, $url, [
				'headers' => [
					'OCS-APIRequest' => 'true',
					'Accept' => 'application/json',
					'Content-Type' => 'application/json',
					'X-Nextcloud-Talk-Bot-Random' => $random,
					'X-Nextcloud-Talk-Bot-Signature' => hash_hmac('sha256', $random . $signedValue, $this->getSecret()),
				],
				'body' => json_encode($body, JSON_THROW_ON_ERROR),
				'timeout' => 30,
				'nextcloud' => ['allow_local_address' => true],
			]);
			return $response->getStatusCode() < 300;
		} catch (\Exception $e) {
			$this->logger->error('Could not post to Talk as the Assistant bot', ['exception' => $e, 'method' => $method]);
			return false;
		}
	}

	private function getSecret(): string {
		$secret = $this->appConfig->getValueString(Application::APP_ID, self::CONFIG_SECRET, lazy: true);
		if ($secret === '') {
			$secret = $this->secureRandom->generate(64, ISecureRandom::CHAR_ALPHANUMERIC);
			$this->appConfig->setValueString(Application::APP_ID, self::CONFIG_SECRET, $secret, lazy: true, sensitive: true);
		}
		return $secret;
	}
}
