<?php
declare(strict_types=1);

/**
 * Renders the public entries into a static gopher site.
 *
 * Output tree (served through the <GOPHER_DIR>/current symlink, which each
 * publish swaps to point at a fresh <GOPHER_DIR>/releases/<token> directory):
 *
 *   <GOPHER_DIR>/current/gophermap          page 1        selector /
 *   <GOPHER_DIR>/current/p2/gophermap       page 2        selector /p2
 *   <GOPHER_DIR>/current/entries/0007.txt   entry bodies  selector /entries/0007.txt
 *   <GOPHER_DIR>/current/media/<file>       attachments   selector /media/<file>
 *   <GOPHER_DIR>/current/cgi-bin/guestbook  guest book    selector /cgi-bin/guestbook
 *
 * A menu line is  <type><display>TAB<selector>TAB<host>TAB<port>CRLF  and the
 * menu ends with a line holding a single period. Display strings and selectors
 * therefore must not contain tabs or line breaks; gopher_clean() enforces that.
 */

require_once __DIR__ . '/paginate.php';

// --------------------------------------------------------------------------
// Menu building blocks
// --------------------------------------------------------------------------

/**
 * Flatten anything that would break the tab-delimited menu format. This is
 * protocol safety only: it must not touch spacing, or the alignment built
 * into a display string gets eaten.
 */
function gopher_clean(string $text): string
{
    $text = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $text);
    return trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $text) ?? '');
}

/**
 * Tidy a piece of author-supplied text for display: protocol-safe, and with
 * runs of whitespace collapsed so a body full of newlines reads as one line.
 * Apply this to content, never to a string you have already laid out.
 */
function gopher_tidy(string $text): string
{
    return trim(preg_replace('/ {2,}/', ' ', gopher_clean($text)) ?? '');
}

/** Trim to a display width, marking the cut with an ellipsis. */
function gopher_truncate(string $text, int $width): string
{
    if ($width < 4 || u_strlen($text) <= $width) {
        return $text;
    }
    return rtrim(u_substr($text, 0, $width - 3)) . '...';
}

/**
 * One menu line. $indent nests an item under its entry heading; it is added
 * after cleaning so it survives whitespace collapsing.
 */
function gopher_line(
    string $type,
    string $display,
    string $selector,
    string $indent = '',
    string $host = GOPHER_HOST,
    int $port = GOPHER_PORT
): string {
    $display = $indent . gopher_truncate(gopher_clean($display), GOPHER_DISPLAY_WIDTH - u_strlen($indent));

    return $type . $display . "\t" . gopher_clean($selector)
        . "\t" . $host . "\t" . $port . "\r\n";
}

/**
 * The menu line for an external link. A gopher address becomes an ordinary
 * item on that server, so any client can follow it; anything else is an 'h'
 * item with a URL: selector.
 *
 * A gopher address is gopher://host:port/ then one character for the item
 * type, then the selector (RFC 4266). With no path it means the root menu.
 * A #fragment is for the client and not part of the selector. An IPv6 host
 * stays in an 'h' item, as clients disagree on how a menu should write one.
 */
function gopher_link_line(string $display, string $url, string $indent = ''): string
{
    if (preg_match('#^gopher://([a-z0-9.-]+)(?::([1-9]\d{0,4}))?(?:/([^\#]*))?(?:\#.*)?$#i', $url, $m)) {
        $path     = rawurldecode($m[3] ?? '');
        $type     = $path === '' ? '1' : $path[0];
        $selector = substr($path, 1);

        // A selector that a menu line would change (one with search text or
        // an outer space, say) is left for the client to work out.
        if (preg_match('/^[0-9A-Za-z+:;<]$/', $type) && gopher_clean($selector) === $selector) {
            return gopher_line($type, $display, $selector, $indent, $m[1], (int) (($m[2] ?? '') ?: 70));
        }
    }

    return gopher_line('h', $display, 'URL:' . $url, $indent);
}

/**
 * An informational line. Clients ignore the selector, host and port on type
 * 'i', but all four fields must be present for strict parsers.
 */
function gopher_info(string $text = ''): string
{
    return 'i' . gopher_truncate(gopher_clean($text), GOPHER_DISPLAY_WIDTH)
        . "\tfake\t(NULL)\t0\r\n";
}

/** Selector for a menu page. Page 1 lives at the base itself. */
function gopher_page_selector(int $page): string
{
    $base = rtrim(GOPHER_SELECTOR_BASE, '/');
    if ($page === 1) {
        return $base === '' ? '/' : $base;
    }
    return $base . '/p' . $page;
}

