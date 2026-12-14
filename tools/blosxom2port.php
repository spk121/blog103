<?php
declare(strict_types=1);

/**
 * Convert a blosxom data directory to the blog's plain-file import format.
 *
 *   php tools/blosxom2port.php SRC_DIR OUT_DIR
 *   php import.php --dry-run OUT_DIR
 *   php import.php OUT_DIR
 *
 * Standalone: it reads SRC_DIR and writes OUT_DIR, and never touches the
 * blog itself, so it can run as any user, on any machine with PHP 8.1+ and
 * mbstring. Only import.php changes the blog.
 *
 * Blosxom keeps one post per SRC_DIR/*.txt (subdirectories, such as its own
 * test suite in t/, and editor backups ending in ~ are not read). Line 1 is
 * the title; the rest is an HTML fragment. The output is auto-wrapped text:
 *  - prose paragraphs filled to 70 columns, blank line between
 *  - <pre> blocks become ``` code blocks, kept exactly as written
 *  - <li> items become "- " paragraphs; <hr> becomes "* * *"
 *  - <a href> links become Link: lines, keeping their text in the prose
 *  - <video>/<audio> sources become Media: attachments if the file is in
 *    SRC_DIR (by its base name); otherwise a warning, and the post keeps
 *    its text only
 *  - every post is Visible: yes, since blosxom published everything
 *  - "<ctrl>"-style text that is not a real HTML tag is kept as text, and
 *    the typos $lt; / $gt; are read as &lt; / &gt;
 *
 * Blosxom dates a post by its file's modification time, which copies and
 * git checkouts do not keep, so the YYYY_MM_DD_ prefix of the file name is
 * used instead, at 12:00 local time (12:01, 12:02... for further posts on
 * the same day, in file-name order). Files without the prefix are skipped
 * with a warning.
 *
 * Files that are not valid UTF-8 are read as ISO-8859-15, the charset the
 * blosxom site declared.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php tools/blosxom2port.php SRC_DIR OUT_DIR\n");
    exit(2);
}
[, $src, $out] = $argv;
$src = rtrim($src, '/');
$out = rtrim($out, '/');

if (file_exists($out)) {
    fwrite(STDERR, "$out already exists. Choose a new directory.\n");
    exit(1);
}
mkdir($out . '/entries', 0755, true);
mkdir($out . '/media', 0755, true);

/** Tags blosxom posts actually use. Anything else in <...> was meant as text. */
const KNOWN_TAGS = 'p|br|hr|pre|span|a|b|i|u|em|strong|code|tt|ul|ol|li|video|audio|source|img|div';

$warnings = [];
$perDay   = [];
$counts   = ['posts' => 0, 'code' => 0, 'media' => 0, 'links' => 0];

$files = glob($src . '/*.txt') ?: [];
sort($files, SORT_STRING);

