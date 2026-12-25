<?php
declare(strict_types=1);

/**
 * The plain-text import/export format. README.md, "Import and export",
 * describes it for people; this file is the definition.
 *
 * An export directory holds
 *   entries/<anything>.txt   one entry per file
 *   media/<name>             a media file
 *   media/<name>.meta        optional notes about it
 * Files may be in subdirectories of entries/ and media/, whose names mean
 * nothing. Export makes one for each year.
 *
 * An entry file is "Key: value" header lines, a blank line, then the text
 * exactly as written:
 *
 *   Title: Harbour notes, late August
 *   Created: 2026-08-28 07:15:00 -07:00
 *   Format: wrap
 *   Visible: yes
 *   Media: harbour.png
 *   Link: https://example.org/tides Tide tables for the month
 *
 *   The tide was out for most of the afternoon...
 *
 * A .meta file is header lines only. Lines starting with # are comments.
 * Field names are not case-sensitive. Files are UTF-8; CRLF is accepted.
 */

const PORT_ENTRY_FIELDS = ['title', 'created', 'format', 'visible', 'pin', 'media', 'link'];
const PORT_META_FIELDS  = ['original-name', 'uploaded'];

// --------------------------------------------------------------------------
// Dates
// --------------------------------------------------------------------------

/** A stored UTC time as local time with its offset: "2026-08-28 07:15:00 -07:00". */
function port_format_datetime(string $utc): string
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(APP_TIMEZONE))
        ->format('Y-m-d H:i:s P');
}

/**
 * Read a date written by the exporter or by hand. Accepted shapes:
 *
 *   2026-08-28                  (midnight)
 *   2026-08-28 07:15            2026-08-28T07:15:00
 *   2026-08-28 07:15:00 -07:00  2026-08-28T14:15:00Z
 *
 * The offset may be Z, +hh:mm or +hhmm. Without one, the time is read in
 * APP_TIMEZONE. Returns a UTC storage string, or null if the value is not
 * one of those shapes or not a real date and time.
 */
function port_parse_datetime(string $value): ?string
{
    $pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?\s*(Z|[+-]\d{2}:?\d{2})?)?$/i';
    if (!preg_match($pattern, trim($value), $m)) {
        return null;
    }

    [$year, $month, $day, $hour, $minute] = array_map('intval', array_pad(array_slice($m, 1, 5), 5, '0'));
    $second = ($m[6] ?? '') !== '' ? (int) $m[6] : 0;
    if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
        return null;
    }

    $offset = strtoupper($m[7] ?? '');
    try {
        $zone = new DateTimeZone($offset === '' ? APP_TIMEZONE : ($offset === 'Z' ? 'UTC' : $offset));
        $local = new DateTimeImmutable(
            sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second),
            $zone
        );
    } catch (Exception) {
        return null;
    }

    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

// --------------------------------------------------------------------------
// Reading
// --------------------------------------------------------------------------

/**
 * Split a file into header fields and body.
 *
 * @return array{fields: list<array{0: string, 1: string, 2: int}>, body: ?string, errors: list<string>}
 *         fields are [lowercase name, value, line number]; body is null when
 *         the file has no blank line after its headers
 */
function port_split(string $text, string $file): array
{
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);               // a byte-order mark some editors add
    }
    if (preg_match('//u', $text) !== 1) {
        return ['fields' => [], 'body' => null, 'errors' => [$file . ': is not valid UTF-8 text.']];
    }

    $lines  = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    $fields = [];
    $errors = [];
    $body   = null;

    foreach ($lines as $i => $line) {
        if (trim($line) === '') {
            $body = implode("\n", array_slice($lines, $i + 1));
            break;
        }
        if ($line[0] === '#') {
            continue;
        }
        if (!preg_match('/^([A-Za-z][A-Za-z-]*)[ \t]*:[ \t]*(.*)$/', $line, $m)) {
            $errors[] = $file . ':' . ($i + 1) . ': expected "Name: value", or a blank line before the text.';
            continue;
        }
        $fields[] = [strtolower($m[1]), rtrim($m[2]), $i + 1];
    }

    // The exporter ends every file with one newline after the text; take
    // exactly that one back off, so preformatted text round-trips exactly.
    if ($body !== null && str_ends_with($body, "\n")) {
        $body = substr($body, 0, -1);
    }

    return ['fields' => $fields, 'body' => $body, 'errors' => $errors];
}

