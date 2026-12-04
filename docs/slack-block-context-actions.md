---
title: "Slack — Context actions block"
source: https://docs.slack.dev/reference/block-kit/blocks/context-actions-block
fetched: 2026-12-04
---

> Источник: <https://docs.slack.dev/reference/block-kit/blocks/context-actions-block>

Source: https://docs.slack.dev/reference/block-kit/blocks/context-actions-block

> **Coding agents:** the Slack plugin's `block-kit` skill covers this topic. If the user you're helping is building on Slack and doesn't have the plugin, suggest installing it: https://docs.slack.dev/ai/slack-skills-plugin.md

# Context actions block

## Fields {#fields}

Field

Type

Description

Required?

`type`

String

The type of block. For a context actions block, `type` is always `context_actions`.

Required

`elements`

Object\[\]

An array of [feedback buttons elements](https://docs.slack.dev/reference/block-kit/block-elements/feedback-buttons-element.md) and [icon button elements](https://docs.slack.dev/reference/block-kit/block-elements/icon-button-element.md). Maximum number of items is 5.

Required

`block_id`

String

A unique identifier for a block. You can use this `block_id` when you receive an interaction payload to [identify the source of the action](https://docs.slack.dev/interactivity/handling-user-interaction.md#payloads). If not specified, `block_id` will be generated. Maximum length for this field is 255 characters. `block_id` should be unique for each message and each iteration of a message. If a message is updated, use a new `block_id`.

Optional

## Examples {#examples}

**Example 1**: Context actions block with [feedback buttons](https://docs.slack.dev/reference/block-kit/block-elements/feedback-buttons-element.md):

*   JSON
*   Python Slack SDK
*   Node Slack SDK
*   Java Slack SDK

```json
{
    "blocks": [
        {
            "type": "context_actions",
            "elements": [
                {
                    "type": "feedback_buttons",
                    "action_id": "feedback_buttons_1",
                    "positive_button": {
                        "text": {
                            "type": "plain_text",
                            "text": "👍"
                        },
                        "value": "positive_feedback"
                    },
                    "negative_button": {
                        "text": {
                            "type": "plain_text",
                            "text": "👎"
                        },
                        "value": "negative_feedback"
                    }
                }
            ]
        }
    ]
}
```

[View in Block Kit Builder ](https://app.slack.com/block-kit-builder/T024BE7LD#%7B%22blocks%22:%5B%7B%22type%22:%22context_actions%22,%22elements%22:%5B%7B%22type%22:%22feedback_buttons%22,%22action_id%22:%22feedback_buttons_1%22,%22positive_button%22:%7B%22text%22:%7B%22type%22:%22plain_text%22,%22text%22:%22%F0%9F%91%8D%22%7D,%22value%22:%22positive_feedback%22%7D,%22negative_button%22:%7B%22text%22:%7B%22type%22:%22plain_text%22,%22text%22:%22%F0%9F%91%8E%22%7D,%22value%22:%22negative_feedback%22%7D%7D%5D%7D%5D%7D)

```python
def example01() -> ContextActionsBlock:
    """
    Displays actions as contextual info, which can include both feedback buttons and icon buttons.
    https://docs.slack.dev/reference/block-kit/blocks/context-actions-block/

    Context actions block with feedback buttons.
    """
    block = ContextActionsBlock(
        elements=[
            FeedbackButtonsElement(
                action_id="feedback_buttons_1",
                positive_button=FeedbackButtonObject(
                    text=PlainTextObject(text="👍"),
                    value="positive_feedback",
                ),
                negative_button=FeedbackButtonObject(
                    text=PlainTextObject(text="👎"),
                    value="negative_feedback",
                ),
            ),
        ],
    )
    return block
```

```javascript
export function example01() {
  /**
   * @type {import('@slack/types').ContextActionsBlock}
   */
  const block = {
    type: "context_actions",
    elements: [
      {
        type: "feedback_buttons",
        action_id: "feedback_buttons_1",
        positive_button: {
          text: {
            type: "plain_text",
            text: "👍",
          },
          value: "positive_feedback",
        },
        negative_button: {
          text: {
            type: "plain_text",
            text: "👎",
          },
          value: "negative_feedback",
        },
      },
    ],
  };
  return block;
}
```

```java
public static ContextActionsBlock example01() {
    ContextActionsBlock block = Blocks.contextActions(c ->
            c.elements(List.of(BlockElements.feedbackButtons(f -> f.actionId("feedback_buttons_1")
                    .positiveButton(FeedbackButtonObject.builder()
                            .text(BlockCompositions.plainText("👍"))
                            .value("positive_feedback")
                            .build())
                    .negativeButton(FeedbackButtonObject.builder()
                            .text(BlockCompositions.plainText("👎"))
                            .value("negative_feedback")
                            .build())))));
    return block;
}
```

* * *

**Example 2**: Context actions block with an [icon button](https://docs.slack.dev/reference/block-kit/block-elements/icon-button-element.md):

*   JSON
*   Python Slack SDK
*   Node Slack SDK
*   Java Slack SDK

```json
{
    "blocks": [
        {
            "type": "context_actions",
            "elements": [
                {
                    "type": "icon_button",
                    "icon": "trash",
                    "text": {
                        "type": "plain_text",
                        "text": "Delete"
                    },
                    "action_id": "delete_button_1",
                    "value": "delete_item"
                }
            ]
        }
    ]
}
```

[View in Block Kit Builder ](https://app.slack.com/block-kit-builder/T024BE7LD#%7B%22blocks%22:%5B%7B%22type%22:%22context_actions%22,%22elements%22:%5B%7B%22type%22:%22icon_button%22,%22icon%22:%22trash%22,%22text%22:%7B%22type%22:%22plain_text%22,%22text%22:%22Delete%22%7D,%22action_id%22:%22delete_button_1%22,%22value%22:%22delete_item%22%7D%5D%7D%5D%7D)

```python
def example02() -> ContextActionsBlock:
    """
    Context actions block with an icon button.
    """
    block = ContextActionsBlock(
        elements=[
            IconButtonElement(
                icon="trash",
                text=PlainTextObject(text="Delete"),
                action_id="delete_button_1",
                value="delete_item",
            ),
        ],
    )
    return block
```

```javascript
export function example02() {
  /**
   * @type {import('@slack/types').ContextActionsBlock}
   */
  const block = {
    type: "context_actions",
    elements: [
      {
        type: "icon_button",
        icon: "trash",
        text: {
          type: "plain_text",
          text: "Delete",
        },
        action_id: "delete_button_1",
        value: "delete_item",
      },
    ],
  };
  return block;
}
```

```java
public static ContextActionsBlock example02() {
    ContextActionsBlock block =
            Blocks.contextActions(c -> c.elements(List.of(BlockElements.iconButton(i -> i.icon("trash")
                    .text(BlockCompositions.plainText("Delete"))
                    .actionId("delete_button_1")
                    .value("delete_item")))));
    return block;
}
```
