---
title: "OpenRouter — images in tool results and provider-native computer use"
source: https://openrouter.ai/docs/api_reference/responses/tool-calling
fetched: 2026-12-05
sources:
  - https://openrouter.ai/docs/api_reference/responses/tool-calling
  - https://openrouter.ai/docs/guides/features/tool-calling
  - https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/claude-5-5
  - https://openrouter.ai/docs/api/api-reference/chat/create-a-chat-completion
  - https://openrouter.ai/docs/api/api-reference/anthropic-messages/create-a-message
  - https://openrouter.ai/docs/api/api-reference/responses/create-a-response
---

> Источник: <https://openrouter.ai/docs/api_reference/responses/tool-calling>

Сборник страниц документации OpenRouter о картинках в результатах инструментов и о нативных инструментах computer use. Страницы 1–3 сохранены целиком (markdown-версии сайта, суффикс `.md`). Страница 4 — выдержки из трёх справочных страниц API (схемы OpenAPI): целиком они занимают около 30 тыс. строк, сохранены только схемы сообщений с результатом инструмента и инструмента computer use; номера строк оригинала указаны у каждой выдержки.

---

<!-- page 1 -->

**Страница 1. Responses API — Tool Calling** — <https://openrouter.ai/docs/api_reference/responses/tool-calling>

> ## Documentation Index
> Fetch the complete documentation index at: https://openrouter.ai/docs/llms.txt
> Use this file to discover all available pages before exploring further.

# Tool Calling

> Function calling and tool integration with the Responses API

The Responses API supports comprehensive tool calling capabilities, allowing models to call functions, execute tools in parallel, and handle complex multi-step workflows.

## Tool calling with the Agent SDK

The OpenRouter agent SDK (`@openrouter/agent` for TypeScript, `openrouter_agent` for Python) runs the whole tool-calling loop for you. You define a tool with a typed input schema and an `execute` function. The SDK sends the tool definition to the Responses API, runs your function when the model calls it, returns the result to the model as a `function_call_output`, and gives you the final answer.

You don't build `function_call` and `function_call_output` items by hand or manage the follow-up requests. The sections below show that manual protocol in case you need raw HTTP control.

```typescript title="TypeScript" lines theme={null}
import { OpenRouter } from '@openrouter/sdk';
import { callModel, tool } from '@openrouter/agent';
import { z } from 'zod';

const client = new OpenRouter({ apiKey: process.env.OPENROUTER_API_KEY });

const weatherTool = tool({
  name: 'get_weather',
  description: 'Get the current weather in a location',
  inputSchema: z.object({
    location: z.string().describe('The city and state, e.g. San Francisco, CA'),
    unit: z.enum(['celsius', 'fahrenheit']).optional(),
  }),
  execute: async ({ location, unit }) => ({
    location,
    temperature: unit === 'celsius' ? 22 : 72,
    unit: unit ?? 'fahrenheit',
    condition: 'sunny',
  }),
});

const result = callModel(client, {
  model: 'openai/gpt-4o-mini',
  input: 'What is the weather like in San Francisco?',
  tools: [weatherTool] as const,
});

// Tools are executed automatically; this is the model's final answer.
console.log(await result.getText());

```

```python title="Python" lines theme={null}
import asyncio
import os
from typing import Literal, Optional

from pydantic import BaseModel, Field
from openrouter_agent import OpenRouter, call_model, tool


class WeatherInput(BaseModel):
    location: str = Field(description="The city and state, e.g. San Francisco, CA")
    unit: Optional[Literal["celsius", "fahrenheit"]] = None


class WeatherOutput(BaseModel):
    location: str
    temperature: int
    unit: str
    condition: str


def get_weather(params: WeatherInput, ctx) -> WeatherOutput:
    unit = params.unit or "fahrenheit"
    return WeatherOutput(
        location=params.location,
        temperature=22 if unit == "celsius" else 72,
        unit=unit,
        condition="sunny",
    )


async def main() -> None:
    client = OpenRouter(api_key=os.environ["OPENROUTER_API_KEY"])

    weather_tool = tool(
        name="get_weather",
        description="Get the current weather in a location",
        input_schema=WeatherInput,
        output_schema=WeatherOutput,
        execute=get_weather,
    )

    result = call_model(
        client,
        {
            "model": "openai/gpt-4o",
            "input": "What is the weather like in San Francisco?",
            "tools": [weather_tool],
        },
    )

    # Tools are executed automatically; this is the model's final answer.
    print(await result.get_text())


asyncio.run(main())

```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
)

func getWeather(args string) map[string]any {
	var a struct {
		Location string `json:"location"`
		Unit     string `json:"unit"`
	}
	json.Unmarshal([]byte(args), &a)
	temp, unit := 72, "fahrenheit"
	if a.Unit == "celsius" {
		temp, unit = 22, "celsius"
	}
	return map[string]any{"location": a.Location, "temperature": temp, "unit": unit, "condition": "sunny"}
}

func main() {
	tools := []any{map[string]any{
		"type":        "function",
		"name":        "get_weather",
		"description": "Get the current weather in a location",
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"location": map[string]any{"type": "string", "description": "The city and state, e.g. San Francisco, CA"},
				"unit":     map[string]any{"type": "string", "enum": []string{"celsius", "fahrenheit"}},
			},
			"required": []string{"location"},
		},
	}}
	input := []any{map[string]any{"type": "message", "role": "user", "content": "What is the weather like in San Francisco?"}}

	// Loop until the model stops calling tools.
	for {
		body, _ := json.Marshal(map[string]any{"model": "openai/gpt-4o-mini", "input": input, "tools": tools})
		req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
		req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
		req.Header.Set("Content-Type", "application/json")
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			log.Fatal(err)
		}
		raw, _ := io.ReadAll(resp.Body)
		resp.Body.Close()
		if resp.StatusCode != http.StatusOK {
			log.Fatalf("%d: %s", resp.StatusCode, raw)
		}
		var out struct {
			Output []map[string]any `json:"output"`
		}
		if err := json.Unmarshal(raw, &out); err != nil {
			log.Fatal(err)
		}

		calls := 0
		for _, item := range out.Output {
			input = append(input, item)
			if item["type"] == "function_call" {
				calls++
				args, _ := item["arguments"].(string)
				result, _ := json.Marshal(getWeather(args))
				input = append(input, map[string]any{"type": "function_call_output", "call_id": item["call_id"], "output": string(result)})
			}
		}
		if calls > 0 {
			continue
		}

		// No more tool calls: print the model's final answer.
		for _, item := range out.Output {
			if item["type"] != "message" {
				continue
			}
			parts, _ := item["content"].([]any)
			for _, p := range parts {
				if part, ok := p.(map[string]any); ok && part["type"] == "output_text" {
					fmt.Println(part["text"])
				}
			}
		}
		return
	}
}

```

```bash title="cURL" lines theme={null}
#!/bin/bash
# Raw HTTP: run the tool-calling loop yourself against the Responses API.
TOOLS='[{"type":"function","name":"get_weather","description":"Get the current weather in a location","parameters":{"type":"object","properties":{"location":{"type":"string","description":"The city and state, e.g. San Francisco, CA"},"unit":{"type":"string","enum":["celsius","fahrenheit"]}},"required":["location"]}}]'
INPUT='[{"type":"message","role":"user","content":"What is the weather like in San Francisco?"}]'

respond() {
  curl -sS https://openrouter.ai/api/v1/responses \
    -H "Authorization: Bearer $OPENROUTER_API_KEY" \
    -H "Content-Type: application/json" \
    -d "$(jq -n --argjson input "$1" --argjson tools "$TOOLS" \
      '{model: "openai/gpt-4o-mini", input: $input, tools: $tools}')"
}

# 1. The model asks for the tool.
CALL=$(respond "$INPUT" | jq -c '[.output[] | select(.type == "function_call")][0]')

# 2. Run the tool locally.
RESULT=$(echo "$CALL" | jq -c '.arguments | fromjson | {location, temperature: (if .unit == "celsius" then 22 else 72 end), unit: (.unit // "fahrenheit"), condition: "sunny"}')

# 3. Send the function_call and its function_call_output back for the final answer.
NEXT=$(jq -n --argjson input "$INPUT" --argjson call "$CALL" --arg out "$RESULT" \
  '$input + [$call, {type: "function_call_output", call_id: $call.call_id, output: $out}]')
respond "$NEXT" | jq -r '.output[] | select(.type == "message") | .content[] | select(.type == "output_text") | .text'

```

```text title="Output" theme={null}
The weather in San Francisco, CA, is currently 72°F and sunny.
```

## How tool calling works under the hood

The rest of this page builds that loop by hand with raw Responses API requests: defining tools, reading `function_call` items, and sending `function_call_output` items back to the model.

### Basic Tool Definition

Define tools using the OpenAI function calling format:

```typescript title="TypeScript" expandable lines theme={null}
const weatherTool = {
  type: 'function' as const,
  name: 'get_weather',
  description: 'Get the current weather in a location',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      location: {
        type: 'string',
        description: 'The city and state, e.g. San Francisco, CA',
      },
      unit: {
        type: 'string',
        enum: ['celsius', 'fahrenheit'],
      },
    },
    required: ['location'],
  },
};

const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    'Authorization': `Bearer ${process.env.OPENROUTER_API_KEY}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: 'openai/gpt-4o-mini',
    input: [
      {
        type: 'message',
        role: 'user' as const,
        content: [
          {
            type: 'input_text',
            text: 'What is the weather in San Francisco?',
          },
        ],
      },
    ],
    tools: [weatherTool] as const,
    tool_choice: 'auto',
    max_output_tokens: 9000,
  }),
});

const result = await response.json();
console.log(JSON.stringify(result, null, 2));

```

```python title="Python" expandable lines theme={null}
import os
import json
import requests

weather_tool = {
    'type': 'function',
    'name': 'get_weather',
    'description': 'Get the current weather in a location',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'location': {
                'type': 'string',
                'description': 'The city and state, e.g. San Francisco, CA',
            },
            'unit': {
                'type': 'string',
                'enum': ['celsius', 'fahrenheit'],
            },
        },
        'required': ['location'],
    },
}

response = requests.post(
    'https://openrouter.ai/api/v1/responses',
    headers={
        'Authorization': f'Bearer {os.environ["OPENROUTER_API_KEY"]}',
        'Content-Type': 'application/json',
    },
    json={
        'model': 'openai/gpt-4o-mini',
        'input': [
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'What is the weather in San Francisco?',
                    },
                ],
            },
        ],
        'tools': [weather_tool],
        'tool_choice': 'auto',
        'max_output_tokens': 9000,
    }
)

result = response.json()
print(json.dumps(result, indent=2))

```

```bash title="cURL" expandable lines theme={null}
curl -X POST https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "openai/gpt-4o-mini",
    "input": [
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "What is the weather in San Francisco?"
          }
        ]
      }
    ],
    "tools": [
      {
        "type": "function",
        "name": "get_weather",
        "description": "Get the current weather in a location",
        "strict": null,
        "parameters": {
          "type": "object",
          "properties": {
            "location": {
              "type": "string",
              "description": "The city and state, e.g. San Francisco, CA"
            },
            "unit": {
              "type": "string",
              "enum": ["celsius", "fahrenheit"]
            }
          },
          "required": ["location"]
        }
      }
    ],
    "tool_choice": "auto",
    "max_output_tokens": 9000
  }'
```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
)

func main() {
	weatherTool := map[string]any{
		"type":        "function",
		"name":        "get_weather",
		"description": "Get the current weather in a location",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"location": map[string]any{
					"type":        "string",
					"description": "The city and state, e.g. San Francisco, CA",
				},
				"unit": map[string]any{
					"type": "string",
					"enum": []string{"celsius", "fahrenheit"},
				},
			},
			"required": []string{"location"},
		},
	}

	body, _ := json.Marshal(map[string]any{
		"model": "openai/gpt-4o-mini",
		"input": []any{
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "What is the weather in San Francisco?"},
				},
			},
		},
		"tools":             []any{weatherTool},
		"tool_choice":       "auto",
		"max_output_tokens": 9000,
	})

	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	data, _ := io.ReadAll(resp.Body)
	var out bytes.Buffer
	if err := json.Indent(&out, data, "", "  "); err != nil {
		fmt.Println(string(data))
		return
	}
	fmt.Println(out.String())
}

```

```text title="Output" theme={null}
{
  "id": "gen-1794947626-wfrC8WVOyUdKsBEDqJYy",
  "object": "response",
  "created_at": 1794947626,
  "model": "openai/gpt-4o-mini",
  "status": "completed",
  "completed_at": 1794947627,
  "output": [
    {
      "id": "fc_tmp_obdhb66hlx",
      "type": "function_call",
      "status": "completed",
      "call_id": "call_gtKR0Mt9UXdJJQmARAwfQVCg",
      "name": "get_weather",
      "arguments": "{\"location\":\"San Francisco, CA\"}"
    }
  ],
  "error": null,
  "incomplete_details": null,
  "access_programs": null,
  "tools": [
    {
      "type": "function",
      "name": "get_weather",
      "description": "Get the current weather in a location",
      "strict": null,
      "parameters": {
        "type": "object",
        "properties": {
          "location": {
            "type": "string",
            "description": "The city and state, e.g. San Francisco, CA"
          },
          "unit": {
            "type": "string",
            "enum": [
              "celsius",
              "fahrenheit"
            ]
          }
```

### Tool Choice Options

Control when and how tools are called:

| Tool Choice | Description |
| - | - |
| `auto` | Model decides whether to call tools |
| `none` | Model will not call any tools |
| `{type: 'function', name: 'tool_name'}` | Force specific tool call |

#### Force Specific Tool

```typescript title="TypeScript" expandable lines theme={null}
const weatherTool = {
  type: 'function',
  name: 'get_weather',
  description: 'Get the current weather in a location',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      location: {
        type: 'string',
        description: 'The city and state, e.g. San Francisco, CA',
      },
      unit: {
        type: 'string',
        enum: ['celsius', 'fahrenheit'],
      },
    },
    required: ['location'],
  },
};

const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    'Authorization': `Bearer ${process.env.OPENROUTER_API_KEY}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: 'openai/gpt-4o-mini',
    input: [
      {
        type: 'message',
        role: 'user',
        content: [
          {
            type: 'input_text',
            text: 'Hello, how are you?',
          },
        ],
      },
    ],
    tools: [weatherTool],
    tool_choice: { type: 'function', name: 'get_weather' },
    max_output_tokens: 9000,
  }),
});

const result = await response.json();
console.log(JSON.stringify(result, null, 2));

```

```python title="Python" expandable lines theme={null}
import json
import os

import requests

weather_tool = {
    'type': 'function',
    'name': 'get_weather',
    'description': 'Get the current weather in a location',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'location': {
                'type': 'string',
                'description': 'The city and state, e.g. San Francisco, CA',
            },
            'unit': {
                'type': 'string',
                'enum': ['celsius', 'fahrenheit'],
            },
        },
        'required': ['location'],
    },
}

response = requests.post(
    'https://openrouter.ai/api/v1/responses',
    headers={
        'Authorization': f'Bearer {os.environ["OPENROUTER_API_KEY"]}',
        'Content-Type': 'application/json',
    },
    json={
        'model': 'openai/gpt-4o-mini',
        'input': [
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'Hello, how are you?',
                    },
                ],
            },
        ],
        'tools': [weather_tool],
        'tool_choice': {'type': 'function', 'name': 'get_weather'},
        'max_output_tokens': 9000,
    }
)

result = response.json()
print(json.dumps(result, indent=2))

```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
)

func main() {
	weatherTool := map[string]any{
		"type":        "function",
		"name":        "get_weather",
		"description": "Get the current weather in a location",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"location": map[string]any{
					"type":        "string",
					"description": "The city and state, e.g. San Francisco, CA",
				},
				"unit": map[string]any{
					"type": "string",
					"enum": []string{"celsius", "fahrenheit"},
				},
			},
			"required": []string{"location"},
		},
	}

	body, _ := json.Marshal(map[string]any{
		"model": "openai/gpt-4o-mini",
		"input": []any{
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "Hello, how are you?"},
				},
			},
		},
		"tools":             []any{weatherTool},
		"tool_choice":       map[string]any{"type": "function", "name": "get_weather"},
		"max_output_tokens": 9000,
	})

	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	data, _ := io.ReadAll(resp.Body)
	var out bytes.Buffer
	if err := json.Indent(&out, data, "", "  "); err != nil {
		fmt.Println(string(data))
		return
	}
	fmt.Println(out.String())
}

