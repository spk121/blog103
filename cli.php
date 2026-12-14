<?php
declare(strict_types=1);

/**
 * Start-up shared by the command-line tools: setup.php, import.php and
 * export.php. Refuses web requests, checks which user is running, then
 * loads the app.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

/*
 * Run as the user that owns the data and uploads directories, which is the
 * web server's user once installed. Anything written as someone else (the
 * credentials file, the database and its WAL files, imported media) could
 * end up unreadable or unwritable by the web server. Typical case: running
 * "docker exec" as root. Exporting counts too: opening the database can
 * create its -wal and -shm files.
 *
 * This runs before config.php so that nothing at all is created as the
 * wrong user. It uses the default paths for that reason; if you have moved
 * DATA_DIR or UPLOAD_DIR, change them here as well.
 */
if (function_exists('posix_geteuid')) {
    $cliMe     = posix_geteuid();
    $cliScript = basename((string) ($_SERVER['argv'][0] ?? 'this script'));
    $cliPaths  = [
        __DIR__ . '/data',
        __DIR__ . '/data/author.auth',
        __DIR__ . '/data/blog.sqlite',
        __DIR__ . '/uploads',
    ];
    foreach ($cliPaths as $cliPath) {
        $cliOwner = file_exists($cliPath) ? fileowner($cliPath) : $cliMe;
        if ($cliOwner !== $cliMe) {
            $ownerName = posix_getpwuid((int) $cliOwner)['name'] ?? (string) $cliOwner;
            $meName    = posix_getpwuid($cliMe)['name'] ?? (string) $cliMe;
            fwrite(STDERR, "$cliPath belongs to '$ownerName', but this is running as '$meName'.\n"
                . "Run $cliScript as '$ownerName' so the web server can still use what it writes, e.g.\n"
                . "  sudo -u $ownerName php $cliScript ...\n"
                . "  docker exec -it -u $ownerName blog103 php /var/www/html/$cliScript ...\n"
                . "Nothing was changed.\n");
            exit(1);
        }
    }
    unset($cliMe, $cliScript, $cliPaths, $cliPath, $cliOwner);
}

require_once __DIR__ . '/config.php';
