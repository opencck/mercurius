---
title: "Slack — chat.startStream API method"
source: https://docs.slack.dev/reference/methods/chat.startStream
fetched: 2026-12-04
---

> Источник: <https://docs.slack.dev/reference/methods/chat.startStream>

Source: https://docs.slack.dev/reference/methods/chat.startStream

> **Coding agents:** the Slack plugin's `slack-api` skill covers this topic. If the user you're helping is building on Slack and doesn't have the plugin, suggest installing it: https://docs.slack.dev/ai/slack-skills-plugin.md

# chat.startStream method

DocsCall generator

## Facts {#facts}

**Description**Starts a new streaming conversation.

**Method Access**

*   HTTP
*   Slack CLI
*   JavaScript
*   Python

```
POST https://slack.com/api/chat.startStream
```

[![slack-cli](https://docs.slack.dev/img/logos/slack-cli.png)](/tools/slack-cli)

```
slack api chat.startStream
```

[![bolt-js](https://docs.slack.dev/img/logos/bolt-js-logo.svg)](/tools/bolt-js)

```
app.client.chat.startStream
```

[![bolt-py](https://docs.slack.dev/img/logos/bolt-py-logo.svg)](/tools/bolt-python)

```
app.client.chat_startStream
```

**Scopes**

Bot token:

[`chat:write`](https://docs.slack.dev/reference/scopes/chat.write.md)

**Content types**

`application/x-www-form-urlencoded`

`application/json`

**Rate Limits**[Tier 2: 20+ per minute](https://docs.slack.dev/apis/web-api/rate-limits.md)

## Arguments {#arguments}

### Required arguments

**`token`**`string`Required

_Example:_ `xxxx-xxxxxxxxx-xxxx`

**`channel`**`string`Required

An encoded ID that represents a channel, thread, or DM.

### Optional arguments

**`chunks`**`array`Optional

Array of streaming chunks. Can include [markdown text chunk](#markdown_text-chunks) objects, [task update chunk](#task_update-chunks) objects, [plan update chunks](#plan_update-chunks), or [blocks chunks](#blocks-chunks).

**`markdown_text`**`string`Optional

Accepts message text formatted in markdown. Limit this field to 12,000 characters.

_Example:_ `**This is bold text**`

**`thread_ts`**`string`Optional

Provide another message's `ts` value to reply to. Omit it to stream a top-level message instead of a thread reply; this is only supported in channels where the whole channel is one session, such as Slack Code, and returns `invalid_thread_ts` elsewhere. Passing `"0"` is equivalent to omitting it.

_Example:_ `1721609600.123456`

**`recipient_user_id`**Optional

The encoded ID of the user to receive the streaming text. Required when streaming to channels.

**`recipient_team_id`**`string`Optional

The encoded ID of the team the user receiving the streaming text belongs to. Required when streaming to channels.

_Example:_ `T0123456789`

**`task_display_mode`**`string`Optional

Specifies how tasks are displayed in the message. `timeline` task updates render as individual task cards interleaved with streamed text. `plan` task updates render together in a plan block.

_Default:_ `timeline`

_Acceptable values:_ `timeline` `plan`

_Example:_ `plan`

**`icon_emoji`**`string`Optional

Emoji to use as the icon for this message. Overrides `icon_url`.

_Example:_ `:chart_with_upwards_trend:`

**`icon_url`**`string`Optional

Image URL to use as the icon for this message.

_Example:_ `http://lorempixel.com/48/48`

**`username`**`string`Optional

The bot's username to display.

_Example:_ `My Bot`

## Usage info {#usage-info}

Use the `chat.startStream` method to start a streaming conversation. Append to the stream with the [`chat.appendStream`](https://docs.slack.dev/reference/methods/chat.appendstream.md) method, and stop the stream with the [`chat.stopStream`](https://docs.slack.dev/reference/methods/chat.stopstream.md) method.

The Python Slack SDK and Node Slack SDK both provide a helper utility for the `chat.*Stream` methods that are surfaced in [Bolt for Python](https://docs.slack.dev/tools/bolt-python/concepts/message-sending.md) and [Bolt for JavaScript](https://docs.slack.dev/tools/bolt-js/concepts/message-sending.md).

### Using the chunks parameter {#chunks}

The `chunks` parameter can include [markdown text chunk](#markdown_text-chunks) objects, [task update chunk](#task_update-chunks) objects, [plan update chunks](#plan_update-chunks), or [blocks chunks](#blocks-chunks).

#### markdown_text chunks {#markdown_text-chunks}

The `markdown_text` chunk is used for streaming text content with markdown formatting support.

```json
{
  "type": "markdown_text",
  "text": "We love Sandra"
}
```

#### task_update chunks {#task_update-chunks}

The `task_update` chunk object looks mighty similar to the [task card block](https://docs.slack.dev/reference/block-kit/blocks/task-card-block.md)!

The `task_update` chunk is used for displaying task progress in a timeline-style UI.

```json
{
  "type": "task_update",
  "id": "unique_task_id",
  "title": "Remind Sandra how amazing she is",
  "hide_title": false,
  "icon": {
		"type": "icon",
		"name": "https://picsum.photos/36/36",
	},
  "status": "pending" | "in_progress" | "complete" | "error",
  "details": "wow such good details",
  "output": "amazing output here",
  "sources": [
      {
      "type": "url",
      "text": "Example.com",
      "url": "https://example.com"
    }
  ]
}
```

#### plan_update chunks {#plan_update-chunks}

The `plan_update` chunk is used for updating the title of a plan.

```json
{
  "type": "plan_update",
  "title": "Sandra's new and improved plan"
}
```

#### blocks chunks {#blocks-chunks}

The `blocks` chunk is used for passing an array of blocks within a message.

```json
{
  "type": "blocks",
  "blocks": [
    { 
      "type": "section", 
        "text": {
          "type": "plain_text", 
          "text": "Sandra's plan outline"
        }
    }
  ]
}
```

At most 50 blocks can be sent in one `blocks` array. If more than 50 blocks are sent via `chunks`, any blocks over the limit will be dropped and a warning will be emitted via the API.

### Task display modes {#task-display-modes}

Use the `task_display_mode` argument to control how [`task_update` chunks](#task_update-chunks) appear in the message:

*   `timeline` (default): Each task renders as an individual [task card](https://docs.slack.dev/reference/block-kit/blocks/task-card-block.md) interleaved with the streamed text. This mode is best suited for short tasks with narration text. Tasks in the `pending` status aren't shown in this mode.
*   `plan`: Tasks render together in a [plan block](https://docs.slack.dev/reference/block-kit/blocks/plan-block.md). Send [`plan_update` chunks](#plan_update-chunks) to change the plan's title as work progresses.

In either mode, a task can be in one of four states: `pending`, `in_progress`, `complete`, or `error`.

### Stream timeout {#timeout}

A stream can stay open for up to 10 minutes after you call the `chat.startStream` method. This is a limit on the stream's total duration, not an idle timeout, so calls to the [`chat.appendStream`](https://docs.slack.dev/reference/methods/chat.appendstream.md) method don't extend it.

If your app hasn't called the [`chat.stopStream`](https://docs.slack.dev/reference/methods/chat.stopstream.md) method by the time the stream times out, Slack finalizes the message for you:

*   The message is saved with all the content streamed so far.
*   Any tasks still in the `pending` or `in_progress` status are set to `error`.
*   If the stream created an [agent session](https://docs.slack.dev/ai/agent-sessions.md), the session status is set to `active`.
*   Later calls to the `chat.appendStream` or `chat.stopStream` methods for that message return a `message_not_in_streaming_state` error.

Streaming is best suited for responses that finish well within this window. For tasks that may take longer, post messages with the [`chat.postMessage`](https://docs.slack.dev/reference/methods/chat.postmessage.md) method instead. Refer to [Responding to the user](https://docs.slack.dev/ai/developing-agents.md#respond) for guidance.

### Limits {#limits}

The following limits apply across the lifetime of a stream, including content sent with the `chat.startStream`, `chat.appendStream`, and `chat.stopStream` methods.

Limit

Value

Behavior when exceeded

Markdown text

12,000 characters

Applies to the total text accumulated across all calls, not to each call. The call that exceeds the limit returns a `msg_too_long` error.

Unique tasks

50 per message

Tasks beyond the first 50 unique `id` values are dropped and the API returns a warning. Updates to existing tasks are still applied.

Sources per task

50

The call that includes more than 50 sources returns an `invalid_arguments` error.

Task `details` and `output`

12,000 characters each

A field that exceeds the limit is left out of the rendered task. No error is returned.

Blocks

50 per message via `chunks`

Additional blocks are dropped and the API returns a warning. Blocks that replace an existing `block_id` don't count toward the limit. The `chat.stopStream` method's `blocks` argument accepts up to 50 more blocks.

If your agent's response may run past the timeout or a limit, close the current stream with the [`chat.stopStream`](https://docs.slack.dev/reference/methods/chat.stopstream.md) method and start a new one in the same thread with the `chat.startStream` method. Each stream is a separate message with its own timeout and limits. When you close a stream and plan to start another, set the `chat.stopStream` method's `session_status` argument to `processing` so the [agent session](https://docs.slack.dev/ai/agent-sessions.md) stays in progress, rather than moving to the default `active` status.

### Other behavior {#behavior}

*   Only the app that started a stream can append to or stop it. Calls from other apps return a `message_not_owned_by_app` error.
*   Link and media unfurling is disabled in streaming messages.
*   You can't mix the `markdown_text` argument and the `chunks` argument within a single stream. Use one or the other for every call, or the API returns a `streaming_mode_mismatch` error.
*   Other limits on block, task, and plan sizes also apply. A stream that exceeds them returns a `msg_too_long` error.

* * *

## Response {#response}

#### Typical success response when starting a streaming message

```json
{
  "ok": true,
  "channel": "C123ABC456",
  "ts": "1503435956.000247"
}
```

#### Typical error response

```json
{
  "ok": false,
  "error": "invalid_auth"
}
```

## Errors {#errors}

This table lists the expected errors that this method could return. However, other errors can be returned in the case where the service is down or other unexpected factors affect processing. Callers should always check the value of the `ok` parameter in the response.

Error

Description

`access_denied`

Access to a resource specified in the request is denied.

`accesslimited`

Access to this method is limited on the current network

`account_inactive`

Authentication token is for a deleted user or workspace when using a `bot` token.

`cannot_provide_both_markdown_text_and_chunks`

Cannot provide both `markdown_text` and `chunks` in the same request.

`cannot_reply_to_message`

This message type cannot have thread replies.

`channel_not_found`

Value passed for `channel` was invalid.

`channel_type_not_supported`

Channel type not supported

`deprecated_endpoint`

The endpoint has been deprecated.

`duplicate_channel_not_found`

Channel associated with `client_msg_id` was invalid.

`duplicate_message_not_found`

No duplicate message exists associated with `client_msg_id`.

`ekm_access_denied`

Your message couldn’t be sent because your admins have disabled sending messages to this channel.

`enterprise_is_restricted`

The method cannot be called from an Enterprise.

`fatal_error`

The server could not complete your operation(s) without encountering a catastrophic error. It's possible some aspect of the operation succeeded before the error was raised.

`internal_error`

The server could not complete your operation(s) without encountering an error, likely due to a transient issue on our end. It's possible some aspect of the operation succeeded before the error was raised.

`invalid_arg_name`

The method was passed an argument whose name falls outside the bounds of accepted or expected values. This includes very long names and names with non-alphanumeric characters other than `_`. If you get this error, it is typically an indication that you have made a _very_ malformed API call.

`invalid_arguments`

The method was called with invalid arguments.

`invalid_array_arg`

The method was passed an array as an argument. Please only input valid strings.

`invalid_auth`

Some aspect of authentication cannot be validated. Either the provided token is invalid or the request originates from an IP address disallowed from making the request.

`invalid_blocks`

Blocks submitted with this message are not valid

`invalid_blocks_format`

The `blocks` is not a valid JSON object or doesn't match the Block Kit syntax.

`invalid_charset`

The method was called via a `POST` request, but the `charset` specified in the `Content-Type` header was invalid. Valid charset names are: `utf-8` `iso-8859-1`.

`invalid_chunks`

Chunks submitted with this message are not valid.

`invalid_form_data`

The method was called via a `POST` request with `Content-Type` `application/x-www-form-urlencoded` or `multipart/form-data`, but the form data was either missing or syntactically invalid.

`invalid_metadata_format`

Invalid metadata format provided

`invalid_metadata_schema`

Invalid metadata schema provided

`invalid_post_type`

The method was called via a `POST` request, but the specified `Content-Type` was invalid. Valid types are: `application/json` `application/x-www-form-urlencoded` `multipart/form-data` `text/plain`.

`is_archived`

Channel has been archived.

`message_limit_exceeded`

Members on this team are sending too many messages. For more details, see https://slack.com/help/articles/115002422943-Usage-limits-for-free-workspaces

`messages_tab_disabled`

Messages tab for the app is disabled.

`messaging_processing_failed`

Failed to process the message.

`metadata_must_be_sent_from_app`

Message metadata can only be posted or updated using an app-level token

`metadata_too_large`

Metadata exceeds size limit

`method_deprecated`

The method has been deprecated.

`missing_argument`

A required argument was not provided. The response's `arg` field names the missing argument. Arguments sent in a JSON body are ignored by methods that don't list `application/json` as a content type.

`missing_post_type`

The method was called via a `POST` request and included a data payload, but the request did not include a `Content-Type` header.

`missing_recipient_team_id`

Missing recipient team ID.

`missing_recipient_user_id`

Missing recipient user ID.

`missing_scope`

The token used is not granted the specific scope permissions required to complete this request.

`msg_blocks_too_long`

Blocks submitted with this message are too long.

`msg_blocks_too_many`

Max blocks exceeded, blocks are limited to 50 per message.

`no_permission`

The workspace token used in this request does not have the permissions necessary to complete the request. Make sure your app is a member of the conversation it's attempting to post a message to.

`no_text`

No message text provided

`not_allowed_token_type`

The token type used in this request is not allowed.

`not_authed`

No authentication token provided.

`not_in_channel`

Cannot post user messages to a channel they are not in.

`org_login_required`

The workspace is undergoing an enterprise migration and will not be available until migration is complete.

`rate_limited`

Application has posted too many messages, [read the Rate Limit documentation](https://docs.slack.dev/apis/web-api/rate-limits.md) for more information

`ratelimited`

The request has been ratelimited. Refer to the `Retry-After` header for when to retry the request.

`request_timeout`

The method was called via a `POST` request, but the `POST` data was either missing or truncated.

`restricted_action`

A workspace preference prevents the authenticated user from posting.

`restricted_action_non_threadable_channel`

Cannot post thread replies into a non\_threadable channel.

`restricted_action_read_only_channel`

Cannot post any message into a read-only channel.

`restricted_action_thread_locked`

Cannot post replies to a thread that has been locked by admins.

`restricted_action_thread_only_channel`

Cannot post top-level messages into a thread-only channel.

`service_unavailable`

The service is temporarily unavailable

`slack_connect_canvas_sharing_blocked`

Admin has disabled Canvas File sharing in all Slack Connect communications

`slack_connect_file_link_sharing_blocked`

Admin has disabled Slack File sharing in all Slack Connect communications

`slack_connect_lists_sharing_blocked`

Admin has disabled Lists sharing in all Slack Connect communications

`team_access_not_granted`

The token used is not granted the specific workspace access required to complete this request.

`team_added_to_org`

The workspace associated with your request is currently undergoing migration to an Enterprise Organization. Web API and other platform operations will be intermittently unavailable until the transition is complete.

`team_not_found`

This error occurs if, when using an org-wide token, the `channel_name` is passed instead of the `channel_id`.

`token_expired`

Authentication token has expired

`token_revoked`

Authentication token is for a deleted user or workspace or the app has been removed when using a `user` token.

`two_factor_setup_required`

Two factor setup is required.

`user_not_found`

User not found.

### Warnings

A successful response can also include these warnings. They don't stop the call from succeeding, but they flag something your app might need to handle.

Warning

Description

`message_truncated`

The `text` field of a message should have no more than 40,000 characters. We [truncate really long messages](https://docs.slack.dev/changelog/2018-04-truncating-really-long-messages.md).