```

```bash title="cURL" lines theme={null}
curl -X POST https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "openai/gpt-4o-mini",
    "input": [
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "Hello, how are you?"
          }
        ]
      }
    ],
    "tools": [
      {
        "type": "function",
        "name": "get_weather",
        "description": "Get the current weather in a location",
        "parameters": {
          "type": "object",
          "properties": { "location": { "type": "string" } },
          "required": ["location"]
        }
      }
    ],
    "tool_choice": { "type": "function", "name": "get_weather" },
    "max_output_tokens": 9000
  }'
```

```text title="Output" theme={null}
{
  "id": "gen-1795430705-UPhkMONZbKnoCZFS6sdX",
  "object": "response",
  "created_at": 1795430705,
  "model": "openai/gpt-4o-mini",
  "status": "completed",
  "completed_at": 1795430706,
  "output": [
    {
      "id": "fc_tmp_mbgdaaz47t",
      "type": "function_call",
      "status": "completed",
      "call_id": "call_YDB09y0YLJlEdjUMfQbMtc33",
      "name": "get_weather",
      "arguments": "{\"location\":\"San Francisco, CA\"}"
    }
  ],
  "error": null,
  "incomplete_details": null,
  "access_programs": null,
  "tools": [
    {
      "type": "function",
      "name": "get_weather",
      "description": "Get the current weather in a location",
      "strict": null,
      "parameters": {
        "type": "object",
        "properties": {
          "location": {
            "type": "string",
            "description": "The city and state, e.g. San Francisco, CA"
          },
          "unit": {
            "type": "string",
            "enum": [
              "celsius",
              "fahrenheit"
            ]
          }
```

#### Disable Tool Calling

```typescript title="TypeScript" expandable lines theme={null}
const weatherTool = {
  type: 'function',
  name: 'get_weather',
  description: 'Get the current weather in a location',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      location: {
        type: 'string',
        description: 'The city and state, e.g. San Francisco, CA',
      },
      unit: {
        type: 'string',
        enum: ['celsius', 'fahrenheit'],
      },
    },
    required: ['location'],
  },
};

const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    'Authorization': `Bearer ${process.env.OPENROUTER_API_KEY}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: 'openai/gpt-4o-mini',
    input: [
      {
        type: 'message',
        role: 'user',
        content: [
          {
            type: 'input_text',
            text: 'What is the weather in Paris?',
          },
        ],
      },
    ],
    tools: [weatherTool],
    tool_choice: 'none',
    max_output_tokens: 9000,
  }),
});

const result = await response.json();
console.log(JSON.stringify(result, null, 2));
```

```python title="Python" expandable lines theme={null}
import json
import os

import requests

weather_tool = {
    'type': 'function',
    'name': 'get_weather',
    'description': 'Get the current weather in a location',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'location': {
                'type': 'string',
                'description': 'The city and state, e.g. San Francisco, CA',
            },
            'unit': {
                'type': 'string',
                'enum': ['celsius', 'fahrenheit'],
            },
        },
        'required': ['location'],
    },
}

response = requests.post(
    'https://openrouter.ai/api/v1/responses',
    headers={
        'Authorization': f'Bearer {os.environ["OPENROUTER_API_KEY"]}',
        'Content-Type': 'application/json',
    },
    json={
        'model': 'openai/gpt-4o-mini',
        'input': [
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'What is the weather in Paris?',
                    },
                ],
            },
        ],
        'tools': [weather_tool],
        'tool_choice': 'none',
        'max_output_tokens': 9000,
    }
)

result = response.json()
print(json.dumps(result, indent=2))

```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
)

func main() {
	weatherTool := map[string]any{
		"type":        "function",
		"name":        "get_weather",
		"description": "Get the current weather in a location",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"location": map[string]any{
					"type":        "string",
					"description": "The city and state, e.g. San Francisco, CA",
				},
				"unit": map[string]any{
					"type": "string",
					"enum": []string{"celsius", "fahrenheit"},
				},
			},
			"required": []string{"location"},
		},
	}

	body, _ := json.Marshal(map[string]any{
		"model": "openai/gpt-4o-mini",
		"input": []any{
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "What is the weather in Paris?"},
				},
			},
		},
		"tools":             []any{weatherTool},
		"tool_choice":       "none",
		"max_output_tokens": 9000,
	})

	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	data, err := io.ReadAll(resp.Body)
	if err != nil {
		panic(err)
	}
	var pretty bytes.Buffer
	if err := json.Indent(&pretty, data, "", "  "); err != nil {
		fmt.Println(string(data))
		return
	}
	fmt.Println(pretty.String())
}

```

```bash title="cURL" lines theme={null}
curl -X POST https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "openai/gpt-4o-mini",
    "input": [
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "What is the weather in Paris?"
          }
        ]
      }
    ],
    "tools": [
      {
        "type": "function",
        "name": "get_weather",
        "description": "Get the current weather in a location",
        "parameters": {
          "type": "object",
          "properties": { "location": { "type": "string" } },
          "required": ["location"]
        }
      }
    ],
    "tool_choice": "none",
    "max_output_tokens": 9000
  }'
```

```text title="Output" theme={null}
{
  "id": "gen-1795430793-xeP21XdFdNTiudUpkvre",
  "object": "response",
  "created_at": 1795430793,
  "model": "openai/gpt-4o-mini",
  "status": "completed",
  "completed_at": 1795430794,
  "output": [
    {
      "id": "msg_tmp_xp5n13ibztm",
      "type": "message",
      "role": "assistant",
      "status": "completed",
      "content": [
        {
          "type": "output_text",
          "text": "I'm unable to provide real-time weather updates. For the most accurate and current weather information in Paris or any other location, I recommend checking a reliable weather website or app.",
          "annotations": [],
          "logprobs": []
        }
      ]
    }
  ],
  "error": null,
  "incomplete_details": null,
  "access_programs": null,
  "tools": [
    {
      "type": "function",
      "name": "get_weather",
      "description": "Get the current weather in a location",
      "strict": null,
      "parameters": {
        "type": "object",
        "properties": {
          "location": {
            "type": "string",
            "description": "The city and state, e.g. San Francisco, CA"
          },
          "unit": {
```

### Multiple Tools

Define multiple tools for complex workflows:

```typescript title="TypeScript" expandable lines theme={null}
const weatherTool = {
  type: 'function' as const,
  name: 'get_weather',
  description: 'Get the current weather in a location',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      location: {
        type: 'string',
        description: 'The city and state, e.g. San Francisco, CA',
      },
      unit: {
        type: 'string',
        enum: ['celsius', 'fahrenheit'],
      },
    },
    required: ['location'],
  },
};

const calculatorTool = {
  type: 'function' as const,
  name: 'calculate',
  description: 'Perform mathematical calculations',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      expression: {
        type: 'string',
        description: 'The mathematical expression to evaluate',
      },
    },
    required: ['expression'],
  },
};

const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    'Authorization': `Bearer ${process.env.OPENROUTER_API_KEY}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: 'openai/gpt-4o-mini',
    input: [
      {
        type: 'message',
        role: 'user' as const,
        content: [
          {
            type: 'input_text',
            text: 'What is 25 * 4?',
          },
        ],
      },
    ],
    tools: [weatherTool, calculatorTool],
    tool_choice: 'auto',
    max_output_tokens: 9000,
  }),
});

const result = await response.json();
console.log(JSON.stringify(result, null, 2));

```

```python title="Python" expandable lines theme={null}
import json
import os

import requests

weather_tool = {
    'type': 'function',
    'name': 'get_weather',
    'description': 'Get the current weather in a location',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'location': {
                'type': 'string',
                'description': 'The city and state, e.g. San Francisco, CA',
            },
            'unit': {
                'type': 'string',
                'enum': ['celsius', 'fahrenheit'],
            },
        },
        'required': ['location'],
    },
}

calculator_tool = {
    'type': 'function',
    'name': 'calculate',
    'description': 'Perform mathematical calculations',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'expression': {
                'type': 'string',
                'description': 'The mathematical expression to evaluate',
            },
        },
        'required': ['expression'],
    },
}

response = requests.post(
    'https://openrouter.ai/api/v1/responses',
    headers={
        'Authorization': f'Bearer {os.environ["OPENROUTER_API_KEY"]}',
        'Content-Type': 'application/json',
    },
    json={
        'model': 'openai/gpt-4o-mini',
        'input': [
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'What is 25 * 4?',
                    },
                ],
            },
        ],
        'tools': [weather_tool, calculator_tool],
        'tool_choice': 'auto',
        'max_output_tokens': 9000,
    }
)

result = response.json()
print(json.dumps(result, indent=2))

```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
)

func main() {
	weatherTool := map[string]any{
		"type":        "function",
		"name":        "get_weather",
		"description": "Get the current weather in a location",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"location": map[string]any{
					"type":        "string",
					"description": "The city and state, e.g. San Francisco, CA",
				},
				"unit": map[string]any{
					"type": "string",
					"enum": []string{"celsius", "fahrenheit"},
				},
			},
			"required": []string{"location"},
		},
	}

	calculatorTool := map[string]any{
		"type":        "function",
		"name":        "calculate",
		"description": "Perform mathematical calculations",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"expression": map[string]any{
					"type":        "string",
					"description": "The mathematical expression to evaluate",
				},
			},
			"required": []string{"expression"},
		},
	}

	body, _ := json.Marshal(map[string]any{
		"model": "openai/gpt-4o-mini",
		"input": []any{
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "What is 25 * 4?"},
				},
			},
		},
		"tools":             []any{weatherTool, calculatorTool},
		"tool_choice":       "auto",
		"max_output_tokens": 9000,
	})

	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	data, _ := io.ReadAll(resp.Body)
	var out bytes.Buffer
	if err := json.Indent(&out, data, "", "  "); err != nil {
		fmt.Println(string(data))
		return
	}
	fmt.Println(out.String())
}

```

```bash title="cURL" lines theme={null}
curl -X POST https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "openai/gpt-4o-mini",
    "input": [
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "What is 25 * 4?"
          }
        ]
      }
    ],
    "tools": [
      {
        "type": "function",
        "name": "get_weather",
        "description": "Get the current weather in a location",
        "strict": null,
        "parameters": {
          "type": "object",
          "properties": {
            "location": {
              "type": "string",
              "description": "The city and state, e.g. San Francisco, CA"
            },
            "unit": {
              "type": "string",
              "enum": ["celsius", "fahrenheit"]
            }
          },
          "required": ["location"]
        }
      },
      {
        "type": "function",
        "name": "calculate",
        "description": "Perform mathematical calculations",
        "strict": null,
        "parameters": {
          "type": "object",
          "properties": {
            "expression": {
              "type": "string",
              "description": "The mathematical expression to evaluate"
            }
          },
          "required": ["expression"]
        }
      }
    ],
    "tool_choice": "auto",
    "max_output_tokens": 9000
  }'

```

```text title="Output" theme={null}
{
  "id": "gen-1794947916-JqitACgZxVM6a051leDL",
  "object": "response",
  "created_at": 1794947916,
  "model": "openai/gpt-4o-mini",
  "status": "completed",
  "completed_at": 1794947916,
  "output": [
    {
      "id": "fc_tmp_84h9i390srq",
      "type": "function_call",
      "status": "completed",
      "call_id": "call_njcjjHkGCOfs99rVDKYW3Xs9",
      "name": "calculate",
      "arguments": "{\"expression\":\"25 * 4\"}"
    }
  ],
  "error": null,
  "incomplete_details": null,
  "access_programs": null,
  "tools": [
    {
      "type": "function",
      "name": "get_weather",
      "description": "Get the current weather in a location",
      "strict": null,
      "parameters": {
        "type": "object",
        "properties": {
          "location": {
            "type": "string",
            "description": "The city and state, e.g. San Francisco, CA"
          },
          "unit": {
            "type": "string",
            "enum": [
              "celsius",
              "fahrenheit"
            ]
          }
```

### Parallel Tool Calls

The API supports parallel execution of multiple tools:

```typescript title="TypeScript" expandable lines theme={null}
const weatherTool = {
  type: 'function' as const,
  name: 'get_weather',
  description: 'Get the current weather in a location',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      location: {
        type: 'string',
        description: 'The city and state, e.g. San Francisco, CA',
      },
      unit: {
        type: 'string',
        enum: ['celsius', 'fahrenheit'],
      },
    },
    required: ['location'],
  },
};

const calculatorTool = {
  type: 'function' as const,
  name: 'calculate',
  description: 'Perform mathematical calculations',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      expression: {
        type: 'string',
        description: 'The mathematical expression to evaluate',
      },
    },
    required: ['expression'],
  },
};

const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    'Authorization': `Bearer ${process.env.OPENROUTER_API_KEY}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: 'openai/gpt-4o-mini',
    input: [
      {
        type: 'message',
        role: 'user' as const,
        content: [
          {
            type: 'input_text',
            text: 'Calculate 10*5 and also tell me the weather in Miami',
          },
        ],
      },
    ],
    tools: [weatherTool, calculatorTool],
    tool_choice: 'auto',
    max_output_tokens: 9000,
  }),
});

const result = await response.json();
console.log(JSON.stringify(result, null, 2));

```

```python title="Python" expandable lines theme={null}
import os
import json
import requests

weather_tool = {
    'type': 'function',
    'name': 'get_weather',
    'description': 'Get the current weather in a location',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'location': {
                'type': 'string',
                'description': 'The city and state, e.g. San Francisco, CA',
            },
            'unit': {
                'type': 'string',
                'enum': ['celsius', 'fahrenheit'],
            },
        },
        'required': ['location'],
    },
}

calculator_tool = {
    'type': 'function',
    'name': 'calculate',
    'description': 'Perform mathematical calculations',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'expression': {
                'type': 'string',
                'description': 'The mathematical expression to evaluate',
            },
        },
        'required': ['expression'],
    },
}

response = requests.post(
    'https://openrouter.ai/api/v1/responses',
    headers={
        'Authorization': f'Bearer {os.environ["OPENROUTER_API_KEY"]}',
        'Content-Type': 'application/json',
    },
    json={
        'model': 'openai/gpt-4o-mini',
        'input': [
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'Calculate 10*5 and also tell me the weather in Miami',
                    },
                ],
            },
        ],
        'tools': [weather_tool, calculator_tool],
        'tool_choice': 'auto',
        'max_output_tokens': 9000,
    }
)

result = response.json()
print(json.dumps(result, indent=2))

```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
)

func main() {
	weatherTool := map[string]any{
		"type":        "function",
		"name":        "get_weather",
		"description": "Get the current weather in a location",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"location": map[string]any{
					"type":        "string",
					"description": "The city and state, e.g. San Francisco, CA",
				},
				"unit": map[string]any{
					"type": "string",
					"enum": []string{"celsius", "fahrenheit"},
				},
			},
			"required": []string{"location"},
		},
	}

	calculatorTool := map[string]any{
		"type":        "function",
		"name":        "calculate",
		"description": "Perform mathematical calculations",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"expression": map[string]any{
					"type":        "string",
					"description": "The mathematical expression to evaluate",
				},
			},
			"required": []string{"expression"},
		},
	}

	body, _ := json.Marshal(map[string]any{
		"model": "openai/gpt-4o-mini",
		"input": []any{
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "Calculate 10*5 and also tell me the weather in Miami"},
				},
			},
		},
		"tools":             []any{weatherTool, calculatorTool},
		"tool_choice":       "auto",
		"max_output_tokens": 9000,
	})

	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	data, _ := io.ReadAll(resp.Body)
	var out bytes.Buffer
	if err := json.Indent(&out, data, "", "  "); err != nil {
		fmt.Println(string(data))
		return
	}
	fmt.Println(out.String())
}