/** Selector for a file inside the tree, e.g. 'entries/0007.txt'. */
function gopher_selector(string $path): string
{
    return rtrim(GOPHER_SELECTOR_BASE, '/') . '/' . ltrim($path, '/');
}

// --------------------------------------------------------------------------
// Entry text
// --------------------------------------------------------------------------

/** Render the entry body and the plain-text preview that should appear in menu lines. */
function gopher_entry_text(array $entry): array
{
    $raw = str_replace(["\r\n", "\r"], "\n", (string) ($entry['body'] ?? ''));
    $body = $raw;

    if (($entry['body_format'] ?? 'wrap') === 'wrap') {
        $body = convert_text_to_paged_document($body);
        $raw  = preg_replace('/^ {0,3}```.*$/m', '', $raw) ?? $raw;   // code fences are markup, not text
    }

    $body = rtrim($body, "\n");
    $body = $body === '' ? '' : $body . "\n";

    return [
        'body' => $body,
        'preview' => $raw,
    ];
}

/** The body exactly as the reader will receive it. */
function gopher_body(array $entry): string
{
    return gopher_entry_text($entry)['body'];
}

// --------------------------------------------------------------------------
// Filesystem
// --------------------------------------------------------------------------

function gopher_mkdir(string $dir): void
{
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create ' . $dir);
    }
}

function gopher_put(string $path, string $contents): int
{
    gopher_mkdir(dirname($path));
    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException('Cannot write ' . $path);
    }
    @chmod($path, 0644);
    return strlen($contents);
}

/**
 * Delete one of our own scratch directories. Refuses anything that is not a
 * direct child of GOPHER_DIR/releases carrying the token name we generated,
 * so a misconfigured GOPHER_DIR cannot turn this into a recursive wipe.
 */
