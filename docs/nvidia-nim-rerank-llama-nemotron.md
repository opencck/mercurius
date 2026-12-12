---
title: "NVIDIA NIM — llama-nemotron-rerank-1b-v2, reranking"
source: https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-rerank-1b-v2-infer
fetched: 2026-12-12
---

> Источник: <https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-rerank-1b-v2-infer>

# Rank passages by their relation to a query.

Order a list of passages by their relation to a query.

Note that if a given query + passage pair is longer than the ranking model's context window,
it will be automatically truncated.

# OpenAPI definition

```json
{
  "openapi": "3.1.0",
  "info": {
    "title": "NVIDIA NIM API for nvidia/llama-nemotron-rerank-1b-v2",
    "description": "The NVIDIA NIM REST API. Please see https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-rerank-1b-v2 for more details.",
    "version": "1.0.0",
    "termsOfService": "https://nvidia.com/legal/terms-of-use",
    "contact": {
      "name": "NVIDIA Support",
      "url": "https://help.nvidia.com/"
    }
  },
  "servers": [
    {
      "url": "https://ai.api.nvidia.com/v1"
    }
  ],
  "paths": {
    "/retrieval/nvidia/llama-nemotron-rerank-1b-v2/reranking": {
      "post": {
        "tags": [
          "Reranking"
        ],
        "summary": "Rank passages by their relation to a query.",
        "description": "Order a list of passages by their relation to a query.\n\nNote that if a given query + passage pair is longer than the ranking model's context window,\nit will be automatically truncated.",
        "operationId": "rank",
        "requestBody": {
          "content": {
            "application/json": {
              "schema": {
                "$ref": "#/components/schemas/RankRequest"
              }
            }
          },
          "required": true
        },
        "x-nvai-meta": {
          "name": "Passage Reranking",
          "description": "Ranks a list of passages based on their relevance to a provided query using a specific model.",
          "path": "create",
          "examples": [
            {
              "name": "Passage Reranking",
              "description": "Ranks a list of passages based on their relevance to a provided query using a specific model.",
              "requestJson": "{\n  \"model\": \"nvidia/llama-nemotron-rerank-1b-v2\",\n  \"query\": {\n    \"text\": \"What is the GPU memory bandwidth of H100 SXM?\"\n  },\n  \"passages\": [\n    {\n      \"text\": \"The Hopper GPU is paired with the Grace CPU using NVIDIA's ultra-fast chip-to-chip interconnect, delivering 900GB/s of bandwidth, 7X faster than PCIe Gen5. This innovative design will deliver up to 30X higher aggregate system memory bandwidth to the GPU compared to today's fastest servers and up to 10X higher performance for applications running terabytes of data.\"\n    },\n    {\n      \"text\": \"A100 provides up to 20X higher performance over the prior generation and can be partitioned into seven GPU instances to dynamically adjust to shifting demands. The A100 80GB debuts the world's fastest memory bandwidth at over 2 terabytes per second (TB/s) to run the largest models and datasets.\"\n    },\n    {\n      \"text\": \"Accelerated servers with H100 deliver the compute power—along with 3 terabytes per second (TB/s) of memory bandwidth per GPU and scalability with NVLink and NVSwitch™.\"\n    }\n  ]\n}\n",
              "responseJson": "{\n  \"rankings\": [\n    {\n      \"index\": 2,\n      \"logit\": 4.55078125\n    },\n    {\n      \"index\": 0,\n      \"logit\": -1.70703125\n    },\n    {\n      \"index\": 1,\n      \"logit\": -5.12109375\n    }\n  ],\n  \"usage\": {\n    \"prompt_tokens\": 233,\n    \"total_tokens\": 233\n  }\n}\n"
            },
            {
              "name": "Passage Reranking",
              "description": "Ranks a list of passages based on their relevance to a provided query using a specific model.",
              "requestJson": "{\n  \"model\": \"nvidia/llama-nemotron-rerank-1b-v2\",\n  \"query\": {\n    \"text\": \"What are the benefits of NVIDIA Morpheus?\"\n  },\n  \"passages\": [\n    {\n      \"text\": \"Morpheus integrates tools to make it easier to build cybersecurity solutions. Built on the NVIDIA AI platform, including RAPIDS™ libraries, deep learning frameworks, and NVIDIA Triton™ Inference Server, Morpheus simplifies the analysis of logs and telemetry to help detect and mitigate security threats.\"\n    },\n    {\n      \"text\": \"Morpheus can receive rich, real-time network telemetry from every NVIDIA® BlueField® DPU-accelerated server and NVIDIA DOCA™-based application, including Telemetry Flow Inspector and App Shield, in the data center without impacting performance. Integrating the framework into a third-party cybersecurity offering brings the world&aposs best AI computing to communication networks.\"\n    },\n    {\n      \"text\": \"Morpheus is a GPU-accelerated SDK enabling, for the first time, the ability to inspect all network traffic in real time, flag anomalies, and provide insights on these anomalies so that threats can be addressed quickly.\"\n    },\n    {\n      \"text\": \"Integrate Triton Inference Server into DevOps and MLOps solutions such as Kubernetes for scaling and Prometheus for monitoring. It can also be used in all major cloud and on-premises AI and MLOps platforms.\"\n    },\n    {\n      \"text\": \"NVIDIA AI Enterprise, including NVIDIA Triton Inference Server, is a secure, production-ready AI software platform designed to accelerate time to value with support, security, and API stability.\"\n    },\n    {\n      \"text\": \"Morpheus ('Fashioner', derived from the Ancient Greek: μορφή meaning 'form, shape') is a god associated with sleep and dreams. In Ovid's Metamorphoses he is the son of Somnus and appears in dreams in human form. From the Middle Ages, the name began to stand more generally for the god of dreams, or of sleep.\"\n    }\n  ]\n}\n",
              "responseJson": "{\n  \"rankings\": [\n    {\n      \"index\": 0,\n      \"logit\": 11.375\n    },\n    {\n      \"index\": 2,\n      \"logit\": 10.2421875\n    },\n    {\n      \"index\": 1,\n      \"logit\": 10.2421875\n    },\n    {\n      \"index\": 3,\n      \"logit\": -9.1015625\n    },\n    {\n      \"index\": 4,\n      \"logit\": -10.2421875\n    },\n    {\n      \"index\": 5,\n      \"logit\": -15.9296875\n    }\n  ],\n  \"usage\": {\n    \"prompt_tokens\": 434,\n    \"total_tokens\": 434\n  }\n}\n"
            }
          ],
          "templates": [
            {
              "title": "Synchronous requests",
              "requestEjs": {
                "python": "",
                "node.js": "",
                "curl": "invoke_url=\"https://ai.api.nvidia.com/v1/retrieval/nvidia/llama-nemotron-rerank-1b-v2/reranking\"\n\nauthorization_header=\"Authorization: Bearer $NVIDIA_API_KEY\"\naccept_header=\"Accept: application/json\"\ncontent_type_header=\"Content-Type: application/json\"\n\ndata=$'{\n  \"model\": \"<%- request.model %>\",\n  \"query\": {\n    \"text\": \"<%- request.query.text.replace(/'/g, \"\\\\'\") %>\"\n  },\n  \"passages\": [<% request.passages.forEach(function(passage, idx) { %>\n    {\n      \"text\": \"<%- passage.text.replace(/'/g, \"\\\\'\") %>\"\n    }<% if (idx < request.passages.length - 1) { %>,<% } %>\n  <% }); %>\n  ]\n}'\n\nresponse=$(curl -s -X POST \"$invoke_url\" -H \"$authorization_header\" -H \"$accept_header\" -H \"$content_type_header\" -d \"$data\")\n\necho \"$response\"\n"
              }
            }
          ]
        },
        "responses": {
          "200": {
            "description": "The ranked list of texts.",
            "content": {
              "application/json": {
                "schema": {
                  "$ref": "#/components/schemas/RankResponse"
                }
              }
            }
          },
          "402": {
            "description": "Payment Required",
            "content": {
              "application/json": {
                "schema": {
                  "$ref": "#/components/schemas/PaymentRequiredError"
                }
              }
            }
          },
          "422": {
            "description": "The request was invalid.",
            "content": {
              "application/json": {
                "schema": {
                  "$ref": "#/components/schemas/HTTPValidationError"
                }
              }
            }
          }
        }
      }
    }
  },
  "security": [
    {
      "Token": []
    }
  ],
  "components": {
    "securitySchemes": {
      "Token": {
        "type": "http",
        "scheme": "bearer"
      }
    },
    "schemas": {
      "MultiModalData": {
        "properties": {
          "text": {
            "type": "string",
            "maxLength": 14598366,
            "minLength": 1,
            "pattern": ".*",
            "title": "Text"
          }
        },
        "required": [
          "text"
        ],
        "title": "MultiModalData",
        "type": "object"
      },
      "RankRequest": {
        "properties": {
          "model": {
            "type": "string",
            "title": "Model",
            "description": "The model to use for ranking.",
            "default": "nvidia/llama-nemotron-rerank-1b-v2"
          },
          "query": {
            "$ref": "#/components/schemas/MultiModalData"
          },
          "passages": {
            "items": {
              "$ref": "#/components/schemas/MultiModalData"
            },
            "type": "array",
            "title": "Passages",
            "description": "The list of passages to rank.",
            "minItems": 1,
            "maxItems": 1000
          },
          "truncate": {
            "type": "string",
            "enum": [
              "NONE",
              "END"
            ],
            "title": "Truncate",
            "description": "How to truncate the input if it's too long for the model.",
            "default": "END"
          }
        },
        "required": [
          "model",
          "query",
          "passages"
        ],
        "title": "RankRequest",
        "type": "object"
      },
      "RankResponse": {
        "properties": {
          "rankings": {
            "items": {
              "$ref": "#/components/schemas/Ranking"
            },
            "type": "array",
            "title": "Rankings",
            "description": "The ranked list of passages."
          }
        },
        "required": [
          "rankings"
        ],
        "title": "RankResponse",
        "type": "object"
      },
      "Ranking": {
        "properties": {
          "index": {
            "type": "integer",
            "title": "Index",
            "description": "The index of the passage in the original list."
          },
          "logit": {
            "type": "number",
            "title": "Logit",
            "description": "The logit score for the passage."
          }
        },
        "required": [
          "index",
          "logit"
        ],
        "title": "Ranking",
        "type": "object"
      },
      "PaymentRequiredError": {
        "properties": {
          "detail": {
            "type": "string",
            "title": "Detail",
            "description": "Error detail message."
          },
          "type": {
            "type": "string",
            "title": "Type",
            "description": "Error type."
          }
        },
        "required": [
          "detail",
          "type"
        ],
        "title": "PaymentRequiredError",
        "type": "object"
      },
      "HTTPValidationError": {
        "properties": {
          "detail": {
            "items": {
              "$ref": "#/components/schemas/ValidationError"
            },
            "type": "array",
            "title": "Detail"
          }
        },
        "title": "HTTPValidationError",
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
            "type": "array",
            "title": "Location"
          },
          "msg": {
            "type": "string",
            "title": "Message"
          },
          "type": {
            "type": "string",
            "title": "Error Type"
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
    }
  },
  "x-readme": {
    "explorer-enabled": true,
    "proxy-enabled": true
  }
}
```