```

```bash title="cURL" lines theme={null}
curl -X POST https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "openai/gpt-4o-mini",
    "input": [
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "Calculate 10*5 and also tell me the weather in Miami"
          }
        ]
      }
    ],
    "tools": [
      {
        "type": "function",
        "name": "get_weather",
        "description": "Get the current weather in a location",
        "strict": null,
        "parameters": {
          "type": "object",
          "properties": {
            "location": {
              "type": "string",
              "description": "The city and state, e.g. San Francisco, CA"
            },
            "unit": {
              "type": "string",
              "enum": ["celsius", "fahrenheit"]
            }
          },
          "required": ["location"]
        }
      },
      {
        "type": "function",
        "name": "calculate",
        "description": "Perform mathematical calculations",
        "strict": null,
        "parameters": {
          "type": "object",
          "properties": {
            "expression": {
              "type": "string",
              "description": "The mathematical expression to evaluate"
            }
          },
          "required": ["expression"]
        }
      }
    ],
    "tool_choice": "auto",
    "max_output_tokens": 9000
  }'

```

```text title="Output" theme={null}
{
  "id": "gen-1794948028-pOJsgjWbBhVMri9oSatO",
  "object": "response",
  "created_at": 1794948028,
  "model": "openai/gpt-4o-mini",
  "status": "completed",
  "completed_at": 1794948030,
  "output": [
    {
      "id": "fc_tmp_4bzk69qn9xw",
      "type": "function_call",
      "status": "completed",
      "call_id": "call_ls7QxqPyMXCm0EGZyUTsvqpd",
      "name": "calculate",
      "arguments": "{\"expression\": \"10*5\"}"
    },
    {
      "id": "fc_tmp_wv729ikcrq",
      "type": "function_call",
      "status": "completed",
      "call_id": "call_tyhKhpubo7N6m4YVBvg0g8Kg",
      "name": "get_weather",
      "arguments": "{\"location\": \"Miami, FL\"}"
    }
  ],
  "error": null,
  "incomplete_details": null,
  "access_programs": null,
  "tools": [
    {
      "type": "function",
      "name": "get_weather",
      "description": "Get the current weather in a location",
      "strict": null,
      "parameters": {
        "type": "object",
        "properties": {
          "location": {
            "type": "string",
            "description": "The city and state, e.g. San Francisco, CA"
```

### Tool Call Response

When tools are called, the response includes function call information:

```json expandable lines theme={null}
{
  "id": "resp_1234567890",
  "object": "response",
  "created_at": 1234567890,
  "model": "openai/o4-mini",
  "output": [
    {
      "type": "function_call",
      "id": "fc_abc123",
      "call_id": "call_xyz789",
      "name": "get_weather",
      "arguments": "{\"location\":\"San Francisco, CA\"}"
    }
  ],
  "usage": {
    "input_tokens": 45,
    "output_tokens": 25,
    "total_tokens": 70
  },
  "status": "completed"
}
```

### Tool Responses in Conversation

Include tool responses in follow-up requests:

```typescript title="TypeScript" expandable lines theme={null}
const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    'Authorization': `Bearer ${process.env.OPENROUTER_API_KEY}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: 'openai/gpt-4o-mini',
    input: [
      {
        type: 'message',
        role: 'user' as const,
        content: [
          {
            type: 'input_text',
            text: 'What is the weather in Boston?',
          },
        ],
      },
      {
        type: 'function_call',
        id: 'fc_1',
        call_id: 'call_123',
        name: 'get_weather',
        arguments: JSON.stringify({ location: 'Boston, MA' }),
      },
      {
        type: 'function_call_output',
        id: 'fc_output_1',
        call_id: 'call_123',
        output: JSON.stringify({ temperature: '72°F', condition: 'Sunny' }),
      },
      {
        type: 'message',
        role: 'assistant',
        id: 'msg_abc123',
        status: 'completed',
        content: [
          {
            type: 'output_text',
            text: 'The weather in Boston is currently 72°F and sunny. This looks like perfect weather for a picnic!',
            annotations: []
          }
        ]
      },
      {
        type: 'message',
        role: 'user' as const,
        content: [
          {
            type: 'input_text',
            text: 'Is that good weather for a picnic?',
          },
        ],
      },
    ],
    max_output_tokens: 9000,
  }),
});

const result = await response.json();
console.log(JSON.stringify(result, null, 2));
```

```python title="Python" expandable lines theme={null}
import os
import json
import requests

response = requests.post(
    'https://openrouter.ai/api/v1/responses',
    headers={
        'Authorization': f'Bearer {os.environ["OPENROUTER_API_KEY"]}',
        'Content-Type': 'application/json',
    },
    json={
        'model': 'openai/gpt-4o-mini',
        'input': [
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'What is the weather in Boston?',
                    },
                ],
            },
            {
                'type': 'function_call',
                'id': 'fc_1',
                'call_id': 'call_123',
                'name': 'get_weather',
                'arguments': '{"location": "Boston, MA"}',
            },
            {
                'type': 'function_call_output',
                'id': 'fc_output_1',
                'call_id': 'call_123',
                'output': '{"temperature": "72°F", "condition": "Sunny"}',
            },
            {
                'type': 'message',
                'role': 'assistant',
                'id': 'msg_abc123',
                'status': 'completed',
                'content': [
                    {
                        'type': 'output_text',
                        'text': 'The weather in Boston is currently 72°F and sunny. This looks like perfect weather for a picnic!',
                        'annotations': []
                    }
                ]
            },
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'Is that good weather for a picnic?',
                    },
                ],
            },
        ],
        'max_output_tokens': 9000,
    }
)

result = response.json()
print(json.dumps(result, indent=2))

```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
)

func main() {
	body, _ := json.Marshal(map[string]any{
		"model": "openai/gpt-4o-mini",
		"input": []any{
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "What is the weather in Boston?"},
				},
			},
			map[string]any{
				"type":      "function_call",
				"id":        "fc_1",
				"call_id":   "call_123",
				"name":      "get_weather",
				"arguments": `{"location":"Boston, MA"}`,
			},
			map[string]any{
				"type":    "function_call_output",
				"id":      "fc_output_1",
				"call_id": "call_123",
				"output":  `{"temperature":"72°F","condition":"Sunny"}`,
			},
			map[string]any{
				"type":   "message",
				"role":   "assistant",
				"id":     "msg_abc123",
				"status": "completed",
				"content": []any{
					map[string]any{
						"type":        "output_text",
						"text":        "The weather in Boston is currently 72°F and sunny. This looks like perfect weather for a picnic!",
						"annotations": []any{},
					},
				},
			},
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "Is that good weather for a picnic?"},
				},
			},
		},
		"max_output_tokens": 9000,
	})

	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	data, _ := io.ReadAll(resp.Body)
	var out bytes.Buffer
	if err := json.Indent(&out, data, "", "  "); err != nil {
		fmt.Println(string(data))
		return
	}
	fmt.Println(out.String())
}

```

```bash title="cURL" lines theme={null}
curl -X POST https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "openai/gpt-4o-mini",
    "input": [
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "What is the weather in Boston?"
          }
        ]
      },
      {
        "type": "function_call",
        "id": "fc_1",
        "call_id": "call_123",
        "name": "get_weather",
        "arguments": "{\"location\":\"Boston, MA\"}"
      },
      {
        "type": "function_call_output",
        "id": "fc_output_1",
        "call_id": "call_123",
        "output": "{\"temperature\":\"72°F\",\"condition\":\"Sunny\"}"
      },
      {
        "type": "message",
        "role": "assistant",
        "id": "msg_abc123",
        "status": "completed",
        "content": [
          {
            "type": "output_text",
            "text": "The weather in Boston is currently 72°F and sunny. This looks like perfect weather for a picnic!",
            "annotations": []
          }
        ]
      },
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "Is that good weather for a picnic?"
          }
        ]
      }
    ],
    "max_output_tokens": 9000
  }'
```

```text title="Output" theme={null}
{
  "id": "gen-1794948128-fwzhtqjBeTidFyD55QW5",
  "object": "response",
  "created_at": 1794948128,
  "model": "openai/gpt-4o-mini",
  "status": "completed",
  "completed_at": 1794948130,
  "output": [
    {
      "id": "msg_tmp_opeouv3gaa",
      "type": "message",
      "role": "assistant",
      "status": "completed",
      "content": [
        {
          "type": "output_text",
          "text": "Yes, 72°F and sunny is typically considered great weather for a picnic! It's warm but not too hot, and the sunshine makes for a pleasant outdoor experience. Just be sure to bring some sunscreen and stay hydrated!",
          "annotations": [],
          "logprobs": []
        }
      ]
    }
  ],
  "error": null,
  "incomplete_details": null,
  "access_programs": null,
  "tools": [],
  "tool_choice": "auto",
  "parallel_tool_calls": true,
  "max_output_tokens": 9000,
  "temperature": 1,
  "top_p": 1,
  "presence_penalty": 0,
  "frequency_penalty": 0,
  "top_logprobs": 0,
  "max_tool_calls": null,
  "metadata": {},
  "background": false,
  "previous_response_id": null,
  "service_tier": "default",
```

> [!NOTE]
>
> **Optional Field**
>
> The `id` field is optional for `function_call_output` objects. Only `type`, `call_id`, and `output` are required — `call_id` is what pairs the output with its originating `function_call`. The examples above include `id` for completeness, but you can safely omit it.

#### Multimodal tool outputs

`function_call_output.output` accepts either a string or an array of input content parts (`input_text`, `input_image`, `input_file`) — the same shape as user-message content. Use the array form to return images or files from a tool; the non-text parts are only forwarded to supported multimodal models.

```json lines theme={null}
{
  "type": "function_call_output",
  "call_id": "call_123",
  "output": [
    {
      "type": "input_text",
      "text": "{\"results\":[{\"title\":\"Golden Gate Bridge\"}]}"
    },
    {
      "type": "input_image",
      "image_url": "https://example.com/image.jpg"
    }
  ]
}
```

### Streaming Tool Calls

Monitor tool calls in real-time with streaming:

```typescript title="TypeScript" expandable lines theme={null}
const weatherTool = {
  type: 'function' as const,
  name: 'get_weather',
  description: 'Get the current weather in a given location',
  strict: null,
  parameters: {
    type: 'object',
    properties: {
      location: {
        type: 'string',
        description: 'The city and state, e.g. San Francisco, CA',
      },
      unit: {
        type: 'string',
        enum: ['celsius', 'fahrenheit'],
      },
    },
    required: ['location'],
  },
};

const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    'Authorization': `Bearer ${process.env.OPENROUTER_API_KEY}`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: 'openai/gpt-4o-mini',
    input: [
      {
        type: 'message',
        role: 'user' as const,
        content: [
          {
            type: 'input_text',
            text: 'What is the weather like in Tokyo, Japan? Please check the weather.',
          },
        ],
      },
    ],
    tools: [weatherTool] as const,
    tool_choice: 'auto',
    stream: true,
    max_output_tokens: 9000,
  }),
});

const reader = response.body!.getReader();
const decoder = new TextDecoder();
let buffer = '';

stream: while (true) {
  const { done, value } = await reader.read();
  if (done) break;

  buffer += decoder.decode(value, { stream: true });
  const lines = buffer.split('\n');
  buffer = lines.pop() ?? '';

  for (const line of lines) {
    if (line.startsWith('data: ')) {
      const data = line.slice(6);
      if (data === '[DONE]') break stream;

      try {
        const parsed = JSON.parse(data);
        if (parsed.type === 'response.output_item.added' &&
            parsed.item?.type === 'function_call') {
          console.log('Function call:', parsed.item.name);
        }
        if (parsed.type === 'response.function_call_arguments.done') {
          console.log('Arguments:', parsed.arguments);
        }
        if (parsed.type === 'response.output_text.delta') {
          process.stdout.write(parsed.delta);
        }
        if (parsed.type === 'response.completed') {
          console.log('\nResponse completed with status:', parsed.response?.status);
        }
      } catch (e) {
        // Skip invalid JSON
      }
    }
  }
}

```

```python title="Python" expandable lines theme={null}
import os
import requests
import json

weather_tool = {
    'type': 'function',
    'name': 'get_weather',
    'description': 'Get the current weather in a given location',
    'strict': None,
    'parameters': {
        'type': 'object',
        'properties': {
            'location': {
                'type': 'string',
                'description': 'The city and state, e.g. San Francisco, CA',
            },
            'unit': {
                'type': 'string',
                'enum': ['celsius', 'fahrenheit'],
            },
        },
        'required': ['location'],
    },
}

response = requests.post(
    'https://openrouter.ai/api/v1/responses',
    headers={
        'Authorization': f'Bearer {os.environ["OPENROUTER_API_KEY"]}',
        'Content-Type': 'application/json',
    },
    json={
        'model': 'openai/gpt-4o-mini',
        'input': [
            {
                'type': 'message',
                'role': 'user',
                'content': [
                    {
                        'type': 'input_text',
                        'text': 'What is the weather like in Tokyo, Japan? Please check the weather.',
                    },
                ],
            },
        ],
        'tools': [weather_tool],
        'tool_choice': 'auto',
        'stream': True,
        'max_output_tokens': 9000,
    },
    stream=True
)

for line in response.iter_lines(decode_unicode=True):
    if line:
        line_str = line if isinstance(line, str) else line.decode('utf-8')
        if line_str.startswith('data: '):
            data = line_str[6:]
            if data == '[DONE]':
                break
            try:
                parsed = json.loads(data)
                if (parsed.get('type') == 'response.output_item.added' and
                    parsed.get('item', {}).get('type') == 'function_call'):
                    print(f"Function call: {parsed['item']['name']}")
                if parsed.get('type') == 'response.function_call_arguments.done':
                    print(f"Arguments: {parsed.get('arguments', '')}")
                if parsed.get('type') == 'response.output_text.delta':
                    print(parsed.get('delta', ''), end='', flush=True)
                if parsed.get('type') == 'response.completed':
                    print(f"\nResponse completed with status: {parsed.get('response', {}).get('status')}")
            except json.JSONDecodeError:
                continue

```

```go title="Go" lines theme={null}
package main

import (
	"bufio"
	"bytes"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"strings"
)

func main() {
	weatherTool := map[string]any{
		"type":        "function",
		"name":        "get_weather",
		"description": "Get the current weather in a given location",
		"strict":      nil,
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"location": map[string]any{
					"type":        "string",
					"description": "The city and state, e.g. San Francisco, CA",
				},
				"unit": map[string]any{
					"type": "string",
					"enum": []string{"celsius", "fahrenheit"},
				},
			},
			"required": []string{"location"},
		},
	}

	body, _ := json.Marshal(map[string]any{
		"model": "openai/gpt-4o-mini",
		"input": []any{
			map[string]any{
				"type": "message",
				"role": "user",
				"content": []any{
					map[string]any{"type": "input_text", "text": "What is the weather like in Tokyo, Japan? Please check the weather."},
				},
			},
		},
		"tools":             []any{weatherTool},
		"tool_choice":       "auto",
		"stream":            true,
		"max_output_tokens": 9000,
	})

	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	scanner := bufio.NewScanner(resp.Body)
	scanner.Buffer(make([]byte, 1024*1024), 1024*1024)
	for scanner.Scan() {
		line := scanner.Text()
		if !strings.HasPrefix(line, "data: ") {
			continue
		}
		data := strings.TrimPrefix(line, "data: ")
		if data == "[DONE]" {
			break
		}

		var parsed struct {
			Type      string `json:"type"`
			Delta     string `json:"delta"`
			Arguments string `json:"arguments"`
			Item      *struct {
				Type string `json:"type"`
				Name string `json:"name"`
			} `json:"item"`
			Response *struct {
				Status string `json:"status"`
			} `json:"response"`
		}
		if err := json.Unmarshal([]byte(data), &parsed); err != nil {
			continue // Skip invalid JSON
		}

		switch parsed.Type {
		case "response.output_item.added":
			if parsed.Item != nil && parsed.Item.Type == "function_call" {
				fmt.Println("Function call:", parsed.Item.Name)
			}
		case "response.function_call_arguments.done":
			fmt.Println("Arguments:", parsed.Arguments)
		case "response.output_text.delta":
			fmt.Print(parsed.Delta)
		case "response.completed":
			status := ""
			if parsed.Response != nil {
				status = parsed.Response.Status
			}
			fmt.Println("\nResponse completed with status:", status)
		}
	}
}

