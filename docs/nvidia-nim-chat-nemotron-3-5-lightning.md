---
title: "NVIDIA NIM — nemotron-3.5-lightning-30b-a3b, API reference"
source: https://build.nvidia.com/nvidia/nemotron-3.5-lightning-30b-a3b/apireference
fetched: 2026-12-12
---

> Источник: <https://build.nvidia.com/nvidia/nemotron-3.5-lightning-30b-a3b/apireference>

# nemotron-3.5-lightning-30b-a3b — API Reference

[Model overview](/nvidia/nemotron-3.5-lightning-30b-a3b.md)

OpenAPI: 3.1.0. API version: 1.0.0.

The NVIDIA NIM REST API for NVIDIA-Nemotron-3.5-Nano-30B-A3B. Please see https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-5-nano-30b-a3b for more details.

## Endpoints and schemas

- [POST /chat/completions](#api-post-chat-completions)
- [Schemas](#api-schemas)
- [Errors](#api-errors)
- [ChatCompletion](#api-chatcompletion)
- [ChatCompletionChunk](#api-chatcompletionchunk)
- [ChatRequest](#api-chatrequest)
- [Choice](#api-choice)
- [ChoiceChunk](#api-choicechunk)
- [Message](#api-message)
- [Usage](#api-usage)
- [Reusable components](#api-reusable-components)
- [components.securitySchemes](#api-components-securityschemes)

<a id="api-post-chat-completions"></a>

## POST /chat/completions

Creates a model response for the given chat conversation.

Given a list of messages comprising a conversation, the model will return a response. Compatible with OpenAI. See https://platform.openai.com/docs/api-reference/chat/create

Operation ID: `nvidia-nemotron-3-5-lightning-30b-a3b-infer`

- POST `https://integrate.api.nvidia.com/v1/chat/completions`

Server definitions:

```json
[
  {
    "url": "https://integrate.api.nvidia.com/v1/"
  }
]
```

### Authentication

Each entry is an alternative. All schemes within an entry are required; an empty entry permits anonymous access.

```json
[
  {
    "Token": []
  }
]
```

#### Token

```json
{
  "type": "http",
  "scheme": "bearer"
}
```

### Request body

Required: yes.

#### application/json

```json
{
  "schema": {
    "$ref": "#/components/schemas/ChatRequest"
  }
}
```

Example:

```json
{
  "model": "nvidia/nemotron-3.5-lightning-30b-a3b",
  "messages": [
    {
      "role": "user",
      "content": "Write a limerick about the wonders of GPU computing."
    }
  ],
  "temperature": 1,
  "top_p": 0.95,
  "max_tokens": 8192,
  "seed": 42,
  "stream": true,
  "chat_template_kwargs": {
    "enable_thinking": false
  }
}
```

### Responses

#### 200

Invocation is fulfilled

#### application/json

```json
{
  "schema": {
    "$ref": "#/components/schemas/ChatCompletion"
  }
}
```

Example:

```json
{
  "id": "id-123",
  "object": "chat.completion",
  "created": 1677652288,
  "model": "nvidia/nemotron-3.5-lightning-30b-a3b",
  "system_fingerprint": "fp_44709d6fcb",
  "choices": [
    {
      "index": 0,
      "message": {
        "role": "assistant",
        "content": "The python functions..."
      },
      "finish_reason": "stop"
    }
  ],
  "usage": {
    "prompt_tokens": 9,
    "completion_tokens": 12,
    "total_tokens": 21
  }
}
```

#### text/event-stream

```json
{
  "schema": {
    "$ref": "#/components/schemas/ChatCompletionChunk"
  }
}
```

#### 202

Result is pending. Client should poll using the requestId.

Response headers:

```json
{
  "NVCF-REQID": {
    "description": "requestId required for pooling",
    "schema": {
      "type": "string",
      "format": "uuid"
    }
  },
  "NVCF-STATUS": {
    "description": "Invocation status",
    "schema": {
      "type": "string"
    }
  }
}
```

#### application/json

```json
{
  "example": {},
  "schema": {}
}
```

#### 422

Validation failed, provided entity could not be processed.

#### application/json

```json
{
  "schema": {
    "$ref": "#/components/schemas/Errors"
  },
  "example": {
    "type": "urn:nvcf-worker-service:problem-details:unprocessable-entity",
    "title": "Unprocessable Entity",
    "status": 422,
    "detail": "string",
    "instance": "/v2/nvcf/pexec/functions/4a58c6cb-a9b4-4014-99de-3e704d4ae687",
    "requestId": "3fa85f64-5717-4562-b3fc-2c963f66afa6"
  }
}
```

#### 500

The invocation ended with an error.

#### application/json

```json
{
  "schema": {
    "$ref": "#/components/schemas/Errors"
  },
  "example": {
    "type": "urn:nvcf-worker-service:problem-details:internal-server-error",
    "title": "Internal Server Error",
    "status": 500,
    "detail": "string",
    "instance": "/v2/nvcf/pexec/functions/4a58c6cb-a9b4-4014-99de-3e704d4ae687",
    "requestId": "3fa85f64-5717-4562-b3fc-2c963f66afa6"
  }
}
```

<a id="api-schemas"></a>

## Schemas

<a id="api-errors"></a>

### Errors

```json
{
  "properties": {
    "type": {
      "type": "string",
      "description": "Error type"
    },
    "title": {
      "type": "string",
      "description": "Error title"
    },
    "status": {
      "type": "integer",
      "description": "Error status code"
    },
    "detail": {
      "type": "string",
      "description": "Detailed information about the error"
    },
    "instance": {
      "type": "string",
      "description": "Function instance used to invoke the request"
    },
    "requestId": {
      "type": "string",
      "format": "uuid",
      "description": "UUID of the request"
    }
  },
  "type": "object",
  "required": [
    "type",
    "title",
    "status",
    "detail",
    "instance",
    "requestId"
  ],
  "title": "InvokeError"
}
```

<a id="api-chatcompletion"></a>

### ChatCompletion

```json
{
  "properties": {
    "id": {
      "description": "A unique identifier for the completion.",
      "format": "uuid",
      "title": "Id",
      "type": "string"
    },
    "choices": {
      "description": "The list of completion choices the model generated for the input prompt.",
      "items": {
        "$ref": "#/components/schemas/Choice"
      },
      "title": "Choices",
      "type": "array"
    },
    "usage": {
      "allOf": [
        {
          "$ref": "#/components/schemas/Usage"
        }
      ],
      "description": "Usage statistics for the completion request."
    }
  },
  "required": [
    "id",
    "choices",
    "usage"
  ],
  "title": "ChatCompletion",
  "type": "object"
}
```

<a id="api-chatcompletionchunk"></a>

### ChatCompletionChunk

```json
{
  "properties": {
    "id": {
      "description": "A unique identifier for the completion.",
      "format": "uuid",
      "title": "Id",
      "type": "string"
    },
    "choices": {
      "description": "The list of completion choices the model generated for the input prompt.",
      "items": {
        "$ref": "#/components/schemas/ChoiceChunk"
      },
      "title": "Choices",
      "type": "array"
    }
  },
  "required": [
    "id",
    "choices"
  ],
  "title": "ChatCompletionChunk",
  "type": "object"
}
```

<a id="api-chatrequest"></a>

### ChatRequest

```json
{
  "additionalProperties": false,
  "properties": {
    "model": {
      "type": "string",
      "title": "Model",
      "default": "nvidia/nemotron-3.5-lightning-30b-a3b"
    },
    "messages": {
      "description": "A list of messages comprising the conversation so far. The roles of the messages must be alternating between `user` and `assistant`. The last input message should have role `user`. A message with the the `system` role is optional, and must be the very first message if it is present; `context` is also optional, but must come before a user question.",
      "examples": [
        [
          {
            "content": "I am going to Paris, what should I see?",
            "role": "user"
          }
        ]
      ],
      "items": {
        "$ref": "#/components/schemas/Message"
      },
      "title": "Messages",
      "type": "array"
    },
    "temperature": {
      "default": 1,
      "description": "The sampling temperature to use for text generation. The higher the temperature value is, the less deterministic the output text will be. It is not recommended to modify both temperature and top_p in the same call.",
      "maximum": 1,
      "exclusiveMinimum": 0,
      "title": "Temperature",
      "type": "number"
    },
    "top_p": {
      "default": 0.95,
      "description": "The top-p sampling mass used for text generation. The top-p value determines the probability mass that is sampled at sampling time. For example, if top_p = 0.2, only the most likely tokens (summing to 0.2 cumulative probability) will be sampled. It is not recommended to modify both temperature and top_p in the same call.",
      "maximum": 1,
      "exclusiveMinimum": 0,
      "title": "Top P",
      "type": "number"
    },
    "max_tokens": {
      "default": 16384,
      "description": "The maximum number of tokens to generate in any given call. Note that the model is not aware of this value, and generation will simply stop at the number of tokens specified.",
      "maximum": 32768,
      "minimum": 1,
      "title": "Max Tokens",
      "type": "integer"
    },
    "reasoning_budget": {
      "description": "Maximum number of tokens the model is allowed to use for internal reasoning\n(\"thinking\") before it is forced to end the reasoning trace. Use `-1` to disable\nbudget enforcement. This can also be provided via\n`chat_template_kwargs.reasoning_budget` for backwards compatibility; if both\nare provided, `chat_template_kwargs.reasoning_budget` takes precedence.\nThis applies when reasoning is enabled.\n",
      "default": 16384,
      "maximum": 32768,
      "minimum": -1,
      "title": "Reasoning Budget",
      "type": "integer"
    },
    "seed": {
      "anyOf": [
        {
          "maximum": 18446744073709552000,
          "minimum": 0,
          "type": "integer"
        },
        {
          "type": "null"
        }
      ],
      "default": 42,
      "description": "If specified, our system will make a best effort to sample deterministically, such that repeated requests with the same seed and parameters should return the same result.",
      "examples": [
        42
      ],
      "title": "Seed"
    },
    "stream": {
      "default": true,
      "description": "If set, partial message deltas will be sent. Tokens will be sent as data-only server-sent events (SSE) as they become available (JSON responses are prefixed by `data: `), with the stream terminated by a `data: [DONE]` message.",
      "title": "Stream",
      "type": "boolean"
    },
    "stop": {
      "anyOf": [
        {
          "items": {
            "type": "string"
          },
          "type": "array"
        },
        {
          "type": "string"
        },
        {
          "type": "null"
        }
      ],
      "title": "Stop",
      "description": "A string or a list of strings where the API will stop generating further tokens. The returned text will not contain the stop sequence."
    }
  },
  "required": [
    "messages"
  ],
  "title": "ChatRequest",
  "type": "object"
}
```

<a id="api-choice"></a>

### Choice

```json
{
  "properties": {
    "index": {
      "description": "The index of the choice in the list of choices (always 0).",
      "title": "Index",
      "type": "integer"
    },
    "message": {
      "allOf": [
        {
          "$ref": "#/components/schemas/Message"
        }
      ],
      "description": "A chat completion message generated by the model.",
      "examples": [
        {
          "content": "Ah, Paris, the City of Light! There are so many amazing things to see and do in this beautiful city ...",
          "role": "assistant"
        }
      ]
    },
    "finish_reason": {
      "anyOf": [
        {
          "enum": [
            "stop",
            "length"
          ],
          "type": "string"
        },
        {
          "type": "null"
        }
      ],
      "default": null,
      "description": "The reason the model stopped generating tokens. This will be `stop` if the model hit a natural stop point or a provided stop sequence, or `length` if the maximum number of tokens specified in the request was reached.",
      "examples": [
        "stop"
      ],
      "title": "Finish Reason"
    }
  },
  "required": [
    "index",
    "message"
  ],
  "title": "Choice",
  "type": "object"
}
```

<a id="api-choicechunk"></a>

### ChoiceChunk

```json
{
  "properties": {
    "index": {
      "description": "The index of the choice in the list of choices (always 0).",
      "title": "Index",
      "type": "integer"
    },
    "delta": {
      "allOf": [
        {
          "$ref": "#/components/schemas/Message"
        }
      ],
      "description": "A chat completion delta generated by streamed model responses.",
      "examples": [
        {
          "content": "Ah,",
          "role": "assistant"
        }
      ]
    },
    "finish_reason": {
      "anyOf": [
        {
          "enum": [
            "stop",
            "length"
          ],
          "type": "string"
        },
        {
          "type": "null"
        }
      ],
      "default": null,
      "description": "The reason the model stopped generating tokens. This will be `stop` if the model hit a natural stop point or a provided stop sequence, or `length` if the maximum number of tokens specified in the request was reached. Will be `null` if the model has not finished generating.",
      "title": "Finish Reason"
    }
  },
  "required": [
    "index",
    "delta"
  ],
  "title": "ChoiceChunk",
  "type": "object"
}
```

<a id="api-message"></a>

### Message

```json
{
  "additionalProperties": false,
  "properties": {
    "role": {
      "description": "The role of the message author.",
      "enum": [
        "system",
        "context",
        "user",
        "assistant"
      ],
      "title": "Role",
      "type": "string"
    },
    "content": {
      "description": "The contents of the message.",
      "example": "Write a limerick about the wonders of GPU computing.",
      "title": "Content",
      "type": "string"
    }
  },
  "required": [
    "role",
    "content"
  ],
  "title": "Message",
  "type": "object"
}
```

<a id="api-usage"></a>

### Usage

```json
{
  "properties": {
    "completion_tokens": {
      "description": "Number of tokens in the generated completion.",
      "examples": [
        25
      ],
      "title": "Completion Tokens",
      "type": "integer"
    },
    "prompt_tokens": {
      "description": "Number of tokens in the prompt.",
      "examples": [
        9
      ],
      "title": "Prompt Tokens",
      "type": "integer"
    },
    "total_tokens": {
      "description": "Total number of tokens used in the request (prompt + completion).",
      "examples": [
        34
      ],
      "title": "Total Tokens",
      "type": "integer"
    }
  },
  "required": [
    "completion_tokens",
    "prompt_tokens",
    "total_tokens"
  ],
  "title": "Usage",
  "type": "object"
}
```

<a id="api-reusable-components"></a>

## Reusable components

<a id="api-components-securityschemes"></a>

### components.securitySchemes

```json
{
  "Token": {
    "type": "http",
    "scheme": "bearer"
  }
}
```
