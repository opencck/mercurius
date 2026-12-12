---
title: "NVIDIA NIM — nemotron-3.5-super-vl-120b-a12b, API reference"
source: https://build.nvidia.com/nvidia/nemotron-3.5-super-vl-120b-a12b/apireference
fetched: 2026-12-12
---

> Источник: <https://build.nvidia.com/nvidia/nemotron-3.5-super-vl-120b-a12b/apireference>

# nemotron-3.5-super-vl-120b-a12b — API Reference

[Model overview](/nvidia/nemotron-3.5-super-vl-120b-a12b.md)

OpenAPI: 3.1.0. API version: 1.0.0.

The NVIDIA NIM REST API. Please see https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3.5-super for more details.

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
- [ContentPart](#api-contentpart)
- [FunctionTool](#api-functiontool)
- [ToolCall](#api-toolcall)
- [ValidationError](#api-validationerror)
- [MessageDelta](#api-messagedelta)
- [Reusable components](#api-reusable-components)
- [components.securitySchemes](#api-components-securityschemes)

<a id="api-post-chat-completions"></a>

## POST /chat/completions

Creates a model response for the given chat conversation.

Given a list of messages comprising a conversation, the model will return a response. Compatible with OpenAI. See https://platform.openai.com/docs/api-reference/chat/create

Operation ID: `nvidia-nemotron-3_5-super-vl-120b-a12b-infer`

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
"{\n  \"model\": \"nvidia/nemotron-3.5-super-vl-120b-a12b\",\n  \"messages\": [\n    {\n      \"role\": \"user\",\n      \"content\": [\n        {\n          \"type\": \"text\",\n          \"text\": <%- JSON.stringify(input.text) %>\n        },\n        {\n          \"type\": \"image_url\",\n          \"image_url\": {\n            \"url\": <%- JSON.stringify(input.images[0]) %>\n          }\n        }\n      ]\n    }\n  ],\n  \"temperature\": 1,\n  \"top_p\": 0.95,\n  \"max_tokens\": 2048,\n  \"seed\": 42,\n  \"stream\": true,\n  \"reasoning_effort\": \"none\"\n}\n"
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
  "id": "chatcmpl-example",
  "object": "chat.completion",
  "created": 1677652288,
  "model": "nvidia/nemotron-3.5-super-vl-120b-a12b",
  "choices": [
    {
      "index": 0,
      "message": {
        "role": "assistant",
        "content": "The red traffic sign says STOP."
      },
      "finish_reason": "stop"
    }
  ],
  "usage": {
    "prompt_tokens": 256,
    "completion_tokens": 8,
    "total_tokens": 264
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

#### 400

Invalid request parameters, model alias, or messages.

#### application/json

```json
{
  "schema": {
    "$ref": "#/components/schemas/ValidationError"
  },
  "example": {
    "message": "The 'messages' field cannot be empty.",
    "type": "Bad Request",
    "code": 400
  }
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
    },
    "object": {
      "type": "string"
    },
    "created": {
      "type": "integer"
    },
    "model": {
      "type": "string",
      "description": "The serving function's primary registered model name; this may differ from a requested alias."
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
    },
    "object": {
      "type": "string"
    },
    "created": {
      "type": "integer"
    },
    "model": {
      "type": "string",
      "description": "The serving function's primary registered model name; this may differ from a requested alias."
    },
    "usage": {
      "anyOf": [
        {
          "$ref": "#/components/schemas/Usage"
        },
        {
          "type": "null"
        }
      ]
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
      "default": "nvidia/nemotron-3.5-super-vl-120b-a12b"
    },
    "messages": {
      "default": [
        {
          "content": "I am going to Paris, what should I see?",
          "role": "user"
        }
      ],
      "description": "Conversation messages. System and developer instructions, user messages, assistant responses, and tool results are supported. Include tool_call_id on tool results.",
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
      "type": "array",
      "minItems": 1
    },
    "temperature": {
      "default": 1,
      "description": "The sampling temperature to use for text generation. The higher the temperature value is, the less deterministic the output text will be. It is not recommended to modify both temperature and top_p in the same call.",
      "maximum": 2,
      "title": "Temperature",
      "type": "number",
      "minimum": 0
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
      "description": "The maximum number of tokens to generate in any given call. Note that the model is not aware of this value, and generation will simply stop at the number of tokens specified. The hosted function caps completion budgets at 131072 tokens.",
      "maximum": 131072,
      "minimum": 1,
      "title": "Max Tokens",
      "type": "integer"
    },
    "reasoning_effort": {
      "enum": [
        "none",
        "low",
        "high"
      ],
      "default": "high",
      "title": "Reasoning Effort",
      "description": "Controls Super's reasoning mode. `none` disables reasoning tokens, `low` enables low-effort reasoning, and `high` enables full reasoning. Snippets translate this field into the model's `chat_template_kwargs`.",
      "type": "string"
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
    },
    "tools": {
      "type": "array",
      "items": {
        "$ref": "#/components/schemas/FunctionTool"
      },
      "description": "Function definitions available for tool calling."
    },
    "tool_choice": {
      "title": "Tool Choice",
      "anyOf": [
        {
          "type": "string",
          "enum": [
            "auto",
            "none",
            "required"
          ]
        },
        {
          "type": "object",
          "properties": {
            "type": {
              "const": "function"
            },
            "function": {
              "type": "object",
              "properties": {
                "name": {
                  "type": "string"
                }
              },
              "required": [
                "name"
              ]
            }
          },
          "required": [
            "type",
            "function"
          ]
        }
      ],
      "description": "Automatically select a tool, disable tools, require a tool, or select a named function."
    },
    "parallel_tool_calls": {
      "title": "Parallel Tool Calls",
      "type": "boolean",
      "default": true,
      "description": "Whether multiple tool calls may be generated in one response."
    },
    "response_format": {
      "type": "object",
      "properties": {
        "type": {
          "type": "string",
          "enum": [
            "text",
            "json_object",
            "json_schema"
          ]
        },
        "json_schema": {
          "type": "object",
          "properties": {
            "name": {
              "type": "string"
            },
            "strict": {
              "type": "boolean"
            },
            "schema": {
              "type": "object"
            }
          },
          "required": [
            "name",
            "schema"
          ]
        }
      },
      "required": [
        "type"
      ],
      "description": "Use json_schema with a JSON schema to constrain structured output."
    },
    "stream_options": {
      "type": "object",
      "properties": {
        "include_usage": {
          "type": "boolean"
        },
        "continuous_usage_stats": {
          "type": "boolean"
        }
      },
      "description": "Include token usage in streamed chunks or emit continuous usage updates."
    },
    "chat_template_kwargs": {
      "type": "object",
      "additionalProperties": true,
      "description": "Optional chat-template arguments. Prefer reasoning_effort for the none, low, and high reasoning modes."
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
            "length",
            "tool_calls"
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
      "$ref": "#/components/schemas/MessageDelta",
      "description": "Partial assistant content, reasoning, or tool-call updates. Fields may be absent in a chunk."
    },
    "finish_reason": {
      "anyOf": [
        {
          "enum": [
            "stop",
            "length",
            "tool_calls"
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
        "developer",
        "system",
        "user",
        "assistant",
        "tool",
        "function"
      ],
      "title": "Role",
      "type": "string"
    },
    "content": {
      "title": "Content",
      "description": "Text, multimodal content parts, or null for an assistant tool call.",
      "anyOf": [
        {
          "type": "string"
        },
        {
          "type": "array",
          "items": {
            "$ref": "#/components/schemas/ContentPart"
          }
        },
        {
          "type": "null"
        }
      ]
    },
    "name": {
      "type": "string"
    },
    "tool_call_id": {
      "type": "string"
    },
    "tool_calls": {
      "type": "array",
      "items": {
        "$ref": "#/components/schemas/ToolCall"
      }
    },
    "reasoning_content": {
      "type": [
        "string",
        "null"
      ],
      "description": "Reasoning text returned separately from the final answer."
    },
    "function_call": {
      "type": [
        "object",
        "null"
      ],
      "properties": {
        "name": {
          "type": "string"
        },
        "arguments": {
          "type": "string"
        }
      },
      "description": "Legacy assistant function call. Prefer tool_calls for new integrations."
    }
  },
  "required": [
    "role"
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
    },
    "prompt_tokens_details": {
      "type": [
        "object",
        "null"
      ],
      "properties": {
        "cached_tokens": {
          "type": "integer"
        }
      }
    },
    "completion_tokens_details": {
      "type": [
        "object",
        "null"
      ],
      "properties": {
        "reasoning_tokens": {
          "type": "integer"
        }
      }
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

<a id="api-contentpart"></a>

### ContentPart

```json
{
  "type": "object",
  "properties": {
    "type": {
      "type": "string",
      "enum": [
        "text",
        "image_url",
        "video_url"
      ]
    },
    "text": {
      "type": "string"
    },
    "image_url": {
      "type": "object",
      "properties": {
        "url": {
          "type": "string"
        },
        "detail": {
          "type": "string",
          "enum": [
            "auto",
            "low",
            "high"
          ]
        }
      },
      "required": [
        "url"
      ]
    },
    "video_url": {
      "type": "object",
      "description": "Video input URL or data URI. MP4 and MOV with H.264 are supported.",
      "properties": {
        "url": {
          "type": "string"
        }
      },
      "required": [
        "url"
      ]
    }
  },
  "required": [
    "type"
  ]
}
```

<a id="api-functiontool"></a>

### FunctionTool

```json
{
  "type": "object",
  "properties": {
    "type": {
      "const": "function"
    },
    "function": {
      "type": "object",
      "properties": {
        "name": {
          "type": "string"
        },
        "description": {
          "type": "string"
        },
        "parameters": {
          "type": "object"
        },
        "strict": {
          "type": "boolean"
        }
      },
      "required": [
        "name"
      ]
    }
  },
  "required": [
    "type",
    "function"
  ]
}
```

<a id="api-toolcall"></a>

### ToolCall

```json
{
  "type": "object",
  "properties": {
    "index": {
      "type": "integer"
    },
    "id": {
      "type": "string"
    },
    "type": {
      "const": "function"
    },
    "function": {
      "type": "object",
      "properties": {
        "name": {
          "type": "string"
        },
        "arguments": {
          "type": "string",
          "description": "JSON-encoded function arguments."
        }
      }
    }
  }
}
```

<a id="api-validationerror"></a>

### ValidationError

```json
{
  "type": "object",
  "properties": {
    "message": {
      "type": "string"
    },
    "type": {
      "type": "string"
    },
    "code": {
      "type": "integer"
    }
  },
  "required": [
    "message",
    "type",
    "code"
  ]
}
```

<a id="api-messagedelta"></a>

### MessageDelta

```json
{
  "additionalProperties": false,
  "properties": {
    "role": {
      "description": "The role of the message author.",
      "enum": [
        "developer",
        "system",
        "user",
        "assistant",
        "tool",
        "function"
      ],
      "title": "Role",
      "type": "string"
    },
    "content": {
      "title": "Content",
      "description": "Text, multimodal content parts, or null for an assistant tool call.",
      "anyOf": [
        {
          "type": "string"
        },
        {
          "type": "array",
          "items": {
            "$ref": "#/components/schemas/ContentPart"
          }
        },
        {
          "type": "null"
        }
      ]
    },
    "name": {
      "type": "string"
    },
    "tool_call_id": {
      "type": "string"
    },
    "tool_calls": {
      "type": "array",
      "items": {
        "$ref": "#/components/schemas/ToolCall"
      }
    },
    "reasoning_content": {
      "type": [
        "string",
        "null"
      ],
      "description": "Reasoning text returned separately from the final answer."
    },
    "function_call": {
      "type": [
        "object",
        "null"
      ],
      "properties": {
        "name": {
          "type": [
            "string",
            "null"
          ]
        },
        "arguments": {
          "type": [
            "string",
            "null"
          ]
        }
      }
    }
  },
  "title": "MessageDelta",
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
