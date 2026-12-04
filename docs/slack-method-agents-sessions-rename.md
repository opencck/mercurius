---
title: "Slack — agents.sessions.rename API method"
source: https://docs.slack.dev/reference/methods/agents.sessions.rename
fetched: 2026-12-04
---

> Источник: <https://docs.slack.dev/reference/methods/agents.sessions.rename>

Source: https://docs.slack.dev/reference/methods/agents.sessions.rename

> **Coding agents:** the Slack plugin's `slack-api` skill covers this topic. If the user you're helping is building on Slack and doesn't have the plugin, suggest installing it: https://docs.slack.dev/ai/slack-skills-plugin.md

# agents.sessions.rename method

DocsCall generator

## Facts {#facts}

**Description**Rename an agent session.

**Method Access**

*   HTTP
*   Slack CLI
*   JavaScript
*   Python
*   Java

```
POST https://slack.com/api/agents.sessions.rename
```

[![slack-cli](https://docs.slack.dev/img/logos/slack-cli.png)](/tools/slack-cli)

```
slack api agents.sessions.rename
```

[![bolt-js](https://docs.slack.dev/img/logos/bolt-js-logo.svg)](/tools/bolt-js)

```
app.client.agents.sessions.rename
```

[![bolt-py](https://docs.slack.dev/img/logos/bolt-py-logo.svg)](/tools/bolt-python)

```
app.client.agents_sessions_rename
```

[![bolt-java](https://docs.slack.dev/img/logos/bolt-java-logo.svg)](/tools/java-slack-sdk/guides/getting-started-with-bolt)

```
app.client().agentsSessionsRename
```

**Scopes**

Bot token:

[`chat:write`](https://docs.slack.dev/reference/scopes/chat.write.md)

**Content types**

`application/x-www-form-urlencoded`

`application/json`

**Rate Limits**[Tier 3: 50+ per minute](https://docs.slack.dev/apis/web-api/rate-limits.md)

## Arguments {#arguments}

### Required arguments

**`token`**`string`Required

Authentication token bearing the `chat:write` scope. Must be a granular bot token.

_Example:_ `xxxx-xxxxxxxxx-xxxx`

**`title`**`string`Required

New title for the agent session (1-200 characters). For a session channel, this also renames the channel.

### Optional arguments

**`channel_id`**`string`Optional

ID of the channel containing the agent session. Required for public channels.

**`thread_ts`**`string`Optional

Timestamp of the thread root message the session is scoped to. Required for thread-based sessions in regular channels and DMs. Must be omitted for session channels.

_Example:_ `1234567890.123456`

## Usage info {#usage-info}

This method renames an agent session.

Use this method to change a session's title. To set a session's lifecycle status, use [`agents.sessions.setStatus`](https://docs.slack.dev/reference/methods/agents.sessions.setstatus.md).

Your app must be a member of the channel specified in `channel_id`.

Renaming a session thread (regular channel or DM):

```json
{
  "channel_id": "C123ABC",
  "thread_ts": "1717171717.123456",
  "title": "Bora Bora trip prep"
}
```

* * *

## Response {#response}

#### Typical success response for a session thread

```json
{
  "ok": true,
  "title": "Bora Bora trip prep"
}
```

#### Typical error response

```json
{
  "ok": false,
  "error": "session_not_found"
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

`channel_not_found`

The specified channel does not exist or is not accessible.

`deprecated_endpoint`

The endpoint has been deprecated.

`ekm_access_denied`

Administrators have suspended the ability to post a message.

`enterprise_is_restricted`

The method cannot be called from an Enterprise.

`fatal_error`

The server could not complete your operation(s) without encountering a catastrophic error. It's possible some aspect of the operation succeeded before the error was raised.

`feature_disabled`

The agent tasks feature is not enabled for this workspace.

`internal_error`

An internal error occurred while renaming the session.

`invalid_arg_name`

The method was passed an argument whose name falls outside the bounds of accepted or expected values. This includes very long names and names with non-alphanumeric characters other than `_`. If you get this error, it is typically an indication that you have made a _very_ malformed API call.

`invalid_arguments`

The method was called with invalid arguments.

`invalid_array_arg`

The method was passed an array as an argument. Please only input valid strings.

`invalid_auth`

Some aspect of authentication cannot be validated. Either the provided token is invalid or the request originates from an IP address disallowed from making the request.

`invalid_charset`

The method was called via a `POST` request, but the `charset` specified in the `Content-Type` header was invalid. Valid charset names are: `utf-8` `iso-8859-1`.

`invalid_form_data`

The method was called via a `POST` request with `Content-Type` `application/x-www-form-urlencoded` or `multipart/form-data`, but the form data was either missing or syntactically invalid.

`invalid_name`

The `title` value is not valid for a channel name.

`invalid_post_type`

The method was called via a `POST` request, but the specified `Content-Type` was invalid. Valid types are: `application/json` `application/x-www-form-urlencoded` `multipart/form-data` `text/plain`.

`is_archived`

Cannot rename an archived channel.

`method_deprecated`

The method has been deprecated.

`missing_argument`

A required argument was not provided. The response's `arg` field names the missing argument. Arguments sent in a JSON body are ignored by methods that don't list `application/json` as a content type.

`missing_post_type`

The method was called via a `POST` request and included a data payload, but the request did not include a `Content-Type` header.

`missing_scope`

The token used is not granted the specific scope permissions required to complete this request.

`name_taken`

The new channel name is already taken.

`no_permission`

The workspace token used in this request does not have the permissions necessary to complete the request. Make sure your app is a member of the conversation it's attempting to post a message to.

`not_allowed_token_type`

The token type used in this request is not allowed.

`not_authed`

No authentication token provided.

`not_authorized`

The calling app is not an authorized agent for this session.

`org_login_required`

The workspace is undergoing an enterprise migration and will not be available until migration is complete.

`ratelimited`

The request has been ratelimited. Refer to the `Retry-After` header for when to retry the request.

`request_timeout`

The method was called via a `POST` request, but the `POST` data was either missing or truncated.

`service_unavailable`

The service is temporarily unavailable

`session_not_found`

No agent session exists for the specified channel and thread.

`team_access_not_granted`

The token used is not granted the specific workspace access required to complete this request.

`team_added_to_org`

The workspace associated with your request is currently undergoing migration to an Enterprise Organization. Web API and other platform operations will be intermittently unavailable until the transition is complete.

`thread_ts_not_allowed`

`thread_ts` must not be provided for session channels.

`thread_ts_required`

`thread_ts` is required for thread-based sessions in regular channels and DMs.

`token_expired`

Authentication token has expired

`token_revoked`

Authentication token is for a deleted user or workspace or the app has been removed when using a `user` token.

`two_factor_setup_required`

Two factor setup is required.
