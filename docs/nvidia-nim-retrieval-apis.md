---
title: "NVIDIA NIM — Retrieval APIs (overview)"
source: https://docs.api.nvidia.com/nim/reference/retrieval-apis
fetched: 2026-12-12
---

> Источник: <https://docs.api.nvidia.com/nim/reference/retrieval-apis>

# Retrieval APIs

# Overview

NeMo Retrieval NIM API endpoints provide easy access to models to perform semantic search of enterprise data and deliver highly precise answers. Developers use these APIs, which are organized as a collection of NIMs, to create robust copilots, chatbots, and AI assistants from start to finish. NeMo Retriever NIMs enhance text question-answering retrieval and increase accuracy by reranking possible candidates.

## Models

### baai

| Model                            | Endpoint                                                                                                                          |
| :------------------------------- | :-------------------------------------------------------------------------------------------------------------------------------- |
| [baai / bge-m3](https://docs.api.nvidia.com/nim/reference/baai-bge-m3) | [Creates an embedding vector from the input text (bge-m3)](https://docs.api.nvidia.com/nim/reference/baai-bge-m3-invoke)                                                |
| [baai / bge-m3](https://docs.api.nvidia.com/nim/reference/baai-bge-m3) | [Gets the result of an earlier function invocation request that returned a status of 202 (bge-m3)](https://docs.api.nvidia.com/nim/reference/baai-bge-m3-statuspolling) |

### nvidia

| Model                                                                                                  | Endpoint                                                                                                                                              |
| :----------------------------------------------------------------------------------------------------- | :---------------------------------------------------------------------------------------------------------------------------------------------------- |
| [nvidia / embed-qa-4](https://docs.api.nvidia.com/nim/reference/nvidia-embed-qa-4)                                                           | [Create embedding vector (embed-qa-4)](https://docs.api.nvidia.com/nim/reference/nvidia-embedding-2b-infer)                                                                                 |
| [nvidia / llama-3.2-nemoretriever-1b-vlm-embed-v1](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nemoretriever-1b-vlm-embed-v1) | [Creates an embedding vector from the input text (llama-3.2-nemoretriever-1b-vlm-embed-v1)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nemoretriever-1b-vlm-embed-v1-infer) |
| [nvidia / llama-3.2-nemoretriever-300m-embed-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nemoretriever-300m-embed-v2)     | [Creates an embedding vector from the input text (llama-3.2-nemoretriever-300m-embed-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nemoretriever-300m-embed-v2-infer)     |
| [nvidia / llama-3.2-nemoretriever-500m-rerank-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nemoretriever-500m-rerank-v2)   | [Rank passages by their relation to a query (llama-3.2-nemoretriever-500m-rerank-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nemoretriever-500m-rerank-v2-infer)        |
| [nvidia / llama-3.2-nv-embedqa-1b-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nv-embedqa-1b-v2)                           | [Creates an embedding vector from the input text (llama-3.2-nv-embedqa-1b-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nv-embedqa-1b-v2-infer)                           |
| [nvidia / llama-3.2-nv-rerankqa-1b-v1](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nv-rerankqa-1b-v1)                         | [Rank passages by their relation to a query (llama-3.2-nv-rerankqa-1b-v1)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nv-rerankqa-1b-v1-infer)                              |
| [nvidia / llama-3.2-nv-rerankqa-1b-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nv-rerankqa-1b-v2)                         | [Rank passages by their relation to a query (llama-3.2-nv-rerankqa-1b-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-3_2-nv-rerankqa-1b-v2-infer)                              |
| [nvidia / llama-nemotron-embed-1b-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-embed-1b-v2)                           | [Creates an embedding vector from the input text (llama-nemotron-embed-1b-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-embed-1b-v2-infer)                           |
| [nvidia / llama-nemotron-embed-vl-1b-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-embed-vl-1b-v2)                     | [Creates an embedding vector from the input text (llama-nemotron-embed-vl-1b-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-embed-vl-1b-v2-infer)                     |
| [nvidia / llama-nemotron-rerank-1b-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-rerank-1b-v2)                         | [Rank passages by their relation to a query (llama-nemotron-rerank-1b-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-rerank-1b-v2-infer)                              |
| [nvidia / llama-nemotron-rerank-vl-1b-v2](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-rerank-vl-1b-v2)                   | [Rank passages by their relation to a query (llama-nemotron-rerank-vl-1b-v2)](https://docs.api.nvidia.com/nim/reference/nvidia-llama-nemotron-rerank-vl-1b-v2-infer)                        |
| [nvidia / nemotron-3-embed-1b](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-embed-1b)                                         | [Creates an embedding vector from the input text. (nemotron-3-embed-1b)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-embed-1b-infer)                                        |
| [nvidia / nemotron-3.5-embed-1b](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-embed-1b)                                     | [Creates an embedding vector from the input text, image, or text and image (nemotron-3.5-embed-1b)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-embed-1b-infer)           |
| [nvidia / nemotron-3.5-embed-8b](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-embed-8b)                                     | [Creates an embedding vector from the input text, image, or text and image (nemotron-3\_5-embed-8b)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-embed-8b-infer)          |
| [nvidia / nemotron-3.5-parse](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-parse)                                           | [Extract Markdown from rendered document (nemotron-3.5-parse)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-parse-infer)                                                   |
| [nvidia / nemotron-3.5-rerank-8b](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-rerank-8b)                                   | [Rank passages by their relation to a query (nemotron-3.5-rerank-8b)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-rerank-8b-infer)                                        |
| [nvidia / nvclip](https://docs.api.nvidia.com/nim/reference/nvidia-nvclip)                                                                   | [Creates an embedding vector representing the input text or image (nvclip)](https://docs.api.nvidia.com/nim/reference/nvidia-nvclip-infer)                                                  |
| [nvidia / nv-embedqa-e5-v5](https://docs.api.nvidia.com/nim/reference/nvidia-nv-embedqa-e5-v5)                                               | [Creates an embedding vector from the input text (nv-embedqa-e5-v5)](https://docs.api.nvidia.com/nim/reference/nvidia-nv-embedqa-e5-v5-infer)                                               |
| [nvidia / nv-rerankqa-mistral-4b-v3](https://docs.api.nvidia.com/nim/reference/nvidia-nv-rerankqa-mistral-4b-v3)                             | [Rank passages by their relation to a query (nv-rerankqa-mistral-4b-v3)](https://docs.api.nvidia.com/nim/reference/nvidia-nv-rerankqa-mistral-4b-v3-infer)                                  |

### snowflake

| Model                                                      | Endpoint                                                                                                                                               |
| :--------------------------------------------------------- | :----------------------------------------------------------------------------------------------------------------------------------------------------- |
| [snowflake / arctic-embed-l](https://docs.api.nvidia.com/nim/reference/snowflake-arctic-embed-l) | [Creates an embedding vector from the input text (arctic-embed-l)](https://docs.api.nvidia.com/nim/reference/snowflake-arctic-embed-l-invoke)                                                |
| [snowflake / arctic-embed-l](https://docs.api.nvidia.com/nim/reference/snowflake-arctic-embed-l) | [Gets the result of an earlier function invocation request that returned a status of 202 (arctic-embed-l)](https://docs.api.nvidia.com/nim/reference/snowflake-arctic-embed-l-statuspolling) |
