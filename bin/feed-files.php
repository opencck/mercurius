<?php

declare(strict_types=1);

/**
 * The big copies of files of the feed of places, from the base onto the shelf of files. For an administrator, in the
 * container of the app; it prints numbers, never names.
 *
 *   docker compose exec app php bin/feed-files.php check   what is in the base and on the shelf; writes nothing
 *   docker compose exec app php bin/feed-files.php copy    copies onto the shelf; the base stays as it is
 *   docker compose exec app php bin/feed-files.php drop    takes out of the base what the shelf holds whole; not undone
 *
 * spec: brief/operations.md#файлы-ленты-вне-базы
 */

use Dotenv\Dotenv;
use OpenCCK\App\Api\FileShelf;
use OpenCCK\App\Peer\FeedFileMove;
use OpenCCK\Infrastructure\Config\Config;
use OpenCCK\Infrastructure\Config\Env;
use OpenCCK\Infrastructure\Database\Database;
use OpenCCK\Infrastructure\Repository\PostgresPlaceFeedRepository;
use Psr\Log\NullLogger;

require dirname(__DIR__) . '/vendor/autoload.php';
ini_set('memory_limit', '512M');

$root = dirname(__DIR__);
Dotenv::createImmutable($root)->safeLoad();
$env = array_merge($_ENV, getenv());
$mode = $argv[1] ?? '';
if (!in_array($mode, ['check', 'copy', 'drop'], true)) {
    fwrite(STDERR, "usage: php bin/feed-files.php check|copy|drop\n");
    exit(2);
}
$db = Database::connect(Config::fromEnv($env)->postgres);
$move = new FeedFileMove(new PostgresPlaceFeedRepository($db), new FileShelf($root . '/storage/app/files', FileShelf::totalOf(Env::raw($env, 'APP_FILES_DISK_MB')), new NullLogger()));
$mb = static fn(int $bytes): string => number_format($bytes / 1_048_576, 1, '.', '') . ' MB';
if ($mode === 'copy') {
    $did = $move->copy();
    printf("copied %d (%s), there already %d, not whole %d%s\n", $did['copied'], $mb($did['bytes']), $did['there'], $did['wrong'], $did['full'] ? ' — stopped: no room on the shelf or the disk' : '');
}
if ($mode === 'drop') {
    $did = $move->drop();
    printf("dropped %d (%s), left in the base %d\n", $did['dropped'], $mb($did['bytes']), $did['left']);
}
$now = $move->check();
printf("base: %d files, %s; big: %d, %s; of them whole on the shelf: %d, %s; shelf: %s of %s\n", $now['files'], $mb($now['bytes']), $now['over'], $mb($now['overBytes']), $now['whole'], $mb($now['wholeBytes']), $mb($now['used']), $mb($now['total']));
$db->close();
exit(0);
