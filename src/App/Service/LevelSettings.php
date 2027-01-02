<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Amp\Cancellation;
use Amp\TimeoutCancellation;
use Closure;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Project\Project;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Amp\Future\await;

/**
 * The settings files of a member in a context, merged: the global one, the member's own, the project's, the one of
 * the home folder of their machines and the one of the folder on the machine. A level that is missing, broken or does
 * not answer is passed over. Only the member's own machines are asked: another person's machine does not dress the
 * app of this one.
 *
 * spec: brief/client-app.md#файл-настроек
 * ref: references/hermes-agent/agent/skill_utils.py@e96221fa:L413-L424 (get_skill_search_roots) — one ordered list of
 *      places, the nearer wins
 *
 * @phpstan-import-type ViewSettings from SettingsFile
 * @psalm-import-type ViewSettings from SettingsFile
 */
final class LevelSettings {
    /** the capability of a machine client that answers `settings.read` */
    public const CAPABILITY = 'settings';
    private const TIMEOUT = 5.0;
    private const MACHINE_TIMEOUT = 3.0;
    /** seconds what was read before stands for a level that does not answer, and until a level never read is asked again */
    private const STALE = 600.0;
    private const SOON = 3.0;
    /** files kept in memory for a while: the app asks at every turn */
    private const KEPT = 500;

    /** @var array<string, array{at: ?float, until: float, settings: ViewSettings}> at — when it was read; null — it has not been */
    private array $cache = [];

    /**
     * @param Closure(int): ?SandboxLimits $limitsOf the sandbox limits of a member; null — they have no sandbox
     * @param Closure(): ?int $agentOwner the holder of projects without an owner
     * @param Closure(Member, ?Project): list<Machine> $machinesOf the machines of a context
     * @param Closure(Project, Member): bool $inProject whether the member has a level in the project
     * @param Closure(): float $clock
     */
    public function __construct(
        private readonly ?Sandbox $sandbox,
        private readonly Closure $limitsOf,
        private readonly Closure $agentOwner,
        private readonly Closure $machinesOf,
        private readonly MachineHub $hub,
        private readonly Closure $inProject,
        private readonly LoggerInterface $logger,
        private readonly Closure $clock,
        private readonly float $ttl = 15.0,
    ) {}

    /** @return ViewSettings */
    public function of(Member $member, ?Project $project): array {
        if ($project !== null && !($this->inProject)($project, $member)) {
            $project = null;
        }
        $cancellation = new TimeoutCancellation(self::TIMEOUT);
        /** @var list<Closure(): ViewSettings> $jobs from the farthest level */
        $jobs = [
            fn(): array => $this->file(SandboxTool::AGENT_OWNERS_AREA, SettingsFile::PATH, $cancellation),
            fn(): array => $this->file($member->id, SettingsFile::PATH, $cancellation),
        ];
        $holder = $project === null ? null : ($project->ownerId ?? ($this->agentOwner)());
        if ($project !== null && $holder !== null) {
            $jobs[] = fn(): array => $this->file($holder, 'projects/' . $project->id . '/' . SettingsFile::PATH, $cancellation);
        }
        $machines = array_values(array_filter(
            ($this->machinesOf)($member, $project),
            fn(Machine $m): bool => $m->memberId === $member->id && $m->status === Machine::ACTIVE && in_array(self::CAPABILITY, $m->capabilities, true) && $this->hub->online($m->id),
        ));
        foreach ($machines as $machine) {
            $jobs[] = fn(): array => $this->machine($machine, null, $cancellation);
        }
        foreach ($machines as $machine) {
            $folder = $machine->defaultFolder($project?->id);
            if ($folder !== null) {
                $jobs[] = fn(): array => $this->machine($machine, $folder, $cancellation);
            }
        }
        // read together, merged in the order of the levels
        $levels = array_fill(0, count($jobs), []);
        $reads = [];
        foreach ($jobs as $n => $job) {
            $reads[] = async(static function () use (&$levels, $n, $job): void {
                $levels[$n] = $job();
            });
        }
        await($reads);
        $known = [];
        foreach ($levels as $level) {
            $known[] = SettingsFile::known($level);
        }
        return SettingsFile::merge($known);
    }

    /** @return ViewSettings the file of a folder of the sandbox */
    private function file(int $holder, string $path, Cancellation $cancellation): array {
        return $this->kept($holder . ':' . $path, function () use ($holder, $path, $cancellation): ?array {
            $limits = ($this->limitsOf)($holder);
            if ($this->sandbox === null || $limits === null) {
                return null;
            }
            try {
                return SettingsFile::parse($this->sandbox->fetch($holder, $limits, $path, SettingsFile::MAX_BYTES, $cancellation));
            } catch (SandboxFailure) {
                return null; // there is no such file
            }
        });
    }

    /** @return ViewSettings the file of the home folder of a machine, or of a folder on it */
    private function machine(Machine $machine, ?string $folder, Cancellation $cancellation): array {
        return $this->kept('m' . $machine->id . ':' . ($folder ?? ''), function () use ($machine, $folder, $cancellation): ?array {
            /** @var mixed $answer */
            $answer = $this->hub->session($machine->id)?->request('settings.read', $folder === null ? new \stdClass() : ['dir' => $folder], self::MACHINE_TIMEOUT, $cancellation);
            /** @var mixed $settings */
            $settings = is_array($answer) ? ($answer['settings'] ?? null) : null;
            return is_array($settings) ? SettingsFile::known($settings) : null;
        });
    }

    /**
     * @param Closure(): ?ViewSettings $read
     * @return ViewSettings
     */
    private function kept(string $key, Closure $read): array {
        $now = ($this->clock)();
        $had = $this->cache[$key] ?? null;
        if ($had !== null && $now < $had['until']) {
            return $had['settings'];
        }
        $read_at = $now;
        $until = $now + $this->ttl;
        try {
            $settings = $read() ?? [];
        } catch (Throwable $e) {
            $this->logger->info('A settings file was not read', ['level' => str_starts_with($key, 'm') ? 'machine' : 'sandbox', 'error' => $e::class]);
            // spec: brief/client-app.md#файл-настроек — a level that did not answer in time has not lost its settings
            $known = $had !== null && $had['at'] !== null && $now - $had['at'] < self::STALE;
            $settings = $known ? $had['settings'] : [];
            $read_at = $known ? $had['at'] : null;
            $until = $now + ($known ? $this->ttl : self::SOON);
        }
        unset($this->cache[$key]);
        if (count($this->cache) >= self::KEPT) {
            array_shift($this->cache);
        }
        $this->cache[$key] = ['at' => $read_at, 'until' => $until, 'settings' => $settings];
        return $settings;
    }
}
