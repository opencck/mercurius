<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;

/**
 * Who calls the tool, in which run and call, with which policy. The cancellation fires on /stop, shutdown or timeout.
 */
final class ToolContext {
    public function __construct(
        public readonly int $runId,
        public readonly int $conversationId,
        public readonly Member $member,
        public readonly Cancellation $cancellation,
        public readonly ?MemberPolicy $policy = null,
        public readonly string $callId = '',
        /** the owner allowed this very call: by the card or by a saved grant */
        public readonly bool $approved = false,
        /** seconds the call may take before it is cut off; null — not known */
        public readonly ?int $seconds = null,
    ) {}

    public function withCancellation(Cancellation $cancellation): self {
        return new self($this->runId, $this->conversationId, $this->member, $cancellation, $this->policy, $this->callId, $this->approved, $this->seconds);
    }

    public function withSeconds(int $seconds): self {
        return new self($this->runId, $this->conversationId, $this->member, $this->cancellation, $this->policy, $this->callId, $this->approved, $seconds);
    }
}
