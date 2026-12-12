---
title: "NVIDIA NIM — black-forest-labs/flux.3-image-klein, image generation"
source: https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux-3-image-klein-infer
fetched: 2026-12-12
---

> Источник: <https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux-3-image-klein-infer>

#  Infer

# OpenAPI definition

```json
{
  "openapi": "3.1.0",
  "info": {
    "contact": {
      "name": "NVIDIA Support",
      "url": "https://help.nvidia.com/"
    },
    "description": "The NVIDIA NIM REST API. Please see https://docs.api.nvidia.com/nim for more details.",
    "license": {
      "name": "Apache 2.0",
      "url": "https://huggingface.co/datasets/choosealicense/licenses/blob/main/markdown/apache-2.0.md"
    },
    "termsOfService": "https://nvidia.com/legal/terms-of-use",
    "title": "NVIDIA NIM API for black-forest-labs/flux.3-image-klein",
    "version": "1.0.0"
  },
  "servers": [
    {
      "url": "https://ai.api.nvidia.com/v1/"
    }
  ],
  "paths": {
    "/genai/black-forest-labs/flux.3-image-klein": {
      "post": {
        "operationId": "black-forest-labs-flux-3-image-klein-infer",
        "requestBody": {
          "content": {
            "application/json": {
              "schema": {
                "$ref": "#/components/schemas/ImageRequest"
              }
            }
          },
          "required": true
        },
        "responses": {
          "200": {
            "content": {
              "application/json": {
                "schema": {
                  "$ref": "#/components/schemas/ImageResponse"
                }
              }
            },
            "description": "Successful Response"
          },
          "422": {
            "content": {
              "application/json": {
                "schema": {
                  "$ref": "#/components/schemas/HTTPValidationError"
                }
              }
            },
            "description": "Validation Error"
          }
        },
        "summary": " Infer",
        "x-nvai-meta": {
          "examples": [
            {
              "name": "Example 0 t2i",
              "input": {
                "text": "A candid photograph from the wings of a theater, looking out at ballet dancers performing Swan Lake. Dark, blurred onlookers fill the foreground; on stage, ballerinas in white tutus are caught mid-motion under a strong central spotlight. Deep blacks, shadowy purples, and stark white. Grainy mid-20th-century color film, shallow depth of field."
              },
              "output": {
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/input1.jpg"
              },
              "requestJson": "{ \"prompt\": \"<%- input.text %>\", \"mode\": \"Image Generation\", \"steps\": 50, \"seed\": 0 }"
            },
            {
              "name": "Example 1 t2i",
              "input": {
                "text": "Stained glass window of an owl in front of a full moon, thick black lead lines, jewel-toned glass in sapphire, amber and emerald, light shining through."
              },
              "output": {
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/input2.jpg"
              },
              "requestJson": "{ \"prompt\": \"<%- input.text %>\", \"mode\": \"Image Generation\", \"steps\": 50, \"seed\": 0 }"
            },
            {
              "name": "Example 2 t2i",
              "input": {
                "text": "A 1970s pedestrian underpass with a strong central vanishing point. A model in a silver sequin gown and oversized leather bomber stands against the left wall; at the far end, a fox looks back at her. Cold green strip lighting, 28mm, deadpan and cinematic."
              },
              "output": {
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/input3.jpg"
              },
              "requestJson": "{ \"prompt\": \"<%- input.text %>\", \"mode\": \"Image Generation\", \"steps\": 50, \"seed\": 0 }"
            },
            {
              "name": "Example 0 ti2i",
              "input": {
                "text": "Make it a winter night: snow on the roof, the dock and the trees, the lake is frozen, warm yellow light glowing in the cabin windows.",
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/input0.jpg"
              },
              "output": {
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/output0.jpg"
              },
              "requestJson": "{ \"prompt\": \"<%- input.text %>\", \"mode\": \"Image Editing\", \"image\": \"data:image/png;example_id,0\", \"steps\": 50, \"seed\": 0 }"
            },
            {
              "name": "Example 1 ti2i",
              "input": {
                "text": "Turn this photo into 16-bit pixel art with big chunky crisp pixels, like a retro SNES game: ballet dancers on a spotlit stage, a dark silhouetted audience in the foreground, limited color palette.",
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/input1.jpg"
              },
              "output": {
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/output1.jpg"
              },
              "requestJson": "{ \"prompt\": \"<%- input.text %>\", \"mode\": \"Image Editing\", \"image\": \"data:image/png;example_id,1\", \"steps\": 50, \"seed\": 0 }"
            },
            {
              "name": "Example 2 ti2i",
              "input": {
                "text": "Recolor the whole window using only green and black glass.",
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/input2.jpg"
              },
              "output": {
                "image": "https://assets.ngc.nvidia.com/products/api-catalog/flux_3-image-klein/output2.jpg"
              },
              "requestJson": "{ \"prompt\": \"<%- input.text %>\", \"mode\": \"Image Editing\", \"image\": \"data:image/png;example_id,2\", \"steps\": 50, \"seed\": 0 }"
            }
          ],
          "name": "Generate a new image from a text prompt",
          "path": "infer",
          "returns": "Returns an Image artifact that consists from a generated image (JPEG) encoded in base64, finish reason and a seed used during the generation",
          "templates": [
            {
              "requestEjs": {
                "curl": "invoke_url='https://ai.api.nvidia.com/v1/genai/black-forest-labs/flux.3-image-klein'\n\nauthorization_header=\"Authorization: Bearer $NVIDIA_API_KEY\"\naccept_header='Accept: application/json'\ncontent_type_header='Content-Type: application/json'\n\ndata='{\n  <% if (request.mode !== \"Image Generation\") { %>\"prompt\": <%- JSON.stringify(request.prompt).replaceAll('\\'', '\\'\\\\\\'\\'') %>,\n  \"image\": [\"<%- request.image %>\"],<% } else { %>\"prompt\": <%- JSON.stringify(request.prompt).replaceAll('\\'', '\\'\\\\\\'\\'') %>,<% } %>\n  <% switch(request.ratio) {\n    case \"9:16\": %>\"width\": 768,\n  \"height\": 1344,<% break; \n    case \"16:9\": %>\"width\": 1344,\n  \"height\": 768,<% break;\n    case \"4:5\": %>\"width\": 896,\n  \"height\": 1152,<% break;\n    case \"5:4\": %>\"width\": 1152,\n  \"height\": 896,<% break;\n    case \"2:3\": %>\"width\": 832,\n  \"height\": 1216,<% break;\n    case \"3:2\": %>\"width\": 1216,\n  \"height\": 832,<% break;\n    case \"1:1\":\n    default: %>\"width\": 1024,\n  \"height\": 1024,<% break; } %>\n  \"seed\": <%- request.seed %>,\n  \"steps\": <%- request.steps %>\n}'\n\nresponse=$(curl --silent -i -w \"\\n%{http_code}\" --request POST \\\n  --url \"$invoke_url\" \\\n  --header \"$authorization_header\" \\\n  --header \"$accept_header\" \\\n  --header \"$content_type_header\" \\\n  --data \"$data\"\n)\n\nhttp_code=$(echo \"$response\" | tail -n 1)\n\necho \"$response\" | awk '/{/,EOF-1'\n",
                "node.js": "import fetch from \"node-fetch\";\n\nconst invokeUrl = \"https://ai.api.nvidia.com/v1/genai/black-forest-labs/flux.3-image-klein\"\n\nconst headers = {\n    \"Authorization\": \"Bearer $NVIDIA_API_KEY\",\n    \"Accept\": \"application/json\",\n}\n\nconst payload = {\n  <% if (request.mode !== \"Image Generation\") { %>\"prompt\": <%- JSON.stringify(request.prompt).replaceAll('\\'', '\\'\\\\\\'\\'') %>,\n  \"image\": [\"<%- request.image %>\"],<% } else { %>\"prompt\": <%- JSON.stringify(request.prompt).replaceAll('\\'', '\\'\\\\\\'\\'') %>,<% } %>\n  <% switch(request.ratio) {\n    case \"9:16\": %>\"width\": 768,\n  \"height\": 1344,<% break; \n    case \"16:9\": %>\"width\": 1344,\n  \"height\": 768,<% break;\n    case \"4:5\": %>\"width\": 896,\n  \"height\": 1152,<% break;\n    case \"5:4\": %>\"width\": 1152,\n  \"height\": 896,<% break;\n    case \"2:3\": %>\"width\": 832,\n  \"height\": 1216,<% break;\n    case \"3:2\": %>\"width\": 1216,\n  \"height\": 832,<% break;\n    case \"1:1\":\n    default: %>\"width\": 1024,\n  \"height\": 1024,<% break; } %>\n  \"seed\": <%- request.seed %>,\n  \"steps\": <%- request.steps %>\n}\n\nlet response = await fetch(invokeUrl, {\n    method: \"post\",\n    body: JSON.stringify(payload),\n    headers: { \"Content-Type\": \"application/json\", ...headers }\n});\n\nif (response.status != 200) {\n  let errBody = await (await response.blob()).text()\n  throw \"invocation failed with status \" + response.status + \" \" + errBody\n}\nlet response_body = await response.json()\nconsole.log(JSON.stringify(response_body))\n",
                "python": "import requests\n\ninvoke_url = \"https://ai.api.nvidia.com/v1/genai/black-forest-labs/flux.3-image-klein\"\n\nheaders = {\n    \"Authorization\": \"Bearer $NVIDIA_API_KEY\",\n    \"Accept\": \"application/json\",\n}\n\npayload = {\n    <% if (request.mode !== \"Image Generation\") { %>\"prompt\": <%- JSON.stringify(request.prompt).replaceAll('\\'', '\\'\\\\\\'\\'') %>,\n    \"image\": [\"<%- request.image %>\"],<% } else { %>\"prompt\": <%- JSON.stringify(request.prompt).replaceAll('\\'', '\\'\\\\\\'\\'') %>,<% } %>\n    <% switch(request.ratio) {\n      case \"9:16\": %>\"width\": 768,\n    \"height\": 1344,<% break; \n      case \"16:9\": %>\"width\": 1344,\n    \"height\": 768,<% break;\n      case \"4:5\": %>\"width\": 896,\n    \"height\": 1152,<% break;\n      case \"5:4\": %>\"width\": 1152,\n    \"height\": 896,<% break;\n      case \"2:3\": %>\"width\": 832,\n    \"height\": 1216,<% break;\n      case \"3:2\": %>\"width\": 1216,\n    \"height\": 832,<% break;\n      case \"1:1\":\n      default: %>\"width\": 1024,\n    \"height\": 1024,<% break; } %>\n    \"seed\": <%- request.seed %>,\n    \"steps\": <%- request.steps %>\n}\n\nresponse = requests.post(invoke_url, headers=headers, json=payload)\n\nresponse.raise_for_status()\nresponse_body = response.json()\nprint(response_body)\n"
              },
              "response": "{\n    \"artifacts\": [\n        {\n            \"base64\":  \"...very long string...\",\n            \"finishReason\": \"SUCCESS\",\n            \"seed\": 1100106574\n        }\n    ]\n}\n",
              "title": "Example"
            }
          ]
        }
      }
    }
  },
  "components": {
    "schemas": {
      "Artifact": {
        "properties": {
          "base64": {
            "description": "A base64-encoded string of the generated image (JPEG)",
            "examples": [
              "/9j/4AAQSkZ...b+AVZ/9k="
            ],
            "title": "Base64",
            "type": "string"
          },
          "finishReason": {
            "allOf": [
              {
                "$ref": "#/components/schemas/FinishReason"
              }
            ],
            "description": "The result of the generation process. `SUCCESS` indicates success. `ERROR` indicates an error. `CONTENT_FILTERED` indicates the result affected by the content filter"
          },
          "seed": {
            "description": "The seed used during generation",
            "title": "Seed",
            "type": "integer"
          }
        },
        "required": [
          "base64",
          "finishReason",
          "seed"
        ],
        "title": "Artifact",
        "type": "object"
      },
      "FinishReason": {
        "enum": [
          "CONTENT_FILTERED",
          "ERROR",
          "SUCCESS"
        ],
        "title": "FinishReason",
        "type": "string"
      },
      "HTTPValidationError": {
        "properties": {
          "detail": {
            "items": {
              "$ref": "#/components/schemas/ValidationError"
            },
            "title": "Detail",
            "type": "array"
          }
        },
        "title": "HTTPValidationError",
        "type": "object"
      },
      "ImageRequest": {
        "additionalProperties": false,
        "properties": {
          "mode": {
            "enum": [
              "Image Generation",
              "Image Editing"
            ],
            "default": "Image Generation",
            "type": "string",
            "description": "NIM inference mode. If Image Editing is selected an image input is required",
            "title": "Mode"
          },
          "prompt": {
            "description": "What you wish to see in the output image. A strong, descriptive prompt that clearly defines elements, colors, and subjects will lead to better results.",
            "maxLength": 2000,
            "title": "Prompt",
            "type": "string",
            "examples": [
              "a simple coffee shop interior"
            ]
          },
          "height": {
            "default": 1024,
            "description": "Height of the image to generate, in pixels. Only height=1024 is supported",
            "enum": [
              768,
              832,
              896,
              960,
              1024,
              1088,
              1152,
              1216,
              1280,
              1344
            ],
            "title": "Height",
            "type": "integer"
          },
          "width": {
            "default": 1024,
            "description": "Width of the image to generate, in pixels. Only width=1024 is supported",
            "enum": [
              768,
              832,
              896,
              960,
              1024,
              1088,
              1152,
              1216,
              1280,
              1344
            ],
            "title": "Width",
            "type": "integer"
          },
          "cfg_scale": {
            "default": 3.5,
            "description": "How strictly the diffusion process adheres to the prompt text (higher values keep your image closer to your prompt).",
            "exclusiveMinimum": 1,
            "maximum": 20,
            "title": "Cfg Scale",
            "type": "number"
          },
          "image": {
            "type": "null",
            "description": "Preview API NIM supports only a predefined set of images. The image should be in form of `data:image/png;example_id,{example_id}` with example_id in a range [0,3]. ",
            "examples": [
              null
            ],
            "title": "Image"
          },
          "samples": {
            "default": 1,
            "description": "Number of images to generate. Only samples=1 is supported",
            "maximum": 1,
            "minimum": 1,
            "title": "Samples",
            "type": "integer"
          },
          "seed": {
            "default": 0,
            "description": "The seed which governs generation. Changing the seed with other inputs fixed results in different outputs. (Use 0 for a random seed)",
            "exclusiveMaximum": 4294967296,
            "minimum": 0,
            "title": "Seed",
            "type": "integer"
          },
          "steps": {
            "default": 50,
            "description": "The number of diffusion steps applied to generate an output image.",
            "maximum": 50,
            "minimum": 1,
            "title": "Steps",
            "type": "integer"
          }
        },
        "required": [
          "prompt"
        ],
        "title": "ImageRequest",
        "type": "object"
      },
      "ImageResponse": {
        "properties": {
          "artifacts": {
            "items": {
              "$ref": "#/components/schemas/Artifact"
            },
            "maxItems": 1,
            "minItems": 1,
            "title": "Artifacts",
            "type": "array"
          }
        },
        "required": [
          "artifacts"
        ],
        "title": "ImageResponse",
        "type": "object"
      },
      "ValidationError": {
        "properties": {
          "loc": {
            "items": {
              "anyOf": [
                {
                  "type": "string"
                },
                {
                  "type": "integer"
                }
              ]
            },
            "title": "Location",
            "type": "array"
          },
          "msg": {
            "title": "Message",
            "type": "string"
          },
          "type": {
            "title": "Error Type",
            "type": "string"
          }
        },
        "required": [
          "loc",
          "msg",
          "type"
        ],
        "title": "ValidationError",
        "type": "object"
      }
    },
    "securitySchemes": {
      "Token": {
        "type": "http",
        "scheme": "bearer"
      }
    }
  },
  "security": [
    {
      "Token": []
    }
  ]
}
```
