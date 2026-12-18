<?php
declare(strict_types=1);

$dir = sys_get_temp_dir() . '/blog103-guestbook-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);
});

define('GUESTBOOK_DIR', $dir);
define('GUESTBOOK_DB', $dir . '/guestbook.sqlite');
define('GUESTBOOK_KEY_FILE', $dir . '/key');
define('GUESTBOOK_MAX_CHARS', 255);
define('GUESTBOOK_MAX_NAME_CHARS', 40);
define('GUESTBOOK_SHOW', 100);
define('GUESTBOOK_MIN_GAP_SECONDS', 60);
define('GUESTBOOK_MAX_PER_ADDRESS', 10);
define('GUESTBOOK_MAX_PER_DAY', 200);
require __DIR__ . '/../helpers.php';
require __DIR__ . '/../guestbook.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

foreach (["Hello\t", "\0Hello", str_repeat(' ', 256), 'example.photography', 'alice@host', 'пример.рф'] as $input) {
    check(is_string(guestbook_check($input)), 'Accepted invalid request: ' . json_encode($input));
}
foreach (['Hello. To everyone visiting!', 'Nice site. Me too!', 'e.g. version 3.1', ' Hello '] as $input) {
    check(is_array(guestbook_check($input)), 'Rejected valid request: ' . $input);
}
foreach ([
    'assess' => 'assess', 'assessment' => 'assessment', 'shiitake' => 'shiitake',
    'I have 455 books' => 'I have 455 books', 'sh1t' => 's***', 'sh!t' => 's***',
    'hello!shit' => 'hello!s***', 'hello!sh!t' => 'hello!s***',
    'ass!ass!ass' => 'a**!a**!a**', 'fuuuck' => 'f*****',
    'Scunthorpe' => 'Scunthorpe', 'cockpit' => 'cockpit',
] as $input => $expected) {
    check(guestbook_filter($input) === $expected, 'Incorrect filtering: ' . $input);
}

$key = bin2hex(random_bytes(32));
file_put_contents(GUESTBOOK_KEY_FILE, $key);
$address = '192.0.2.1';
$legacy = substr(hash('sha256', 'guestbook-sender:' . $address), 0, 16);
$db = new PDO('sqlite:' . GUESTBOOK_DB);
$db->exec('CREATE TABLE guestbook (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, message TEXT NOT NULL, created_at TEXT NOT NULL, sender TEXT NOT NULL)');
$db->prepare('INSERT INTO guestbook (message, created_at, sender) VALUES (?, ?, ?)')
    ->execute(['old entry', gmdate('Y-m-d H:i:s'), $legacy]);
$db = null;

$tag = guestbook_sender_tag($address);
check($tag !== $legacy, 'Sender tag is not keyed');
check(guestbook_recent()[0]['sender'] === $tag, 'Existing sender was not migrated');
check(!str_contains(file_get_contents(GUESTBOOK_DB), $legacy), 'Old sender tag remains in the database');
check(guestbook_add(null, 'new entry', $address) !== null, 'Existing rate limit was not migrated');
guestbook_delete_sender($tag);
check(guestbook_add(null, 'new entry', $address) !== null, 'Deleting an entry reset its rate limit');
echo "Guest book checks passed.\n";
