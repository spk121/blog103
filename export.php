<?php
declare(strict_types=1);

/**
 * Export every entry and media file as plain, hand-editable files.
 * Command line only, run as the owner of data/ (see cli.php).
 *
 *   php export.php DIR
 *
 * DIR must not exist yet, or be empty. It receives
 *   DIR/entries/2026-08-28-0007.txt   one per entry, drafts included
 *   DIR/media/<file>                  each library file, byte for byte
 *   DIR/media/<file>.meta             its original name and upload time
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
foreach ([$dir . '/entries', $dir . '/media'] as $sub) {
    if (!is_dir($sub) && !mkdir($sub, 0755, true)) {
        fwrite(STDERR, "Cannot create $sub.\n");
        exit(1);
    }
}

function export_write(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Cannot write ' . $path);
    }
}

// Read everything inside one transaction, so the export is a single
// consistent snapshot even if someone is editing in the browser meanwhile.
$pdo = db();
$pdo->beginTransaction();
$warnings = [];

try {
    $entries = $pdo->query('SELECT * FROM entries ORDER BY id')->fetchAll();
    foreach ($entries as $entry) {
        $id   = (int) $entry['id'];
        $name = sprintf('%s-%04d.txt', fmt_datetime($entry['created_at'], 'Y-m-d'), $id);
        export_write(
            $dir . '/entries/' . $name,
            port_format_entry($entry, entry_media($id), entry_links($id))
        );
    }

    $media = $pdo->query('SELECT * FROM media ORDER BY id')->fetchAll();
    $copied = 0;
    foreach ($media as $item) {
        $source = UPLOAD_DIR . '/' . $item['filename'];
        $target = $dir . '/media/' . $item['filename'];

        if (!is_file($source) || !copy($source, $target)) {
            $warnings[] = $item['filename'] . ' (' . $item['original_name'] . ') is in the library but '
                . 'could not be read from ' . UPLOAD_DIR . '. Entries that use it still name it.';
            continue;
        }
        export_write($target . '.meta', port_format_meta($item, media_used_by((int) $item['id'])));
        $copied++;
    }
} finally {
    $pdo->commit();     // nothing was written; this just ends the snapshot
}

fwrite(STDOUT, 'Exported ' . count($entries) . (count($entries) === 1 ? ' entry' : ' entries')
    . ' and ' . $copied . ($copied === 1 ? ' media file' : ' media files') . " to $dir\n");

foreach ($warnings as $warning) {
    fwrite(STDERR, 'Warning: ' . $warning . "\n");
}
exit($warnings === [] ? 0 : 1);
