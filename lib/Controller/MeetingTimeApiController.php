<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Controller;

use OCA\Assistant\ResponseDefinitions;
use OCA\Assistant\Service\BadRequestException;
use OCA\Assistant\Service\MeetingTimeService;
use OCA\Assistant\Service\NotFoundException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @psalm-import-type AssistantMeetingTimeSlots from ResponseDefinitions
 */
class MeetingTimeApiController extends OCSController {

	public function __construct(
		string $appName,
		IRequest $request,
		private ?string $userId,
		private IL10N $l10n,
		private MeetingTimeService $meetingTimeService,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Find meeting times
	 *
	 * Find up to three times in the given range when the current user and the given users of this instance are all free.
	 * Times inside everyone's working hours come first, then the earliest ones. Busy times come from free/busy information only.
	 *
	 * @param list<string> $userIds Ids of the users to meet
	 * @param int $duration Length of the meeting in minutes, between 15 and 480
	 * @param int $start Start of the time range as a Unix timestamp
	 * @param int $end End of the time range as a Unix timestamp, at most 31 days after the start
	 * @return DataResponse<Http::STATUS_OK, AssistantMeetingTimeSlots, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 200: Participants and up to three free times, an empty list if there is no time when everyone is free
	 * 400: Invalid users, duration or time range
	 * 401: User is not authenticated
	 * 500: Availability could not be checked
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['meeting_time'])]
	#[ApiRoute(verb: 'GET', url: '/api/{apiVersion}/meeting-time/slots', requirements: ['apiVersion' => '(v1)'])]
	public function findSlots(array $userIds, int $duration, int $start, int $end): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new DataResponse($this->meetingTimeService->findSlots($this->userId, $userIds, $duration, $start, $end));
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (Throwable $e) {
			$this->logger->error('Failed to find meeting times', ['exception' => $e]);
			return new DataResponse(['error' => $this->l10n->t('Could not check the availability')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Invite to a meeting
	 *
	 * Create an event with the given users as attendees in the current user's default calendar, which sends the invitations.
	 *
	 * @param list<string> $userIds Ids of the users to invite
	 * @param int $start Start of the meeting as a Unix timestamp
	 * @param int $end End of the meeting as a Unix timestamp
	 * @param string $title Title of the event, "Meeting" if empty
	 * @return DataResponse<Http::STATUS_CREATED, array{}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
	 *
	 * 201: Event created and invitations sent
	 * 400: Invalid users or time
	 * 401: User is not authenticated
	 * 404: The user has no calendar to add the event to
	 * 500: The event could not be created
	 */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT, tags: ['meeting_time'])]
	#[ApiRoute(verb: 'POST', url: '/api/{apiVersion}/meeting-time/event', requirements: ['apiVersion' => '(v1)'])]
	public function createEvent(array $userIds, int $start, int $end, string $title = ''): DataResponse {
		if ($this->userId === null) {
			return new DataResponse(['error' => $this->l10n->t('Unknown user')], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->meetingTimeService->createEvent($this->userId, $userIds, $start, $end, $title);
			return new DataResponse([], Http::STATUS_CREATED);
		} catch (BadRequestException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NotFoundException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		} catch (Throwable $e) {
			$this->logger->error('Failed to create the meeting', ['exception' => $e]);
			return new DataResponse(['error' => $this->l10n->t('Could not create the event')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
