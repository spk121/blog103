<?php
declare(strict_types=1);

/**
 * Import entries and media from plain files, in the format export.php
 * writes. Command line only, run as the owner of data/ (see cli.php).
 *
 *   php import.php [--dry-run] DIR
 *
 * DIR holds entries/*.txt and/or media/<file> with optional <file>.meta.
 *
 * Every file is checked first. If anything is wrong, every problem is
 * listed and nothing is imported. Otherwise everything is written in one
 * transaction: it all goes in, or none of it does.
 *
 * Import only adds. It never changes or deletes what is already there, and
 * it skips what is already there, so running it twice is harmless:
 *  - a media file whose bytes match a library file reuses that file
 *  - an entry with the same Created time, title and text is skipped
 *
 * --dry-run checks everything and reports what would happen, writing nothing.
 */

require __DIR__ . '/cli.php';
require APP_ROOT . '/port.php';

$args   = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$args   = array_values(array_diff($args, ['--dry-run']));

if (count($args) !== 1 || str_starts_with($args[0], '-')) {
    fwrite(STDERR, "Usage: php import.php [--dry-run] DIR\n");
    exit(2);
}

$dir        = rtrim($args[0], '/');
$entriesDir = $dir . '/entries';
$mediaDir   = $dir . '/media';

if (!is_dir($entriesDir) && !is_dir($mediaDir)) {
    fwrite(STDERR, "$dir has neither an entries/ nor a media/ directory. Nothing to import.\n");
    exit(1);
}

/** Plain files in a directory, sorted, skipping hidden ones such as .DS_Store. */
function import_list(string $dir, array &$errors): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $names = [];
    foreach (scandir($dir) ?: [] as $name) {
        if ($name[0] === '.') {
            continue;
        }
        if (!is_file($dir . '/' . $name)) {
            $errors[] = basename($dir) . '/' . $name . ': is not a plain file; subdirectories are not read.';
            continue;
        }
        $names[] = $name;
    }
    sort($names, SORT_STRING);
    return $names;
}

function import_read(string $path): string
{
    $text = file_get_contents($path);
    if ($text === false) {
        throw new RuntimeException('Cannot read ' . $path);
    }
    return $text;
}

$errors = [];

// --------------------------------------------------------------------------
// 1. Check the media
// --------------------------------------------------------------------------

/** name => [path, info, original_name, uploaded_at, hash] */
$media = [];
$metaNames = [];

foreach (import_list($mediaDir, $errors) as $name) {
    if (str_ends_with($name, '.meta')) {
        $metaNames[] = $name;
        continue;
    }
    $path = $mediaDir . '/' . $name;
    try {
        $info = media_check_file($path, 'media/' . $name);
    } catch (MediaRejected $e) {
        $errors[] = $e->getMessage();
        continue;
    }
    $media[$name] = [
        'path'          => $path,
        'original_name' => tidy_filename($name),
        'uploaded_at'   => null,
        'hash'          => hash_file('sha256', $path),
    ];
}

foreach ($metaNames as $metaName) {
    $file = 'media/' . $metaName;
    $for  = substr($metaName, 0, -strlen('.meta'));
    if (!isset($media[$for]) && !is_file($mediaDir . '/' . $for)) {
        $errors[] = $file . ': there is no media/' . $for . ' for it to describe.';
        continue;
    }
    $parsed = port_parse_meta(import_read($mediaDir . '/' . $metaName), $file);
    $errors = array_merge($errors, $parsed['errors']);
    if ($parsed['meta'] !== null && isset($media[$for])) {
        $media[$for]['original_name'] = $parsed['meta']['original_name'] ?? $media[$for]['original_name'];
        $media[$for]['uploaded_at']   = $parsed['meta']['uploaded_at'];
    }
}

// --------------------------------------------------------------------------
// 2. Check the entries
// --------------------------------------------------------------------------

/** file => parsed entry */
$entries = [];

foreach (import_list($entriesDir, $errors) as $name) {
    $file = 'entries/' . $name;
    if (!str_ends_with($name, '.txt')) {
        $errors[] = $file . ': only .txt files are read from entries/. Rename it or move it out.';
        continue;
    }
    $parsed = port_parse_entry(import_read($entriesDir . '/' . $name), $file);
    $errors = array_merge($errors, $parsed['errors']);

    foreach ($parsed['entry']['media'] as [$mediaName, $line]) {
        if (!isset($media[$mediaName]) && !is_file($mediaDir . '/' . $mediaName)) {
            $errors[] = $file . ':' . $line . ': there is no media/' . $mediaName . '.';
        }
        // A file that exists but was refused already has its own error above.
    }
    if ($parsed['errors'] === []) {
        $entries[$file] = $parsed['entry'];
    }
}

