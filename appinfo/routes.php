<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

$requirements = [
	'apiVersion' => '(v1)',
];

$itemRequirements = [
	'apiVersion' => '(v1)',
	'itemId' => '.+',
];

return [
	'routes' => [
		['name' => 'config#getConfigValue', 'url' => '/config', 'verb' => 'GET'],
		['name' => 'config#setConfig', 'url' => '/config', 'verb' => 'PUT'],
		['name' => 'config#setAdminConfig', 'url' => '/admin-config', 'verb' => 'PUT'],
		['name' => 'config#setGlobalSkillsFolder', 'url' => '/admin-config/global-skills', 'verb' => 'PUT'],

		['name' => 'assistant#getAssistantTaskResultPage', 'url' => '/task/view/{taskId}', 'verb' => 'GET'],
		['name' => 'assistant#getAssistantStandalonePage', 'url' => '/', 'verb' => 'GET'],

		['name' => 'preview#getFileImage', 'url' => '/preview', 'verb' => 'GET'],
	],
	'ocs' => [
		['name' => 'assistantApi#getAvailableTaskTypes', 'url' => '/api/{apiVersion}/task-types', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#getUserTasks', 'url' => '/api/{apiVersion}/tasks', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#parseTextFromFile', 'url' => '/api/{apiVersion}/parse-file', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'assistantApi#getNotifyWhenReady', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/notify', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#notifyWhenReady', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/notify', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'assistantApi#cancelNotifyWhenReady', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/notify', 'verb' => 'DELETE', 'requirements' => $requirements],
		['name' => 'assistantApi#uploadInputFile', 'url' => '/api/{apiVersion}/input-file', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'assistantApi#displayUserFile', 'url' => '/api/{apiVersion}/file/{fileId}/display', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#getUserFileInfo', 'url' => '/api/{apiVersion}/file/{fileId}/info', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#shareOutputFile', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/file/{fileId}/share', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'assistantApi#saveOutputFile', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/file/{fileId}/save', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'assistantApi#getOutputFilePreview', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/output-file/{fileId}/preview', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#getOutputFileInfo', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/output-file/{fileId}/info', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#getOutputFile', 'url' => '/api/{apiVersion}/task/{ocpTaskId}/output-file/{fileId}/download', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'assistantApi#runFileAction', 'url' => '/api/{apiVersion}/file-action/{fileId}/{taskTypeId}', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'assistantApi#getAssistantFolderPath', 'url' => '/api/{apiVersion}/assistant-folder-path', 'verb' => 'GET', 'requirements' => $requirements],

		['name' => 'agentSkillsApi#listSkills', 'url' => '/api/{apiVersion}/skills', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'agentSkillsApi#storeSkill', 'url' => '/api/{apiVersion}/skills', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'agentSkillsApi#loadSkill', 'url' => '/api/{apiVersion}/skills/{skillName}', 'verb' => 'GET', 'requirements' => $requirements],

		['name' => 'teamAgentsApi#listTeamAgents', 'url' => '/api/{apiVersion}/team-agents', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'teamAgentsApi#createTeamAgent', 'url' => '/api/{apiVersion}/team-agents', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'teamAgentsApi#updateTeamAgent', 'url' => '/api/{apiVersion}/team-agents/{id}', 'verb' => 'PUT', 'requirements' => $requirements],
		['name' => 'teamAgentsApi#deleteTeamAgent', 'url' => '/api/{apiVersion}/team-agents/{id}', 'verb' => 'DELETE', 'requirements' => $requirements],

		['name' => 'mcpServersApi#listServers', 'url' => '/api/{apiVersion}/mcp-servers', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'mcpServersApi#createServer', 'url' => '/api/{apiVersion}/mcp-servers', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'mcpServersApi#createServerFromPreset', 'url' => '/api/{apiVersion}/mcp-servers/from-preset', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'mcpServersApi#createPreset', 'url' => '/api/{apiVersion}/mcp-presets', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'mcpServersApi#deletePreset', 'url' => '/api/{apiVersion}/mcp-presets/{presetId}', 'verb' => 'DELETE', 'requirements' => $requirements],
		['name' => 'mcpServersApi#getConnections', 'url' => '/api/{apiVersion}/mcp-servers/connections', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'mcpServersApi#updateServer', 'url' => '/api/{apiVersion}/mcp-servers/{serverId}', 'verb' => 'PUT', 'requirements' => $requirements],
		['name' => 'mcpServersApi#deleteServer', 'url' => '/api/{apiVersion}/mcp-servers/{serverId}', 'verb' => 'DELETE', 'requirements' => $requirements],

		['name' => 'agentScopeApi#getAgent', 'url' => '/api/{apiVersion}/agent', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'agentScopeApi#addCreatedItem', 'url' => '/api/{apiVersion}/agent/created-items', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'agentScopeApi#areInScope', 'url' => '/api/{apiVersion}/agent/{agentId}/scope-checks', 'verb' => 'POST', 'requirements' => $requirements],
		['name' => 'agentScopeApi#getScope', 'url' => '/api/{apiVersion}/scope/{agentId}', 'verb' => 'GET', 'requirements' => $requirements],
		['name' => 'agentScopeApi#setScope', 'url' => '/api/{apiVersion}/scope/{agentId}', 'verb' => 'PUT', 'requirements' => $requirements],
		// app-level entries have no item id; item ids may contain slashes ("path:/a/b")
		['name' => 'agentScopeApi#isInScope', 'url' => '/api/{apiVersion}/scope/{agentId}/{app}', 'verb' => 'GET', 'requirements' => $requirements, 'postfix' => 'app'],
		['name' => 'agentScopeApi#isInScope', 'url' => '/api/{apiVersion}/scope/{agentId}/{app}/{itemId}', 'verb' => 'GET', 'requirements' => $itemRequirements],
		['name' => 'agentScopeApi#addToScope', 'url' => '/api/{apiVersion}/scope/{agentId}/{app}', 'verb' => 'POST', 'requirements' => $requirements, 'postfix' => 'app'],
		['name' => 'agentScopeApi#addToScope', 'url' => '/api/{apiVersion}/scope/{agentId}/{app}/{itemId}', 'verb' => 'POST', 'requirements' => $itemRequirements],
		['name' => 'agentScopeApi#removeFromScope', 'url' => '/api/{apiVersion}/scope/{agentId}/{app}', 'verb' => 'DELETE', 'requirements' => $requirements, 'postfix' => 'app'],
		['name' => 'agentScopeApi#removeFromScope', 'url' => '/api/{apiVersion}/scope/{agentId}/{app}/{itemId}', 'verb' => 'DELETE', 'requirements' => $itemRequirements],

		['name' => 'chattyLLM#newSession', 'url' => '/chat/sessions', 'verb' => 'POST', 'postfix' => 'restful'],
		['name' => 'chattyLLM#updateChatSession', 'url' => '/chat/sessions/{sessionId}', 'verb' => 'PUT', 'postfix' => 'restful'],
		['name' => 'chattyLLM#deleteSession', 'url' => '/chat/sessions/{sessionId}', 'verb' => 'DELETE', 'postfix' => 'restful'],
		['name' => 'chattyLLM#deleteSessions', 'url' => '/chat/sessions', 'verb' => 'DELETE', 'postfix' => 'restful'],

		['name' => 'chattyLLM#newSession', 'url' => '/chat/new_session', 'verb' => 'PUT'],
		['name' => 'chattyLLM#updateSessionTitle', 'url' => '/chat/update_session', 'verb' => 'PATCH'],
		['name' => 'chattyLLM#deleteSession', 'url' => '/chat/delete_session', 'verb' => 'DELETE'],
		['name' => 'chattyLLM#deleteSessions', 'url' => '/chat/delete_sessions', 'verb' => 'DELETE'],
		['name' => 'chattyLLM#getSessions', 'url' => '/chat/sessions', 'verb' => 'GET'],
		['name' => 'chattyLLM#searchMessages', 'url' => '/chat/search', 'verb' => 'GET'],
		['name' => 'chattyLLM#newMessage', 'url' => '/chat/new_message', 'verb' => 'PUT'],
		['name' => 'chattyLLM#deleteMessage', 'url' => '/chat/delete_message', 'verb' => 'DELETE'],
		['name' => 'chattyLLM#getMessages', 'url' => '/chat/messages', 'verb' => 'GET'],
		['name' => 'chattyLLM#getSessionExport', 'url' => '/chat/sessions/{sessionId}/export', 'verb' => 'GET'],
		['name' => 'chattyLLM#exportSession', 'url' => '/chat/sessions/{sessionId}/export', 'verb' => 'POST'],
		['name' => 'chattyLLM#getMessage', 'url' => '/chat/sessions/{sessionId}/messages/{messageId}', 'verb' => 'GET'],
		['name' => 'chattyLLM#newSessionFromMessage', 'url' => '/chat/sessions/{sessionId}/messages/{messageId}/new_session', 'verb' => 'POST'],
		['name' => 'chattyLLM#generateForSession', 'url' => '/chat/generate', 'verb' => 'GET'],
		['name' => 'chattyLLM#cancelAssignmentRun', 'url' => '/chat/sessions/{sessionId}/cancel_run', 'verb' => 'POST'],
		['name' => 'chattyLLM#regenerateForSession', 'url' => '/chat/regenerate', 'verb' => 'GET'],
		['name' => 'chattyLLM#checkSession', 'url' => '/chat/check_session', 'verb' => 'GET'],
		['name' => 'chattyLLM#checkMessageGenerationTask', 'url' => '/chat/check_generation', 'verb' => 'GET'],
		['name' => 'chattyLLM#generateTitle', 'url' => '/chat/generate_title', 'verb' => 'GET'],
		['name' => 'chattyLLM#checkTitleGenerationTask', 'url' => '/chat/check_title_generation', 'verb' => 'GET'],
		['name' => 'chattyLLM#getAgentFolders', 'url' => '/chat/agent_folders', 'verb' => 'GET'],
	],
];