foreach ($files as $path) {
    $name = basename($path);
    if (!preg_match('/^(\d{4})_(\d{2})_(\d{2})_/', $name, $d)) {
        $warnings[] = "$name: no YYYY_MM_DD_ prefix, skipped.";
        continue;
    }

    $raw = (string) file_get_contents($path);
    if (preg_match('//u', $raw) !== 1) {
        // The blosxom site declared ISO-8859-15.
        $raw = mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-15');
    }
    $raw   = str_replace(["\r\n", "\r"], "\n", $raw);
    $lines = explode("\n", $raw);
    $title = trim(html_entity_decode(strip_tags(array_shift($lines)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $html  = implode("\n", $lines);

    // Typos for &lt; and &gt; in the originals.
    $html = str_replace(['$lt;', '$gt;'], ['&lt;', '&gt;'], $html);

    // "<ctrl><shift>" and the like were meant to be read, not parsed.
    $html = preg_replace('#<(?!/?(?:' . KNOWN_TAGS . ')\b)#i', '&lt;', $html);

    // Video and audio become attachments; their fallback text is dropped.
    $media = [];
    $html = preg_replace_callback(
        '#<(video|audio)\b.*?</\1\s*>#is',
        function (array $m) use (&$media, &$warnings, $src, $name): string {
            preg_match_all('#\bsrc\s*=\s*["\']?([^"\'\s>]+)#i', $m[0], $srcs);
            foreach ($srcs[1] as $url) {
                $file = basename(parse_url($url, PHP_URL_PATH) ?: $url);
                if (is_file($src . '/' . $file)) {
                    $media[] = $file;
                } else {
                    $warnings[] = "$name: $url is not in $src, so the post keeps its text only.";
                }
            }
            return "\n<p></p>\n";
        },
        $html
    );

    // Links become Link: lines; the link text stays in the prose.
    $links = [];
    $html = preg_replace_callback(
        '#<a\b[^>]*\bhref\s*=\s*["\']?([^"\'\s>]+)[^>]*>(.*?)</a\s*>#is',
        function (array $m) use (&$links): string {
            $text = trim(preg_replace('/\s+/', ' ', strip_tags($m[2])));
            $links[] = rtrim($m[1] . ' ' . html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $m[2];
        },
        $html
    );

    $hasCode = preg_match('#<pre\b#i', $html) === 1;   // only counted for the summary
    $body  = blosxom_to_text($html);

    if (count($links) > 4) {
        $warnings[] = "$name: " . count($links) . ' links; only the first 4 are kept as Link lines.';
        $links = array_slice($links, 0, 4);
    }
    if (count($media) > 4) {
        $warnings[] = "$name: " . count($media) . ' media files; only the first 4 are attached.';
        $media = array_slice($media, 0, 4);
    }

    $day = "$d[1]-$d[2]-$d[3]";
    $nth = $perDay[$day] = ($perDay[$day] ?? -1) + 1;

    $text = ($title !== '' ? "Title: $title\n" : '')
        . sprintf("Created: %s 12:%02d\n", $day, $nth)
        . "Format: wrap\n"
        . "Visible: yes\n";
    foreach ($media as $file) {
        $text .= "Media: $file\n";
        if (!is_file("$out/media/$file")) {
            copy("$src/$file", "$out/media/$file");
            file_put_contents("$out/media/$file.meta",
                "Original-Name: $file\nUploaded: $day 12:00\n");
        }
    }
    foreach ($links as $link) {
        $text .= "Link: $link\n";
    }
    if ($body !== '') {
        $text .= "\n" . $body . "\n";
    }

    file_put_contents("$out/entries/$name", $text);
    $counts['posts']++;
    $counts['code'] += (int) $hasCode;
    $counts['media'] += count($media);
    $counts['links'] += count($links);
}

/**
 * The post as auto-wrapped text: prose paragraphs filled to 70 columns
 * with a blank line between, and each <pre> block as a ``` code block,
 * kept exactly as written.
 */
function blosxom_to_text(string $html): string
{
    $parts = preg_split('#(<pre\b[^>]*>.*?</pre\s*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = [];
    foreach ($parts as $part) {
        if (preg_match('#^<pre\b#i', $part)) {
            $code = html_entity_decode(strip_tags($part), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $code = preg_replace('/[ \t]+$/m', '', trim($code, "\n"));
            if ($code !== '') {
                $out[] = "```\n" . $code . "\n```";
            }
            continue;
        }
        foreach (blosxom_paragraphs($part) as $paragraph) {
            $out[] = wordwrap($paragraph, 70, "\n", false);
        }
    }
    return implode("\n\n", $out);
}

/** Prose HTML as a list of paragraphs, each one line of words. */
function blosxom_paragraphs(string $html): array
{
    $html = preg_replace('#<hr\b[^>]*>#i', "\n\n* * *\n\n", $html);
    $html = preg_replace('#<li\b[^>]*>#i', "\n\n- ", $html);
    $html = preg_replace('#</?(p|br|ul|ol|li|div)\b[^>]*>#i', "\n\n", $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $paragraphs = [];
    foreach (preg_split('/\n\s*\n/', $text) as $block) {
        $block = trim(preg_replace('/\s+/u', ' ', $block));
        if ($block !== '') {
            $paragraphs[] = $block;
        }
    }
    return $paragraphs;
}

fwrite(STDOUT, sprintf(
    "Converted %d posts (%d with code blocks) with %d media files and %d links into %s\n",
    $counts['posts'], $counts['code'], $counts['media'], $counts['links'], $out
));
foreach ($warnings as $warning) {
    fwrite(STDERR, "Warning: $warning\n");
}
