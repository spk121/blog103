<?php
declare(strict_types=1);

/**
 * Sign the guest book with gopher search requests, then read it back over
 * gopher, in the admin pages and in its database. Run after web.php, as a
 * user who may read the database:
 *
 *   BLOG_USER=... BLOG_PASSWORD=... sudo -E -u www-data php tests/site/guestbook.php
 */

require __DIR__ . '/common.php';

define('CONFIG_ONLY', true);
require __DIR__ . '/../../config.php';
restore_exception_handler();    // the app's own prints less than PHP's

$front = gopher_menu(gopher('/'));
$sign  = gopher_item($front, 'Sign the guest book (name|brief comment)');
$read  = gopher_item($front, 'Read the guest book');
same(['7', '1'], [$sign['type'], $read['type']], 'Item types of the guest book links.');

/** Sign the book and return the page that comes back. */
$signAs = static fn(string $entry, string $from): string
    => gopher_text(gopher_menu(gopher($sign['selector'], $entry, $from)));
$book = static fn(): string => gopher_text(gopher_menu(gopher($read['selector'])));

check(str_contains($book(), 'No one has signed yet.'), 'The new guest book is not empty.');
passed('the gopher server runs the guest book script');

// --- signing ------------------------------------------------------------

check(str_contains($signAs('Alice|Hello from the burrow!', '127.0.0.1'), 'Hello from the burrow!'), 'Alice could not sign.');
check(str_contains($signAs('No name, no sh1t', '127.0.0.2'), 'No name, no s***'), 'The second visitor could not sign.');

$page = $book();
check(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d  Alice\nHello from the burrow!$/m', $page) === 1, "Alice's entry is missing:\n$page");
check(preg_match('/  Anonymous\nNo name, no s\*\*\*$/m', $page) === 1, "The unsigned entry is missing:\n$page");
passed('two visitors can sign, and reading the book shows both');

// --- refusals -----------------------------------------------------------

check(str_contains($signAs('Alice|Me again', '127.0.0.1'), 'You signed the guest book a moment ago.'), 'No limit on signing.');
check(str_contains($signAs('Buy at http://spam.example', '127.0.0.3'), 'addresses are not allowed'), 'An address got through.');
$page = $book();
check(!str_contains($page, 'Me again') && !str_contains($page, 'spam'), "A refused entry is in the book:\n$page");
passed('a second entry within a minute and one with an address are refused');

// --- the database -------------------------------------------------------

$pdo = new PDO('sqlite:' . GUESTBOOK_DB, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM]);
same([['Alice', 'Hello from the burrow!'], [null, 'No name, no sh1t']],
    $pdo->query('SELECT name, message FROM guestbook ORDER BY id')->fetchAll(), 'Entries in the database.');
$senders = $pdo->query('SELECT DISTINCT sender FROM guestbook')->fetchAll(PDO::FETCH_COLUMN);
check(count($senders) === 2 && preg_grep('/^[0-9a-f]{16}$/', $senders) === $senders, 'Senders: ' . json_encode($senders));
same('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn(), 'Guest book integrity.');
same(0660, fileperms(GUESTBOOK_DB) & 0777, 'Permissions of the guest book database.');
$log = GUESTBOOK_DIR . '/errors.log';
check(!is_file($log) || filesize($log) === 0, 'The guest book logged errors: ' . @file_get_contents($log));
passed('the guest book database is sound');

// --- moderation: the web server shares the database ---------------------

$browser = new Browser();
$browser->login();
$html = $browser->get('signatures.php');
check(str_contains($html, 'Hello from the burrow!'), 'The admin page does not show the entry.');
check(preg_match('/name="id" value="(\d+)"/', substr($html, (int) strpos($html, 'Hello from the burrow!')), $m) === 1,
    'The entry has no delete button.');
$browser->submit('signatures.php', ['action' => 'delete', 'id' => $m[1]]);
check(str_contains($browser->follow(), 'Entry deleted.'), 'The deletion was not confirmed.');
$page = $book();
check(!str_contains($page, 'Alice') && str_contains($page, 'No name'), "After deleting one entry the book reads:\n$page");
passed('an entry deleted in the admin pages is gone from gopher');