function gopher_rmtree(string $dir): bool
{
    $real = realpath($dir);
    $parent = realpath(rtrim(GOPHER_DIR, '/') . '/releases');

    if ($real === false || $parent === false) {
        return false;
    }
    if (dirname($real) !== $parent) {
        return false;
    }
    if (!preg_match('/^[0-9a-f]{12}$/', basename($real))) {
        return false;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    return @rmdir($real);
}

// --------------------------------------------------------------------------
// Rendering
// --------------------------------------------------------------------------

/** What a publish would contain, without writing anything. */
function gopher_preview(): array
{
    $row = db()->query(
        'SELECT COUNT(*) AS entries,
                COALESCE(SUM(body IS NOT NULL AND body <> \'\'), 0) AS with_text,
                COALESCE(SUM(pin > 0), 0) AS pinned
         FROM entries WHERE visible = 1'
    )->fetch();

    $media = db()->query(
        'SELECT COUNT(DISTINCT em.media_id) AS n
         FROM entry_media em
         JOIN entries e ON e.id = em.entry_id
         WHERE e.visible = 1'
    )->fetch();

    $entries = (int) $row['entries'];

    return [
        'entries' => $entries,
        'pinned'  => (int) $row['pinned'],
        'text'    => (int) $row['with_text'],
        'media'   => (int) $media['n'],
        'pages'   => max(1, (int) ceil(($entries - (int) $row['pinned']) / GOPHER_ENTRIES_PER_PAGE)),
    ];
}

/**
 * The menu lines for one entry: its heading, media, text and links. Copies
 * media into $root and writes the text file as it goes.
 *
 * @param array<string, true> $copied media already copied, by filename
 */
function gopher_entry_block(array $entry, bool $pinnedEntry, string $root, array &$report, array &$copied): string
{
    $id    = (int) $entry['id'];
    $date  = fmt_datetime($entry['created_at'], GOPHER_DATE_FORMAT);
    $title = trim((string) ($entry['title'] ?? ''));

    // With no title of its own, the date becomes the title. A pinned
    // entry with a title shows just the title: it is not part of the
    // dated list.
    if ($title === '') {
        $block = gopher_info($date);
    } elseif ($pinnedEntry) {
        $block = gopher_info(gopher_tidy($title));
    } else {
        $block = gopher_info($date . '  ' . gopher_tidy($title));
    }

    // Media first, in the slot order the author chose.
    foreach (entry_media($id) as $item) {
        $type = GOPHER_MEDIA_TYPES[$item['kind']] ?? '9';
        if ($item['kind'] === 'image' && $item['mime'] === 'image/gif') {
            $type = 'g';
        }

        $source = UPLOAD_DIR . '/' . $item['filename'];
        if (!is_file($source)) {
            $report['warnings'][] = 'Entry ' . $id . ': the file for '
                . $item['original_name'] . ' is missing from uploads, so it was skipped.';
            continue;
        }

        if (!isset($copied[$item['filename']])) {
            gopher_mkdir($root . '/media');
            if (!@copy($source, $root . '/media/' . $item['filename'])) {
                throw new RuntimeException('Cannot copy ' . $item['filename']);
            }
            @chmod($root . '/media/' . $item['filename'], 0644);
            $copied[$item['filename']] = true;
            $report['media_files']++;
            $report['bytes'] += (int) $item['bytes'];
        }

        $block .= gopher_line(
            $type,
            gopher_tidy($item['original_name']),
            gopher_selector('media/' . $item['filename']),
            '  '
        );
    }

    // Then the text.
    $entryText = gopher_entry_text($entry);
    $body = $entryText['body'];
    if ($body !== '') {
        $name = sprintf('entries/%04d.txt', $id);
        $text = GOPHER_TEXT_CRLF ? str_replace("\n", "\r\n", $body) : $body;
        $report['bytes'] += gopher_put($root . '/' . $name, $text);
        $report['text_files']++;

        if (preg_match('/^\.$/m', $body)) {
            $report['warnings'][] = 'Entry ' . $id . ' has a line containing only a period. '
                . 'Some gopher servers read that as end of file and will truncate it there.';
        }

        $block .= gopher_line(
            '0',
            gopher_truncate(gopher_tidy($entryText['preview']), GOPHER_LINK_PREVIEW_CHARS),
            gopher_selector($name),
            '  '
        );
    }

    // Then the outside world.
    foreach (entry_links($id) as $link) {
        $label = trim((string) ($link['label'] ?? ''));
        $block .= gopher_link_line(gopher_tidy($label !== '' ? $label : $link['url']), $link['url'], '  ');
    }

    $block .= gopher_info();
    $report['entries']++;
    return $block;
}

/**
 * Build the whole site into $root. Returns a report of what was written.
 */
function gopher_build(string $root): array
{
    $report = [
        'entries' => 0, 'pages' => 0, 'text_files' => 0,
        'media_files' => 0, 'bytes' => 0, 'warnings' => [],
    ];

    // Pinned entries sit at the top of page 1, highest pin first, ties
    // newest first. They are left out of the dated list and its pages.
    // One query, split here, so an entry saved mid-publish can't land in
    // both lists or neither.
    $pinned = [];
    $entries = [];
    $all = db()->query(
        'SELECT * FROM entries WHERE visible = 1 ORDER BY created_at DESC, id DESC'
    )->fetchAll();
    foreach ($all as $entry) {
        if ((int) $entry['pin'] > 0) {
            $pinned[] = $entry;
        } else {
            $entries[] = $entry;
        }
    }
    // usort is stable, so equal pins keep the newest-first order.
    usort($pinned, static fn(array $a, array $b): int => (int) $b['pin'] <=> (int) $a['pin']);

    $pages = max(1, (int) ceil(count($entries) / GOPHER_ENTRIES_PER_PAGE));
    $copied = [];

    // The guest book is a script the gopher server runs from cgi-bin/.
    $guestbook = false;
    if (GUESTBOOK_ENABLED) {
        require_once __DIR__ . '/guestbook.php';
        $php = guestbook_php_binary();
        if ($php === null) {
            $report['warnings'][] = 'The guest book was left out: no PHP command-line binary was found. '
                . 'Set GUESTBOOK_PHP_BINARY in config.php.';
        } else {
            $script = $root . '/cgi-bin/guestbook';
            $report['bytes'] += gopher_put($script, guestbook_cgi_stub($php));
            if (!@chmod($script, 0755)) {
                throw new RuntimeException('Cannot make ' . $script . ' executable');
            }
            $guestbook = true;
        }
    }

    foreach (array_chunk($entries, GOPHER_ENTRIES_PER_PAGE) ?: [[]] as $index => $chunk) {
        $page = $index + 1;
        $menu = gopher_info(GOPHER_TITLE);
        $menu .= gopher_info(str_repeat('=', min(u_strlen(GOPHER_TITLE), GOPHER_DISPLAY_WIDTH)));
        if ($pages > 1) {
            $menu .= gopher_info('Page ' . $page . ' of ' . $pages);
        }
        $menu .= gopher_info();

        if ($page === 1) {
            foreach ($pinned as $entry) {
                $menu .= gopher_entry_block($entry, true, $root, $report, $copied);
            }
        }

        if ($guestbook && $page === 1) {
            $menu .= gopher_line('1', 'Read the guest book', guestbook_selector());
            $menu .= gopher_line('7', 'Sign the guest book (name|brief comment)', guestbook_selector());
            $menu .= gopher_info();
        }

        foreach ($chunk as $entry) {
            $menu .= gopher_entry_block($entry, false, $root, $report, $copied);
        }

        if ($chunk === [] && $pinned === []) {
            $menu .= gopher_info('Nothing has been published yet.');
            $menu .= gopher_info();
        }

        if ($pages > 1) {
            $menu .= gopher_info(str_repeat('-', 40));
            if ($page > 1) {
                $menu .= gopher_line('1', 'Previous page (' . ($page - 1) . ' of ' . $pages . ')',
                    gopher_page_selector($page - 1));
            }
            if ($page < $pages) {
                $menu .= gopher_line('1', 'Next page (' . ($page + 1) . ' of ' . $pages . ')',
                    gopher_page_selector($page + 1));
            }
        }

        $menu .= ".\r\n";

        $path = $page === 1 ? $root . '/gophermap' : $root . '/p' . $page . '/gophermap';
        $report['bytes'] += gopher_put($path, $menu);
        $report['pages']++;
    }

    // Keep servers from auto-listing the two content directories.
    foreach (['entries' => 'Entry text', 'media' => 'Attached files'] as $dir => $label) {
        if (is_dir($root . '/' . $dir)) {
            gopher_put(
                $root . '/' . $dir . '/gophermap',
                gopher_info($label)
                . gopher_info()
                . gopher_line('1', 'Back to the blog', gopher_page_selector(1))
                . ".\r\n"
            );
        }
    }

    return $report;
}

/**
 * Render into a fresh release directory under GOPHER_DIR/releases, then swap
 * a "current" symlink over to it, so a failure part way through never leaves
 * a half-written site being served.
 *
 * GOPHER_DIR itself is never renamed. When Docker (or anything else) bind
 * mounts a volume at GOPHER_DIR, the mount point cannot be moved aside with
 * rename(2) — the kernel refuses with EBUSY. Renaming a symlink that lives
 * inside GOPHER_DIR has no such problem, so that is what gets swapped
 * instead.
 */
function gopher_publish(): array
{
    // One publish at a time. A second click waits for the first to finish
    // and then publishes again, which is harmless: the output is the same.
    $lock = fopen(DATA_DIR . '/publish.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Cannot lock ' . DATA_DIR . '/publish.lock.');
    }

    try {
        return gopher_publish_locked();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function gopher_publish_locked(): array
{
    $base        = rtrim(GOPHER_DIR, '/');
    $releasesDir = $base . '/releases';
    $link        = $base . '/current';

    gopher_mkdir($releasesDir);
    if (!is_writable($releasesDir)) {
        throw new RuntimeException($releasesDir . ' is not writable by the web server.');
    }

    $token   = bin2hex(random_bytes(6));
    $release = $releasesDir . '/' . $token;

    gopher_mkdir($release);

    try {
        $report = gopher_build($release);
    } catch (Throwable $e) {
        gopher_rmtree($release);
        throw $e;
    }

    $tmpLink = $link . '.new-' . $token;

    if (!@symlink('releases/' . $token, $tmpLink)) {
        gopher_rmtree($release);
        throw new RuntimeException('Cannot prepare the new site symlink in ' . $base . '.');
    }

    if (!@rename($tmpLink, $link)) {
        @unlink($tmpLink);
        gopher_rmtree($release);
        throw new RuntimeException('Cannot swap the new site into place.');
    }

    // With the lock held, every other release is stale: the one just
    // replaced, plus any left behind by a publish that crashed. gopher_rmtree
    // only deletes directories named like our own tokens, so the "empty"
    // placeholder and anything else in releases/ survive.
    foreach (glob($releasesDir . '/*', GLOB_ONLYDIR) ?: [] as $old) {
        if (!is_link($old) && basename($old) !== $token) {
            gopher_rmtree($old);
        }
    }

    $report['path'] = $link;
    $report['at']   = now_utc();

    @file_put_contents(DATA_DIR . '/gopher-publish.json', json_encode($report, JSON_PRETTY_PRINT));

    return $report;
}

/** The report from the last publish, or null. */
function gopher_last_publish(): ?array
{
    $file = DATA_DIR . '/gopher-publish.json';
    if (!is_readable($file)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : null;
}
