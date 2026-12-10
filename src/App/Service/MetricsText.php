<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\Domain\Repository\MetricsRepository;

/**
 * The Prometheus text exposition format (0.0.4) of the agent's counters.
 *
 * spec: brief/operations.md#метрики-prometheus — runs, tokens and cost by model, tools, step durations, approvals
 * ref: .claude/skills/skill-opencck/references/prometheus-exporter.md — HELP and TYPE lines, labels in braces; here
 *      label values are escaped as the format requires
 */
final class MetricsText {
    /** Seconds: from a quick tool to a long model answer. */
    public const BOUNDS = [0.1, 0.5, 1.0, 2.5, 5.0, 10.0, 30.0, 60.0, 300.0];
    private const BUCKETS = ['input', 'output', 'cache_read', 'cache_write', 'reasoning'];
    private const ACTIVE = ['running', 'waiting_approval'];

    /** subagents a run may start: none, one, the parallel three, a full delegation and its retries */
    /**
     * The metrics of subagents by their name and, for one release, by the name they had: a dashboard that reads the
     * old name keeps working until it is moved.
     *
     * spec: brief/glossary.md#имена-хранения
     */
    private const SUBAGENTS_TOTAL = [
        'mercurius_subagents_total' => 'Subagent runs by kind (subagent, retry, reviewer) and status',
        'mercurius_workers_total' => 'Deprecated name of mercurius_subagents_total',
    ];
    private const SUBAGENTS_PER_RUN = [
        'mercurius_subagents_per_run' => 'Subagent runs started by each finished top-level run',
        'mercurius_workers_per_run' => 'Deprecated name of mercurius_subagents_per_run',
    ];
    private const SUBAGENT_BOUNDS = [0, 1, 2, 3, 5, 10];

    public function __construct(
        private readonly MetricsRepository $figures,
        /** @var (\Closure(): array<string, bool>)|null the modules set up and whether each answers now */
        private readonly ?\Closure $modules = null,
        /** @var (\Closure(): list<\OpenCCK\Domain\Mcp\McpConnection>)|null the MCP connections of every context */
        private readonly ?\Closure $mcp = null,
        /**
         * @var (\Closure(): array{calls: list<array{state: string, error: ?string, calls: int, tokens: int}>, refusals: array<string, int>})|null
         *      the calls of the models given to peers and the refusals by reason
         */
        private readonly ?\Closure $given = null,
        /** @var (\Closure(): array{status: array<string, int>, online: int})|null machines kept by state and those on the line */
        private readonly ?\Closure $machines = null,
        /**
         * @var (\Closure(): array{devices: array<string, int>, online: int, chats: array<string, int>})|null devices of the
         *      client app by state, those on the line, and its chats by kind
         */
        private readonly ?\Closure $appClients = null,
    ) {}