```

```bash title="cURL" lines theme={null}
curl -sN https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "model": "openai/gpt-4o-mini",
    "input": [
      {
        "type": "message",
        "role": "user",
        "content": [
          {
            "type": "input_text",
            "text": "What is the weather like in Tokyo, Japan? Please check the weather."
          }
        ]
      }
    ],
    "tools": [
      {
        "type": "function",
        "name": "get_weather",
        "description": "Get the current weather in a given location",
        "strict": null,
        "parameters": {
          "type": "object",
          "properties": {
            "location": {
              "type": "string",
              "description": "The city and state, e.g. San Francisco, CA"
            },
            "unit": {
              "type": "string",
              "enum": ["celsius", "fahrenheit"]
            }
          },
          "required": ["location"]
        }
      }
    ],
    "tool_choice": "auto",
    "stream": true,
    "max_output_tokens": 9000
  }' | sed -n 's/^data: //p' | jq -rjR --unbuffered 'fromjson? |
    if .type == "response.output_item.added" and .item.type == "function_call" then "Function call: \(.item.name)\n"
    elif .type == "response.function_call_arguments.done" then "Arguments: \(.arguments)\n"
    elif .type == "response.output_text.delta" then .delta
    elif .type == "response.completed" then "\nResponse completed with status: \(.response.status)\n"
    else empty end'

```

```text title="Output" theme={null}
Function call: get_weather
Arguments: {"location":"Tokyo, Japan"}

Response completed with status: completed
```

### Tool Validation

Ensure tool calls have proper structure:

```json lines theme={null}
{
  "type": "function_call",
  "id": "fc_abc123",
  "call_id": "call_xyz789",
  "name": "get_weather",
  "arguments": "{\"location\":\"Seattle, WA\"}"
}
```

Required fields:

* `type`: Always "function\_call"
* `id`: Unique identifier for the function call object
* `name`: Function name matching tool definition
* `arguments`: Valid JSON string with function parameters
* `call_id`: Unique identifier for the call

### Best Practices

1. **Clear descriptions**: Provide detailed function descriptions and parameter explanations
2. **Proper schemas**: Use valid JSON Schema for parameters
3. **Error handling**: Handle cases where tools might not be called
4. **Parallel execution**: Design tools to work independently when possible
5. **Conversation flow**: Include tool responses in follow-up requests for context

### Next Steps

* Learn about [Web Search](https://openrouter.ai/docs/api_reference/responses/web-search.md) integration
* Explore [Reasoning](https://openrouter.ai/docs/api_reference/responses/reasoning.md) with tools
* Review [Basic Usage](https://openrouter.ai/docs/api_reference/responses/basic-usage.md) fundamentals


---

<!-- page 2 -->

**Страница 2. Client Tools** — <https://openrouter.ai/docs/guides/features/tool-calling>

> ## Documentation Index
> Fetch the complete documentation index at: https://openrouter.ai/docs/llms.txt
> Use this file to discover all available pages before exploring further.

# Client Tools

> Use client tools in your prompts

Tool calls (also known as function calls) give an LLM access to external tools. The LLM does not call the tools directly. Instead, it suggests the tool to call. The user then calls the tool separately and provides the results back to the LLM. Finally, the LLM formats the response into an answer to the user's original question.

OpenRouter standardizes the tool calling interface across models and providers, making it easy to integrate external tools with any supported model.

**Supported Models**: You can find models that support tool calling by filtering on [openrouter.ai/models?supported\_parameters=tools](https://openrouter.ai/models?supported_parameters=tools).

If you prefer to learn from a full end-to-end example, keep reading.

## Tool calling with the Agent SDK

The OpenRouter Agent SDK (`@openrouter/agent` for TypeScript, `openrouter_agent` for Python) runs the tool-calling loop for you. You define a tool with a name, description, input schema, and an `execute` function. When the model requests the tool, the SDK validates the arguments, runs your function, sends the result back to the model, and repeats until the model gives a final answer.

You don't need to append output items, match tool call IDs, or write your own agentic loop. The example below uses the same Project Gutenberg book search tool as the rest of this page.

```typescript title="TypeScript" lines theme={null}
import { OpenRouter } from '@openrouter/sdk';
import { callModel, tool } from '@openrouter/agent';
import { z } from 'zod';

const openRouter = new OpenRouter({ apiKey: process.env.OPENROUTER_API_KEY });

const searchGutenbergBooks = tool({
  name: 'searchGutenbergBooks',
  description:
    'Search for books in the Project Gutenberg library based on specified search terms',
  inputSchema: z.object({
    search_terms: z
      .array(z.string())
      .describe("List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)"),
  }),
  execute: async ({ search_terms }) => {
    const query = encodeURIComponent(search_terms.join(' '));
    const response = await fetch(`https://gutendex.com/books?search=${query}`);
    const data = (await response.json()) as {
      results: { id: number; title: string; authors: { name: string }[] }[];
    };
    return data.results.map((book) => ({
      id: book.id,
      title: book.title,
      authors: book.authors.map((author) => ({ name: author.name })),
    }));
  },
});

const result = callModel(openRouter, {
  model: 'google/gemini-3-flash-preview',
  instructions: 'You are a helpful assistant.',
  input: 'What are the titles of some James Joyce books?',
  tools: [searchGutenbergBooks] as const,
});

// The SDK runs the tool and sends the results back to the model
console.log(await result.getText());

```

```python title="Python" lines theme={null}
import asyncio
import os

import httpx
from pydantic import BaseModel, Field
from openrouter_agent import OpenRouter, call_model, tool


class SearchInput(BaseModel):
    search_terms: list[str] = Field(
        description="List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)"
    )


class Author(BaseModel):
    name: str


class Book(BaseModel):
    id: int
    title: str
    authors: list[Author]


class SearchOutput(BaseModel):
    books: list[Book]


def search_gutenberg_books(params: SearchInput, ctx) -> SearchOutput:
    response = httpx.get(
        "https://gutendex.com/books",
        params={"search": " ".join(params.search_terms)},
        timeout=30,
    )
    data = response.json()
    return SearchOutput(
        books=[
            Book(
                id=book["id"],
                title=book["title"],
                authors=[Author(name=a["name"]) for a in book["authors"]],
            )
            for book in data["results"]
        ]
    )


async def main() -> None:
    client = OpenRouter(api_key=os.environ["OPENROUTER_API_KEY"])

    search_tool = tool(
        name="searchGutenbergBooks",
        description="Search for books in the Project Gutenberg library based on specified search terms",
        input_schema=SearchInput,
        output_schema=SearchOutput,
        execute=search_gutenberg_books,
    )

    result = call_model(
        client,
        {
            "model": "google/gemini-3-flash-preview",
            "instructions": "You are a helpful assistant.",
            "input": "What are the titles of some James Joyce books?",
            "tools": [search_tool],
        },
    )

    # The SDK runs the tool and sends the results back to the model
    print(await result.get_text())


asyncio.run(main())

```

```go title="Go" lines theme={null}
package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/url"
	"os"
	"strings"
)

func searchGutenbergBooks(searchTerms []string) any {
	resp, err := http.Get("https://gutendex.com/books?search=" + url.QueryEscape(strings.Join(searchTerms, " ")))
	if err != nil {
		return map[string]string{"error": err.Error()}
	}
	defer resp.Body.Close()
	var data struct {
		Results []struct {
			ID      int    `json:"id"`
			Title   string `json:"title"`
			Authors []struct {
				Name string `json:"name"`
			} `json:"authors"`
		} `json:"results"`
	}
	json.NewDecoder(resp.Body).Decode(&data)
	return data.Results
}

func main() {
	tools := []any{map[string]any{
		"type": "function",
		"function": map[string]any{
			"name":        "searchGutenbergBooks",
			"description": "Search for books in the Project Gutenberg library based on specified search terms",
			"parameters": map[string]any{
				"type": "object",
				"properties": map[string]any{
					"search_terms": map[string]any{
						"type":        "array",
						"items":       map[string]any{"type": "string"},
						"description": "List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)",
					},
				},
				"required": []string{"search_terms"},
			},
		},
	}}

	messages := []any{
		map[string]any{"role": "system", "content": "You are a helpful assistant."},
		map[string]any{"role": "user", "content": "What are the titles of some James Joyce books?"},
	}

	// Agentic loop: send tools, run requested tool calls, send results back
	for {
		body, _ := json.Marshal(map[string]any{
			"model":    "google/gemini-3-flash-preview",
			"messages": messages,
			"tools":    tools,
		})
		req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/chat/completions", bytes.NewReader(body))
		req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
		req.Header.Set("Content-Type", "application/json")
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			log.Fatal(err)
		}
		raw, _ := io.ReadAll(resp.Body)
		resp.Body.Close()

		var out struct {
			Choices []struct {
				Message map[string]any `json:"message"`
			} `json:"choices"`
		}
		if err := json.Unmarshal(raw, &out); err != nil || len(out.Choices) == 0 {
			log.Fatalf("unexpected response (%d): %s", resp.StatusCode, raw)
		}
		msg := out.Choices[0].Message
		messages = append(messages, msg)

		calls, _ := msg["tool_calls"].([]any)
		if len(calls) == 0 {
			fmt.Println(msg["content"])
			return
		}
		for _, c := range calls {
			call := c.(map[string]any)
			fn := call["function"].(map[string]any)
			var args struct {
				SearchTerms []string `json:"search_terms"`
			}
			argStr, _ := fn["arguments"].(string)
			json.Unmarshal([]byte(argStr), &args)
			result, _ := json.Marshal(searchGutenbergBooks(args.SearchTerms))
			messages = append(messages, map[string]any{
				"role":         "tool",
				"tool_call_id": call["id"],
				"content":      string(result),
			})
		}
	}
}

```

```text title="Output" theme={null}
Some of the most famous books and works by **James Joyce** include:

*   ***Ulysses*** (1922) – His most famous work, known for its stream-of-consciousness technique.
*   ***A Portrait of the Artist as a Young Man*** (1916) – A semi-autobiographical novel featuring his recurring character Stephen Dedalus.
*   ***Dubliners*** (1914) – A collection of 15 short stories depicting life in Dublin at the turn of the century (includes the famous story "The Dead").
*   ***Finnegans Wake*** (1939) – His final, highly experimental, and complex work.
*   ***Chamber Music*** (1907) – A collection of poetry.
*   ***Exiles*** (1918) – Joyce's only published play.
*   ***Pomes Penyeach*** (1927) – Another collection of his poetry.
*   ***Stephen Hero*** (Published posthumously in 1944) – An early draft and precursor to *A Portrait of the Artist as a Young Man*.
```

## How tool calling works under the hood

The rest of this page does by hand what the Agent SDK does for you: it sends the tools, runs the requested calls, returns the results to the model, and loops until the model gives a final answer.

### Request Body Examples

Tool calling with OpenRouter involves three key steps. Here are the essential request body formats for each step, first for the [Responses API](https://openrouter.ai/docs/api_reference/responses/overview.md) (`POST /api/v1/responses`) and then for Chat Completions (`POST /api/v1/chat/completions`).

#### Responses API

##### Step 1: Inference Request with Tools

```json expandable lines theme={null}
{
  "model": "google/gemini-3-flash-preview",
  "input": [
    {
      "role": "user",
      "content": "What are the titles of some James Joyce books?"
    }
  ],
  "tools": [
    {
      "type": "function",
      "name": "search_gutenberg_books",
      "description": "Search for books in the Project Gutenberg library",
      "parameters": {
        "type": "object",
        "properties": {
          "search_terms": {
            "type": "array",
            "items": {"type": "string"},
            "description": "List of search terms to find books"
          }
        },
        "required": ["search_terms"],
        "additionalProperties": false
      }
    }
  ]
}
```

##### Step 2: Tool Execution (Client-Side)

After receiving a response whose `output` contains a `function_call` item, execute the requested tool locally and prepare the result:

```javascript lines theme={null}
// Model responds with a function_call output item, you execute the tool locally
const toolResult = await searchGutenbergBooks(["James", "Joyce"]);
```

```python title="Python" lines theme={null}
# Model responds with a function_call output item, you execute the tool locally
tool_result = search_gutenberg_books(["James", "Joyce"])
```

```go title="Go" lines theme={null}
// Model responds with a function_call output item, you execute the tool locally
toolResult, err := searchGutenbergBooks([]string{"James", "Joyce"})
if err != nil {
	log.Fatal(err)
}
```

##### Step 3: Inference Request with Tool Results

```json expandable lines theme={null}
{
  "model": "google/gemini-3-flash-preview",
  "input": [
    {
      "role": "user",
      "content": "What are the titles of some James Joyce books?"
    },
    {
      "type": "function_call",
      "call_id": "call_abc123",
      "name": "search_gutenberg_books",
      "arguments": "{\"search_terms\": [\"James\", \"Joyce\"]}"
    },
    {
      "type": "function_call_output",
      "call_id": "call_abc123",
      "output": "[{\"id\": 4300, \"title\": \"Ulysses\", \"authors\": [{\"name\": \"Joyce, James\"}]}]"
    }
  ],
  "tools": [
    {
      "type": "function",
      "name": "search_gutenberg_books",
      "description": "Search for books in the Project Gutenberg library",
      "parameters": {
        "type": "object",
        "properties": {
          "search_terms": {
            "type": "array",
            "items": {"type": "string"},
            "description": "List of search terms to find books"
          }
        },
        "required": ["search_terms"],
        "additionalProperties": false
      }
    }
  ]
}
```

#### Chat Completions API

On Chat Completions, function tools are nested under `function`, the model returns `tool_calls` on an assistant message, and tool results go back as `role: "tool"` messages.

##### Step 1: Inference Request with Tools

```json expandable lines theme={null}
{
  "model": "google/gemini-3-flash-preview",
  "messages": [
    {
      "role": "user",
      "content": "What are the titles of some James Joyce books?"
    }
  ],
  "tools": [
    {
      "type": "function",
      "function": {
        "name": "search_gutenberg_books",
        "description": "Search for books in the Project Gutenberg library",
        "parameters": {
          "type": "object",
          "properties": {
            "search_terms": {
              "type": "array",
              "items": {"type": "string"},
              "description": "List of search terms to find books"
            }
          },
          "required": ["search_terms"]
        }
      }
    }
  ]
}
```

##### Step 2: Tool Execution (Client-Side)

After receiving the model's response with `tool_calls`, execute the requested tool locally and prepare the result:

```javascript lines theme={null}
// Model responds with tool_calls, you execute the tool locally
const toolResult = await searchGutenbergBooks(["James", "Joyce"]);
```

```bash title="cURL" lines theme={null}
# Model responds with tool_calls, you execute the tool locally
TOOL_RESULT=$(search_gutenberg_books "James" "Joyce")
```

##### Step 3: Inference Request with Tool Results

```json expandable lines theme={null}
{
  "model": "google/gemini-3-flash-preview",
  "messages": [
    {
      "role": "user",
      "content": "What are the titles of some James Joyce books?"
    },
    {
      "role": "assistant",
      "content": null,
      "tool_calls": [
        {
          "id": "call_abc123",
          "type": "function",
          "function": {
            "name": "search_gutenberg_books",
            "arguments": "{\"search_terms\": [\"James\", \"Joyce\"]}"
          }
        }
      ]
    },
    {
      "role": "tool",
      "tool_call_id": "call_abc123",
      "content": "[{\"id\": 4300, \"title\": \"Ulysses\", \"authors\": [{\"name\": \"Joyce, James\"}]}]"
    }
  ],
  "tools": [
    {
      "type": "function",
      "function": {
        "name": "search_gutenberg_books",
        "description": "Search for books in the Project Gutenberg library",
        "parameters": {
          "type": "object",
          "properties": {
            "search_terms": {
              "type": "array",
              "items": {"type": "string"},
              "description": "List of search terms to find books"
            }
          },
          "required": ["search_terms"]
        }
      }
    }
  ]
}
```

**Note**: On both APIs, the `tools` parameter must be included in every request (Steps 1 and 3) so the router can validate the tool schema on each call.

#### Tool Calling Example

Here is an end-to-end example that gives LLMs the ability to call an external API -- in this case Project Gutenberg, to search for books.

First, let's do some basic setup:

```typescript title="TypeScript SDK" expandable lines theme={null}
import type {
  FunctionCallOutputItem,
  InputsUnion1,
  OpenAIResponsesRefusalContent,
  OpenResponsesResult,
  OutputFunctionCallItem,
  OutputMessageItem,
  OutputReasoningItem,
  ResponseOutputText,
  ResponsesRequestToolFunction,
} from '@openrouter/sdk/models';
import { OpenRouter } from '@openrouter/sdk';

