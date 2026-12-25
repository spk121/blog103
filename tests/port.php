<?php
declare(strict_types=1);

/**
 * Import and export, run as separate processes against a scratch copy of
 * the app:  php tests/port.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

$tmp = realpath(sys_get_temp_dir()) . '/blog103-port-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
$app = $tmp . '/app';
mkdir($app);
foreach (glob(__DIR__ . '/../*.php') as $file) {
    copy($file, $app . '/' . basename($file));
}

function rm_tree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        chmod($path, 0700);
        foreach (array_diff(scandir($path), ['.', '..']) as $name) {
            rm_tree($path . '/' . $name);
        }
        rmdir($path);
    } else {
        unlink($path);
    }
}
register_shutdown_function(static fn() => rm_tree($tmp));

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// The copied config.php may be a real blog's. Go no further if it keeps its
// data at a fixed path, because the imports below would then write there.
$paths = json_decode((string) shell_exec(implode(' ', array_map('escapeshellarg', [
    PHP_BINARY, '-r',
    'define("CONFIG_ONLY", true); require $argv[1]; echo json_encode([DATA_DIR, UPLOAD_DIR, DB_FILE]);',
    "$app/config.php",
]))), true);
if ($paths !== ["$app/data", "$app/uploads", "$app/data/blog.sqlite"]) {
    fwrite(STDERR, "config.php sets its own DATA_DIR, UPLOAD_DIR or DB_FILE, so these tests would write\n"
        . "to a real blog. Run them from a copy with the default paths.\n");
    exit(1);
}

/** @return array{0: int, 1: string} exit status and output */
function run(string $script, string ...$args): array
{
    global $app;
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, "$app/$script", ...$args])) . ' 2>&1', $out, $status);
    return [$status, implode("\n", $out)];
}

/** Write files under a new directory in $tmp. */
function tree(string $name, array $files): string
{
    global $tmp;
    foreach ($files as $path => $contents) {
        $full = "$tmp/$name/$path";
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0755, true);
        }
        file_put_contents($full, $contents);
    }
    return "$tmp/$name";
}

/** Relative paths of all the files under a directory, sorted. */
function files(string $dir): array
{
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $found[] = substr($file->getPathname(), strlen($dir) + 1);
    }
    sort($found);
    return $found;
}

function entry(string $created, string $text, string $media = ''): string
{
    return "Created: $created\nVisible: yes\n" . ($media !== '' ? "Media: $media\n" : '') . "\n$text\n";
}

/** A small valid PNG; $n makes it a different file. */
function png(int $n): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')
        . str_repeat("\0", $n);
}

// Files at the top, one level down and deeper all count, whatever the
// directories are called; a .meta file need not be beside its media file.
$in = tree('in', [
    'entries/top.txt'            => entry('2014-05-01 12:00', 'top', 'a.png'),
    'entries/2015/one.txt'       => entry('2015-05-01 12:00', 'one', 'b.png'),
    'entries/any name/x/two.txt' => entry('2015-12-31 23:30', 'two', 'c.png'),
    'entries/.git/ignored'       => 'not an entry',
    'media/a.png'                => png(1),
    'media/2015/b.png'           => png(2),
    'media/2015/b.png.meta'      => "Original-Name: bee.png\nUploaded: 2015-05-01 12:00\n",
    'media/p/q/c.png'            => png(3),
    'media/c.png.meta'           => "Original-Name: sea.png\nUploaded: 2016-05-01 12:00\n",
    'media/copy/a.png'           => png(1),
    'media/copy/a.png.meta'      => "Uploaded: 2014-12-31 23:30\n",
]);
[$status, $out] = run('import.php', '--dry-run', $in);
check($status === 0 && str_contains($out, '3 of 3 entries are new'), "Dry run: $out");
[$status, $out] = run('import.php', $in);
check($status === 0 && str_contains($out, 'Imported 3 entries and 3 media files'), "Import: $out");

