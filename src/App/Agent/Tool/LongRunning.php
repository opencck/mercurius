<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * A tool that runs other runs (delegation) or waits for a long job of a provider (a video takes minutes): it is bounded
 * by its own timeout and the time left in the run, not by the per-tool limit meant for single commands and requests.
 *
 * ref: references/hermes-agent/tools/video_generation_tool.py@e96221fa:L253-L254 — a generation may take from 30 seconds
 *      to several minutes, the call blocks until the video is ready
 */
interface LongRunning {}
