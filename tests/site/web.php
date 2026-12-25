<?php
declare(strict_types=1);

/**
 * Use the admin pages over HTTP: sign in, create, edit and delete entries,
 * upload a file, publish. Run after content.php.
 *
 *   BLOG_USER=... BLOG_PASSWORD=... php tests/site/web.php
 */

require __DIR__ . '/common.php';

/** A second of silence. */
function wav(): string
{
    $samples = str_repeat("\x80", 8000);
    return 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
        . 'data' . pack('V', strlen($samples)) . $samples;
}

$browser = new Browser();

// --- what a stranger can reach ------------------------------------------

foreach (['index.php', 'entry.php', 'media.php', 'publish.php', 'signatures.php'] as $page) {
    $browser->get($page);
    check($browser->status === 302 && str_starts_with($browser->location, 'login.php'), "$page is open to anyone.");
}
foreach (['data/blog.sqlite', 'data/author.auth', 'tests/port.php', 'tests/site/content.php', 'setup.php'] as $path) {
    $browser->get($path);
    same(403, $browser->status, "Status of $path.");
}
passed('the admin pages, database and scripts are closed to strangers');

// --- signing in ---------------------------------------------------------

$browser->submit('login.php', ['username' => setting('BLOG_USER'), 'password' => 'not the password']);
check($browser->status === 200 && str_contains($browser->body, 'do not match'), 'A wrong password was not refused.');
$browser->get('index.php');
same(302, $browser->status, 'A wrong password opened the entry list.');
$browser->login();
check(str_contains($browser->body, MEDIA_TITLE), 'The entry list lacks the entry that content.php added.');
passed('a wrong password is refused, the right one signs in');

// --- uploading ----------------------------------------------------------

$file = tempnam(sys_get_temp_dir(), 'wav');
file_put_contents($file, wav());
$browser->submit('media.php', ['action' => 'upload', 'files[0]' => new CURLFile($file, 'audio/wav', 'silence.wav')], true);
unlink($file);
check(str_contains($browser->follow(), 'Uploaded 1 file.'), 'The upload was not confirmed.');

$editor = $browser->get('entry.php');
check(preg_match('/<option value="(\d+)"\s*>\s*silence\.wav\s*</', $editor, $m) === 1, 'The editor does not offer silence.wav.');
$wavId = $m[1];
check(preg_match('/<option value="\d+"\s*>\s*highway\.jpg\s*</', $editor) === 1, 'The editor does not offer highway.jpg.');
check(preg_match('/var library = (\{.*\});/', $editor, $m) === 1, 'The editor has no list of files.');
foreach (json_decode($m[1], true, 512, JSON_THROW_ON_ERROR) as $item) {
    $expected = $item['name'] === 'silence.wav' ? wav() : file_get_contents(SAMPLES . '/' . $item['name']);
    same(sha1($expected), sha1($browser->get($item['url'])), $item['name'] . ' over HTTP.');
}
passed('an uploaded sound file is in the library, and every file is served intact');

// --- creating -----------------------------------------------------------

$fields = [
    'title' => WEB_TITLE, 'body' => WEB_OLD_BODY, 'body_format' => 'wrap', 'visible' => 1, 'pin' => 0,
    'created' => '2026-08-30T09:00', 'media' => [$wavId], 'link_url' => [HTTPS_URL], 'link_label' => [''],
];
$browser->forge('entry.php', $fields);
same(400, $browser->status, 'Status of a form without its token.');

$browser->submit('entry.php', $fields);
check(preg_match('/^entry\.php\?id=(\d+)$/', $browser->location, $m) === 1, 'Creating an entry led to ' . $browser->location);
$page = "entry.php?id=$m[1]";
$html = $browser->follow();
foreach (["Entry $m[1] created.", WEB_TITLE, WEB_OLD_BODY, HTTPS_URL] as $text) {
    check(str_contains($html, $text), "The new entry's page lacks '$text'.");
}
check(preg_match('/<option value="' . $wavId . '"\s+selected>/', $html) === 1, 'The new entry lost its sound file.');
passed('an entry can be created');

// --- editing ------------------------------------------------------------

$browser->submit($page, ['body' => WEB_BODY] + $fields);
check(str_contains($browser->follow(), 'saved.'), 'The edit was not confirmed.');
$html = $browser->get($page);
check(str_contains($html, WEB_BODY) && !str_contains($html, WEB_OLD_BODY), 'The edit was not stored.');

$browser->submit($page, ['pin' => 'high'] + $fields);
check($browser->status === 200 && str_contains($browser->body, 'was not saved'), 'A bad pin number was accepted.');
check(str_contains($browser->get($page), WEB_BODY), 'A refused edit changed the entry.');
passed('an entry can be modified');

// --- deleting -----------------------------------------------------------

$browser->submit('entry.php', ['title' => GONE_TITLE, 'media' => []] + $fields);
check(str_contains($browser->follow(), GONE_TITLE), 'The second entry was not created.');
check(preg_match('/action="entry\.php\?id=(\d+)"/', $browser->body, $m) === 1, 'The second entry has no page.');
$browser->submit('index.php', ['action' => 'delete', 'id' => $m[1]]);
check(str_contains($browser->follow(), 'was deleted.'), 'The deletion was not confirmed.');
check(!str_contains($browser->get('index.php'), GONE_TITLE), 'The deleted entry is still listed.');
$browser->get("entry.php?id=$m[1]");
same('index.php', $browser->location, 'The deleted entry still has a page.');
passed('an entry can be deleted');

// --- publishing ---------------------------------------------------------

$browser->submit('publish.php', []);
$html = $browser->follow();
check(str_contains($html, 'Published 3 entries'), 'Publishing said: ' . strip_tags($html));
check(!str_contains($html, 'finished with notes'), 'Publishing gave warnings: ' . strip_tags($html));
passed('the site can be published');

// --- signing out --------------------------------------------------------

check(preg_match('/name="csrf" value="([0-9a-f]+)"/', $browser->get('index.php'), $m) === 1, 'No form token.');
$browser->forge('logout.php', ['csrf' => $m[1]]);
$browser->get('index.php');
same(302, $browser->status, 'The entry list is still open after signing out.');
passed('signing out closes the admin pages');
