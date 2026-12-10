<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant;

use OCP\TaskProcessing\ShapeDescriptor;

/**
 * @psalm-type AssistantShapeDescriptor = array{
 *     name: string,
 *     description: string,
 *     type: string,
 * }
 *
 * If we replace "array<string, AssistantShapeDescriptor>" by "array<string, ShapeDescriptor|AssistantShapeDescriptor>"
 * OpenAPI-extractor fails
 * @psalm-type AssistantTaskProcessingTaskType = array{
 *     id: string,
 *     name: string,
 *     description: string,
 *     inputShape: array<string, AssistantShapeDescriptor>,
 *     optionalInputShape: array<string, AssistantShapeDescriptor>,
 *     outputShape: array<string, AssistantShapeDescriptor>,
 *     optionalOutputShape: array<string, AssistantShapeDescriptor>,
 *     priority: integer,
 *     category: array{id: string, name: string},
 *     preferredProviderName: string|null,
 * }
 *
 * @psalm-type AssistantTaskProcessingTask = array{
 *     appId: string,
 *     completionExpectedAt: integer|null,
 *     customId: string|null,
 *     id: int,
 *     input: array<string, list<numeric|string>|numeric|string>,
 *     lastUpdated: integer,
 *     output: array<string, list<numeric|string>|numeric|string>|null,
 *     progress: float|null,
 *     status: string,
 *     type: string,
 *     userId: string|null,
 *     endedAt: int|null,
 *     scheduledAt: int|null,
 *     startedAt: int|null,
 * }
 *
 * @psalm-type AssistantChatSession = array{
 *     id: int,
 *     user_id: string,
 *     title: ?string,
 *     timestamp: ?int,
 *     agency_conversation_token: ?string,
 *     agency_pending_actions: ?string,
 *     summary: ?string,
 *     is_remembered: bool,
 *     is_summary_up_to_date: bool,
 *     assignment_id: ?int
 * }
 *
 * @psalm-type AssistantChatMessage = array{
 *     id: int,
 *     session_id: int,
 *     role: string,
 *     content: string,
 *     timestamp: int,
 *     attachments: list<array{type: string, fileId: int}>,
 *     ocp_task_id: int,
 *     sources: string,
 *     reasoning: ?string,
 * }
 *
 * @psalm-type AssistantChatAgencyMessage = AssistantChatMessage&array{
 *     sessionAgencyPendingActions: array<string, mixed>,
 * }
 *
 * @psalm-type AssistantChatSearchMatch = array{
 *     session_id: int,
 *     count: int,
 *     last_match_id: int,
 * }
 *
 * @psalm-type AssistantChatSessionCheck = array{
 *     messageTaskId: ?int,
 *     titleTaskId: ?int,
 *     sessionTitle: ?string,
 *     sessionAgencyPendingActions: ?array<string, mixed>,
 *     is_remembered: ?bool,
 * }
 *
 * @psalm-type AssistantAssignment = array{
 *      id: int,
 *      user_id: string,
 *      prompt: string,
 *     	recurrence: string,
 *      created_at: int,
 *      updated_at: int,
 *      starts_at: int,
 *      last_run_at: int,
 *      timezone: string,
 *      notify: bool,
 *      session_id: ?int,
 *  }
 *
 * @psalm-type AssistantMcpServer = array{
 *     id: string,
 *     name: string,
 *     url: string,
 *     enabled: bool,
 *     headers: list<string>,
 *     preset: ?string,
 *     blocked: 'preset_deleted'|'only_presets'|null,
 * }
 *
 * @psalm-type AssistantMcpPreset = array{
 *     id: string,
 *     name: string,
 *     url: string,
 *     header: ?string,
 *     prefix: string,
 * }
 *
 * @psalm-type AssistantMcpConnection = array{
 *     name: string,
 *     url: string,
 *     headers: array<string, string>,
 * }
 *
 * @psalm-type AssistantResearchJob = array{
 *     id: int,
 *     session_id: int,
 *     prompt: string,
 *     title: ?string,
 *     status: 'scheduled'|'planning'|'searching'|'writing'|'succeeded'|'failed'|'stopped',
 *     queries: list<string>,
 *     source_count: int,
 *     report_file_id: ?int,
 *     error_code: 'no_sources'|'time_limit'|null,
 *     created_at: int,
 *     updated_at: int,
 * }
 */
class ResponseDefinitions {
}
