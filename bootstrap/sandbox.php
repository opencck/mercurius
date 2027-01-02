<?php

declare(strict_types=1);

// Sandbox executor: runs inside the sandbox container as root with a minimal set of capabilities and does every
// member operation as that member's Unix user. Listens on the sandbox network only (compose).
// spec: brief/agent-loop.md#исполнитель

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use OpenCCK\Infrastructure\Logger\LoggerFactory;
use OpenCCK\Sandbox\CommandRunner;
use OpenCCK\Sandbox\ExecutorServer;
use OpenCCK\Sandbox\Files;
use OpenCCK\Sandbox\Streams;
use OpenCCK\Sandbox\Users;
use OpenCCK\Sandbox\Workspace;

use function Amp\trapSignal;

require dirname(__DIR__) . '/vendor/autoload.php';

$token = getenv('SANDBOX_TOKEN');
if (!is_string($token) || strlen($token) < 16) {
    fwrite(STDERR, json_encode(['level' => 'CRITICAL', 'message' => 'SANDBOX_TOKEN must be set (at least 16 characters)'], JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(78); // EX_CONFIG
}
// The token must not reach the members' commands: they get a clean environment, and it leaves ours too.
putenv('SANDBOX_TOKEN');

$logger = LoggerFactory::create('info');
// /workspace is a project directory mounted from the host: members may pass through it, not list it.
@chmod('/workspace', 0711);
$workspace = new Workspace('/workspace');
$users = new Users($workspace);
$files = new Files($workspace, $users);
$runner = new CommandRunner($workspace, $users, $files);
$files->attach($runner);
$streams = new Streams($runner, $users, $workspace);
$forwards = new \OpenCCK\Sandbox\Forwards($runner, $users, $workspace);
// spec: brief/agent-loop.md#службы-песочницы — daemons of the contexts: no idle limit, the application restarts them
// spec: brief/agent-loop.md#сеть-служб — the range of ports of daemons is closed by nftables of this container; where nft
//       does not work, daemons get sockets only
$daemonPorts = new \OpenCCK\Sandbox\DaemonPorts(static function (array $args): array {
    $process = \Amp\Process\Process::start(['nft', ...$args]);
    $out = \Amp\ByteStream\buffer($process->getStdout());
    \Amp\ByteStream\buffer($process->getStderr());
    return [$process->join(), $out];
});
try {
    $portsWork = $daemonPorts->setUp();
} catch (\Throwable) {
    $portsWork = false;
}
$logger->info('Daemon ports', ['nftables' => $portsWork]);
$daemons = new \OpenCCK\Sandbox\Daemons($runner, $users, $workspace, ports: $portsWork ? $daemonPorts : null);
// spec: brief/agent-loop.md#точка-входа-служб — a socket per daemon, answered only to a process of that daemon
$daemonEntrance = new \OpenCCK\Sandbox\DaemonEntrance($daemons->rootOf(...));
$daemons->useEntrance($daemonEntrance);
// spec: brief/agent-loop.md#фоновые-команды
$keptCommands = new \OpenCCK\Sandbox\KeptCommands($runner);
// spec: brief/agent-loop.md#потоковый-api-исполнителя — a long-lived process nobody touched for half an hour is killed
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(60, static function () use ($streams, $forwards, $logger): void {
    $forwards->reap();
    $reaped = $streams->reap();
    if ($reaped > 0) {
        $logger->info('Idle streams killed', ['count' => $reaped]);
    }
}));

// A few connections per address: members cannot crowd out the core.
$server = SocketHttpServer::createForDirectAccess($logger, connectionLimit: 256, connectionLimitPerIp: 16);
$server->expose(new InternetAddress('0.0.0.0', 9000));
$server->start(new ExecutorServer($token, $workspace, $runner, $files, $logger, $streams, $forwards, $daemons, $daemonEntrance, $keptCommands), new DefaultErrorHandler());
$logger->info('Sandbox executor listening', ['port' => 9000]);

trapSignal([2, 15]); // SIGINT, SIGTERM
$streams->stopAll();
$forwards->stopAll();
$daemons->stopAll();
$keptCommands->stopAll();
$server->stop();
