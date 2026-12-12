---
title: "build.nvidia.com — nemotron-transcribe (model card)"
source: https://build.nvidia.com/nvidia/nemotron-transcribe
fetched: 2026-12-12
---

> Источник: <https://build.nvidia.com/nvidia/nemotron-transcribe>

# NVIDIA Nemotron 3.5 Transcribe NIM Overview

## Description

NVIDIA Nemotron 3.5 Transcribe NIM provides GPU-accelerated inference for
[Nemotron-3.5-Transcribe-30B-A4B](https://huggingface.co/nvidia/NVIDIA-Nemotron-3.5-Transcribe-30B-A4B),
a speech-augmented language model developed by NVIDIA. The model combines
speech and speaker-aware audio perception with an autoregressive
mixture-of-experts language model to produce text from audio and task
instructions.

The NIM is designed for offline multilingual transcription, speech translation,
contextual and speaker-attributed transcription, and audio understanding.
Applications include meeting and media processing, subtitles, localization,
and speech-enabled interfaces. It processes complete recordings; it is not
a realtime streaming ASR service. Available tasks, languages, optional word
timestamps, and deployment limits depend on the selected model artifact and
serving configuration. See the model card and deployment documentation for
release-specific details.

### License/Terms of Use

Governing Terms: The NIM container is governed by the
[NVIDIA Software License Agreement](https://www.nvidia.com/en-us/agreements/enterprise-software/nvidia-software-license-agreement/)
and the [Product-Specific Terms for NVIDIA AI Products](https://www.nvidia.com/en-us/agreements/enterprise-software/product-specific-terms-for-ai-products/);
and use of the model is governed by the
[OpenMDW License Agreement v1.1](https://github.com/OpenMDW/OpenMDW/blob/main/1.1/LICENSE.OpenMDW-1.1).

You are responsible for ensuring that your use of NVIDIA provided models
complies with all applicable laws.

### Deployment Geography

Global

### Release Date

October 28, 2026.

- **build.nvidia.com — 10/28/2026:**
[Nemotron 3.5 Transcribe](https://build.nvidia.com/nvidia/nemotron-transcribe)
- **Hugging Face — 10/28/2026:**
[Nemotron-3.5-Transcribe-30B-A4B](https://huggingface.co/nvidia/NVIDIA-Nemotron-3.5-Transcribe-30B-A4B)
- **NGC — 10/28/2026:**
[Nemotron 3.5 Transcribe NIM container](https://catalog.ngc.nvidia.com/orgs/nim/nvidia/containers/nemotron-transcribe/-)

## Program Classes

The container provides the serving software for the following NVIDIA model.
Model artifacts are downloaded automatically during initialization when not
already available in the configured model cache. Download-disabled deployments
must provide the required artifacts in advance.

| Model Name & Link | Use Case | How to Pull the Model |
| :--- | :--- | :--- |
| [NVIDIA Nemotron-3.5-Transcribe-30B-A4B](https://huggingface.co/nvidia/NVIDIA-Nemotron-3.5-Transcribe-30B-A4B) | Offline multilingual transcription, speech translation, contextual and speaker-attributed transcription, and audio understanding. | Automatic through the NIM model-artifact initialization workflow |

## Deployment Details

Follow the [ASR model deployment guide](https://docs.nvidia.com/nim/speech/latest/asr/deploy-asr-models/nemotron-transcribe.html)
for environment requirements, container startup, model-artifact access, and
deployment configuration. The NIM is designed for Linux systems with supported
NVIDIA GPUs, NVIDIA drivers, and NVIDIA Container Toolkit.

Select a supported precision and concurrency profile for the available GPU
memory and workload. Hardware, precision, parallelism, and serving-mode
support must be checked against the selected release. Enabling multi-turn
serving disables MTP and DFlash2 speculative decoding.

Audio and text instructions are submitted through the documented HTTP APIs.
The service returns text and, when requested and supported, structured speech
metadata. Word timestamps and speaker labels are estimates; speaker labels
do not establish a person's identity.

The model is designed and optimized for NVIDIA GPU-accelerated systems using
CUDA libraries and GPU inference kernels. Evaluate accuracy, latency, memory
usage, and throughput on representative data for your application.

## References

- [Nemotron-3.5-Transcribe-30B-A4B model card](https://huggingface.co/nvidia/NVIDIA-Nemotron-3.5-Transcribe-30B-A4B)
- [Nemotron 3.5 Transcribe on build.nvidia.com](https://build.nvidia.com/nvidia/nemotron-transcribe)
- [Nemotron 3.5 Transcribe NIM on NGC](https://catalog.ngc.nvidia.com/orgs/nim/nvidia/containers/nemotron-transcribe/-)
- [ASR model deployment documentation](https://docs.nvidia.com/nim/speech/latest/asr/deploy-asr-models/nemotron-transcribe.html)

## Security Common Vulnerabilities and Exposures (CVEs)

Please review the Security Scanning tab on NGC to view the latest security
scan results. For certain open-source vulnerabilities listed in the scan
results, NVIDIA provides a response in the form of a Vulnerability
Exploitability eXchange (VEX) document. The VEX information can be reviewed
and downloaded from the Security Scanning tab.

## Ethical Considerations

NVIDIA believes Trustworthy AI is a shared responsibility and we have
established policies and practices to enable development for a wide array of
AI applications. Developers should work with their internal developer team
to ensure these software components meet requirements for the relevant
industry and use case and address unforeseen product misuse.

Transcripts and answers can contain omissions, hallucinations, incorrect
language choices, or speaker-attribution errors. Review outputs before using
them in consequential workflows. Audio, prompts, and outputs can contain
personal or sensitive information; follow applicable privacy and data-handling
requirements. See the Bias, Explainability, Privacy, and Safety & Security
subcards for the model's disclosures and limitations.

Please report quality, risk, security vulnerabilities, or NVIDIA AI concerns
through the [NVIDIA reporting program](https://app.intigriti.com/programs/nvidia/nvidiavdp/detail).

# Get Help

## Getting Started with the NIM

Visit the [ASR model deployment guide](https://docs.nvidia.com/nim/speech/latest/asr/deploy-asr-models/nemotron-transcribe.html)
for prerequisites, deployment instructions, and configuration details, and the
[NGC container page](https://catalog.ngc.nvidia.com/orgs/nim/nvidia/containers/nemotron-transcribe/-)
for release information.

## Capabilities

- **Function Calling:** Not supported

## Bias

# Bias Subcard

| Field | Response |
| --- | --- |
| Participation considerations from adversely impacted groups [protected classes](https://calcivilrights.ca.gov/disputeresolution/protected-characteristics/) in model design and testing: | None. |
| Measures taken to mitigate unwanted bias: | The recipe diversifies prompts, reweights selected under-sampled data sources, retains multiple language/task families, and boosts selected multi-speaker sources. These are coverage and sampling measures. Proposed deployment measures include representative subgroup testing and monitoring of correction rates. |
| Bias Metric: | [BBQ Accuracy Scores in Ambiguous Contexts](https://github.com/nyu-mll/BBQ/) |
| Which characteristic (feature) show(s) the greatest difference in performance? | Not established. Corpus-level outcomes vary, but the evaluated corpora differ in recording conditions, language, duration, and scoring. |
| Which feature(s) have the worst performance overall? | No ranked protected-group or demographic-feature assessment is available. The reviewed evaluations report benchmark- and language-specific performance, but they do not isolate demographic features. |
| If using internal data, description of methods implemented in data acquisition or processing, if any, to address the prevalence of identifiable biases in the training, testing, and validation data: | To bolster coverage and sampling choices, the training recipe uses explicit mixture weights across task and language sources, includes multiple multilingual and multi-speaker datasets, and includes a balanced language-identification component spanning 48 language labels, distinct from the 40-language core speech coverage described in the overview. |
| Tools used to assess statistical imbalances and highlight patterns that may introduce bias into AI models: | Indexed-sampler progress and answer-token-mass reports were used to inspect mixture exposure, and benchmark scorers report language- and subset-level errors. |
| Tools used to assess statistical imbalances and highlight patterns that may introduce bias into AI models: | The reviewed inventory does not establish proportional coverage across age, gender, ethnicity, disability, dialect, accent, or recording environment. These attributes must not be inferred from voices to fill that gap. Instead, obtain appropriate evaluation data and report subgroup sizes, uncertainty estimates, and error types explicitly. Before making support claims, test for overlapping speech, distant microphones, code-switching, and underrepresented languages. Where transcription errors can disadvantage users, retain human correction paths. |

## Explainability

# Explainability Subcard

| Field | Response |
| --- | --- |
| Intended Task/Domain: | Speech transcription and translation, contextual and speaker-attributed transcription, rich transcription, language identification, and audio/text question answering. |
| Model Type: | Speech/audio encoder with speaker-aware perception, projection to a mixture-of-experts autoregressive language model, and joint MTP. |
| Intended Users: | Developers and researchers building speech and audio applications with application-specific evaluation and review. |
| Output: | Generated text, optionally containing task-specific speaker/event tags or PII annotations. When timestamp capture is enabled in vLLM, the response also includes [word timestamps, diarization segments, and a mapping between transcript speaker tags and diarization speakers](https://huggingface.co/nvidia/NVIDIA-Nemotron-3.5-Transcribe-30B-A4B#word-timestamps-and-speaker-diarization). Conversation history must be supplied by the application; persistent memory is not established by this recipe. |
| Tools evaluating synthetic data and authenticity | The pipeline includes transcript classification, annotation/span checks, multiple-model-agreement based high quality filtering metrics, and judge based filtering for preference transcription instruction answers. |
| Describe how the model works: | The model preprocesses 16-kHz audio and encodes it into features. The configured speaker-aware encoder contributes speaker information. Features pass through the perception projection and are combined with the text prompt. The language backbone predicts output text autoregressively. When requested, the bundled CTC heads align the generated transcript to the audio, and the speaker encoder supplies diarization segments. Two trained MTP depths supply auxiliary training objectives, and the repeated layer can be reused for speculative decoding. |
| List the groups (or group characteristics) for which this was tested to produce comparable outcomes: | Not Applicable |
| Technical Limitations & Mitigation: | Errors include substitutions, deletions, repetitions, hallucinated speech, incorrect language choice, and speaker attribution errors. Targeted testing is recommended for long recordings, overlapping speakers, noise, names, code-switching, and misleading context. Performance on text-only tasks, without audio input, is not as good as on audio tasks: text-only reasoning and instruction following were not a primary training objective, and the model scores below its base language model on text-only benchmarks. Audio understanding, reasoning, and spoken instruction following were evaluated only in English and may not work reliably in other languages. |
| Verified to meet prescribed NVIDIA quality standards: | Yes. |
| Performance Metrics: | The evaluation plan covers WER/CER and corpus-specific variants; context-biasing WER, named-entity WER, named-entity false-negative rate, and entity F1; multi-speaker cpWER/tcpWER; translation BLEU/spBLEU/COMET; language-identification accuracy; word-level timestamp accuracy; instruction-following scores; benchmark-specific hallucination and event metrics; and serving latency/throughput. |
| Potential Known Risks: | The model may misrepresent a recording and generate a plausible transcript or answer. Speaker tags may not always attribute statements to the correct person.<br><br>When context is supplied, it can influence the output toward incorrect or irrelevant terms, and the model's robustness to misleading context has not been fully established across all supported settings. Any explanations the model generates should not be taken as verified causal accounts of the model's prediction.<br><br>The model was optimized explicitly for instruction following and as such is more susceptible to prompt injection and jailbreaking in various forms as a result of its instruction tuning. This means that the model should be paired with additional rails or system filtering to limit exposure to instructions from malicious sources -- either directly or indirectly by retrieval (e.g. via visiting a website) -- as they may yield outputs that can lead to harmful, system-level outcomes up to and including remote code execution in agentic systems when effective security controls including guardrails are not in place. The model may generate answers that may be inaccurate, omit key information, include irrelevant or redundant text, or produce socially unacceptable or undesirable text, even if the prompt itself does not include anything explicitly offensive. |
| Licensing: | Use of this model is governed by the [OpenMDW License Agreement, version 1.1 (OpenMDW-1.1)](https://openmdw.ai/license/1-1/). Users are responsible for complying with this license and with any third-party licenses or notices applicable to components included in the distributed model materials. |

## Privacy

# Privacy Subcard

The datasets used to train Nemotron-3.5-Transcribe included personal data. NVIDIA collected and used this data in compliance with applicable data protection and privacy laws. NVIDIA uses a combination of filters, data minimization techniques, and other guardrails to help prevent personal data from being recited by our models. In addition, we employ automated tools and data processing techniques during pre-training or training to identify and filter certain categories of personal data. The datasets used to train this model were reviewed; the dataset is initially reviewed upon addition, and subsequent reviews are conducted as needed or upon request for changes. Please review NVIDIA’s Privacy Policy (https://www.nvidia.com/en-us/about-nvidia/privacy-policy/) for more information.

## Safety & Security

# Safety & Security Subcard

| Field | Response |
| --- | --- |
| Model Application Field(s): | Customer Service |
| Describe the life critical impact (if present). | Not Applicable |
| Use Case Restrictions: | Use of this model is governed by the [OpenMDW License Agreement, version 1.1 (OpenMDW-1.1)](https://openmdw.ai/license/1-1/). Users are responsible for complying with this license and with any third-party licenses or notices applicable to components included in the distributed model materials. |
| Model and dataset restrictions: | The Principle of least privilege (PoLP) is applied limiting access for dataset generation and model development. Restrictions enforce dataset access during training, and dataset license constraints adhered to. |