// Export sorts by local year, also for times that are next year in UTC.
[$status, $out] = run('export.php', "$tmp/out");
check($status === 0, "Export: $out");
$years = array_count_values(array_map(static fn($f) => implode('/', array_slice(explode('/', $f), 0, 2)), files("$tmp/out")));
check($years === [
    'entries/2014' => 1, 'entries/2015' => 2, 'media/2014' => 2, 'media/2015' => 2, 'media/2016' => 2,
], 'Export layout: ' . json_encode($years));
check(count(glob("$tmp/out/entries/2015/2015-12-31-*.txt")) === 1, 'Entry is not under its local year.');
$meta = implode('', array_map('file_get_contents', glob("$tmp/out/media/*/*.meta")));
check(str_contains($meta, 'bee.png') && str_contains($meta, 'sea.png'), "Lost a .meta file: $meta");

// An export imports as already present, and into an empty blog in full.
[$status, $out] = run('import.php', "$tmp/out");
check($status === 0 && str_contains($out, 'Imported 0 entries and 0 media files'), "Re-import: $out");
rm_tree("$app/data");
rm_tree("$app/uploads");
[$status, $out] = run('import.php', "$tmp/out");
check($status === 0 && str_contains($out, 'Imported 3 entries and 3 media files'), "Restore: $out");

// A single entry file still takes its media from beside it.
$one = tree('one', ['e.txt' => entry('2020-01-01', 'alone', 'd.png'), 'd.png' => png(4), 'd.png.meta' => "Original-Name: dee.png\n"]);
[$status, $out] = run('import.php', "$one/e.txt");
check($status === 0 && str_contains($out, 'Imported 1 entry and 1 media file'), "Single file: $out");

// Problems stop the import.
$bad = tree('clash', ['media/x/a.png' => png(5), 'media/y/a.png' => png(6)]);
[$status, $out] = run('import.php', $bad);
check($status === 1 && str_contains($out, 'has the same name as'), "Name clash: $out");

// Copies of a .meta file may differ in their comments, but not in what they say.
$copies = tree('copies', [
    'media/x/a.png' => png(1), 'media/x/a.png.meta' => "# attached to entry 1\nOriginal-Name: a.png\n",
    'media/y/a.png' => png(1), 'media/y/a.png.meta' => "# attached to entry 2\nOriginal-Name: a.png\n",
]);
[$status, $out] = run('import.php', '--dry-run', $copies);
check($status === 0, "Copies of a .meta file: $out");
file_put_contents("$copies/media/y/a.png.meta", "Original-Name: other.png\n");
[$status, $out] = run('import.php', '--dry-run', $copies);
check($status === 1 && str_contains($out, 'Keep only one'), "Conflicting .meta files: $out");
file_put_contents("$copies/media/y/a.png.meta", "Nonsense: yes\n");
[$status, $out] = run('import.php', '--dry-run', $copies);
check($status === 1 && str_contains($out, 'unknown field'), "Invalid .meta copy: $out");

$bad = tree('orphan', ['media/x/a.png.meta' => "Original-Name: a.png\n"]);
[$status, $out] = run('import.php', $bad);
check($status === 1 && str_contains($out, 'for it to describe'), "Orphan .meta: $out");

$bad = tree('stray', ['entries/x/notes.md' => 'hello']);
[$status, $out] = run('import.php', $bad);
check($status === 1 && str_contains($out, 'only .txt files'), "Stray file: $out");

$bad = tree('link', ['entries/a.txt' => entry('2021-01-01', 'a')]);
symlink("$in/entries", "$bad/entries/linked");
[$status, $out] = run('import.php', $bad);
check($status === 1 && str_contains($out, 'is a link'), "Linked directory: $out");

if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {    // root may read anything
    $bad = tree('closed', ['entries/a.txt' => entry('2021-01-01', 'a'), 'entries/x/b.txt' => entry('2021-01-02', 'b')]);
    foreach ([0000, 0400, 0100] as $mode) {
        chmod("$bad/entries/x", $mode);
        [$status, $out] = run('import.php', $bad);
        check($status === 1 && str_contains($out, 'may not be read'), "Unreadable directory: $out");
    }
} else {
    echo "Running as root, so the permission checks were not tested.\n";
}

echo "Import and export: OK\n";
