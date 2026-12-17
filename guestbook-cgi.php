<?php
declare(strict_types=1);

/**
 * The gopher side of the guest book. The gopher server runs this, through
 * the cgi-bin/guestbook script that publishing writes, once per request:
 *
 *   /cgi-bin/guestbook                      shows the latest entries
 *   /cgi-bin/guestbook <TAB> name|message   signs, then shows them
 *
 * It runs as the gopher server's user with the PHP command line, reads the
 * search text from SEARCHREQUEST and the visitor's address from
 * REMOTE_ADDR (both set by gophernicus), and writes a gopher menu to stdout.
 *
 * Nothing may go to stderr: under inetd/xinetd that is the client's
 * connection too. Errors are logged to GUESTBOOK_DIR/errors.log.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script is run by the gopher server only.\n");
}

define('CONFIG_ONLY', true);   // settings only; see the end of config.php
require __DIR__ . '/config.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', is_writable(GUESTBOOK_DIR) ? GUESTBOOK_DIR . '/errors.log' : 'syslog');

require __DIR__ . '/helpers.php';
require __DIR__ . '/guestbook.php';

set_exception_handler(static function (Throwable $e): void {
    error_log('guestbook: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    echo guestbook_menu([], 'Sorry, the guest book is not working right now. Please try again later.');
    exit(0);
});

if (!GUESTBOOK_ENABLED) {
    echo guestbook_menu([], 'The guest book is closed.');
    exit(0);
}

echo guestbook_respond((string) getenv('SEARCHREQUEST'), (string) (getenv('REMOTE_ADDR') ?: 'unknown'));