    public function render(): string {
        $out = [];
        $runs = $this->figures->runs();
        self::head($out, 'mercurius_runs_total', 'counter', 'Finished runs by final status and stop reason');
        foreach ($runs as $row) {
            if (!in_array($row['status'], self::ACTIVE, true)) {
                $out[] = self::line('mercurius_runs_total', ['status' => $row['status'], 'reason' => $row['reason']], $row['count']);
            }
        }
        self::head($out, 'mercurius_runs_active', 'gauge', 'Runs going on now, by status');
        foreach ($runs as $row) {
            if (in_array($row['status'], self::ACTIVE, true)) {
                $out[] = self::line('mercurius_runs_active', ['status' => $row['status']], $row['count']);
            }
        }
        $models = $this->figures->models();
        self::head($out, 'mercurius_model_tokens_total', 'counter', 'Tokens of model calls by bucket');
        foreach ($models as $row) {
            foreach (self::BUCKETS as $bucket) {
                $out[] = self::line('mercurius_model_tokens_total', ['model' => $row['model'], 'bucket' => $bucket], $row[$bucket]);
            }
        }
        self::head($out, 'mercurius_model_cost_usd_total', 'counter', 'Cost of model calls in USD');
        foreach ($models as $row) {
            $out[] = self::line('mercurius_model_cost_usd_total', ['model' => $row['model']], $row['cost']);
        }
        self::head($out, 'mercurius_tool_calls_total', 'counter', 'Tool calls by tool and status');
        foreach ($this->figures->tools() as $row) {
            $out[] = self::line('mercurius_tool_calls_total', ['tool' => $row['tool'], 'status' => $row['status']], $row['count']);
        }
        self::head($out, 'mercurius_approvals_total', 'counter', 'Approvals by outcome');
        foreach ($this->figures->approvals() as $row) {
            $out[] = self::line('mercurius_approvals_total', ['outcome' => $row['outcome']], $row['count']);
        }
        $subagentRuns = $this->figures->subagents();
        foreach (self::SUBAGENTS_TOTAL as $name => $help) {
            self::head($out, $name, 'counter', $help);
            foreach ($subagentRuns as $row) {
                $out[] = self::line($name, ['kind' => $row['kind'], 'status' => $row['status']], $row['count']);
            }
        }
        self::head($out, 'mercurius_step_duration_seconds', 'histogram', 'Duration of run steps by kind');
        foreach ($this->figures->durations(self::BOUNDS) as $row) {
            foreach (self::BOUNDS as $i => $bound) {
                $out[] = self::line('mercurius_step_duration_seconds_bucket', ['kind' => $row['kind'], 'le' => self::number($bound)], $row['buckets'][$i] ?? 0);
            }
            $out[] = self::line('mercurius_step_duration_seconds_bucket', ['kind' => $row['kind'], 'le' => '+Inf'], $row['count']);
            $out[] = self::line('mercurius_step_duration_seconds_sum', ['kind' => $row['kind']], $row['sum']);
            $out[] = self::line('mercurius_step_duration_seconds_count', ['kind' => $row['kind']], $row['count']);
        }
        // spec: brief/operations.md#метрики-prometheus — how many subagents a run starts
        $subagents = $this->figures->subagentsPerRun(self::SUBAGENT_BOUNDS);
        foreach (self::SUBAGENTS_PER_RUN as $name => $help) {
            self::head($out, $name, 'histogram', $help);
            foreach (self::SUBAGENT_BOUNDS as $i => $bound) {
                $out[] = self::line($name . '_bucket', ['le' => (string) $bound], $subagents['buckets'][$i] ?? 0);
            }
            $out[] = self::line($name . '_bucket', ['le' => '+Inf'], $subagents['count']);
            $out[] = self::line($name . '_sum', [], $subagents['sum']);
            $out[] = self::line($name . '_count', [], $subagents['count']);
        }
        // spec: brief/channels.md#здоровье-локального-сервера-bot-api — whether each module answers, the local Bot API among them
        $modules = $this->modules === null ? [] : ($this->modules)();
        if ($modules !== []) {
            // the old name is served next to the new one for one release
            foreach (['mercurius_service_up' => 'Whether a service answers its check now', 'mercurius_module_up' => 'Deprecated name of mercurius_service_up'] as $metric => $help) {
                self::head($out, $metric, 'gauge', $help);
                foreach ($modules as $name => $up) {
                    $out[] = self::line($metric, ['module' => $name], $up ? 1 : 0);
                }
            }
        }
        // spec: brief/skills-mcp.md#три-слоя-установленный-mcp-запись-подключение — the state of each connection
        try {
            $connections = $this->mcp === null ? [] : ($this->mcp)();
        } catch (\Throwable) {
            $connections = [];
        }
        if ($connections !== []) {
            self::head($out, 'mercurius_mcp_connection', 'gauge', 'The state of each MCP connection: 1 for its state now');
            foreach ($connections as $server) {
                $out[] = self::line('mercurius_mcp_connection', ['context' => $server->context, 'name' => $server->name, 'state' => $server->status], 1);
            }
        }
        $this->given($out);
        // spec: brief/connections.md#наблюдаемость-машин — machines by state and how many are on the line now
        try {
            $machines = $this->machines === null ? null : ($this->machines)();
        } catch (\Throwable) {
            $machines = null;
        }
        if ($machines !== null) {
            self::head($out, 'mercurius_machines', 'gauge', 'Machines of users kept, by state');
            foreach ($machines['status'] as $status => $count) {
                $out[] = self::line('mercurius_machines', ['status' => $status], $count);
            }
            self::head($out, 'mercurius_machines_online', 'gauge', 'Machines connected now');
            $out[] = self::line('mercurius_machines_online', [], $machines['online']);
        }
        // spec: brief/client-app.md#протокол-клиентского-приложения — devices of the client app and its chats
        try {
            $app = $this->appClients === null ? null : ($this->appClients)();
        } catch (\Throwable) {
            $app = null;
        }
        if ($app !== null) {
            self::head($out, 'mercurius_app_devices', 'gauge', 'Devices of the client app kept, by state');
            foreach ($app['devices'] as $status => $count) {
                $out[] = self::line('mercurius_app_devices', ['status' => $status], $count);
            }
            self::head($out, 'mercurius_app_devices_online', 'gauge', 'Devices of the client app connected now');
            $out[] = self::line('mercurius_app_devices_online', [], $app['online']);
            self::head($out, 'mercurius_app_chats', 'gauge', 'Chats of the client app, by kind');
            foreach ($app['chats'] as $kind => $count) {
                $out[] = self::line('mercurius_app_chats', ['kind' => $kind], $count);
            }
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * The models given to peers: calls by state and failure, their tokens, refusals by reason.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @param list<string> $out
     */
    private function given(array &$out): void {
        try {
            $given = $this->given === null ? null : ($this->given)();
        } catch (\Throwable) {
            $given = null;
        }
        if ($given === null || ($given['calls'] === [] && $given['refusals'] === [])) {
            return;
        }
        $tokens = array_sum(array_column($given['calls'], 'tokens'));
        // the old names are served next to the new ones for one release
        foreach (['mercurius_shared_model', 'mercurius_given_model'] as $prefix) {
            $old = $prefix === 'mercurius_given_model' ? 'Deprecated name: ' : '';
            self::head($out, $prefix . '_calls_total', 'counter', $old . 'Calls of the models shared with peers by state and failure');
            foreach ($given['calls'] as $row) {
                $out[] = self::line($prefix . '_calls_total', ['state' => $row['state'], 'error' => $row['error'] ?? ''], $row['calls']);
            }
            self::head($out, $prefix . '_tokens_total', 'counter', $old . 'Tokens of the calls of the models shared with peers');
            $out[] = self::line($prefix . '_tokens_total', [], $tokens);
            self::head($out, $prefix . '_refusals_total', 'counter', $old . 'Calls of peers refused before a model was called, by reason, since the start');
            foreach ($given['refusals'] as $reason => $count) {
                $out[] = self::line($prefix . '_refusals_total', ['reason' => $reason], $count);
            }
        }
    }

    /** A label value as the format wants it: backslash, quote and newline escaped. */
    public static function label(string $value): string {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }

    /** @param list<string> $out */
    private static function head(array &$out, string $name, string $type, string $help): void {
        $out[] = sprintf('# HELP %s %s', $name, $help);
        $out[] = sprintf('# TYPE %s %s', $name, $type);
    }

    /** @param array<string, string> $labels */
    private static function line(string $name, array $labels, int|float $value): string {
        $pairs = [];
        foreach ($labels as $key => $label) {
            $pairs[] = sprintf('%s="%s"', $key, self::label($label));
        }
        return $pairs === [] ? sprintf('%s %s', $name, self::number($value)) : sprintf('%s{%s} %s', $name, implode(',', $pairs), self::number($value));
    }

    private static function number(int|float $value): string {
        if (is_int($value)) {
            return (string) $value;
        }
        $text = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');
        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
