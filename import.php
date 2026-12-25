<?php
declare(strict_types=1);

/**
 * Import entries and media from plain files, in the format export.php
 * writes. Command line only, run as the owner of data/ (see cli.php).
 *
 *   php import.php [--dry-run] PATH...
 *
 * Each PATH is either
 *  - a directory laid out like an export: entries/*.txt and/or media/<file>
 *    with optional <file>.meta. Every media file in it is imported, attached
 *    to an entry or not. Files may also be in subdirectories of entries/ and
 *    media/, to any depth, whatever those are called. It makes no difference
 *    to the import. Subdirectories that are links are refused.
 *  - a single entry .txt file, e.g. one written by hand. Its Media: lines
 *    name files in the same directory as the .txt file; only those are
 *    imported.
 *
 * Either way, a Media: line may instead name a file already in the library
 * by its stored name (as an export writes them), which is then reused.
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
$paths  = array_values(array_diff($args, ['--dry-run']));

if ($paths === [] || array_filter($paths, static fn($p) => str_starts_with($p, '-')) !== []) {
    fwrite(STDERR, "Usage: php import.php [--dry-run] PATH...\n"
        . "  PATH is an export-style directory (entries/, media/) or an entry .txt file.\n");
    exit(2);
}

/**
 * The plain files in a directory and all its subdirectories, as paths,
 * skipping anything hidden, such as .DS_Store. Subdirectories only keep
 * things tidy: their names mean nothing, and the files are sorted by name
 * as if they were all in one directory. A subdirectory that is a link, or
 * that may not be read, is reported rather than quietly left out.
 */
function import_list(string $dir, array &$errors): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $paths = import_walk($dir, $errors);
    usort($paths, static fn(string $a, string $b): int =>
        strcmp(basename($a), basename($b)) ?: strcmp($a, $b));
    return $paths;
}

function import_walk(string $dir, array &$errors): array
{
    if (!is_readable($dir) || !is_executable($dir)) {
        $errors[] = $dir . ': this directory may not be read. Check its permissions.';
        return [];
    }
    $names = @scandir($dir);
    if ($names === false) {
        $errors[] = $dir . ': this directory could not be read.';
        return [];
    }
    $paths = [];
    foreach ($names as $name) {
        $path = $dir . '/' . $name;
        if ($name[0] === '.') {
            continue;
        }
        if (is_file($path)) {
            $paths[] = $path;
        } elseif (is_link($path)) {
            $errors[] = $path . ': is a link, and only links to files are followed.';
        } elseif (is_dir($path)) {
            array_push($paths, ...import_walk($path, $errors));
        } else {
            $errors[] = $path . ': is not a plain file or a directory.';
        }
    }
    return $paths;
}

/**
 * Media files and their .meta files by name, wherever they are under media/.
 * Entries name media without a directory, so one name must mean one file.
 * Copies are fine: the same bytes, or .meta files that say the same thing.
 */
