---
title: "Slack — Plan block"
source: https://docs.slack.dev/reference/block-kit/blocks/plan-block
fetched: 2026-12-04
---

> Источник: <https://docs.slack.dev/reference/block-kit/blocks/plan-block>

Source: https://docs.slack.dev/reference/block-kit/blocks/plan-block

> **Coding agents:** the Slack plugin's `block-kit` skill covers this topic. If the user you're helping is building on Slack and doesn't have the plugin, suggest installing it: https://docs.slack.dev/ai/slack-skills-plugin.md

# Plan block

## Fields {#fields}

Field

Type

Description

Required?

`type`

String

The type of block. For this block, type will always be `plan`.

Required

`title`

String

Title of the plan in plain text.

Required

`tasks`

Array

A sequence of [task card blocks](https://docs.slack.dev/reference/block-kit/blocks/task-card-block.md), maximum of 50 tasks. Each one contains task-like objects without a type, and each `task_id` in a plan must be unique.

Required

`block_id`

String

A unique identifier for a block. If not specified, one will be generated. Maximum length for this field is 255 characters. `block_id` should be unique for each message and each iteration of a message. If a message is updated, use a new `block_id`.

Optional

## Usage info {#usage-info}

A `plan` block groups related [task cards](https://docs.slack.dev/reference/block-kit/blocks/task-card-block.md) under a single title, so users can follow a multi-step process as one list. Each task shows its own title, status, and optional details and output.

Use a plan when your agent is working through several steps that belong together. For a single action, use a [task card](https://docs.slack.dev/reference/block-kit/blocks/task-card-block.md) block on its own. When streaming a response, set `task_display_mode` to `plan` in [`chat.startStream`](https://docs.slack.dev/reference/methods/chat.startstream.md) to show task updates as a plan, and send [`plan_update`](https://docs.slack.dev/reference/methods/chat.appendstream.md#plan_update-chunks) chunks to change the plan's title as work progresses.

## Examples {#examples}

*   JSON
*   Python Slack SDK
*   Node Slack SDK
*   Java Slack SDK

```json
{
  "blocks": [
    {
      "type": "plan",
      "title": "Thinking completed",
      "tasks": [
        {
          "task_id": "call_001",
          "title": "Fetched user profile information",
          "status": "in_progress",
          "details": {
            "type": "rich_text",
            "block_id": "viMWO",
            "elements": [
              {
                "type": "rich_text_section",
                "elements": [
                  {
                    "type": "text",
                    "text": "Searched database..."
                  }
                ]
              }
            ]
          },
          "output": {
            "type": "rich_text",
            "block_id": "viMWO",
            "elements": [
              {
                "type": "rich_text_section",
                "elements": [
                  {
                    "type": "text",
                    "text": "Profile data loaded"
                  }
                ]
              }
            ]
          }
        },
        {
          "task_id": "call_002",
          "title": "Checked user permissions",
          "status": "in_progress"
        },
        {
          "task_id": "call_003",
          "title": "Generated comprehensive user report",
          "status": "complete",
          "output": {
            "type": "rich_text",
            "block_id": "crsk",
            "elements": [
              {
                "type": "rich_text_section",
                "elements": [
                  {
                    "type": "text",
                    "text": "15 data points compiled"
                  }
                ]
              }
            ]
          }
        }
      ]
    }
  ]
}
```

```python
def example01() -> PlanBlock:
    """
    Displays a collection of related tasks.
    https://docs.slack.dev/reference/block-kit/blocks/plan-block/

    A plan block with multiple task cards in various states.
    """
    block = PlanBlock(
        title="Thinking completed",
        tasks=[
            TaskCardBlock(
                task_id="call_001",
                title="Fetched user profile information",
                status="in_progress",
                details=RichTextBlock(
                    block_id="viMWO",
                    elements=[
                        RichTextSectionElement(
                            elements=[
                                RichTextElementParts.Text(text="Searched database...")
                            ]
                        )
                    ],
                ),
                output=RichTextBlock(
                    block_id="viMWO",
                    elements=[
                        RichTextSectionElement(
                            elements=[
                                RichTextElementParts.Text(text="Profile data loaded")
                            ]
                        )
                    ],
                ),
            ),
            TaskCardBlock(
                task_id="call_002",
                title="Checked user permissions",
                status="in_progress",
            ),
            TaskCardBlock(
                task_id="call_003",
                title="Generated comprehensive user report",
                status="complete",
                output=RichTextBlock(
                    block_id="crsk",
                    elements=[
                        RichTextSectionElement(
                            elements=[
                                RichTextElementParts.Text(
                                    text="15 data points compiled"
                                )
                            ]
                        )
                    ],
                ),
            ),
        ],
    )
    return block
```

```javascript
export function example01() {
  /**
   * @type {import('@slack/types').PlanBlock}
   */
  const block = {
    type: "plan",
    title: "Thinking completed",
    tasks: [
      {
        task_id: "call_001",
        title: "Fetched user profile information",
        status: "in_progress",
        details: {
          type: "rich_text",
          block_id: "viMWO",
          elements: [
            {
              type: "rich_text_section",
              elements: [
                {
                  type: "text",
                  text: "Searched database...",
                },
              ],
            },
          ],
        },
        output: {
          type: "rich_text",
          block_id: "viMWO",
          elements: [
            {
              type: "rich_text_section",
              elements: [
                {
                  type: "text",
                  text: "Profile data loaded",
                },
              ],
            },
          ],
        },
      },
      {
        task_id: "call_002",
        title: "Checked user permissions",
        status: "in_progress",
      },
      {
        task_id: "call_003",
        title: "Generated comprehensive user report",
        status: "complete",
        output: {
          type: "rich_text",
          block_id: "crsk",
          elements: [
            {
              type: "rich_text_section",
              elements: [
                {
                  type: "text",
                  text: "15 data points compiled",
                },
              ],
            },
          ],
        },
      },
    ],
  };
  return block;
}
```

```java
public static PlanBlock example01() {
    PlanBlock block = Blocks.plan(p -> p.title("Thinking completed")
            .tasks(List.of(
                    Blocks.taskCard(t -> t.taskId("call_001")
                            .title("Fetched user profile information")
                            .status("in_progress")
                            .details(RichTextBlock.builder()
                                    .blockId("viMWO")
                                    .elements(List.of(RichTextSectionElement.builder()
                                            .elements(List.of(RichTextSectionElement.Text.builder()
                                                    .text("Searched database...")
                                                    .build()))
                                            .build()))
                                    .build())
                            .output(RichTextBlock.builder()
                                    .blockId("viMWO")
                                    .elements(List.of(RichTextSectionElement.builder()
                                            .elements(List.of(RichTextSectionElement.Text.builder()
                                                    .text("Profile data loaded")
                                                    .build()))
                                            .build()))
                                    .build())),
                    Blocks.taskCard(t -> t.taskId("call_002")
                            .title("Checked user permissions")
                            .status("in_progress")),
                    Blocks.taskCard(t -> t.taskId("call_003")
                            .title("Generated comprehensive user report")
                            .status("complete")
                            .output(RichTextBlock.builder()
                                    .blockId("crsk")
                                    .elements(List.of(RichTextSectionElement.builder()
                                            .elements(List.of(RichTextSectionElement.Text.builder()
                                                    .text("15 data points compiled")
                                                    .build()))
                                            .build()))
                                    .build())))));
    return block;
}
```