const OPENROUTER_API_KEY = "<OPENROUTER_API_KEY>";

// You can use any model that supports tool calling
const MODEL = "google/gemini-3-flash-preview";

const openRouter = new OpenRouter({
  apiKey: OPENROUTER_API_KEY,
});

const instructions = "You are a helpful assistant.";
const task = "What are the titles of some James Joyce books?";

const input: InputsUnion1[] = [
  {
    role: "user",
    content: task,
  }
];

function convertOutputItemToInput(
  item: OpenResponsesResult['output'][number],
): InputsUnion1 {
  if (isOutputMessageItem(item)) {
    const content = item.content.filter(isKnownMessageContent);
    if (content.length !== item.content.length) {
      throw new Error('Received an unsupported message content type');
    }
    return { ...item, content };
  }

  if (isFunctionCallOrReasoningItem(item)) {
    return item;
  }

  throw new Error(`Received an unexpected output item: ${item.type}`);
}

function isOutputMessageItem(
  item: OpenResponsesResult['output'][number],
): item is OutputMessageItem {
  return item.type === 'message';
}

function isKnownMessageContent(
  content: OutputMessageItem['content'][number],
): content is OpenAIResponsesRefusalContent | ResponseOutputText {
  return content.type === 'output_text' || content.type === 'refusal';
}

function isFunctionCallOrReasoningItem(
  item: OpenResponsesResult['output'][number],
): item is OutputFunctionCallItem | OutputReasoningItem {
  return item.type === 'function_call' || item.type === 'reasoning';
}
```

```python Python expandable lines theme={null}
import json, requests
from openai import OpenAI

OPENROUTER_API_KEY = f"<OPENROUTER_API_KEY>"

# You can use any model that supports tool calling
MODEL = "google/gemini-3-flash-preview"

openai_client = OpenAI(
  base_url="https://openrouter.ai/api/v1",
  api_key=OPENROUTER_API_KEY,
)

instructions = "You are a helpful assistant."
task = "What are the titles of some James Joyce books?"

input_items = [
  {
    "role": "user",
    "content": task,
  }
]

```

```typescript title="TypeScript (fetch)" lines theme={null}
const instructions = 'You are a helpful assistant.';

const input: unknown[] = [
  {
    role: 'user',
    content: 'What are the titles of some James Joyce books?',
  },
];
```

```go title="Go" lines theme={null}
// You can use any model that supports tool calling
const MODEL = "google/gemini-3-flash-preview"

const instructions = "You are a helpful assistant."

var input = []any{
	map[string]any{
		"role":    "user",
		"content": "What are the titles of some James Joyce books?",
	},
}
```

```bash title="cURL" lines theme={null}
# You can use any model that supports tool calling
MODEL="google/gemini-3-flash-preview"
INSTRUCTIONS="You are a helpful assistant."
INPUT='[{"role": "user", "content": "What are the titles of some James Joyce books?"}]'
```

#### Define the Tool

Next, we define the tool that we want to call. Remember, the tool is going to get *requested* by the LLM, but the code we are writing here is ultimately responsible for executing the call and returning the results to the LLM.

```typescript title="TypeScript SDK" expandable lines theme={null}
type Book = {
  id: number;
  title: string;
  authors: { name: string }[];
};

async function searchGutenbergBooks(searchTerms: string[]): Promise<Book[]> {
  const searchQuery = searchTerms.join(' ');
  const url = 'https://gutendex.com/books';
  const response = await fetch(`${url}?search=${searchQuery}`);
  const data: unknown = await response.json();

  if (!isGutenbergResponse(data)) {
    throw new Error('Invalid response from the Gutenberg API');
  }

  return data.results.map((book) => ({
    id: book.id,
    title: book.title,
    authors: book.authors.map((author) => ({ name: author.name })),
  }));
}

const tools: ResponsesRequestToolFunction[] = [
  {
    type: 'function',
    name: 'searchGutenbergBooks',
    description:
      'Search for books in the Project Gutenberg library based on specified search terms',
    parameters: {
      type: 'object',
      properties: {
        search_terms: {
          type: 'array',
          items: {
            type: 'string',
          },
          description:
            "List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)",
        },
      },
      required: ['search_terms'],
    },
  },
];

function parseSearchTerms(argumentsJson: string): string[] {
  const args: unknown = JSON.parse(argumentsJson);

  if (
    !isRecord(args) ||
    !isStringArray(args.search_terms)
  ) {
    throw new Error('Invalid arguments for searchGutenbergBooks');
  }

  return args.search_terms;
}

function isGutenbergResponse(value: unknown): value is { results: Book[] } {
  return isRecord(value) && Array.isArray(value.results) && value.results.every(isBook);
}

function isBook(value: unknown): value is Book {
  return (
    isRecord(value) &&
    typeof value.id === 'number' &&
    typeof value.title === 'string' &&
    Array.isArray(value.authors) &&
    value.authors.every(isBookAuthor)
  );
}

function isBookAuthor(value: unknown): value is { name: string } {
  return isRecord(value) && typeof value.name === 'string';
}

function isStringArray(value: unknown): value is string[] {
  return Array.isArray(value) && value.every((item: unknown) => typeof item === 'string');
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}
```

```python Python expandable lines theme={null}
def search_gutenberg_books(search_terms):
    search_query = " ".join(search_terms)
    url = "https://gutendex.com/books"
    response = requests.get(url, params={"search": search_query})

    simplified_results = []
    for book in response.json().get("results", []):
        simplified_results.append({
            "id": book.get("id"),
            "title": book.get("title"),
            "authors": book.get("authors")
        })

    return simplified_results

tools = [
  {
    "type": "function",
    "name": "search_gutenberg_books",
    "description": "Search for books in the Project Gutenberg library based on specified search terms",
    "parameters": {
      "type": "object",
      "properties": {
        "search_terms": {
          "type": "array",
          "items": {
            "type": "string"
          },
          "description": "List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)"
        }
      },
      "required": ["search_terms"]
    }
  }
]

TOOL_MAPPING = {
    "search_gutenberg_books": search_gutenberg_books
}

```

```typescript title="TypeScript (fetch)" expandable lines theme={null}
type Book = { id: number; title: string; authors: { name: string }[] };

async function searchGutenbergBooks(searchTerms: string[]): Promise<Book[]> {
  const query = encodeURIComponent(searchTerms.join(' '));
  const response = await fetch(`https://gutendex.com/books?search=${query}`);
  const data = await response.json();
  return data.results.map((book: Book) => ({
    id: book.id,
    title: book.title,
    authors: book.authors,
  }));
}

const tools = [
  {
    type: 'function',
    name: 'search_gutenberg_books',
    description:
      'Search for books in the Project Gutenberg library based on specified search terms',
    parameters: {
      type: 'object',
      properties: {
        search_terms: {
          type: 'array',
          items: { type: 'string' },
          description:
            "List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)",
        },
      },
      required: ['search_terms'],
    },
  },
];
```

```go title="Go" lines theme={null}
type Book struct {
	ID      int    `json:"id"`
	Title   string `json:"title"`
	Authors []struct {
		Name string `json:"name"`
	} `json:"authors"`
}

