<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Agent2Agent protocol

The assistant can be exposed to other AI agents through the [Agent2Agent (A2A) protocol](https://a2a-protocol.org/latest/specification/),
version 1.0, JSON-RPC binding. A remote agent then chats with the assistant on behalf of a Nextcloud user,
the same way the user does in the "Chat with AI" UI. With the Context Agent installed, that includes
looking things up in and acting on the user's Nextcloud data.

An administrator enables it in the admin settings of the assistant, section "Agent2Agent protocol".
It is off by default.

## Discovery

The public agent card is served at `https://<instance>/.well-known/agent-card.json`
(and at `https://<instance>/apps/assistant/a2a/agent-card.json`). It lists one interface:

```json
"supportedInterfaces": [
	{ "url": "https://<instance>/apps/assistant/a2a", "protocolBinding": "JSONRPC", "protocolVersion": "1.0" }
]
```

`GetExtendedAgentCard` additionally returns the [agent skills](https://github.com/nextcloud/context_agent) of the user
the remote agent acts for, as skills with the `skill:` prefix.

## Authentication

A remote agent acts as one Nextcloud user and authenticates like any API client: with an app password of that
user, either as `Authorization: Bearer <app password>` or with HTTP Basic authentication. Generate a separate app
password for each agent in the security settings of the user, so that it can be revoked on its own.

The agent then has the user's access to Nextcloud, including confirming actions of the Context Agent.

Every request must carry the protocol version, `A2A-Version: 1.0`, as the specification requires.

## Tasks and contexts

* A **context** (`contextId`) is a chat session. The sessions started by remote agents show up in the user's chat
  history like any other session.
* A **task** is one turn of the conversation: the message of the remote agent and the reply of the assistant.
  The reply is the task's artifact. A task is created by `SendMessage` without a `taskId`; passing the `contextId`
  of an earlier task continues the conversation in a new task, leaving it out starts a new conversation.
* `SendMessage` blocks for up to 25 seconds. If the reply takes longer, the task is returned in
  `TASK_STATE_WORKING` and the agent polls it with `GetTask`. `configuration.returnImmediately` skips the wait.
* A user can send 20 messages per minute and make 120 requests per minute in total. Requests beyond that are
  answered with the HTTP status 429.
* `ListTasks` lists the user's tasks with the filters and the pagination of the specification. `CancelTask`
  cancels a running task.
* Streaming (`SendStreamingMessage`, `SubscribeToTask`) and push notifications are not supported, the agent card
  says so, and the corresponding methods return the errors the specification defines for that.

## Confirming actions

When the Context Agent wants to run actions with side effects, like sending an email, the task is interrupted with
`TASK_STATE_INPUT_REQUIRED`. The status message holds the assistant's question and a data part with the pending
`actions`. The remote agent resumes the task by sending a message with the task's `taskId` and a data part:

```json
{
	"jsonrpc": "2.0",
	"id": 2,
	"method": "SendMessage",
	"params": {
		"message": {
			"messageId": "b1d0...",
			"role": "ROLE_USER",
			"taskId": "<task id>",
			"parts": [ { "data": { "confirmation": true } } ]
		}
	}
}
```

`{"confirmation": false}` rejects the actions. A message with a `taskId` but without a confirmation, for example a
new instruction, also rejects them. Starting a new task in the same context while a task waits for a confirmation
rejects the pending actions and cancels the waiting task. A confirmation without a `taskId` is refused with an
invalid parameters error, so that it cannot be mistaken for such a new task.

## Message parts

* `text` parts are the message. Several text parts are joined with blank lines.
* `raw` parts (base64 bytes, up to 50 MB) are stored in the user's assistant folder and attached to the message,
  like an upload in the chat UI. Audio parts (`mediaType` `audio/*`) are treated as voice messages. Whether the
  assistant makes use of attachments depends on the installed providers, the agent card lists the accepted types.
* `url` parts are rejected with `ContentTypeNotSupportedError`: the server does not fetch remote files.
* `data` parts other than a confirmation are passed to the assistant as a JSON code block.

Replies are markdown text parts. Sources the assistant cites come as a data part, generated files as file parts
whose `url` points to `https://<instance>/apps/assistant/a2a/files/<fileId>`, which needs the same authentication.

## Example

```sh
curl -u alice:<app password> \
	-H 'Content-Type: application/json' -H 'A2A-Version: 1.0' \
	https://<instance>/apps/assistant/a2a \
	-d '{"jsonrpc": "2.0", "id": 1, "method": "SendMessage", "params": {"message": {"messageId": "1", "role": "ROLE_USER", "parts": [{"text": "What is on my calendar tomorrow?"}]}}}'
```