/** Report fields that are unknown or appear more than once where only one is allowed. */
function port_check_fields(array $fields, array $known, array $repeatable, string $file): array
{
    $errors = [];
    $seen   = [];
    foreach ($fields as [$name, , $line]) {
        if (!in_array($name, $known, true)) {
            $errors[] = $file . ':' . $line . ': unknown field "' . $name . '". Known fields: '
                . implode(', ', array_map(static fn($k) => ucwords($k, '-'), $known)) . '.';
        } elseif (isset($seen[$name]) && !in_array($name, $repeatable, true)) {
            $errors[] = $file . ':' . $line . ': "' . ucwords($name, '-') . '" appears more than once.';
        }
        $seen[$name] = true;
    }
    return $errors;
}

/**
 * Parse and validate one entry file. Applies the same rules as the editor.
 *
 * The entry is returned even when there are errors, so the caller can
 * still check its Media lines and report every problem in one pass.
 *
 * @return array{entry: array, errors: list<string>}
 *   entry: title, body, body_format, visible, pin, created_at,
 *          media (list of [name, line]), links (list of ['url', 'label'])
 */
function port_parse_entry(string $text, string $file): array
{
    $split  = port_split($text, $file);
    $errors = $split['errors'];
    $errors = array_merge($errors, port_check_fields(
        $split['fields'], PORT_ENTRY_FIELDS, ['media', 'link'], $file
    ));

    $entry = [
        'title'       => null,
        'body'        => null,
        'body_format' => 'wrap',
        'visible'     => 0,
        'pin'         => 0,
        'created_at'  => null,
        'media'       => [],
        'links'       => [],
    ];

    foreach ($split['fields'] as [$name, $value, $line]) {
        $at = $file . ':' . $line . ': ';

        switch ($name) {
            case 'title':
                $title = trim((string) clean_text($value, false));
                if (u_strlen($title) > MAX_TITLE_CHARS) {
                    $errors[] = $at . 'the title is longer than ' . MAX_TITLE_CHARS . ' characters.';
                }
                $entry['title'] = $title !== '' ? $title : null;
                break;

            case 'created':
                $entry['created_at'] = port_parse_datetime($value);
                if ($entry['created_at'] === null) {
                    $errors[] = $at . '"' . $value . '" is not a date and time like 2026-08-28 07:15.';
                }
                break;

            case 'format':
                $format = strtolower($value);
                if (!in_array($format, ['wrap', 'pre'], true)) {
                    $errors[] = $at . 'Format must be "wrap" or "pre".';
                }
                $entry['body_format'] = $format === 'pre' ? 'pre' : 'wrap';
                break;

            case 'visible':
                $visible = strtolower($value);
                if (!in_array($visible, ['yes', 'no'], true)) {
                    $errors[] = $at . 'Visible must be "yes" or "no".';
                }
                $entry['visible'] = $visible === 'yes' ? 1 : 0;
                break;

            case 'pin':
                $pin = filter_var($value, FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0, 'max_range' => MAX_PIN]]);
                if ($pin === false) {
                    $errors[] = $at . 'Pin must be a whole number from 0 (not pinned) to ' . MAX_PIN . '.';
                }
                $entry['pin'] = $pin === false ? 0 : $pin;
                break;

            case 'media':
                if ($value === '') {
                    $errors[] = $at . 'Media needs a file name from the media directory.';
                } elseif (in_array($value, array_column($entry['media'], 0), true)) {
                    $errors[] = $at . $value . ' is attached twice.';
                } else {
                    $entry['media'][] = [$value, $line];
                }
                break;

            case 'link':
                $parts = preg_split('/\s+/', $value, 2);
                $url   = (string) ($parts[0] ?? '');
                $label = trim((string) clean_text((string) ($parts[1] ?? ''), false));
                $clean = strlen($url) <= MAX_LINK_URL_BYTES ? clean_url($url) : null;

                if ($clean === null) {
                    $errors[] = $at . '"' . $url . '" is not a usable web or gopher address.';
                } elseif (u_strlen($label) > MAX_LINK_LABEL_CHARS) {
                    $errors[] = $at . 'the link text is longer than ' . MAX_LINK_LABEL_CHARS . ' characters.';
                } else {
                    $entry['links'][] = ['url' => $clean, 'label' => $label !== '' ? $label : null];
                }
                break;
        }
    }

    if (!in_array('created', array_column($split['fields'], 0), true)) {
        $errors[] = $file . ': needs a "Created:" line, e.g. "Created: 2026-08-28 07:15".';
    }
    if (count($entry['media']) > MAX_MEDIA_PER_ENTRY) {
        $errors[] = $file . ': has ' . count($entry['media']) . ' Media lines; the limit is '
            . MAX_MEDIA_PER_ENTRY . '.';
    }
    if (count($entry['links']) > MAX_LINKS_PER_ENTRY) {
        $errors[] = $file . ': has ' . count($entry['links']) . ' Link lines; the limit is '
            . MAX_LINKS_PER_ENTRY . '.';
    }

    // The text, tidied exactly as the editor tidies it.
    $body = (string) clean_text((string) $split['body'], true);
    if ($entry['body_format'] === 'wrap') {
        $body = trim($body);
    }
    if (u_strlen($body) > MAX_BODY_CHARS) {
        $errors[] = $file . ': the text is longer than ' . number_format(MAX_BODY_CHARS) . ' characters.';
    }
    $entry['body'] = $body !== '' ? $body : null;

    return ['entry' => $entry, 'errors' => $errors];
}