func searchGutenbergBooks(searchTerms []string) ([]Book, error) {
	query := url.QueryEscape(strings.Join(searchTerms, " "))
	resp, err := http.Get("https://gutendex.com/books?search=" + query)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("Gutenberg search failed: %s", resp.Status)
	}
	var data struct {
		Results []Book `json:"results"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&data); err != nil {
		return nil, err
	}
	return data.Results, nil
}

// runSearch decodes a function call's arguments and runs the search. Invalid arguments
// and failed lookups go back to the model as an error, never as an empty result.
func runSearch(arguments string) string {
	var args struct {
		SearchTerms []string `json:"search_terms"`
	}
	var result any
	if err := json.Unmarshal([]byte(arguments), &args); err != nil {
		result = map[string]string{"error": "invalid arguments: " + err.Error()}
	} else if books, err := searchGutenbergBooks(args.SearchTerms); err != nil {
		result = map[string]string{"error": err.Error()}
	} else {
		result = books
	}
	out, _ := json.Marshal(result)
	return string(out)
}

var tools = []map[string]any{
	{
		"type":        "function",
		"name":        "search_gutenberg_books",
		"description": "Search for books in the Project Gutenberg library based on specified search terms",
		"parameters": map[string]any{
			"type": "object",
			"properties": map[string]any{
				"search_terms": map[string]any{
					"type":        "array",
					"items":       map[string]any{"type": "string"},
					"description": "List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)",
				},
			},
			"required": []string{"search_terms"},
		},
	},
}
```

```bash title="cURL" lines theme={null}
search_gutenberg_books() {
  local query body
  query=$(jq -rn --arg q "$*" '$q | @uri')
  body=$(curl -sfL "https://gutendex.com/books?search=$query") || return 1
  jq '[.results[] | {id, title, authors}]' <<<"$body"
}

TOOLS=$(cat <<'EOF'
[
  {
    "type": "function",
    "name": "search_gutenberg_books",
    "description": "Search for books in the Project Gutenberg library based on specified search terms",
    "parameters": {
      "type": "object",
      "properties": {
        "search_terms": {
          "type": "array",
          "items": { "type": "string" },
          "description": "List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)"
        }
      },
      "required": ["search_terms"]
    }
  }
]
EOF
)
```

Note that the "tool" is just a normal function. We then write a JSON "spec" compatible with the OpenAI function calling parameter. We'll pass that spec to the LLM so that it knows this tool is available and how to use it. It will request the tool when needed, along with any arguments. We'll then marshal the tool call locally, make the function call, and return the results to the LLM.

#### Tool use and tool results

Let's make the first OpenRouter API call to the model:

```typescript title="TypeScript SDK" lines theme={null}
const response_1 = await openRouter.responses.send({
  responsesRequest: {
    model: MODEL,
    instructions,
    tools,
    input,
    stream: false,
  },
});

if (!('output' in response_1)) {
  throw new Error('Expected a non-streaming response');
}
```

```python Python lines theme={null}
request_1 = {
    "model": MODEL,
    "instructions": instructions,
    "tools": tools,
    "input": input_items
}

response_1 = openai_client.responses.create(**request_1)
```

```typescript title="TypeScript (fetch)" lines theme={null}
const request_1 = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    Authorization: `Bearer <OPENROUTER_API_KEY>`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: MODEL,
    instructions,
    tools,
    input,
  }),
});

const data_1 = await request_1.json();
```

```go title="Go" lines theme={null}
body, _ := json.Marshal(map[string]any{
	"model":        MODEL,
	"instructions": instructions,
	"tools":        tools,
	"input":        input,
	"stream":       false,
})
req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
req.Header.Set("Content-Type", "application/json")
resp, err := http.DefaultClient.Do(req)
if err != nil {
	log.Fatal(err)
}
defer resp.Body.Close()

var response1 map[string]any
json.NewDecoder(resp.Body).Decode(&response1)
if _, ok := response1["output"]; !ok {
	log.Fatalf("Expected a non-streaming response: %v", response1)
}
```

```bash title="cURL" lines theme={null}
RESPONSE_1=$(curl -s https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d "$(jq -n \
    --arg model "$MODEL" \
    --arg instructions "$INSTRUCTIONS" \
    --argjson tools "$TOOLS" \
    --argjson input "$INPUT" \
    '{model: $model, instructions: $instructions, tools: $tools, input: $input, stream: false}')")

echo "$RESPONSE_1" | jq -e 'has("output")' > /dev/null \
  || { echo "Expected a non-streaming response" >&2; exit 1; }
```

`response.output` contains `function_call` items with a `call_id`, `name`, and JSON-encoded `arguments`. Production code should verify that at least one exists; this example assumes one does:

```typescript title="TypeScript SDK" lines theme={null}
const toolCalls = response_1.output.filter(
  (item): item is OutputFunctionCallItem => item.type === 'function_call',
);

if (toolCalls.length === 0) {
  throw new Error('Expected the model to request a tool call');
}

// Append every output item in order so the LLM has the full context.
// It's easy to forget this step!
input.push(...response_1.output.map(convertOutputItemToInput));

// Now we process the requested tool calls, and use our book lookup tool
for (const toolCall of toolCalls) {
  if (toolCall.name !== 'searchGutenbergBooks') {
    throw new Error(`Unknown tool: ${toolCall.name}`);
  }

  const searchTerms = parseSearchTerms(toolCall.arguments);
  const toolResponse = await searchGutenbergBooks(searchTerms);
  input.push({
    type: 'function_call_output',
    callId: toolCall.callId,
    output: JSON.stringify(toolResponse),
  });
}
```

```python Python lines theme={null}
# Append the model's output items to the input array so the LLM has the full context
# It's easy to forget this step!
input_items += response_1.output

# Now we process the requested tool calls, and use our book lookup tool
for item in response_1.output:
    if item.type != "function_call":
        continue
    '''
    In this case we only provided one tool, so we know what function to call.
    When providing multiple tools, you can inspect `item.name`
    to figure out what function you need to call locally.
    '''
    tool_name = item.name
    tool_args = json.loads(item.arguments)
    tool_response = TOOL_MAPPING[tool_name](**tool_args)
    input_items.append({
      "type": "function_call_output",
      "call_id": item.call_id,
      "output": json.dumps(tool_response),
    })
```

```typescript title="TypeScript (fetch)" lines theme={null}
const toolCalls = data_1.output.filter(
  (item: { type: string }) => item.type === 'function_call',
);

// Carry every output item forward in order so the model has the full context
// It's easy to forget this step!
const input_2 = [
  ...input,
  ...data_1.output,
];

// Now we process the requested tool calls, and use our book lookup tool
for (const toolCall of toolCalls) {
  if (toolCall.name !== 'search_gutenberg_books') {
    throw new Error(`Unknown tool: ${toolCall.name}`);
  }

  const { search_terms } = JSON.parse(toolCall.arguments);
  const toolResponse = await searchGutenbergBooks(search_terms);
  input_2.push({
    type: 'function_call_output',
    call_id: toolCall.call_id,
    output: JSON.stringify(toolResponse),
  });
}
```

```go title="Go" lines theme={null}
// Append the model's output items to the input array so the LLM has the full context
// It's easy to forget this step!
output := response1["output"].([]any)
input = append(input, output...)

// Now we process the requested tool calls, and use our book lookup tool
for _, o := range output {
	item := o.(map[string]any)
	if item["type"] != "function_call" {
		continue
	}
	// In this case we only provided one tool, so we know what function to call.
	// When providing multiple tools, you can inspect item["name"]
	// to figure out what function you need to call locally.
	input = append(input, map[string]any{
		"type":    "function_call_output",
		"call_id": item["call_id"],
		"output":  runSearch(item["arguments"].(string)),
	})
}
```

```bash title="cURL" lines theme={null}
# Append the model's output items to the input array so the LLM has the full context
# It's easy to forget this step!
INPUT=$(jq -c --argjson output "$(jq -c '.output' <<<"$RESPONSE_1")" '. + $output' <<<"$INPUT")

# Now we process the requested tool calls, and use our book lookup tool
while IFS= read -r call; do
  terms=$(jq -er '.arguments | fromjson | .search_terms | join(" ")' <<<"$call") \
    || { echo "Invalid arguments for search_gutenberg_books" >&2; exit 1; }
  result=$(search_gutenberg_books "$terms") \
    || { echo "Gutenberg search failed" >&2; exit 1; }
  INPUT=$(jq -c --arg call_id "$(jq -r '.call_id' <<<"$call")" --arg output "$result" \
    '. + [{type: "function_call_output", call_id: $call_id, output: $output}]' <<<"$INPUT")
done < <(jq -c '.output[] | select(.type == "function_call")' <<<"$RESPONSE_1")
```

The input array now has:

1. Our original request
2. The LLM's reasoning items, when present, and `function_call` items
3. A `function_call_output` item with the tool result

Now, we can make a second OpenRouter API call, and hopefully get our result!

```typescript title="TypeScript SDK" lines theme={null}
const response_2 = await openRouter.responses.send({
  responsesRequest: {
    model: MODEL,
    instructions,
    input,
    tools,
    stream: false,
  },
});

if (!('output' in response_2)) {
  throw new Error('Expected a non-streaming response');
}

const finalMessage = [...response_2.output].reverse().find((item) => item.type === 'message');
console.log(finalMessage?.content.find((part) => part.type === 'output_text')?.text);
```

```python Python lines theme={null}
request_2 = {
  "model": MODEL,
  "instructions": instructions,
  "input": input_items,
  "tools": tools
}

response_2 = openai_client.responses.create(**request_2)

print(response_2.output_text)

```

```typescript title="TypeScript (fetch)" lines theme={null}
const response = await fetch('https://openrouter.ai/api/v1/responses', {
  method: 'POST',
  headers: {
    Authorization: `Bearer <OPENROUTER_API_KEY>`,
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    model: MODEL,
    instructions,
    input: input_2,
    tools,
  }),
});

const data = await response.json();
const message = [...data.output].reverse().find((item: { type: string }) => item.type === 'message');
console.log(message?.content.find((part: { type: string; text?: string }) => part.type === 'output_text')?.text);
```

```go title="Go" lines theme={null}
body2, _ := json.Marshal(map[string]any{
	"model":        MODEL,
	"instructions": instructions,
	"input":        input,
	"tools":        tools,
	"stream":       false,
})
req2, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body2))
req2.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
req2.Header.Set("Content-Type", "application/json")
resp2, err := http.DefaultClient.Do(req2)
if err != nil {
	log.Fatal(err)
}
defer resp2.Body.Close()

var response2 map[string]any
json.NewDecoder(resp2.Body).Decode(&response2)
output2, ok := response2["output"].([]any)
if !ok {
	log.Fatalf("Expected a non-streaming response: %v", response2)
}

// Print the text of the last message item
for i := len(output2) - 1; i >= 0; i-- {
	item := output2[i].(map[string]any)
	if item["type"] != "message" {
		continue
	}
	for _, p := range item["content"].([]any) {
		if part := p.(map[string]any); part["type"] == "output_text" {
			fmt.Println(part["text"])
			break
		}
	}
	break
}
```

```bash title="cURL" lines theme={null}
RESPONSE_2=$(curl -s https://openrouter.ai/api/v1/responses \
  -H "Authorization: Bearer $OPENROUTER_API_KEY" \
  -H "Content-Type: application/json" \
  -d "$(jq -n \
    --arg model "$MODEL" \
    --arg instructions "$INSTRUCTIONS" \
    --argjson input "$INPUT" \
    --argjson tools "$TOOLS" \
    '{model: $model, instructions: $instructions, input: $input, tools: $tools, stream: false}')")

echo "$RESPONSE_2" | jq -e 'has("output")' > /dev/null \
  || { echo "Expected a non-streaming response" >&2; exit 1; }

echo "$RESPONSE_2" | jq -r '[.output[] | select(.type == "message")] | last | .content[] | select(.type == "output_text") | .text'
```

The output will be something like:

```text lines theme={null}
Here are some books by James Joyce:

*   *Ulysses*
*   *Dubliners*
*   *A Portrait of the Artist as a Young Man*
*   *Chamber Music*
*   *Exiles: A Play in Three Acts*
```

We did it! We've successfully used a tool in a prompt.

### A Simple Agentic Loop

In the example above, the calls are made explicitly and sequentially. To handle a wide variety of user inputs and tool calls, you can use an agentic loop.

Here's an example of a simple agentic loop (using the same `tools`, `instructions`, and initial `input` as above):

```typescript title="TypeScript SDK" expandable lines theme={null}
async function callLLM(input: InputsUnion1[]): Promise<OpenResponsesResult> {
  const result = await openRouter.responses.send({
    responsesRequest: {
      model: MODEL,
      instructions,
      tools,
      input,
      stream: false,
    },
  });

  if (!('output' in result)) {
    throw new Error('Expected a non-streaming response');
  }
  if (result.status !== 'completed') {
    throw new Error(result.error?.message ?? `Response ended as ${result.status}`);
  }

  // Replay every output item in order so the model keeps its full context
  input.push(...result.output.map(convertOutputItemToInput));
  return result;
}

async function getToolResponse(toolCall: OutputFunctionCallItem): Promise<FunctionCallOutputItem> {
  if (toolCall.name !== 'searchGutenbergBooks') {
    throw new Error(`Unknown tool: ${toolCall.name}`);
  }

  const searchTerms = parseSearchTerms(toolCall.arguments);
  const toolResult = await searchGutenbergBooks(searchTerms);

  return {
    type: 'function_call_output',
    callId: toolCall.callId,
    output: JSON.stringify(toolResult),
  };
}

const maxIterations = 10;
let iterationCount = 0;
let finalText: string | undefined;

while (iterationCount < maxIterations) {
  iterationCount++;
  const response = await callLLM(input);
  const toolCalls = response.output.filter(
    (item): item is OutputFunctionCallItem => item.type === 'function_call',
  );

  if (toolCalls.length === 0) {
    const message = [...response.output].reverse().find((item) => item.type === 'message');
    finalText = message?.content.find((part) => part.type === 'output_text')?.text ?? '';
    break;
  }

  for (const toolCall of toolCalls) {
    input.push(await getToolResponse(toolCall));
  }
}

if (finalText === undefined) {
  console.warn("Warning: Maximum iterations reached");
}

console.log(finalText);
```

```python Python expandable lines theme={null}
class SearchGutenbergBooksInput(BaseModel):
    search_terms: list[str] = Field(
        description="List of search terms to find books in the Gutenberg library (e.g. ['dickens', 'great'] to search for books by Dickens with 'great' in the title)"
    )

# Other tools can be added to this list without changing the agentic loop
agent_tools = [
    tool(
        name="search_gutenberg_books",
        description="Search for books in the Project Gutenberg library based on specified search terms",
        input_schema=SearchGutenbergBooksInput,
        execute=lambda params, ctx: search_gutenberg_books(params.search_terms),
    )
]

async def main():
    # call_model runs the agentic loop: it sends the request, executes any
    # requested tool calls, appends the function_call_output items, and calls
    # the model again until it answers (or the stop condition is reached).
    result = call_model(
        client,
        {
            "model": MODEL,
            "instructions": instructions,
            "input": input_items,
            "tools": agent_tools,
            "stop_when": step_count_is(10),
        },
    )
    print(await result.get_text())

asyncio.run(main())
```

```go title="Go" lines theme={null}
callLLM := func() []any {
	body, _ := json.Marshal(map[string]any{
		"model":        MODEL,
		"instructions": instructions,
		"tools":        tools,
		"input":        input,
		"stream":       false,
	})
	req, _ := http.NewRequest("POST", "https://openrouter.ai/api/v1/responses", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+os.Getenv("OPENROUTER_API_KEY"))
	req.Header.Set("Content-Type", "application/json")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		log.Fatal(err)
	}
	defer resp.Body.Close()

	var result map[string]any
	json.NewDecoder(resp.Body).Decode(&result)
	output, ok := result["output"].([]any)
	if !ok {
		log.Fatalf("Expected a non-streaming response: %v", result)
	}
	if result["status"] != "completed" {
		log.Fatalf("Response ended as %v: %v", result["status"], result["error"])
	}

	// Replay every output item in order so the model keeps its full context
	input = append(input, output...)
	return output
}

getToolResponse := func(toolCall map[string]any) map[string]any {
	if toolCall["name"] != "search_gutenberg_books" {
		log.Fatalf("Unknown tool: %v", toolCall["name"])
	}

	return map[string]any{
		"type":    "function_call_output",
		"call_id": toolCall["call_id"],
		"output":  runSearch(toolCall["arguments"].(string)),
	}
}

maxIterations := 10
finalText, done := "", false

for iterationCount := 0; iterationCount < maxIterations; iterationCount++ {
	output := callLLM()
	var toolCalls []map[string]any
	for _, o := range output {
		if item := o.(map[string]any); item["type"] == "function_call" {
			toolCalls = append(toolCalls, item)
		}
	}

	if len(toolCalls) == 0 {
		for i := len(output) - 1; i >= 0 && !done; i-- {
			item := output[i].(map[string]any)
			if item["type"] != "message" {
				continue
			}
			for _, p := range item["content"].([]any) {
				if part := p.(map[string]any); part["type"] == "output_text" {
					finalText, _ = part["text"].(string)
					break
				}
			}
			done = true
		}
		done = true
		break
	}

	for _, toolCall := range toolCalls {
		input = append(input, getToolResponse(toolCall))
	}
}

if !done {
	log.Println("Warning: Maximum iterations reached")
}

fmt.Println(finalText)
```

## Advanced patterns

[Tool Calling Best Practices](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md) covers [interleaved thinking](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md#interleaved-thinking) between tool calls, [function definition guidelines](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md#function-definition-guidelines), [streaming tool calls](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md#streaming-with-tool-calls), [tool choice configuration](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md#tool-choice-configuration), [parallel tool calls](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md#parallel-tool-calls), [multi-tool workflows](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md#multi-tool-workflows), and [reliability tracking](https://openrouter.ai/docs/guides/features/tool-calling-best-practices.md#reliability-tracking).

For more details on the Responses API input format and tool parameters, see the [Responses API reference](https://openrouter.ai/docs/api_reference/responses/overview.md).


---

<!-- page 3 -->

**Страница 3. Claude 5.5 Migration Guide** — <https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/claude-5-5>

> ## Documentation Index
> Fetch the complete documentation index at: https://openrouter.ai/docs/llms.txt
> Use this file to discover all available pages before exploring further.

# Claude 5.5 Migration Guide

> Migrate to Claude Opus 5.5, Claude Sonnet 5.5, and Claude Haiku 5.5. Adaptive thinking by default with effort as the control, between_tools on Sonnet 5.5, forced tool use and prefill removed, preserved and account-bound thinking, and new pricing

## What's New

This guide covers the three Claude 5.5 models.

| | Claude Opus 5.5 | Claude Sonnet 5.5 | Claude Haiku 5.5 |
| - | - | - | - |
| OpenRouter slug | [`anthropic/claude-opus-5.5`](https://openrouter.ai/anthropic/claude-opus-5.5) | [`anthropic/claude-sonnet-5.5`](https://openrouter.ai/anthropic/claude-sonnet-5.5) | [`anthropic/claude-haiku-5.5`](https://openrouter.ai/anthropic/claude-haiku-5.5) |
| Latest alias | `~anthropic/claude-opus-latest` | `~anthropic/claude-sonnet-latest` | `~anthropic/claude-haiku-latest` |
| Migrating from | Claude Opus 5 | Claude Sonnet 5 | Claude Haiku 4.5 |
| Thinking | Adaptive, always on | Adaptive, always on through Chat Completions | Adaptive by default, can be turned off |
| Default effort | `medium` | `high` | `medium` |
| Context / max output | 1M / 128K | 1M / 128K | 1M / 128K |

All three models share these changes:

1. **Adaptive thinking runs by default.** Effort (`low`, `medium`, `high`, `xhigh`, `max`) controls how much the model thinks. Thinking budgets are not forwarded
2. **Sampling parameters and assistant prefill are removed.** Non-default `temperature`, `top_p`, and `top_k` are not supported, and neither is a final assistant turn (already the case on Opus 5)
3. **Preserved thinking.** Thinking blocks are bound to the transcript prefix that produced them. Enforcement through OpenRouter depends on the provider, see [Preserved Thinking](#preserved-thinking). Sonnet 5.5 and Haiku 5.5 thinking blocks are also account-bound, and OpenRouter keeps replays on a provider that can read them
4. **Mid-conversation controls.** Mid-conversation system messages, `clear_at`, and per-turn effort
5. **512-token minimum cacheable prompt.** See [Prompt Caching](https://openrouter.ai/docs/guides/best-practices/prompt-caching.md#minimum-token-requirements)

See Anthropic's [Opus 5.5](https://platform.claude.com/docs/en/models/opus-5-5/migration-guide), [Sonnet 5.5](https://platform.claude.com/docs/en/models/sonnet-5-5/migration-guide), and [Haiku 5.5](https://platform.claude.com/docs/en/models/haiku-5-5/migration-guide) migration guides for the full upstream lists.

## Claude Opus 5.5

Most Opus 5 prompts work unchanged. The API changes are the same set that arrived with [Fable 5.1](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/fable-5-1.md), plus mid-thinking display updates. Pricing is lower than Opus 5, see the [Opus 5.5 model page](https://openrouter.ai/anthropic/claude-opus-5.5) for current rates.

### Thinking Is Always Adaptive

On Opus 5, reasoning was on by default but could be disabled, or given a fixed budget with `thinking.budget_tokens` / `reasoning.max_tokens`. On Opus 5.5 both options are gone upstream. Anthropic returns a 400 `invalid_request_error` for `thinking: {"type": "disabled"}` and for `thinking: {"type": "enabled", "budget_tokens": ...}`. Omitting `thinking` or setting `{"type": "adaptive"}` are the only valid forms, and `output_config.effort` (`low`, `medium`, `high`, `xhigh`, `max`) decides how much the model thinks.

How this surfaces through OpenRouter

* **Disabling reasoning fails at OpenRouter, not upstream.** The model is registered as mandatory-reasoning, so `reasoning: {"enabled": false}`, `reasoning: {"effort": "none"}`, and Messages API `thinking: {"type": "disabled"}` return a 400 (`Reasoning is mandatory for this endpoint and cannot be disabled.`) before the request is routed. The exception is the `~anthropic/claude-opus-latest` alias, where OpenRouter coerces a disable request to the lowest supported effort instead. The `/models` entry reports `reasoning.mandatory: true` so client UIs can hide the disable control (see [Reasoning Tokens](https://openrouter.ai/docs/guides/best-practices/reasoning-tokens.md#discovering-per-model-reasoning-options)).
* **Budgets are not forwarded.** `reasoning.max_tokens` and `thinking.budget_tokens` are accepted by OpenRouter but the request goes upstream as adaptive thinking with no budget, the same as [Sonnet 5](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/sonnet-5.md#adaptive-only-thinking). Remove them and set an effort instead.
* **Effort maps straight through.** Chat Completions `reasoning.effort` and Messages API `output_config.effort` both become Anthropic's `output_config.effort`. Requests that set no effort are sent without one and run at Anthropic's default of `medium` (Opus 5's default was `high`), so a request that never set effort gets a different setting than it did on Opus 5.
* **Reasoning text is summarized by default.** OpenRouter sends `display: "summarized"` unless you set otherwise. Set `thinking.display` to `"omitted"`, or `reasoning.exclude: true` on Chat Completions, if you do not want it.

```json lines theme={null}
// Chat Completions API — pick an effort instead of a budget
{
  "model": "anthropic/claude-opus-5.5",
  "reasoning": { "effort": "medium" },
  "messages": [{ "role": "user", "content": "Find the bug in this diff and propose a fix." }]
}
```

```json lines theme={null}
// Messages API — adaptive is the only thinking type; effort lives in output_config
{
  "model": "anthropic/claude-opus-5.5",
  "max_tokens": 64000,
  "thinking": { "type": "adaptive" },
  "output_config": { "effort": "medium" },
  "messages": [{ "role": "user", "content": "Find the bug in this diff and propose a fix." }]
}
```

Thinking and the reply share `max_tokens`. Anthropic reports that 64k worked well for long agentic coding turns in its testing, and a `max_tokens` sized for a non-thinking Opus 5 request can now end with `stop_reason: "max_tokens"` and no visible answer. A response can also begin with a thinking block, so read responses by block type.

Anthropic's guidance is to re-tune effort rather than carry over your Opus 5 setting. In their testing Opus 5.5 at `medium` exceeded Opus 5 at `high` on coding and knowledge-work evaluations, and at a given effort Opus 5.5 thinks more per turn than Opus 5 did, especially at `xhigh` and `max`. Start at `medium`, lower it if you need faster first tokens, and raise it only where quality demands it.

### Forced Tool Use Is Rejected

On models with thinking always enabled, forcing a tool call makes the model skip its thinking and squeeze its working-out into the tool arguments. Opus 5.5 rejects `tool_choice` set to `{"type": "any"}` or a named tool, and the Chat Completions forms `tool_choice: "required"` and `{"type": "function", "function": {"name": ...}}`, with the provider's 400 (`tool_choice: type "tool" and "any" are not supported for this model.`). `{"type": "auto"}` (the default) and `{"type": "none"}` are unaffected.

* **Steering toward a tool**: use `tool_choice: {"type": "auto"}` and state the expectation in the prompt (e.g. "Use the get\_weather tool to answer"). Because `auto` does not guarantee a call, check that one was made and retry if not.
* **Extracting structured data**: if you were forcing a tool call to get JSON back, use [structured outputs](https://openrouter.ai/docs/guides/features/structured-outputs.md) instead, which constrain the response format without skipping thinking.

### Mid-Thinking Display Updates (Beta)

Between tool calls, Opus 5.5 writes short progress notes on what it just found and what it is doing next. On Opus 5 these came back as ordinary text. On Opus 5.5, as on Fable 5.1, notes longer than a sentence or two are returned as thinking blocks, so under `display: "omitted"` they are hidden along with the reasoning and a long turn can look silent.

`thinking.display` controls what thinking blocks contain. `"summarized"` (OpenRouter's default) returns a summarized reasoning trace and `"omitted"` returns empty thinking blocks. `"updates"` is meant for long tool-using turns: it returns a short summary of each progress note in its thinking block and leaves the reasoning blocks empty, so you can render any thinking block that has text.

```json lines theme={null}
// Messages API
{
  "model": "anthropic/claude-opus-5.5",
  "max_tokens": 64000,
  "thinking": { "type": "adaptive", "display": "updates" },
  "tools": ["..."],
  "messages": [{ "role": "user", "content": "Review the PRs open against our billing service." }]
}
```

How much text `"updates"` emits depends on the shape of the turn. Outside multi-tool agent loops it can return an empty thinking block where `"summarized"` would stream a full trace. If your UI needs thinking text on every request, stay on `"summarized"`.

### Computer Use

OpenRouter's Messages API does not accept either computer tool form, so computer-use requests through OpenRouter are rejected at validation. If you call Anthropic directly, Opus 5.5 accepts only the `computer_toolset_20260801` toolset and rejects `computer_20251124`. See [Anthropic's computer use documentation](https://platform.claude.com/docs/en/agents-and-tools/tool-use/computer-use-tool).

## Claude Sonnet 5.5

Code written for Sonnet 5 mostly keeps working. The changes below are the ones that return errors or change the response shape.

### Thinking and Effort

Sonnet 5.5 thinks adaptively on every request. Its effort levels are recalibrated against Sonnet 5, so re-run your effort sweep instead of carrying a setting over.

How this surfaces through OpenRouter

* **No reasoning setting means adaptive thinking at `high`.** OpenRouter sends `thinking: {"type": "adaptive", "display": "summarized"}` with no effort, so Anthropic's default of `high` applies.
* **Effort maps straight through.** Chat Completions `reasoning.effort` (or `verbosity`) and Messages API `output_config.effort` become Anthropic's `output_config.effort`.
* **Budgets are not forwarded.** `reasoning.max_tokens` and `thinking.budget_tokens` go upstream as adaptive thinking with no budget. Set an effort instead.
* **Reasoning can't be disabled on Chat Completions.** Sonnet 5 accepted `reasoning: {"enabled": false}`. On Sonnet 5.5, OpenRouter returns a 400 (`Reasoning is mandatory for this endpoint and cannot be disabled.`) for `enabled: false` or `effort: "none"`. The exception is the `~anthropic/claude-sonnet-latest` alias, where OpenRouter runs adaptive thinking instead of returning the 400 (`effort: "none"` becomes `low`).
* **Reasoning text is summarized by default.** Anthropic's default for Sonnet 5.5 is empty thinking blocks (`display: "omitted"`). OpenRouter sends `display: "summarized"` instead, so you get a reasoning summary.

### Turn Off Up-Front Thinking with `between_tools`

Sonnet 5 turned thinking off with `thinking: {"type": "disabled"}`. On Sonnet 5.5, OpenRouter returns the same mandatory-reasoning 400 for `disabled` (Anthropic rejects it too). Sonnet 5.5 uses `thinking: {"type": "between_tools"}` as its lowest setting: the model does not think before responding, and the short notes it writes between tool calls come back as thinking blocks. Send it through OpenRouter's [Messages API](https://openrouter.ai/docs/api/api-reference/anthropic-messages/create-a-message.md). It works at effort `high` and below. At `xhigh` or `max` Anthropic returns a 400.

```json lines theme={null}
// Messages API — no up-front thinking
{
  "model": "anthropic/claude-sonnet-5.5",
  "max_tokens": 4096,
  "thinking": { "type": "between_tools" },
  "output_config": { "effort": "high" },
  "messages": [{ "role": "user", "content": "What's the weather in Paris?" }]
}
```

With `between_tools`, effort can't change mid-conversation. Use adaptive thinking if you need per-turn effort.

### Forced Tool Use Removed

Sonnet 5.5 rejects forced tool choice. Chat Completions `tool_choice: "required"` or a named function, and Messages API `{"type": "any"}` or `{"type": "tool"}`, return the provider's 400 (`tool_choice: type "tool" and "any" are not supported for this model.`). Send `auto`, say in the prompt when to call the tool, and mark the tool `strict: true` so its input matches the schema.

### Text Between Tool Calls Moves into Thinking Blocks

Notes longer than a sentence or two that Sonnet 5.5 writes between tool calls come back as progress-update thinking blocks instead of text. Because OpenRouter requests summarized display, these notes appear in the reasoning output rather than disappearing. If your interface streams text between tool calls, read reasoning too, or set Messages API `thinking.display` to `"updates"` (beta) to get only the progress updates.

### Account-Bound Thinking (Sonnet)

Sonnet 5.5 thinking blocks are readable only by the account that produced them or an account linked to it. Anthropic, Claude Platform on AWS, and Azure share an account group, so OpenRouter can fall back among them when you replay Sonnet 5.5 thinking blocks. It does not send those replays to Amazon Bedrock or Google Vertex. If `provider.only` or `provider.ignore` leaves no provider that can read the blocks, OpenRouter returns a 400 asking you to allow one of them or start a new conversation without the thinking blocks.

Sonnet 5.5 thinking blocks are also bound to the transcript prefix that produced them, see [Preserved Thinking](#preserved-thinking).

### Other Sonnet Changes

* **Computer use**: OpenRouter's Messages API does not accept either computer tool form, so computer-use requests through OpenRouter are rejected at validation. If you call Anthropic or Google Vertex directly, Sonnet 5.5 accepts only the `computer_toolset_20260801` toolset and rejects `computer_20251124`. See [Anthropic's computer use documentation](https://platform.claude.com/docs/en/agents-and-tools/tool-use/computer-use-tool).
* **Refusals**: a declined request returns `stop_reason: "refusal"` with a `stop_details` category (`cyber`, `bio`, `frontier_llm`, `reasoning_extraction`, or `general_harms`).
* **Prompt caching**: the minimum cacheable prompt drops from 1,024 tokens to 512.
* **Pricing**: cache reads cost less than on Sonnet 5. See the [Sonnet 5.5 model page](https://openrouter.ai/anthropic/claude-sonnet-5.5) for current rates.

## Claude Haiku 5.5

Haiku 5.5 is the first Haiku with an effort setting. Code written for Haiku 4.5 can break on Haiku 5.5, mostly around thinking and request parameters. Pricing is tiered by prompt length, so prompts over 100K tokens cost more per token. See the [Haiku 5.5 model page](https://openrouter.ai/anthropic/claude-haiku-5.5) for current rates.

### Thinking and Effort

Haiku 4.5 ran without thinking unless you enabled it with a token budget. Haiku 5.5 thinks adaptively by default at effort `medium`, and Anthropic returns a 400 for `thinking: {"type": "enabled", "budget_tokens": ...}`. Unlike Opus 5.5 and Sonnet 5.5, thinking can still be turned off.

How this surfaces through OpenRouter

* **No reasoning setting means adaptive thinking at `medium`.** OpenRouter sends no `thinking` field, so Anthropic's default applies. A response can begin with a reasoning block even though the request never asked for one.
* **Effort maps straight through.** Chat Completions `reasoning.effort` and Messages API `output_config.effort` both become Anthropic's `output_config.effort`, with adaptive thinking. Where Haiku 4.5 ran without thinking to save tokens, try `low` before turning thinking off.
* **Budgets are not forwarded.** `reasoning.max_tokens` and `thinking.budget_tokens` are accepted by OpenRouter, but the request goes upstream as adaptive thinking with no budget, the same as [Sonnet 5](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/sonnet-5.md#adaptive-only-thinking). Set an effort instead.
* **Disabling thinking works at `high` and below.** `reasoning: {"enabled": false}`, `reasoning: {"effort": "none"}`, and Messages API `thinking: {"type": "disabled"}` send `thinking: {"type": "disabled"}`. Combining that with effort `xhigh` or `max` returns a 400 from Anthropic.
* **Reasoning text is summarized by default.** When reasoning is enabled, OpenRouter sends `display: "summarized"`, so you get a reasoning summary rather than Anthropic's default of empty thinking blocks. Set `thinking.display` to `"omitted"`, or `reasoning.exclude: true` on Chat Completions, if you do not want it.

```json lines theme={null}
// Chat Completions API — pick an effort instead of a budget
{
  "model": "anthropic/claude-haiku-5.5",
  "reasoning": { "effort": "low" },
  "messages": [{ "role": "user", "content": "Classify this support ticket." }]
}
```

```json lines theme={null}
// Messages API — adaptive thinking with effort in output_config
{
  "model": "anthropic/claude-haiku-5.5",
  "max_tokens": 16000,
  "thinking": { "type": "adaptive" },
  "output_config": { "effort": "medium" },
  "messages": [{ "role": "user", "content": "Summarize this changelog." }]
}
```

Thinking tokens count toward `max_tokens`, so a `max_tokens` sized for non-thinking Haiku 4.5 requests can end with `stop_reason: "max_tokens"` before any text. Raise it or lower the effort, and read responses by block type rather than assuming the first block is text.

Forced tool use still works on Haiku 5.5 (`tool_choice: "required"`, `{"type": "any"}`, or a named tool), but the model skips thinking before a forced call. Use `{"type": "auto"}` plus a prompt instruction if you want it to think first.

### Sampling Parameters Removed

Haiku 5.5 rejects any `temperature` other than `1`, any `top_p` other than its default, any `top_k`, and requests that set both `temperature` and `top_p`. Remove all three from your requests and steer the model with prompting instead.

### Assistant Prefill Removed

Haiku 4.5 continued a final assistant turn when thinking was off. Haiku 5.5 rejects it on every provider, even with thinking off, and OpenRouter returns the provider's 400 (`This model does not support assistant message prefill. The conversation must end with a user message.`). End `messages` with a user turn and replace each prefill:

* **Output format**: use [structured outputs](https://openrouter.ai/docs/guides/features/structured-outputs.md).
* **Preambles**: ask for a direct answer in the system prompt.
* **Continuations**: move the partial text into the user message and ask the model to continue from it.

### Recount Tokens

Haiku 5.5 uses the tokenizer introduced with Claude 4.7, which produces about 30% more tokens than Haiku 4.5 for the same text. Request and response shapes do not change, but `usage` numbers, `max_tokens` limits, and cost estimates measured on Haiku 4.5 need re-measuring. The minimum cacheable prompt length drops from 4,096 tokens to 512 (see [Prompt Caching](https://openrouter.ai/docs/guides/best-practices/prompt-caching.md#minimum-token-requirements)).

### Account-Bound Thinking (Haiku)

Thinking blocks from Haiku 5.5 are only readable by the provider account that produced them. Replaying one through a different account is not an error upstream: Anthropic drops the block and the model loses that reasoning.

OpenRouter handles this in routing. When a request replays Haiku 5.5 thinking blocks, OpenRouter keeps it on the provider that produced them instead of falling back to a different provider. If you pass thinking blocks back unchanged, nothing changes for you. If `provider.only` or `provider.ignore` excludes the provider that produced the blocks, OpenRouter returns a 400 asking you to allow that provider or start a new conversation without the thinking blocks.

Haiku 5.5 thinking blocks are also bound to the transcript prefix that produced them, see [Preserved Thinking](#preserved-thinking).

## Preserved Thinking

Preserved thinking ties each thinking block to the conversation that produced it, meaning the system prompt, the tool list, and every message before it. This applies to all three models. Upstream, replaying a thinking block after editing any part of that prefix (injected or removed messages, in-place summarization, a changed system prompt, a changed tool list) returns a 400 `invalid_request_error` on enforced accounts (Anthropic API accounts created on or after August 31, 2026), or drops the affected blocks if you opt in to `drop_block`.

Whether it is enforced through OpenRouter depends on the provider that serves the request. Some providers already return this 400 for requests through OpenRouter, and the rest can start enforcing it, so do not rely on history edits succeeding. OpenRouter passes the upstream error through and does not drop thinking blocks for you; set `drop_block` yourself if you want that. A stable prefix also keeps the prompt cache valid. If your harness replays history exactly as received and only appends, nothing changes for you. Three kinds of edit break the prefix, and each has an append-only alternative:

* **Per-turn reminders or mid-session system prompt changes**: append a mid-conversation system message instead of editing the system prompt, and mark a one-turn reminder with `clear_at: "next_user_message"` (see [Mid-Conversation Controls](#mid-conversation-controls)).
* **Adding or removing tools**: declare the full set at session start and send a [mid-conversation tool-change block](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/opus-5.md#mid-conversation-tool-changes-beta) instead of changing `tools`.
* **Compaction that summarizes older turns while replaying newer ones with their thinking blocks**: replace the whole history with one summary message and replay no earlier thinking blocks, or set `drop_block` below so mismatched blocks are dropped instead of erroring.

```json lines theme={null}
// Messages API — drop mismatched thinking blocks instead of erroring
{
  "model": "anthropic/claude-opus-5.5",
  "max_tokens": 64000,
  "thinking": {
    "type": "adaptive",
    "block_binding": { "prefix_mismatch_behavior": "drop_block" }
  },
  "messages": ["...full history with thinking blocks replayed verbatim..."]
}
```

With `drop_block`, each removal is reported in the response's `input_transformations`, which makes it a good audit tool. Run a session with it set, log `input_transformations`, and fix any `prefix_binding_mismatch` your harness produces. (`model_binding_mismatch` entries after a model switch are expected.)

## Mid-Conversation Controls

These Messages API controls work on all three models through OpenRouter's [Messages API](https://openrouter.ai/docs/api/api-reference/anthropic-messages/create-a-message.md) (`/api/v1/messages`). You do **not** need to send Anthropic beta headers: OpenRouter detects each feature, attaches the beta, and routes only to providers that support it.

* **Mid-conversation system messages and `clear_at`**: append a `role: "system"` message instead of editing the system prompt, and mark one-turn reminders with `clear_at: "next_user_message"`. See [Fable 5.1](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/fable-5-1.md#ephemeral-mid-conversation-system-messages-beta).
* **Per-turn effort changes**: a system message with `output_config.effort` changes effort for later turns without busting the prompt cache. See [Fable 5.1](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/fable-5-1.md#per-turn-effort-changes-beta).

## Migration Checklist

**Opus 5 → Opus 5.5**

1. Swap the slug to `anthropic/claude-opus-5.5`, or use `~anthropic/claude-opus-latest`.
2. Remove any `reasoning: {"enabled": false}`, `reasoning.effort: "none"`, `thinking: {"type": "disabled"}`, or thinking budget. Set an effort instead, starting at `medium`, and re-tune rather than carrying over your Opus 5 effort.
3. Raise `max_tokens` so thinking and the reply both fit, and parse responses by block type.
4. Replace forced tool use with `{"type": "auto"}` plus prompt instructions, or structured outputs for JSON extraction. Add a check-and-retry when a tool call is required.
5. If your product shows progress during long agentic turns, try `thinking: {"type": "adaptive", "display": "updates"}`, and keep `"summarized"` where you need thinking text on every request.
6. Keep passing thinking blocks back unchanged, and audit transcript edits with `prefix_mismatch_behavior: "drop_block"` plus `input_transformations` logging.

**Sonnet 5 → Sonnet 5.5**

1. Swap the slug to `anthropic/claude-sonnet-5.5`, or use `~anthropic/claude-sonnet-latest`.
2. Remove `reasoning: {"enabled": false}` and `effort: "none"`. To skip up-front thinking, use Messages API `thinking: {"type": "between_tools"}` at effort `high` or below.
3. Replace forced `tool_choice` with `auto` plus strict tools and a prompt instruction.
4. Read text between tool calls from reasoning output.
5. Re-run your effort sweep. Levels are recalibrated.
6. Keep passing thinking blocks back unchanged, and keep replayed conversations on Anthropic, Claude Platform on AWS, or Azure.

**Haiku 4.5 → Haiku 5.5**

1. Swap the slug to `anthropic/claude-haiku-5.5`, or use `~anthropic/claude-haiku-latest`.
2. Replace `reasoning.max_tokens` or `thinking.budget_tokens` with an effort. Requests with no reasoning setting now think at `medium`, so set `low` or disable reasoning where latency matters most.
3. Raise `max_tokens` so thinking and the reply both fit, and parse responses by block type.
4. Remove `temperature`, `top_p`, and `top_k`.
5. Replace assistant prefills with structured outputs, tools, or instructions in the user turn.
6. Re-measure token counts and costs with Haiku 5.5's tokenizer.
7. Keep passing thinking blocks back unchanged, and avoid pinning a replayed conversation to a different provider.

## Breaking Changes

**Opus 5 → Opus 5.5**

| Behavior | Opus 5 | Opus 5.5 |
| - | - | - |
| `thinking: {"type": "disabled"}` / `reasoning.enabled: false` / `effort: "none"` | Allowed (at effort `high` or lower) | 400, reasoning is mandatory (lowest effort through `~anthropic/claude-opus-latest`) |
| `thinking.budget_tokens` / `reasoning.max_tokens` | Sets a thinking budget | Not forwarded (adaptive used), rejected upstream if sent directly |
| Default effort when none is set | `high` | `medium` |
| Forced `tool_choice` (`required`, named, `any`, `tool`) | Accepted | 400 upstream |
| Progress notes between tool calls | Returned as text | Returned as thinking blocks, readable via `display: "updates"` |
| Replaying thinking blocks after a history edit | Allowed | Rejected (400) by providers that enforce the prefix check, including through OpenRouter |
| `computer_20251124` on direct Anthropic requests | Accepted | 400, use `computer_toolset_20260801` |

**Sonnet 5 → Sonnet 5.5**

| Behavior | Sonnet 5 | Sonnet 5.5 |
| - | - | - |
| `reasoning.enabled: false` / `effort: "none"` (Chat Completions) | Thinking off | 400, reasoning is mandatory (adaptive thinking through `~anthropic/claude-sonnet-latest`) |
| `thinking: {"type": "disabled"}` (Messages API) | Thinking off | 400, use `between_tools` |
| Forced `tool_choice` (`required`, named, `any`, `tool`) | Accepted | 400 upstream |
| Text between tool calls | Text blocks | Longer notes arrive as thinking blocks |
| Thinking block replay across provider accounts | Works | Dropped upstream outside Anthropic, Claude Platform on AWS, and Azure. OpenRouter keeps replays in that group |
| `computer_20251124` on direct Anthropic and Google Vertex requests | Accepted | 400, use `computer_toolset_20260801` |
| Minimum cacheable prompt | 1,024 tokens | 512 tokens |

**Haiku 4.5 → Haiku 5.5**

| Behavior | Haiku 4.5 | Haiku 5.5 |
| - | - | - |
| Thinking when no reasoning setting is sent | Off | Adaptive, effort `medium` |
| `thinking.budget_tokens` / `reasoning.max_tokens` | Sets a thinking budget | Not forwarded (adaptive used), rejected upstream if sent directly |
| Effort levels | None | `low`, `medium`, `high`, `xhigh`, `max` |
| `temperature`, `top_p`, `top_k` | Accepted | Non-default values not supported |
| Final assistant turn (prefill) | Accepted with thinking off | Rejected (400) |
| Thinking block replay across provider accounts | Works | Dropped upstream. OpenRouter keeps replays on the producing provider and returns 400 if provider preferences exclude it |
| Tokenizer | Haiku 4.5 tokenizer | Claude 4.7+ tokenizer, about 30% more tokens |
| Minimum cacheable prompt | 4,096 tokens | 512 tokens |
| Context / max output | 200K / 64K | 1M / 128K |

## Resources

* [Claude Opus 5 Migration Guide](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/opus-5.md), mid-conversation tool changes
* [Claude Sonnet 5 Migration Guide](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/sonnet-5.md)
* [Claude Fable 5.1 Migration Guide](https://openrouter.ai/docs/cookbook/evaluate-and-optimize/model-migrations/fable-5-1.md), `clear_at` ephemeral system messages and per-turn effort
* [Reasoning Tokens](https://openrouter.ai/docs/guides/best-practices/reasoning-tokens.md)
* [Structured Outputs](https://openrouter.ai/docs/guides/features/structured-outputs.md)
* [Prompt Caching](https://openrouter.ai/docs/guides/best-practices/prompt-caching.md)
* [OpenRouter Messages API](https://openrouter.ai/docs/api/api-reference/anthropic-messages/create-a-message.md)
* [Anthropic Opus 5.5 migration guide](https://platform.claude.com/docs/en/models/opus-5-5/migration-guide)
* [Anthropic Sonnet 5.5 migration guide](https://platform.claude.com/docs/en/models/sonnet-5-5/migration-guide)
* [Anthropic Haiku 5.5 migration guide](https://platform.claude.com/docs/en/models/haiku-5-5/migration-guide)
* [Anthropic preserved thinking](https://platform.claude.com/docs/en/build-with-claude/preserved-thinking)


---

<!-- page 4 -->

**Страница 4. Справка API: выдержки схем** — <https://openrouter.ai/docs/_llms/api-reference.txt>

### Chat Completions — `POST /chat/completions`

Источник: <https://openrouter.ai/docs/api/api-reference/chat/create-a-chat-completion>

Схема `ChatToolMessage` (строки 3528–3555 markdown-версии страницы):

```yaml
    ChatToolMessage:
      description: Tool response message
      example:
        content: The weather in San Francisco is 72°F and sunny.
        role: tool
        tool_call_id: call_abc123
      properties:
        content:
          anyOf:
            - type: string
            - items:
                $ref: '#/components/schemas/ChatContentItems'
              type: array
          description: Tool response content
          example: The weather in San Francisco is 72°F and sunny.
        role:
          enum:
            - tool
          type: string
        tool_call_id:
          description: ID of the assistant message tool call this message responds to
          example: call_abc123
          type: string
      required:
        - role
        - content
        - tool_call_id
      type: object
```

Схема `ChatContentItems` (строки 5364–5384 markdown-версии страницы):

```yaml
    ChatContentItems:
      description: Content part for chat completion messages
      discriminator:
        mapping:
          file: '#/components/schemas/ChatContentFile'
          image_url: '#/components/schemas/ChatContentImage'
          input_audio: '#/components/schemas/ChatContentAudio'
          input_video: '#/components/schemas/Legacy_ChatContentVideo'
          text: '#/components/schemas/ChatContentText'
          video_url: '#/components/schemas/ChatContentVideo'
        propertyName: type
      example:
        text: Hello, world!
        type: text
      oneOf:
        - $ref: '#/components/schemas/ChatContentText'
        - $ref: '#/components/schemas/ChatContentImage'
        - $ref: '#/components/schemas/ChatContentAudio'
        - $ref: '#/components/schemas/Legacy_ChatContentVideo'
        - $ref: '#/components/schemas/ChatContentVideo'
        - $ref: '#/components/schemas/ChatContentFile'
```

Схема `ChatContentImage` (строки 6412–6447 markdown-версии страницы):

```yaml
    ChatContentImage:
      description: Image content part for vision models
      example:
        image_url:
          detail: auto
          url: https://example.com/image.jpg
        type: image_url
      properties:
        image_url:
          properties:
            detail:
              description: >-
                Image detail level for vision models. `original` is an
                OpenRouter extension (not in the OpenAI Chat Completions spec)
                requesting true original-resolution media; it is downgraded to
                `high` for providers that lack an original-resolution tier.
              enum:
                - auto
                - low
                - high
                - original
              type: string
            url:
              description: 'URL of the image (data: URLs supported)'
              type: string
          required:
            - url
          type: object
        type:
          enum:
            - image_url
          type: string
      required:
        - type
        - image_url
      type: object
```

### Messages API — `POST /messages`

Источник: <https://openrouter.ai/docs/api/api-reference/anthropic-messages/create-a-message>

Схема `AnthropicImageBlockParam` (строки 3305–3333 markdown-версии страницы):

```yaml
    AnthropicImageBlockParam:
      example:
        source:
          data: /9j/4AAQ...
          media_type: image/jpeg
          type: base64
        type: image
      properties:
        cache_control:
          $ref: '#/components/schemas/AnthropicCacheControlDirective'
        source:
          discriminator:
            mapping:
              base64: '#/components/schemas/AnthropicBase64ImageSource'
              file: '#/components/schemas/AnthropicFileDocumentSource'
              url: '#/components/schemas/AnthropicUrlImageSource'
            propertyName: type
          oneOf:
            - $ref: '#/components/schemas/AnthropicBase64ImageSource'
            - $ref: '#/components/schemas/AnthropicUrlImageSource'
            - $ref: '#/components/schemas/AnthropicFileDocumentSource'
        type:
          enum:
            - image
          type: string
      required:
        - type
        - source
      type: object
```

Блок `tool_result` в `messages[].content[]` (строки 1304–1343 markdown-версии страницы):

```yaml
                      cache_control:
                        $ref: '#/components/schemas/AnthropicCacheControlDirective'
                      content:
                        anyOf:
                          - type: string
                          - items:
                              anyOf:
                                - $ref: '#/components/schemas/AnthropicTextBlockParam'
                                - $ref: >-
                                    #/components/schemas/AnthropicImageBlockParam
                                - properties:
                                    tool_name:
                                      type: string
                                    type:
                                      enum:
                                        - tool_reference
                                      type: string
                                  required:
                                    - type
                                    - tool_name
                                  type: object
                                - $ref: >-
                                    #/components/schemas/AnthropicSearchResultBlockParam
                                - $ref: >-
                                    #/components/schemas/AnthropicDocumentBlockParam
                            type: array
                      is_error:
                        type: boolean
                      tool_use_id:
                        type: string
                      type:
                        enum:
                          - tool_result
                        type: string
                    required:
                      - type
                      - tool_use_id
                    type: object
                  - properties:
                      signature:
```

> Примечание при сохранении: слово `computer` на странице `POST /messages` встречается 0 раз (поиск без учёта регистра по markdown-версии, 2026-12-05).

### Responses API — `POST /responses`

Источник: <https://openrouter.ai/docs/api/api-reference/responses/create-a-response>

Схема `FunctionCallOutputItem` (строки 4979–5010 markdown-версии страницы):

```yaml
    FunctionCallOutputItem:
      allOf:
        - $ref: '#/components/schemas/OpenAIResponseFunctionToolCallOutput'
        - properties:
            output:
              anyOf:
                - type: string
                - items:
                    oneOf:
                      - $ref: '#/components/schemas/InputText'
                      - allOf:
                          - $ref: '#/components/schemas/InputImage'
                          - properties: {}
                            type: object
                        description: >-
                          Image input content item. Provide either an image_url
                          (a URL or a base64 data URL) or the file_id of an
                          uploaded image.
                        example:
                          detail: auto
                          image_url: https://example.com/image.jpg
                          type: input_image
                      - $ref: '#/components/schemas/InputFile'
                  type: array
          type: object
      description: The output from a function call execution
      example:
        call_id: call-abc123
        id: output-abc123
        output: '{"temperature":72,"conditions":"sunny"}'
        status: completed
        type: function_call_output
```

Схема `InputImage` (строки 7503–7534 markdown-версии страницы):

```yaml
    InputImage:
      description: >-
        Image input content item. Provide either an image_url (a URL or a base64
        data URL) or the file_id of an uploaded image.
      example:
        detail: auto
        image_url: https://example.com/image.jpg
        type: input_image
      properties:
        detail:
          enum:
            - auto
            - high
            - low
            - original
          type: string
        file_id:
          type:
            - string
            - 'null'
        image_url:
          type:
            - string
            - 'null'
        type:
          enum:
            - input_image
          type: string
      required:
        - type
        - detail
      type: object
```

Схема `ComputerUseServerTool` (строки 3023–3052 markdown-версии страницы):

```yaml
    ComputerUseServerTool:
      description: Computer use preview tool configuration
      example:
        display_height: 768
        display_width: 1024
        environment: linux
        type: computer_use_preview
      properties:
        display_height:
          type: integer
        display_width:
          type: integer
        environment:
          enum:
            - windows
            - mac
            - linux
            - ubuntu
            - browser
          type: string
        type:
          enum:
            - computer_use_preview
          type: string
      required:
        - type
        - display_height
        - display_width
        - environment
      type: object
```

Схема `OutputComputerCallItem` (строки 5274–5319 markdown-версии страницы):

```yaml
    OutputComputerCallItem:
      example:
        action:
          type: screenshot
        call_id: call-abc123
        id: cu-abc123
        pending_safety_checks: []
        status: completed
        type: computer_call
      properties:
        action: {}
        call_id:
          type: string
        id:
          type: string
        pending_safety_checks:
          items:
            properties:
              code:
                type: string
              id:
                type: string
              message:
                type: string
            required:
              - id
              - code
              - message
            type: object
          type: array
        status:
          enum:
            - completed
            - incomplete
            - in_progress
          type: string
        type:
          enum:
            - computer_call
          type: string
      required:
        - type
        - call_id
        - status
        - pending_safety_checks
      type: object
```

> Примечание при сохранении: строка `computer_call_output` на странице `POST /responses` встречается 1 раз — только в перечислении `ResponseIncludesEnum` (`computer_call_output.output.image_url`); отдельной схемы входного элемента `computer_call_output` на странице нет (2026-12-05).
