---
title: "NVIDIA NIM — Visual Models APIs (overview)"
source: https://docs.api.nvidia.com/nim/reference/visual-models-apis
fetched: 2026-12-12
---

> Источник: <https://docs.api.nvidia.com/nim/reference/visual-models-apis>

# Visual Models APIs

# Overview

## Models

### black forest labs

| Model                                                                              | Endpoint                                                                     |
| :--------------------------------------------------------------------------------- | :--------------------------------------------------------------------------- |
| [black forest labs / flux.1-dev](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_1-dev)                 | [Infer (flux.1-dev)](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_1-dev-infer)                 |
| [black forest labs / flux.1-schnell](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_1-schnell)         | [Infer (flux.1-schnell)](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_1-schnell-infer)         |
| [black forest labs / flux.2-klein-4b](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_2-klein-4b)       | [Infer (flux.2-klein-4b)](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux_2-klein-4b-infer)       |
| [black-forest-labs / flux-3-image-klein](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux-3-image-klein) | [Infer (flux-3-image-klein)](https://docs.api.nvidia.com/nim/reference/black-forest-labs-flux-3-image-klein-infer) |

### google

| Model                                                               | Endpoint                                                                                           |
| :------------------------------------------------------------------ | :------------------------------------------------------------------------------------------------- |
| [google / diffusiongemma-26b-a4b-it](https://docs.api.nvidia.com/nim/reference/diffusiongemma-26b-a4b-it) | [Request response from the model (diffusiongemma-26b-a4b-it)](https://docs.api.nvidia.com/nim/reference/diffusiongemma-26b-a4b-it-infer) |
| [google / gemma-3-27b-it](https://docs.api.nvidia.com/nim/reference/google-gemma-3-27b-it)                | [Request response from the model (gemma-3-27b-it)](https://docs.api.nvidia.com/nim/reference/google-gemma-3-27b-it-infer)                |
| [google / gemma-3n-e4b-it](https://docs.api.nvidia.com/nim/reference/google-gemma-3n-e4b-it)              | [Request response from the model (gemma-3n-e4b-it)](https://docs.api.nvidia.com/nim/reference/google-gemma-3n-e4b-it-infer)              |
| [google / gemma-4-31b-it](https://docs.api.nvidia.com/nim/reference/google-gemma-4-31b-it)                | [Request response from the model (google-gemma-4-31b-it)](https://docs.api.nvidia.com/nim/reference/google-gemma-4-31b-it-infer)         |

### hive

| Model                                                                        | Endpoint                                                                                                      |
| :--------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------ |
| [hive / ai-generated-image-detection](https://docs.api.nvidia.com/nim/reference/hive-ai-generated-image-detection) | [Request response from the model (ai-generated-image-detection)](https://docs.api.nvidia.com/nim/reference/hive-ai-generated-image-detection-infer) |
| [hive / deepfake-image-detection](https://docs.api.nvidia.com/nim/reference/hive-deepfake-image-detection)         | [Infer (deepfake-image-detection)](https://docs.api.nvidia.com/nim/reference/hive-deepfake-image-detection-infer)                                   |

### meta

| Model                                                  | Endpoint                                                                                |
| :----------------------------------------------------- | :-------------------------------------------------------------------------------------- |
| [meta / llama-guard-4-12b](https://docs.api.nvidia.com/nim/reference/meta-llama-guard-4-12b) | [Request response from the model (llama-guard-4-12b)](https://docs.api.nvidia.com/nim/reference/meta-llama-guard-4-12b-infer) |

### microsoft

| Model                                                                            | Endpoint                                                                                                     |
| :------------------------------------------------------------------------------- | :----------------------------------------------------------------------------------------------------------- |
| [microsoft / phi-4-multimodal-instruct](https://docs.api.nvidia.com/nim/reference/microsoft-phi-4-multimodal-instruct) | [Request response from the model (phi-4-multimodal-instruct)](https://docs.api.nvidia.com/nim/reference/microsoft-phi-4-multimodal-instruct-infer) |
| [microsoft / trellis](https://docs.api.nvidia.com/nim/reference/microsoft-trellis)                                     | [Infer (trellis)](https://docs.api.nvidia.com/nim/reference/microsoft-trellis-infer)                                                               |

### minimaxai

| Model                                              | Endpoint                                                               |
| :------------------------------------------------- | :--------------------------------------------------------------------- |
| [minimaxai / minimax-m3](https://docs.api.nvidia.com/nim/reference/minimaxai-minimax-m3) | [Create a model response (minimax-m3)](https://docs.api.nvidia.com/nim/reference/minimaxai-minimax-m3-infer) |

### mistralai

| Model                                                                                              | Endpoint                                                                                                                       |
| :------------------------------------------------------------------------------------------------- | :----------------------------------------------------------------------------------------------------------------------------- |
| [mistralai / mistral-large-3-675b-instruct-2512](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-large-3-675b-instruct-2512) | [Request response from the model (mistral-large-3-675b-instruct-2512)](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-large-3-675b-instruct-2512-infer) |
| [mistralai / ministral-14b-instruct-2512](https://docs.api.nvidia.com/nim/reference/mistralai-ministral-14b-instruct-2512)               | [Request response from the model (ministral-14b-instruct-2512)](https://docs.api.nvidia.com/nim/reference/mistralai-ministral-14b-instruct-2512-infer)               |
| [mistralai / mistral-medium-3.5-128b](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-medium-3-5-128b)                       | [Request response from the model (mistralai-mistral-medium-3.5-128b)](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-medium-3-5-128b-infer)             |
| [mistralai / mistral-small-4-119b-2603](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-small-4-119b-2603)                   | [Request response from the model (mistralai-mistral-small-4-119b-2603)](https://docs.api.nvidia.com/nim/reference/mistralai-mistral-small-4-119b-2603-infer)         |

### moonshot ai

| Model                                               | Endpoint                                                                      |
| :-------------------------------------------------- | :---------------------------------------------------------------------------- |
| [moonshot ai / kimi-k2.6](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k2-6) | [Request response from the model (kimi-k2.6)](https://docs.api.nvidia.com/nim/reference/moonshotai-kimi-k2-6-infer) |

### nvidia

| Model                                                                                                | Endpoint                                                                                                                                        |
| :--------------------------------------------------------------------------------------------------- | :---------------------------------------------------------------------------------------------------------------------------------------------- |
| [nvidia / bevformer](https://docs.api.nvidia.com/nim/reference/nvidia-bevformer)                                                           | [Post V1 Bevformer Process (bevformer)](https://docs.api.nvidia.com/nim/reference/nvidia-bevformer-infer)                                                                             |
| [nvidia / cosmos-predict1-7b](https://docs.api.nvidia.com/nim/reference/nvidia-cosmos-1_0-diffusion-7b)                                    | -                                                                                                                                               |
| [nvidia / ising-calibration-1.5-31b](https://docs.api.nvidia.com/nim/reference/nvidia-ising-calibration-1-5-31b)                           | [Request response from the model (ising-calibration-1.5-31b)](https://docs.api.nvidia.com/nim/reference/nvidia-ising-calibration-1-5-31b-infer)                                       |
| [nvidia / nemoretriever-parse](https://docs.api.nvidia.com/nim/reference/nvidia-nemoretriever-parse)                                       | [Request response from the model (nemoretriever-parse)](https://docs.api.nvidia.com/nim/reference/nvidia-nemoretriever-parse-infer)                                                   |
| [nvidia / nemotron-3-nano-omni-30b-a3b-reasoning](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-nano-omni-30b-a3b-reasoning) | [Request response from the model (nvidia-nemotron-3-nano-omni-30b-a3b-reasoning)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3-nano-omni-30b-a3b-reasoning)            |
| [nvidia / nemotron-3\_5-super-vl-120b-a12b](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-super-vl-120b-a12b)              | [Creates a model response for the given chat conversation (nemotron-3\_5-super-vl-120b-a12b)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-3_5-super-vl-120b-a12b-infer) |
| [nvidia / nemotron-nano-12b-v2-vl](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-nano-12b-v2-vl)                               | [Request response from the model (nemotron-nano-12b-v2-vl)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-nano-12b-v2-vl-infer)                                           |
| [nvidia / nemotron-parse](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-parse)                                                 | [Request response from the model (nemotron-parse)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-parse-infer)                                                             |
| [nvidia / nemotron-parse-2.0](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-parse-2_0)                                         | [Request response from the model (nemotron-parse-2.0)](https://docs.api.nvidia.com/nim/reference/nvidia-nemotron-parse-2_0-infer)                                                     |
| [nvidia / nv-dinov2](https://docs.api.nvidia.com/nim/reference/nvidia-nv-dinov2)                                                           | [Run inference on the input image (nv-dinov2)](https://docs.api.nvidia.com/nim/reference/nvidia-nv-dinov2-infer)                                                                      |
| [nvidia / nv-grounding-dino](https://docs.api.nvidia.com/nim/reference/nvidia-nv-grounding-dino)                                           | [Run inference on the input image/video for a given text prompt (nv-grounding-dino)](https://docs.api.nvidia.com/nim/reference/nvidia-nv-grounding-dino-infer)                        |
| [nvidia / retail-object-detection](https://docs.api.nvidia.com/nim/reference/nvidia-retail-object-detection)                               | [Request response from the model (retail-object-detection)](https://docs.api.nvidia.com/nim/reference/nvidia-retail-object-detection-infer)                                           |
| [nvidia / sparsedrive](https://docs.api.nvidia.com/nim/reference/nvidia-sparsedrive)                                                       | [Post V1 Sparsedrive Inference (sparsedrive)](https://docs.api.nvidia.com/nim/reference/nvidia-sparsedrive-infer)                                                                     |
| [nvidia / streampetr](https://docs.api.nvidia.com/nim/reference/nvidia-streampetr)                                                         | [Post V1 Streampetr Process (streampetr)](https://docs.api.nvidia.com/nim/reference/nvidia-streampetr-infer)                                                                          |
| [nvidia / vila](https://docs.api.nvidia.com/nim/reference/nvidia-vila)                                                                     | [Request response from the model (vila)](https://docs.api.nvidia.com/nim/reference/nvidia-vila-infer)                                                                                 |
| [nvidia / visual-changenet](https://docs.api.nvidia.com/nim/reference/nvidia-visual-changenet)                                             | [Request response from the model (visual-changenet)](https://docs.api.nvidia.com/nim/reference/nvidia-visual-changenet-infer)                                                         |

### stabilityai

| Model                                                                                | Endpoint                                                                                          |
| :----------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------ |
| [stabilityai / stable-diffusion-3-medium](https://docs.api.nvidia.com/nim/reference/stabilityai-stable-diffusion-3-medium) | [Request generation (stable-diffusion-3-medium)](https://docs.api.nvidia.com/nim/reference/stabilityai-stable-diffusion-3-medium-infer) |
| [stabilityai / stable-diffusion-xl](https://docs.api.nvidia.com/nim/reference/stabilityai-stable-diffusion-xl)             | [Request generation (stable-diffusion-xl)](https://docs.api.nvidia.com/nim/reference/stabilityai-stable-diffusion-xl-infer)             |
| [stabilityai / stable-video-diffusion](https://docs.api.nvidia.com/nim/reference/stabilityai-stable-video-diffusion)       | [Request generation (stable-video-diffusion)](https://docs.api.nvidia.com/nim/reference/stabilityai-stable-video-diffusion-infer)       |

### stepfun-ai

| Model                                                        | Endpoint                                                                                          |
| :----------------------------------------------------------- | :------------------------------------------------------------------------------------------------ |
| [stepfun-ai / step-3.7-flash](https://docs.api.nvidia.com/nim/reference/stepfun-ai-step-3-7-flash) | [Creates a model response for a given chat (step-3-7-flash)](https://docs.api.nvidia.com/nim/reference/stepfun-ai-step-3-7-flash-infer) |
| [stepfun-ai / step-5-preview](https://docs.api.nvidia.com/nim/reference/stepfun-ai-step-5-preview) | [Create a chat completion (step-5-preview)](https://docs.api.nvidia.com/nim/reference/stepfun-ai-step-5-preview-infer)                  |