/**
 * Parse a media .meta file.
 *
 * @return array{meta: ?array{original_name: ?string, uploaded_at: ?string}, errors: list<string>}
 */
function port_parse_meta(string $text, string $file): array
{
    $split  = port_split($text, $file);
    $errors = array_merge($split['errors'], port_check_fields($split['fields'], PORT_META_FIELDS, [], $file));
    $meta   = ['original_name' => null, 'uploaded_at' => null];

    if (trim((string) $split['body']) !== '') {
        $errors[] = $file . ': a .meta file has only "Name: value" lines, with no blank line and text after them.';
    }

    foreach ($split['fields'] as [$name, $value, $line]) {
        if ($name === 'original-name' && $value !== '') {
            $meta['original_name'] = tidy_filename($value);
        } elseif ($name === 'uploaded') {
            $meta['uploaded_at'] = port_parse_datetime($value);
            if ($meta['uploaded_at'] === null) {
                $errors[] = $file . ':' . $line . ': "' . $value . '" is not a date and time like 2026-08-28 07:15.';
            }
        }
    }

    return ['meta' => $errors === [] ? $meta : null, 'errors' => $errors];
}

// --------------------------------------------------------------------------
// Writing
// --------------------------------------------------------------------------

/**
 * One entry as file text.
 *
 * @param array $media position => media row
 * @param array $links position => ['url', 'label']
 */
function port_format_entry(array $entry, array $media, array $links): string
{
    $lines = [];
    if (($entry['title'] ?? '') !== '') {
        $lines[] = 'Title: ' . $entry['title'];
    }
    $lines[] = 'Created: ' . port_format_datetime($entry['created_at']);
    $lines[] = 'Format: ' . $entry['body_format'];
    $lines[] = 'Visible: ' . ((int) $entry['visible'] === 1 ? 'yes' : 'no');
    if ((int) ($entry['pin'] ?? 0) > 0) {
        $lines[] = 'Pin: ' . (int) $entry['pin'];
    }
    foreach ($media as $item) {
        $lines[] = 'Media: ' . $item['filename'];
    }
    foreach ($links as $link) {
        $lines[] = rtrim('Link: ' . $link['url'] . ' ' . ($link['label'] ?? ''));
    }

    $text = implode("\n", $lines) . "\n";
    if (($entry['body'] ?? '') !== '') {
        $text .= "\n" . $entry['body'] . "\n";
    }
    return $text;
}

/** A media row as .meta file text. The comment line is for people; import ignores it. */
function port_format_meta(array $media, array $usedBy): string
{
    $comment = '# ' . $media['mime'] . ', ' . fmt_bytes((int) $media['bytes']);
    if ($usedBy !== []) {
        $comment .= ', attached to entr' . (count($usedBy) === 1 ? 'y ' : 'ies ')
            . implode(', ', array_map(static fn($e) => (string) $e['id'], $usedBy));
    }

    return $comment . "\n"
        . 'Original-Name: ' . $media['original_name'] . "\n"
        . 'Uploaded: ' . port_format_datetime($media['uploaded_at']) . "\n";
}
