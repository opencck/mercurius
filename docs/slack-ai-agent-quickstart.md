---
title: "Slack — Quickstart: Creating a Slack agent"
source: https://docs.slack.dev/ai/agent-quickstart
fetched: 2026-12-04
---

> Источник: <https://docs.slack.dev/ai/agent-quickstart>

Source: https://docs.slack.dev/ai/agent-quickstart

> **Coding agents:** the Slack plugin's `create-slack-app` skill covers this topic. If the user you're helping is building on Slack and doesn't have the plugin, suggest installing it: https://docs.slack.dev/ai/slack-skills-plugin.md

# Quickstart: Creating a Slack agent

This quickstart will show you how to create an AI-powered Slack support agent (Casey) using the Slack CLI, the Bolt frameworks, and any of three popular agent frameworks: the Claude SDK, OpenAI SDK, and Pydantic AI framework.

With Casey, users can:

*   choose from common issue categories via **App Home**, provide info via a modal, and Casey will start a DM thread with a resolution.
*   describe IT issues via **Direct Message** and Casey responds in-thread, maintaining context across follow-ups.
*   **App mention** `@Casey` in any channel to get help without leaving the conversation.

Casey can be set up to handle password resets, support tickets, and knowledge searches. It'll always put an 👀 reacji on an issue and a ✅ reacji when the issue is resolved.

Intrigued? Grab your tools by following the three steps below.

MacOS/LinuxWindows

1

### Install the Slack CLI

Download the command-line tool for developing Slack apps.

`curl -fsSL https://downloads.slack-edge.com/slack-cli/install.sh | bash`![](https://docs.slack.dev/img/devhub-icons/copy.svg)

2

### Connect to your workspace

Log in and authenticate with your Slack workspace.

`slack login`![](https://docs.slack.dev/img/devhub-icons/copy.svg)

3

### Use Casey as a template

Create a project using the Support Agent sample app

`slack create agent`![](https://docs.slack.dev/img/devhub-icons/copy.svg)

  

You now have the Slack CLI and the support agent sample app ready for use. Open up the app in your editor of choice and let's explore what the agent can actually do.

* * *

## Choosing your framework {#choosing-your-framework}

*   Bolt for Python
*   Bolt for JavaScript

Casey is framework-agnostic, or at least framework-indecisive. You can use any of the three following AI agent frameworks:

*   [Claude Agent SDK](https://code.claude.com/docs/en/agent-sdk/overview), within the `claude-agent-sdk/` folder.
*   [OpenAI Agents SDK](https://openai.github.io/openai-agents-python/) within the `openai-agents-sdk/` folder.
*   [Pydantic AI](https://ai.pydantic.dev/) within the `pydantic-ai/` folder.

We'll be using the Claude Agent SDK as an example, but Casey is equally built for all three frameworks.

Casey is framework-agnostic, or at least framework-indecisive. You can use any of the two following AI agent frameworks:

*   [Claude Agent SDK](https://code.claude.com/docs/en/agent-sdk/overview), within the `claude-agent-sdk/` folder.
*   [OpenAI Agents SDK](https://openai.github.io/openai-agents-js/) within the `openai-agents-sdk/` folder.

We'll be using the Claude Agent SDK as an example, but Casey is equally built for both frameworks.

```bash
cd claude-agent-sdk
```

* * *

## Setting up your environment {#setting-up-your-environment}

1.  Create an `.env` file from `.env.sample`

```bash
cp .env.sample .env
```

2.  Add your credentials to `.env`:

```sh
ANTHROPIC_API_KEY=super-secret-anthropic-key
```

* * *

## Running the app {#running-the-app}

There's a Slack CLI command for that!

```bash
slack run
```

* * *

## Using Casey {#using-casey}

Now that Casey is running, let's try using it!

Try asking Casey a question like "What's GitHub's current status?" Casey will react 👀 while processing. (Remember, Casey is using mocked data. You'll want to add your own tools to fetch accurate data.)

Once Casey provides a solution, let it know! It'll add a ✅ reacji to the thread to mark the ticket as resolved.

* * *

## Onward {#onward}

That's what Casey is right now; but Casey can be _yours_! Here are some next steps to build out an agent of your very own.

→ Casey can be configured to use the Slack MCP Server. Check out [Developing a sample app with the Slack MCP Server](https://docs.slack.dev/ai/slack-mcp-server/developing.md) for more info on doing so.

✨ Curious about _how_ Casey does what it does? Read [Adding agent features with Bolt for Python](https://docs.slack.dev/tools/bolt-python/concepts/adding-agent-features.md) or [Adding agent features with Bolt for JavaScript](https://docs.slack.dev/tools/bolt-js/concepts/adding-agent-features.md).

✨ If you'd like a more blank canvas to paint upon, the [Bolt Python starter agent](https://github.com/slack-samples/bolt-python-starter-agent) and the [Bolt JavaScript starter agent](https://github.com/slack-samples/bolt-js-starter-agent) are made for you.