function import_index(array $paths, array &$errors): array
{
    $index = [];
    foreach ($paths as $path) {
        $name = basename($path);
        if (!isset($index[$name])) {
            $index[$name] = $path;
        } elseif (hash_file('sha256', $path) === hash_file('sha256', $index[$name])) {
            continue;
        } elseif (str_ends_with($name, '.meta')) {
            // Export's comment line can differ between copies, so compare the fields.
            $first  = port_parse_meta(import_read($index[$name]), $index[$name]);
            $second = port_parse_meta(import_read($path), $path);
            array_push($errors, ...$first['errors'], ...$second['errors']);
            if ($first['errors'] === [] && $second['errors'] === [] && $first['meta'] !== $second['meta']) {
                $errors[] = $path . ': disagrees with ' . $index[$name]
                    . ' about the same media file. Keep only one of them.';
            }
        } else {
            $errors[] = $path . ': has the same name as ' . $index[$name]
                . ', but is a different file. Rename one of them.';
        }
    }
    return $index;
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
// 1. Gather and check every file
// --------------------------------------------------------------------------

/** real path => [path, original_name, uploaded_at, hash], for media files to import */
$media = [];

/** list of [label, entry, refs]; refs are 'file:<real path>' or 'library:<id>' */
$entries = [];

/**
 * Check one media file, reading its .meta file if there is one.
 * Returns its key, or null if it was refused (the reason is in $errors).
 */
function import_media_file(string $path, ?string $metaPath, array &$media, array &$errors): ?string
{
    $real = (string) realpath($path);
    if (isset($media[$real])) {
        return $real;
    }

    try {
        media_check_file($path, $path);
    } catch (MediaRejected $e) {
        $errors[] = $e->getMessage();
        return null;
    }

    $item = [
        'path'          => $path,
        'original_name' => tidy_filename(basename($path)),
        'uploaded_at'   => null,
        'hash'          => hash_file('sha256', $path),
    ];

    if ($metaPath !== null) {
        $parsed = port_parse_meta(import_read($metaPath), $metaPath);
        if ($parsed['errors'] !== []) {
            array_push($errors, ...$parsed['errors']);
            return null;
        }
        $item['original_name'] = $parsed['meta']['original_name'] ?? $item['original_name'];
        $item['uploaded_at']   = $parsed['meta']['uploaded_at'];
    }

    $media[$real] = $item;
    return $real;
}

/**
 * Parse an entry file and resolve its Media: lines, first with $find, which
 * takes a file name and returns its path or null, then in the library.
 * $mediaDir is only for the error message.
 */
function import_entry_file(string $path, string $mediaDir, callable $find, array &$media, array &$entries, array &$errors): void
{
    $parsed = port_parse_entry(import_read($path), $path);
    $ok     = $parsed['errors'] === [];
    array_push($errors, ...$parsed['errors']);

    $refs = [];
    foreach ($parsed['entry']['media'] as [$name, $line]) {
        $at = $path . ':' . $line . ': ';

        if ($name !== basename($name) || $name[0] === '.') {
            $errors[] = $at . 'Media must be a plain file name, without any directory part.';
            $ok = false;
        } elseif (($file = $find($name)) !== null) {
            $key = import_media_file($file, $find($name . '.meta'), $media, $errors);
            $ok  = $ok && $key !== null;
            $refs[] = 'file:' . $key;
        } elseif (($existing = media_find_by_filename($name)) !== null) {
            $refs[] = 'library:' . $existing['id'];
        } else {
            $errors[] = $at . 'there is no ' . $mediaDir . '/' . $name . ', and no library file of that name.';
            $ok = false;
        }
    }

    if ($ok) {
        $entries[] = [$path, $parsed['entry'], $refs];
    }
}

foreach ($paths as $path) {
    $path = rtrim($path, '/');

    if (is_file($path)) {
        if (!str_ends_with($path, '.txt')) {
            $errors[] = $path . ': only entry .txt files, or directories, can be imported.';
            continue;
        }
        $beside = static fn(string $name): ?string =>
            is_file(dirname($path) . '/' . $name) ? dirname($path) . '/' . $name : null;
        import_entry_file($path, dirname($path), $beside, $media, $entries, $errors);
        continue;
    }

    if (!is_dir($path . '/entries') && !is_dir($path . '/media')) {
        $errors[] = $path . ': is neither an entry .txt file nor a directory with entries/ or media/ in it.';
        continue;
    }

    // Every media file in the directory goes into the library.
    $index = import_index(import_list($path . '/media', $errors), $errors);
    $find  = static fn(string $name): ?string => $index[$name] ?? null;
    foreach ($index as $name => $file) {
        $name = (string) $name;     // PHP turns a key such as "2024" into a number
        if (!str_ends_with($name, '.meta')) {
            import_media_file($file, $find($name . '.meta'), $media, $errors);
        } elseif ($find(substr($name, 0, -strlen('.meta'))) === null) {
            $errors[] = $file . ': there is no media file in ' . $path . '/media for it to describe.';
        }
    }

    foreach (import_list($path . '/entries', $errors) as $file) {
        if (!str_ends_with($file, '.txt')) {
            $errors[] = $file . ': only .txt files are read from entries/. Rename it or move it out.';
            continue;
        }
        import_entry_file($file, $path . '/media', $find, $media, $entries, $errors);
    }
}

if ($errors !== []) {
    $errors = array_values(array_unique($errors));
    usort($errors, 'strnatcmp');    // by file, then by line number
    foreach ($errors as $error) {
        fwrite(STDERR, $error . "\n");
    }
    fwrite(STDERR, count($errors) . (count($errors) === 1 ? ' problem' : ' problems')
        . " found. Nothing was imported.\n");
    exit(1);
}

if ($entries === [] && $media === []) {
    fwrite(STDOUT, "There was nothing to import.\n");
    exit(0);
}

// --------------------------------------------------------------------------
// 2. Work out what is new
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
foreach ($media as $item) {
    if (!isset($libraryByHash[$item['hash']])) {
        $newMedia[$item['hash']] = true;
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
foreach ($entries as [, $entry]) {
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
// 3. Write it all, or nothing
// --------------------------------------------------------------------------

$pdo = db();
$storedFiles = [];
$skipped = 0;

$pdo->beginTransaction();
try {
    /** 'file:<real path>' => media id */
    $mediaIds = [];
    foreach ($media as $key => $item) {
        if (!isset($libraryByHash[$item['hash']])) {
            $added = media_add_file($item['path'], $item['original_name'], false, $item['uploaded_at']);
            $storedFiles[] = UPLOAD_DIR . '/' . $added['filename'];
            $libraryByHash[$item['hash']] = $added['id'];
        }
        $mediaIds['file:' . $key] = $libraryByHash[$item['hash']];
    }

    foreach ($entries as [, $entry, $refs]) {
        // Checked again here, inside the transaction, so it also catches
        // duplicates within this import and anything saved since step 2.
        if (import_is_duplicate($findDuplicate, $entry)) {
            $skipped++;
            continue;
        }
        $ids = array_map(
            static fn(string $ref): int => str_starts_with($ref, 'library:')
                ? (int) substr($ref, strlen('library:'))
                : $mediaIds[$ref],
            $refs
        );
        entry_save(null, $entry, $ids, $entry['links']);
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

$added = count($entries) - $skipped;
fwrite(STDOUT, sprintf(
    "Imported %d %s and %d media %s. Skipped %d %s and %d media %s already present.\n"
    . "%s",
    $added, $added === 1 ? 'entry' : 'entries',
    count($storedFiles), count($storedFiles) === 1 ? 'file' : 'files',
    $skipped, $skipped === 1 ? 'entry' : 'entries',
    count($media) - count($storedFiles), count($media) - count($storedFiles) === 1 ? 'file' : 'files',
    $added > 0 ? "Press \"Publish the site\" to update the gopher site.\n" : ''
));
