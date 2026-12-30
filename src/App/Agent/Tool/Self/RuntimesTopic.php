<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;

use function Mercurius\I18n\t;

/**
 * The topic runtimes of self_info: how another version of Node is installed and chosen, and what the sandbox of the one
 * who asks has now. The versions are asked at the call.
 *
 * spec: brief/agent-loop.md#версии-nodejs
 */
final class RuntimesTopic {
    /** `node-install` without arguments names the version of the folder and the installed ones */
    private const ASK = "node-install; php -r 'echo \"PHP \", PHP_VERSION, PHP_EOL;'; python3 -V 2>&1; go version 2>/dev/null";
    private const SECONDS = 30;
    private const MAX = 4000;

    public function __construct(private readonly ?Sandbox $sandbox) {}

    public function text(ToolContext $context): string {
        $limits = $context->policy?->sandbox;
        if ($limits === null || $this->sandbox === null) {
            return t('self.resources.no_sandbox');
        }
        $now = '';
        try {
            $now = trim($this->sandbox->exec(SandboxTool::holderOf($context), $limits, 'self-runtimes', self::ASK, '.', self::SECONDS, $context->cancellation)->stdout);
        } catch (SandboxFailure) {
            // the sandbox did not answer: how it is done is said without the versions
        }
        return t('self.runtimes') . ($now === '' ? '' : "\n\n" . sprintf(t('self.runtimes.now'), mb_strcut($now, 0, self::MAX)));
    }
}
