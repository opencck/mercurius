<?php

declare(strict_types=1);

/**
 * The relay of one forward of a machine port, started by the sandbox executor as the participant:
 * `forward-relay.php <name> <host> <port> <ttl>`; the door (host, port, login, password) comes as one JSON line on
 * stdin, so it is never in the arguments or the environment other processes may read.
 *
 * spec: brief/connections.md#сеть-через-машину
 */

use Mercurius\Connectors\Socks5Connector;
use OpenCCK\Sandbox\ForwardRelay;

require dirname(__DIR__) . '/vendor/autoload.php';

[$name, $host, $port, $ttl] = [$argv[1] ?? '', $argv[2] ?? '', (int) ($argv[3] ?? 0), (int) ($argv[4] ?? 0)];
$line = fgets(STDIN, 4096);
try {
    /** @var mixed $door */
    $door = json_decode($line === false ? '' : $line, true, 4, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    $door = null;
}
/** @var mixed $doorHost */
$doorHost = is_array($door) ? ($door['host'] ?? null) : null;
/** @var mixed $doorPort */
$doorPort = is_array($door) ? ($door['port'] ?? null) : null;
/** @var mixed $login */
$login = is_array($door) ? ($door['login'] ?? null) : null;
/** @var mixed $password */
$password = is_array($door) ? ($door['password'] ?? null) : null;
if (!is_string($doorHost) || !is_int($doorPort) || !is_string($login) || !is_string($password)
    || preg_match('~^[a-z0-9][a-z0-9._-]{0,63}$~', $name) !== 1 || $host === '' || $port < 1 || $port > 65535 || $ttl < 1) {
    fwrite(STDERR, "forward-relay: bad start\n");
    exit(2);
}
$home = getenv('HOME');
if (!is_string($home) || $home === '') {
    fwrite(STDERR, "forward-relay: no HOME\n");
    exit(2);
}
$relay = new ForwardRelay(new Socks5Connector($doorHost, $doorPort, $login, $password), $host, $port);
try {
    $path = $relay->open($home, $name);
} catch (Throwable $e) {
    fwrite(STDERR, 'forward-relay: ' . $e->getMessage() . "\n");
    exit(1);
}
echo 'listening ' . $path . "\n";
$relay->run($path, $ttl);
