<?php
declare(strict_types=1);

/**
 * Export every entry and media file as plain, hand-editable files.
 * Command line only, run as the owner of data/ (see cli.php).
 *
 *   php export.php DIR
 *
 * DIR must not exist yet, or be empty. Everything is written into a
 * temporary directory beside it, which is renamed to DIR only once the
 * export is complete, so a DIR that exists is always a whole export. That
 * matters for scheduled backups: a crash or a full disk leaves no DIR,
 * rather than a partial one that looks fine. It receives
 *   DIR/entries/2026/2026-08-28-0007.txt   one per entry, drafts included
 *   DIR/media/2026/<file>                  each library file, byte for byte
 *   DIR/media/2026/<file>.meta             its original name and upload time
 *
 * The years are when each entry was created and each file uploaded, in
 * APP_TIMEZONE. They only keep directories to a browsable size: import.php
 * ignores them.
 *
 * The format is described in port.php and in README.md.
 */

require __DIR__ . '/cli.php';
require APP_ROOT . '/port.php';

$dir = rtrim((string) ($argv[1] ?? ''), '/');
if ($dir === '' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php export.php DIR\n");
    exit(2);
}

if (file_exists($dir) && (!is_dir($dir) || count(scandir($dir)) > 2)) {
    fwrite(STDERR, "$dir already exists and is not an empty directory. Choose a new one.\n");
    exit(1);
}

// Open the database before creating anything, so a failure here leaves nothing behind.
$pdo = db();

$final = $dir;
$dir   = $final . '.partial-' . bin2hex(random_bytes(4));
foreach ([$dir . '/entries', $dir . '/media'] as $sub) {
    if (!mkdir($sub, 0755, true)) {
        fwrite(STDERR, "Cannot create $sub.\n");
        exit(1);
    }
}

/** Remove the unfinished export. Only ever called on the directory made above. */
function export_discard(string $dir): void
{
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            export_discard($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/** The subdirectory of $dir for a stored UTC time's local year, made if needed. */
function export_year_dir(string $dir, string $utc): string
{
    $path = $dir . '/' . fmt_datetime($utc, 'Y');
    if (!is_dir($path) && !mkdir($path, 0755)) {
        throw new RuntimeException('Cannot create ' . $path);
    }
    return $path;
}

function export_write(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Cannot write ' . $path);
    }
}

// Read everything inside one transaction, so the export is a single
// consistent snapshot even if someone is editing in the browser meanwhile.
$warnings = [];

try {
    $pdo->beginTransaction();
    try {
        $entries = $pdo->query('SELECT * FROM entries ORDER BY id')->fetchAll();
        foreach ($entries as $entry) {
            $id   = (int) $entry['id'];
            $name = sprintf('%s-%04d.txt', fmt_datetime($entry['created_at'], 'Y-m-d'), $id);
            export_write(
                export_year_dir($dir . '/entries', $entry['created_at']) . '/' . $name,
                port_format_entry($entry, entry_media($id), entry_links($id))
            );
        }

        $media = $pdo->query('SELECT * FROM media ORDER BY id')->fetchAll();
        $copied = 0;
        foreach ($media as $item) {
            $source = UPLOAD_DIR . '/' . $item['filename'];

            // A file missing from the live blog is the blog's problem: say so, and
            // still keep the rest of the backup. Failing to *write* the backup
            // (a full disk, say) is fatal, so a half-copied file never ends up
            // in an export that looks complete.
            if (!is_file($source)) {
                $warnings[] = $item['filename'] . ' (' . $item['original_name'] . ') is in the library but '
                    . 'missing from ' . UPLOAD_DIR . '. Entries that use it still name it.';
                continue;
            }
            $target = export_year_dir($dir . '/media', $item['uploaded_at']) . '/' . $item['filename'];
            if (!@copy($source, $target) || filesize($target) !== filesize($source)) {
                throw new RuntimeException('Cannot copy ' . $source . ' to ' . $target);
            }
            export_write($target . '.meta', port_format_meta($item, media_used_by((int) $item['id'])));
            $copied++;
        }
    } finally {
        $pdo->commit();     // nothing was written; this just ends the snapshot
    }

    // An empty directory left at $final (allowed above) is replaced by the rename.
    if (!rename($dir, $final)) {
        throw new RuntimeException("Cannot rename $dir to $final");
    }
} catch (Throwable $e) {
    export_discard($dir);
    fwrite(STDERR, 'Export failed, and its unfinished files were removed: ' . $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, 'Exported ' . count($entries) . (count($entries) === 1 ? ' entry' : ' entries')
    . ' and ' . $copied . ($copied === 1 ? ' media file' : ' media files') . " to $final\n");

foreach ($warnings as $warning) {
    fwrite(STDERR, 'Warning: ' . $warning . "\n");
}
exit($warnings === [] ? 0 : 1);
