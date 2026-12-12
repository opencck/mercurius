---
title: "NVIDIA NIM — Multimodal APIs (overview)"
source: https://docs.api.nvidia.com/nim/reference/multimodal-apis
fetched: 2026-12-12
---

> Источник: <https://docs.api.nvidia.com/nim/reference/multimodal-apis>

# Multimodal APIs

# Overview

## Models

### black-forest-labs

| Model                                                                              | Endpoint                                                                                               |
| :--------------------------------------------------------------------------------- | :----------------------------------------------------------------------------------------------------- |
| [black-forest-labs / flux.1-kontext-dev](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_1-kontext-dev) | [Request response from the model (flux.1-kontext-dev)](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_1-kontext-dev-infer) |

### google

| Model                                      | Endpoint                                                                  |
| :----------------------------------------- | :------------------------------------------------------------------------ |
| [google / paligemma](https://docs.api.nvidia.com/nim/reference/google-paligemma) | [Request response from the model (paligemma)](https://docs.api.nvidia.com/nim/reference/google-paligemma-infer) |
| [google / paligemma](https://docs.api.nvidia.com/nim/reference/google-paligemma) | [Status polling (paligemma)](https://docs.api.nvidia.com/nim/reference/google-paligemma-statuspolling)          |

### meta

| Model                                                                          | Endpoint                                                                                                        |
| :----------------------------------------------------------------------------- | :-------------------------------------------------------------------------------------------------------------- |
| [meta / llama-3.2-11b-vision-instruct](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-11b-vision-instruct) | [Request response from the model (llama-3.2-11b-vision-instruct)](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-11b-vision-instruct-infer) |
| [meta / llama-3.2-11b-vision-instruct](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-11b-vision-instruct) | [Status polling (llama-3.2-11b-vision-instruct)](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-11b-vision-instruct-statuspolling)          |
| [meta / llama-3.2-90b-vision-instruct](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-90b-vision-instruct) | [Request response from the model (llama-3.2-90b-vision-instruct)](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-90b-vision-instruct-infer) |
| [meta / llama-3.2-90b-vision-instruct](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-90b-vision-instruct) | [Status polling (llama-3.2-90b-vision-instruct)](https://docs.api.nvidia.com/nim/reference/meta-llama-3_2-90b-vision-instruct-statuspolling)          |
| [meta / muse-glimmer-30b](https://docs.api.nvidia.com/nim/reference/meta-muse-glimmer-30b)                           | [Creates a model response for the given chat (muse-glimmer-30b)](https://docs.api.nvidia.com/nim/reference/meta-muse-glimmer-30b-infer)               |

### minimaxai

| Model                                                              | Endpoint                                                                                       |
| :----------------------------------------------------------------- | :--------------------------------------------------------------------------------------------- |
| [minimaxai / minimax-m3.1-flash](https://docs.api.nvidia.com/nim/reference/minimaxai-minimax-m3-1-flash) | [Request response from the model (minimax-m3.1-flash)](https://docs.api.nvidia.com/nim/reference/minimaxai-minimax-m3-1-flash-infer) |

### mistralai

| Model                                                                        | Endpoint                                                                                                 |
| :--------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------- |
| [mistralai / mistral-large-4-1t-a52b](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-large-4-1t-a52b) | [Request response from the model (mistral-large-4-1t-a52b)](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-large-4-1t-a52b-infer) |

### moonshotai

| Model                                                      | Endpoint                                                                               |
| :--------------------------------------------------------- | :------------------------------------------------------------------------------------- |
| [moonshotai / kimi-k2.5](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k2-5)         | [Request response from the model (kimi-k2.5)](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k2-5-infer)          |
| [moonshotai / kimi-k2.5](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k2-5)         | [Status polling (kimi-k2.5)](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k2-5-statuspolling)                   |
| [moonshotai / kimi-k3.1-pro](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k3_1-pro) | [Request response from the model (kimi-k3\_1-pro)](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k3_1-pro-infer) |

### nvidia

| Model                                                                          | Endpoint                                                                                                                |
| :----------------------------------------------------------------------------- | :---------------------------------------------------------------------------------------------------------------------- |
| [nvidia / deepseek-v4.1-flash](https://docs.api.nvidia.com/nim/reference/nvidia-deepseek-v4_1-flash)                 | [Creates a model response for the given chat conversation. (deepseek-v4.1-flash)](https://docs.api.nvidia.com/nim/reference/nvidia-deepseek-v4_1-flash-infer) |
| [nvidia / kumo-relational](https://docs.api.nvidia.com/nim/reference/nvidia-kumo-relational)                         | [Run a Kumo Relational prediction (kumo-relational)](https://docs.api.nvidia.com/nim/reference/nvidia-kumo-relational-statuspolling)                          |
| [nvidia / kumo-tabular](https://docs.api.nvidia.com/nim/reference/nvidia-kumo-tabular)                               | [Run a one-shot Kumo Tabular prediction (kumo-tabular)](https://docs.api.nvidia.com/nim/reference/nvidia-kumo-tabular-statuspolling)                          |
| [nvidia / nemotron-3-content-safety](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-content-safety)     | [Request response from the model (nemotron-3-content-safety)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-content-safety-infer)               |
| [nvidia / nemotron-3-content-safety](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-content-safety)     | [Status polling (nemotron-3-content-safety)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-content-safety-statuspolling)                        |
| [nvidia / nemotron-3.5-content-safety](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-5-content-safety) | [Request response from the model (nemotron-3-5-content-safety)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-5-content-safety-infer)           |

### qwen

| Model                                                  | Endpoint                                                                                |
| :----------------------------------------------------- | :-------------------------------------------------------------------------------------- |
| [qwen / qwen3.5-122b-a10b](https://docs.api.nvidia.com/nim/reference/qwen-qwen3-5-122b-a10b) | [Request response from the model (qwen3.5-122b-a10b)](https://docs.api.nvidia.com/nim/reference/qwen-qwen3-5-122b-a10b-infer) |
