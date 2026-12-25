<?php
declare(strict_types=1);

/**
 * Use a running container from outside, over HTTP and gopher:
 *
 *   BLOG_USER=... BLOG_PASSWORD=... php tests/docker/smoke.php
 *   ... php tests/docker/smoke.php again    after replacing the container
 *
 * The site tests cover the app in detail. This checks that the container has
 * its parts connected: Apache, PHP, SQLite, the volumes, gophernicus, and
 * the guest book that both servers share.
 */

putenv('BLOG_URL=http://127.0.0.1');
require __DIR__ . '/../site/common.php';

const ENTRY_TITLE = 'Hello from a container';
const ENTRY_BODY  = 'Written over HTTP, read over gopher.';
const SIGNATURE   = 'Greetings to the container!';

$again   = ($argv[1] ?? '') === 'again';
$browser = new Browser();

// --- the web server -----------------------------------------------------

foreach (['data/blog.sqlite', 'data/author.auth', 'setup.php', 'tools/blosxom2port.php'] as $path) {
    $browser->get($path);
    same(403, $browser->status, "Status of $path.");
}
$browser->get('tests/site/common.php');
same(404, $browser->status, 'Status of a test file, which should not be there.');
$browser->login();
passed('Apache serves the admin pages and guards the data');

if (!$again) {
    foreach (['highway.jpg' => 'image/jpeg', 'highway.gif' => 'image/gif'] as $name => $mime) {
        $browser->submit('media.php', [
            'action' => 'upload', 'files[0]' => new CURLFile(SAMPLES . '/' . $name, $mime, $name),
        ], true);
        check(str_contains($browser->follow(), 'Uploaded 1 file.'), "$name was not uploaded.");
    }
    preg_match_all('/<option value="(\d+)"\s*>\s*highway\./', $browser->get('entry.php'), $m);
    $media = array_values(array_unique($m[1]));
    same(2, count($media), 'Pictures the editor offers.');

    $browser->submit('entry.php', [
        'title' => ENTRY_TITLE, 'body' => ENTRY_BODY, 'body_format' => 'wrap', 'visible' => 1, 'pin' => 0,
        'created' => '2026-08-30T09:00', 'media' => $media,
        'link_url' => [HTTPS_URL, GOPHER_URL], 'link_label' => [HTTPS_LABEL, GOPHER_LABEL],
    ]);
    check(str_contains($browser->follow(), 'created.'), 'The entry was not created.');

    $browser->submit('publish.php', []);
    $html = $browser->follow();
    check(str_contains($html, 'Published 1 entry'), 'Publishing said: ' . strip_tags($html));
    check(!str_contains($html, 'finished with notes'), 'Publishing gave warnings: ' . strip_tags($html));
    passed('an entry with pictures can be written and published');
}
check(str_contains($browser->get('index.php'), ENTRY_TITLE), 'The entry is not listed.');

// The uploads themselves: gopher serves copies, from another volume.
check(preg_match('/var library = (\{.*\});/', $browser->get('entry.php'), $m) === 1, 'The editor has no list of files.');
$library = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
same(2, count($library), 'Files in the library.');
foreach ($library as $item) {
    same(sha1_file(SAMPLES . '/' . $item['name']), sha1($browser->get($item['url'])), $item['name'] . ' over HTTP.');
}
passed('the uploaded pictures are served over HTTP');

// --- the gopher server --------------------------------------------------

$menu = gopher_menu(gopher('/'));
gopher_item($menu, '2026-08-30 09:00  ' . ENTRY_TITLE);
check(str_contains(gopher(gopher_item($menu, ENTRY_BODY)['selector']), ENTRY_BODY), 'The article lacks its text.');
foreach (['highway.jpg' => 'I', 'highway.gif' => 'g'] as $name => $type) {
    $item = gopher_item($menu, $name);
    same($type, $item['type'], "Item type of $name.");
    same(sha1_file(SAMPLES . '/' . $name), sha1(gopher($item['selector'])), "$name over gopher.");
}
same('h', gopher_item($menu, HTTPS_LABEL)['type'], 'Item type of the https link.');
same('gopher.example.org', gopher_item($menu, GOPHER_LABEL)['host'], 'Server of the gopher link.');
passed('gophernicus serves the published entry and its pictures');

// --- the guest book, which both servers write ---------------------------

if (!$again) {
    $sign = gopher_item($menu, 'Sign the guest book (name|brief comment)');
    $page = gopher_text(gopher_menu(gopher($sign['selector'], 'Docker|' . SIGNATURE)));
    check(str_contains($page, SIGNATURE), "Signing the guest book gave:\n$page");
}
$page = gopher_text(gopher_menu(gopher(gopher_item($menu, 'Read the guest book')['selector'])));
check(str_contains($page, SIGNATURE), "The guest book reads:\n$page");
check(str_contains($browser->get('signatures.php'), SIGNATURE), 'The admin page does not show the guest book entry.');
passed('the guest book can be ' . ($again ? 'read' : 'signed and read') . ' over gopher, and in the admin pages');
