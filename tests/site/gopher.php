<?php
declare(strict_types=1);

/**
 * Read the published site from the gopher server, as a client would. Run
 * after web.php.
 *
 *   php tests/site/gopher.php
 */

require __DIR__ . '/common.php';

$answer = gopher('');
same($answer, gopher('/'), "The menus at '' and '/'.");
$menu = gopher_menu($answer);
$text = gopher_text($menu);

// --- the front page -----------------------------------------------------

// Newest first, with times in the blog's zone.
$titles = ['2026-08-30 09:00  ' . WEB_TITLE, '2026-08-28 07:15  ' . MEDIA_TITLE, '2026-08-27 07:15  ' . PRE_TITLE];
same($titles, array_values(array_filter(array_column($menu, 'text'), static fn($t) => str_starts_with($t, '2026-'))),
    'Entries on the front page.');
foreach ([DRAFT_TITLE, DRAFT_BODY, GONE_TITLE] as $hidden) {
    check(!str_contains($text, $hidden), "The front page shows '$hidden'.");
}
passed('the front page lists the public entries, and only those');

// --- media --------------------------------------------------------------

foreach (['highway.jpg' => 'I', 'highway.gif' => 'g', 'yo.m4a' => ';', 'silence.wav' => 's'] as $name => $type) {
    $item = gopher_item($menu, $name);
    same($type, $item['type'], "Item type of $name.");
    same(['localhost', '70'], [$item['host'], $item['port']], "Server of $name.");
    $data = gopher($item['selector']);
    if ($name === 'silence.wav') {
        check(strlen($data) === 8044 && str_starts_with($data, 'RIFF'), 'silence.wav was not served intact.');
    } else {
        same(sha1_file(SAMPLES . '/' . $name), sha1($data), "$name over gopher.");
    }
}
same('image/jpeg', getimagesizefromstring(gopher(gopher_item($menu, 'highway.jpg')['selector']))['mime'], 'highway.jpg');
same('image/gif', getimagesizefromstring(gopher(gopher_item($menu, 'highway.gif')['selector']))['mime'], 'highway.gif');
passed('the JPG is type I, the GIF type g, and every file is served intact');

// --- links --------------------------------------------------------------

$link = gopher_item($menu, HTTPS_LABEL);
same(['h', 'URL:' . HTTPS_URL], [$link['type'], $link['selector']], 'The https link.');
$link = gopher_item($menu, GOPHER_LABEL);
same(['1', '/friends/blog', 'gopher.example.org', '70'],
    [$link['type'], $link['selector'], $link['host'], $link['port']], 'The gopher link.');
passed('the https link is type h, the gopher link points at its own server');

// --- text ---------------------------------------------------------------

/** The text file whose menu line starts like $body. */
$article = static function (string $body) use ($menu): string {
    $start = substr(trim(preg_replace('/\s+/', ' ', $body)), 0, 30);
    foreach ($menu as $item) {
        if ($item['type'] === '0' && str_starts_with($item['text'], $start)) {
            check(preg_match('#^/entries/\d{4}\.txt$#', $item['selector']) === 1, 'Selector ' . $item['selector']);
            return gopher($item['selector']);
        }
    }
    throw new RuntimeException("FAILED: no text item starts with '$start'.");
};

$served = $article(MEDIA_BODY);
foreach (explode("\n\n", MEDIA_BODY) as $paragraph) {
    check(str_contains($served, $paragraph), "The article lacks '$paragraph':\n$served");
}
$served = $article(WEB_BODY);
check(str_contains($served, WEB_BODY) && !str_contains($served, WEB_OLD_BODY), "The edited article reads:\n$served");
same(PRE_BODY, rtrim(str_replace("\r\n", "\n", $article(PRE_BODY)), "\n"), 'The preformatted article.');
passed('articles read as written, including the edit made in the browser');

// --- everything the menu points at --------------------------------------

foreach ($menu as $item) {
    if ($item['host'] === 'localhost' && $item['type'] === '1') {
        gopher_menu(gopher($item['selector']));
    }
}
foreach (['/entries', '/media'] as $selector) {
    same('/', gopher_item(gopher_menu(gopher($selector)), 'Back to the blog')['selector'], "The menu at $selector.");
}
check(str_contains(gopher('/entries/9999.txt'), 'not found'), 'A missing file does not give an error.');
passed('the other menus work, and a missing file is an error');