if ($errors !== []) {
    usort($errors, 'strnatcmp');    // by file, then by line number
    foreach ($errors as $error) {
        fwrite(STDERR, $error . "\n");
    }
    fwrite(STDERR, count($errors) . (count($errors) === 1 ? ' problem' : ' problems')
        . " found. Nothing was imported.\n");
    exit(1);
}

// --------------------------------------------------------------------------
// 3. Work out what is new
// --------------------------------------------------------------------------

/** sha256 => media id, for everything already in the library */
$libraryByHash = [];
if ($media !== []) {
    foreach (media_list() as $item) {
        $path = UPLOAD_DIR . '/' . $item['filename'];
        if (is_file($path)) {
            $libraryByHash[hash_file('sha256', $path)] = (int) $item['id'];
        }
    }
}

$newMedia = [];
foreach ($media as $name => $item) {
    if (!isset($libraryByHash[$item['hash']]) && !isset($newMedia[$item['hash']])) {
        $newMedia[$item['hash']] = $name;
    }
}

$findDuplicate = db()->prepare(
    'SELECT id FROM entries WHERE created_at = ? AND title IS ? AND body IS ? LIMIT 1'
);
function import_is_duplicate(PDOStatement $find, array $entry): bool
{
    $find->execute([$entry['created_at'], $entry['title'], $entry['body']]);
    $found = $find->fetchColumn() !== false;
    $find->closeCursor();
    return $found;
}

$seen = [];
$newEntries = 0;
foreach ($entries as $entry) {
    $key = $entry['created_at'] . "\0" . $entry['title'] . "\0" . $entry['body'];
    if (!isset($seen[$key]) && !import_is_duplicate($findDuplicate, $entry)) {
        $newEntries++;
    }
    $seen[$key] = true;
}

$summary = sprintf(
    "%d of %d %s new, %d already present.\n%d of %d media %s new, %d already in the library.\n",
    $newEntries, count($entries), count($entries) === 1 ? 'entry is' : 'entries are',
    count($entries) - $newEntries,
    count($newMedia), count($media), count($media) === 1 ? 'file is' : 'files are',
    count($media) - count($newMedia)
);

if ($dryRun) {
    fwrite(STDOUT, "Everything checks out. Dry run, so nothing was written.\n" . $summary);
    exit(0);
}

// --------------------------------------------------------------------------
// 4. Write it all, or nothing
// --------------------------------------------------------------------------

$pdo = db();
$storedFiles = [];
$skipped = 0;

$pdo->beginTransaction();
try {
    /** import name => media id */
    $mediaIds = [];
    foreach ($media as $name => $item) {
        if (!isset($libraryByHash[$item['hash']])) {
            $added = media_add_file($item['path'], $item['original_name'], false, $item['uploaded_at']);
            $storedFiles[] = UPLOAD_DIR . '/' . $added['filename'];
            $libraryByHash[$item['hash']] = $added['id'];
        }
        $mediaIds[$name] = $libraryByHash[$item['hash']];
    }

    foreach ($entries as $entry) {
        // Checked again here, inside the transaction, so it also catches
        // duplicates within this import and anything saved since step 3.
        if (import_is_duplicate($findDuplicate, $entry)) {
            $skipped++;
            continue;
        }
        entry_save(
            null,
            $entry,
            array_map(static fn(array $ref): int => $mediaIds[$ref[0]], $entry['media']),
            $entry['links']
        );
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    foreach ($storedFiles as $path) {
        @unlink($path);
    }
    fwrite(STDERR, 'Import failed and was rolled back, so nothing changed: ' . $e->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf(
    "Imported %d %s and %d media %s. Skipped %d %s and %d media %s already present.\n"
    . "Press \"Publish the site\" to update the gopher site.\n",
    count($entries) - $skipped, count($entries) - $skipped === 1 ? 'entry' : 'entries',
    count($storedFiles), count($storedFiles) === 1 ? 'file' : 'files',
    $skipped, $skipped === 1 ? 'entry' : 'entries',
    count($media) - count($storedFiles), count($media) - count($storedFiles) === 1 ? 'file' : 'files'
));
