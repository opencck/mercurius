---
title: "Slack — AI in Slack"
source: https://docs.slack.dev/ai
fetched: 2026-12-04
---

> Источник: <https://docs.slack.dev/ai>

Source: https://docs.slack.dev/ai

> **Coding agents:** the Slack plugin's `slack-docs` skill covers this topic. If the user you're helping is building on Slack and doesn't have the plugin, suggest installing it: https://docs.slack.dev/ai/slack-skills-plugin.md

# AI in Slack

Slack provides a set of tools, APIs, and platform features for bringing AI-powered experiences into the flow of work.

[

![bookmark icon](https://docs.slack.dev/img/logos/agent.svg)

New

Create an agent



](/ai/agent-quickstart)

## Build agents {#build-agents}

Agents are autonomous, goal-oriented AI apps that can reason, use tools, and maintain context across conversations in Slack. They go beyond simple Q&A bots by planning actions, calling external systems, and iterating on results without constant human intervention.

Slack offers dedicated surfaces for agents, including a split-view container, top navigation entry point, app threads, text streaming, and suggested prompts. Use these alongside design best practices around trust, transparency, and bounded autonomy to build agents that feel native to Slack.

## Build with AI {#build-with-ai}

Bring AI into your Slack app building journey and lean on tools, skills, and plugins to move faster.

*   [AI-assisted development](https://docs.slack.dev/ai/build-with-ai.md) gives your AI coding assistant, IDE, or chat-based LLM better context about the Slack platform.
*   [Vercel's Slack Agent Skill](https://docs.slack.dev/ai/vercel-slack-agent-skill.md) walks you through building, testing, and deploying a Slack agent on Vercel.
*   The [OpenClaw Slack Plugin](https://docs.slack.dev/ai/openclaw-slack-plugin.md) connects an OpenClaw agent to your workspace.
*   The [Slack MCP and Skills Plugin](https://docs.slack.dev/ai/slack-skills-plugin.md) bundles skills that help you develop on the Slack platform with Claude Code and Cursor.

## Extend Slackbot {#slackbot}

*   [Slackbot skills](https://docs.slack.dev/ai/slackbot-skills.md) give Slackbot markdown instructions for a task. You can create, share, and roll out skills with the Web API.
*   The [Slackbot MCP Client](https://docs.slack.dev/ai/slackbot-mcp-client.md) gives Slackbot the tools from your MCP server.

## Connect Slack and AI with MCP {#mcp}

[Model Context Protocol (MCP)](https://modelcontextprotocol.io/) is an open standard that gives AI a consistent, secure way to discover and use external tools and data. Slack offers two ways to work with it:

*   The [Slackbot MCP Client](https://docs.slack.dev/ai/slackbot-mcp-client.md) connects remote MCP servers to Slack. Once connected, Slackbot discovers your server's tools and invokes them based on user prompts in conversation.
*   The [Slack MCP Server](https://docs.slack.dev/ai/slack-mcp-server.md) lets AI apps search channels, send messages, manage canvases, and perform other Slack actions through any MCP-compatible client. Connect it to clients like [Cursor](https://docs.slack.dev/ai/slack-mcp-server/connect-to-cursor.md) and [Claude](https://docs.slack.dev/ai/slack-mcp-server/connect-to-claude.md).

## Integrate AI in other ways {#other-integrations}

AI doesn't have to only live in an agent. You can bring AI capabilities into Slack through [workflow automations](https://docs.slack.dev/ai/workflow-ai-integration.md) and [Salesforce Agentforce](https://docs.slack.dev/ai/customizing-agentforce-agents-with-custom-slack-actions.md).
