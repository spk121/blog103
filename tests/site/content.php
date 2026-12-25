<?php
declare(strict_types=1);

/**
 * Add entries, media and links with the functions the app itself uses, with
 * no web server involved, and check what ends up in the database.
 *
 *   sudo -u www-data php tests/site/content.php
 *
 * It writes to the blog it is part of, so it stops unless that blog is empty.
 */

require __DIR__ . '/common.php';
require __DIR__ . '/../../cli.php';
require __DIR__ . '/../../gopher.php';

restore_exception_handler();    // the app's own prints less than PHP's

if (entry_list() !== [] || media_list() !== []) {
    fwrite(STDERR, "This blog has entries or media already. Nothing was changed.\n");
    exit(1);
}

// --- media --------------------------------------------------------------

// fileinfo reports .m4a sound as video/mp4, so the app files it under video;
// see ALLOWED_UPLOAD_TYPES in config.php.
$media = [];
foreach ([
    'highway.jpg' => ['image', 'image/jpeg', 'jpg'],
    'highway.gif' => ['image', 'image/gif', 'gif'],
    'yo.m4a'      => ['video', 'video/mp4', 'mp4'],
] as $name => [$kind, $mime, $extension]) {
    $added = media_add_file(SAMPLES . '/' . $name, $name, false);
    $row   = media_find($added['id']);
    same([$name, $kind, $mime], [$row['original_name'], $row['kind'], $row['mime']], "$name in the library.");
    same($extension, pathinfo($row['filename'], PATHINFO_EXTENSION), "$name stored extension.");
    same(sha1_file(SAMPLES . '/' . $name), sha1_file(UPLOAD_DIR . '/' . $row['filename']), "$name stored contents.");
    $media[] = $added['id'];
}

try {
    media_add_file(__FILE__, 'fake.jpg', false);
    check(false, 'A PHP script was accepted as a picture.');
} catch (MediaRejected) {
}
same(3, count(media_list()), 'Files in the library.');
passed('a JPG, a GIF and a sound file are in the library; a fake JPG is not');

// --- links --------------------------------------------------------------

foreach ([HTTPS_URL => HTTPS_URL, GOPHER_URL => GOPHER_URL, 'example.org' => 'https://example.org',
    'GOPHER://example.org' => 'GOPHER://example.org', 'gopher://' => null, 'javascript:alert(1)' => null,
] as $url => $expected) {
    same($expected, clean_url($url), "clean_url('$url')");
}

foreach ([
    'gopher://example.org'                 => ['1x', '', 'example.org', '70'],
    'gopher://example.org:7070/0/a%20b.txt' => ['0x', '/a b.txt', 'example.org', '7070'],
    'gopher://example.org/7/find%09word'   => ['hx', 'URL:gopher://example.org/7/find%09word', GOPHER_HOST, (string) GOPHER_PORT],
    'gopher://example.org/0/a.txt#notes'   => ['0x', '/a.txt', 'example.org', '70'],
    'gopher://example.org/1/cgi?a=%23b'    => ['1x', '/cgi?a=#b', 'example.org', '70'],
    'gopher://example.org#notes'           => ['1x', '', 'example.org', '70'],
    'gopher://example.org/0/a%20'          => ['hx', 'URL:gopher://example.org/0/a%20', GOPHER_HOST, (string) GOPHER_PORT],
    'gopher://example.org:0/1/a'           => ['hx', 'URL:gopher://example.org:0/1/a', GOPHER_HOST, (string) GOPHER_PORT],
    'gopher://[2001:db8::1]/1/a'           => ['hx', 'URL:gopher://[2001:db8::1]/1/a', GOPHER_HOST, (string) GOPHER_PORT],
    'https://example.org/'                 => ['hx', 'URL:https://example.org/', GOPHER_HOST, (string) GOPHER_PORT],
] as $url => $fields) {
    same(implode("\t", $fields) . "\r\n", gopher_link_line('x', $url), "Menu line for $url.");
}
passed('links become the right kind of menu line');

$save = static fn(array $data, array $media = [], array $links = []): int => entry_save(null, $data + [
    'body_format' => 'wrap', 'visible' => 1, 'pin' => 0,
], $media, $links);

// --- entries ------------------------------------------------------------

$links = [
    ['url' => clean_url(HTTPS_URL), 'label' => HTTPS_LABEL],
    ['url' => clean_url(GOPHER_URL), 'label' => GOPHER_LABEL],
];
$id = $save(['title' => MEDIA_TITLE, 'body' => MEDIA_BODY, 'created_at' => '2026-08-28 14:15:00'], $media, $links);
$pre = $save(['title' => PRE_TITLE, 'body' => PRE_BODY, 'body_format' => 'pre', 'created_at' => '2026-08-27 14:15:00']);
$draft = $save(['title' => DRAFT_TITLE, 'body' => DRAFT_BODY, 'visible' => 0, 'created_at' => '2026-08-29 14:15:00']);

// Read back on a connection of our own: what counts is what is in the file.
$pdo = new PDO('sqlite:' . DB_FILE, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM]);
$rows = static function (string $sql, mixed ...$args) use ($pdo): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
};
same([
    [$id, MEDIA_TITLE, MEDIA_BODY, 'wrap', 1],
    [$pre, PRE_TITLE, PRE_BODY, 'pre', 1],
    [$draft, DRAFT_TITLE, DRAFT_BODY, 'wrap', 0],
], $rows('SELECT id, title, body, body_format, visible FROM entries ORDER BY id'), 'Entries in the database.');
same(array_map(static fn(int $mediaId, int $slot): array => [$mediaId, $slot], $media, array_keys($media)),
    $rows('SELECT media_id, position FROM entry_media WHERE entry_id = ? ORDER BY position', $id), 'Attached media.');
same([[HTTPS_URL, HTTPS_LABEL], [GOPHER_URL, GOPHER_LABEL]],
    $rows('SELECT url, label FROM entry_links WHERE entry_id = ? ORDER BY position', $id), 'Links.');
same([['ok']], $rows('PRAGMA integrity_check'), 'Database integrity.');
same(['total' => 3, 'live' => 2, 'drafts' => 1], array_map('intval', entry_counts()), 'Entry counts.');
passed('entries with media, an https link and a gopher link are in the database');
