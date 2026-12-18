<?php
declare(strict_types=1);

/**
 * The gopher guest book: checking, filtering, storing and rendering entries.
 * Used by guestbook-cgi.php (run by the gopher server for each request) and
 * by signatures.php (the admin page).
 *
 * A visitor signs with a gopher search request. The search text is either
 *   a message                     signed as "Anonymous"
 *   name|message                  the text before the first | is the name
 * It is refused unless it is valid text, under GUESTBOOK_MAX_CHARS
 * characters, and free of web or gopher addresses. Swear words are masked
 * when shown ("f***"); the stored text is kept as written, so improving the
 * word list also cleans up entries already in the book.
 *
 * Entries live in their own SQLite database (GUESTBOOK_DB), because the
 * gopher server's user must be able to write to it and should not be able
 * to write to the blog's own database.
 */

require_once __DIR__ . '/gopher.php';

/** The guest book's database is missing or cannot be used. The message is fit to show. */
final class GuestbookUnavailable extends RuntimeException
{
}

// --------------------------------------------------------------------------
// Storage
// --------------------------------------------------------------------------

/**
 * Open the guest book database, creating it if needed.
 *
 * The web server and the gopher server share it through a group (see
 * README.md). The file is created group-writable, and SQLite gives its
 * journal files the same permissions as the database, so either user can
 * write after the other.
 */
function guestbook_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!is_dir(GUESTBOOK_DIR)) {
        throw new GuestbookUnavailable('The guest book has not been set up on this server yet.');
    }

    if (!file_exists(GUESTBOOK_DB)) {
        $old = umask(0007);
        try {
            $created = @touch(GUESTBOOK_DB);
        } finally {
            umask($old);
        }
        if (!$created) {
            throw new GuestbookUnavailable('The guest book cannot be created: '
                . GUESTBOOK_DIR . ' is not writable.');
        }
    }

    $db = new PDO('sqlite:' . GUESTBOOK_DB, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec(
        'CREATE TABLE IF NOT EXISTS guestbook (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT,
            message    TEXT    NOT NULL,
            created_at TEXT    NOT NULL,
            sender     TEXT    NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_guestbook_created ON guestbook (created_at);
        CREATE INDEX IF NOT EXISTS idx_guestbook_sender  ON guestbook (sender, created_at);
        CREATE TABLE IF NOT EXISTS guestbook_events AS SELECT sender, created_at FROM guestbook;
        CREATE INDEX IF NOT EXISTS idx_guestbook_events_created ON guestbook_events (created_at);
        CREATE INDEX IF NOT EXISTS idx_guestbook_events_sender ON guestbook_events (sender, created_at);
        CREATE TABLE IF NOT EXISTS guestbook_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);'
    );

    if (!$db->query("SELECT 1 FROM guestbook_meta WHERE key = 'keyed_senders'")->fetchColumn()) {
        $key = guestbook_sender_key();
        $db->exec('PRAGMA secure_delete = ON');
        $db->exec('BEGIN IMMEDIATE');
        try {
            if (!$db->query("SELECT 1 FROM guestbook_meta WHERE key = 'keyed_senders'")->fetchColumn()) {
                $senders = $db->query('SELECT sender FROM guestbook UNION SELECT sender FROM guestbook_events')->fetchAll(PDO::FETCH_COLUMN);
                $db->exec('CREATE TEMP TABLE sender_migration (old TEXT PRIMARY KEY, tag TEXT NOT NULL)');
                $insert = $db->prepare('INSERT INTO sender_migration (old, tag) VALUES (?, ?)');
                foreach ($senders as $sender) {
                    $insert->execute([$sender, substr(hash_hmac('sha256', $sender, $key), 0, 16)]);
                }
                $db->exec('UPDATE guestbook SET sender = (SELECT tag FROM sender_migration WHERE old = guestbook.sender)');
                $db->exec('UPDATE guestbook_events SET sender = (SELECT tag FROM sender_migration WHERE old = guestbook_events.sender)');
                $db->exec('DROP TABLE sender_migration');
                $db->exec("INSERT INTO guestbook_meta (key, value) VALUES ('keyed_senders', '1')");
            }
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    $pdo = $db;
    return $pdo;
}

function guestbook_sender_key(): string
{
    $key = @file_get_contents(GUESTBOOK_KEY_FILE);
    if ($key === false || strlen($key) < 32) {
        throw new GuestbookUnavailable('The guest book sender key is missing or unreadable.');
    }
    return $key;
}

/**
 * A short, stable tag for the visitor's address, used for rate limits and
 * for "delete everything from this sender". The address itself is not kept.
 */
function guestbook_sender_tag(string $address): string
{
    $legacy = substr(hash('sha256', 'guestbook-sender:' . $address), 0, 16);
    return substr(hash_hmac('sha256', $legacy, guestbook_sender_key()), 0, 16);
}

/** @return list<array{id: int|string, name: ?string, message: string, created_at: string, sender: string}> */
function guestbook_recent(int $limit = GUESTBOOK_SHOW): array
{
    $stmt = guestbook_db()->prepare('SELECT * FROM guestbook ORDER BY created_at DESC, id DESC LIMIT ?');
    $stmt->execute([$limit]);
    return $stmt->fetchAll();
}

/** Counts for sender-wide moderation, including entries outside the shown window. */
function guestbook_sender_counts(): array
{
    return guestbook_db()->query('SELECT sender, COUNT(*) FROM guestbook GROUP BY sender')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * Store an entry that guestbook_check() accepted, unless a limit stops it.
 * Returns null when stored, or a message saying why not.
 */
function guestbook_add(?string $name, string $message, string $address): ?string
{
    $pdo    = guestbook_db();
    $sender = guestbook_sender_tag($address);
    $now    = time();

    // IMMEDIATE takes the write lock now, so two requests at once cannot
    // both pass the limits and then both insert.
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $count = static function (string $sql, array $args) use ($pdo): int {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            return (int) $stmt->fetchColumn();
        };
        $since = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', $now - $seconds);
        $pdo->prepare('DELETE FROM guestbook_events WHERE created_at <= ?')
            ->execute([$since(max(86400, GUESTBOOK_MIN_GAP_SECONDS))]);

        $refusal = null;
        if ($count('SELECT COUNT(*) FROM guestbook_events WHERE sender = ? AND created_at > ?',
                [$sender, $since(GUESTBOOK_MIN_GAP_SECONDS)]) > 0) {
            $refusal = 'You signed the guest book a moment ago. Please wait a minute before signing again.';
        } elseif ($count('SELECT COUNT(*) FROM guestbook_events WHERE sender = ? AND created_at > ?',
                [$sender, $since(86400)]) >= GUESTBOOK_MAX_PER_ADDRESS) {
            $refusal = 'You have signed the guest book plenty today. Thank you! Come back tomorrow.';
        } elseif ($count('SELECT COUNT(*) FROM guestbook_events WHERE created_at > ?',
                [$since(86400)]) >= GUESTBOOK_MAX_PER_DAY) {
            $refusal = 'The guest book is full for today. Please try again tomorrow.';
        } elseif ($count('SELECT COUNT(*) FROM (SELECT message FROM guestbook ORDER BY id DESC LIMIT ?)
                          WHERE lower(message) = lower(?)', [GUESTBOOK_SHOW, $message]) > 0) {
            $refusal = 'That message is already in the guest book.';
        }

        if ($refusal === null) {
            $pdo->prepare('INSERT INTO guestbook (name, message, created_at, sender) VALUES (?, ?, ?, ?)')
                ->execute([$name, $message, gmdate('Y-m-d H:i:s', $now), $sender]);
            $pdo->prepare('INSERT INTO guestbook_events (sender, created_at) VALUES (?, ?)')
                ->execute([$sender, gmdate('Y-m-d H:i:s', $now)]);
        }
        $pdo->exec('COMMIT');
        return $refusal;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function guestbook_delete(int $id): void
{
    guestbook_db()->prepare('DELETE FROM guestbook WHERE id = ?')->execute([$id]);
}

/** Delete every entry from one sender. Returns how many went. */
function guestbook_delete_sender(string $sender): int
{
    $stmt = guestbook_db()->prepare('DELETE FROM guestbook WHERE sender = ?');
    $stmt->execute([$sender]);
    return $stmt->rowCount();
}

// --------------------------------------------------------------------------
// Checking a request
// --------------------------------------------------------------------------

/**
 * Check a search request as a guest book entry.
 *
 * @return array{name: ?string, message: string}|string  the entry, or why it was refused
 */
function guestbook_check(string $request): array|string
{
    if (preg_match('//u', $request) !== 1) {
        return 'That entry has characters the guest book cannot read. Please use plain text.';
    }

    // Control characters, and the invisible ones that reorder text on screen.
    if (preg_match('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $request)) {
        return 'That entry has characters the guest book cannot show. Please use plain text.';
    }

    $length = u_strlen($request);
    if ($length > GUESTBOOK_MAX_CHARS) {
        return 'Entries are limited to ' . GUESTBOOK_MAX_CHARS . ' characters, and that one has '
            . $length . '. Please shorten it.';
    }

    $request = trim($request);

    if (guestbook_has_address($request)) {
        return 'Web and gopher addresses are not allowed in the guest book.';
    }

    $name = null;
    $message = $request;
    $bar = strpos($request, '|');
    if ($bar !== false) {
        $name    = trim(substr($request, 0, $bar));
        $message = trim(substr($request, $bar + 1));
        if ($name === '') {
            $name = null;
        } elseif (u_strlen($name) > GUESTBOOK_MAX_NAME_CHARS) {
            return 'Names are limited to ' . GUESTBOOK_MAX_NAME_CHARS . ' characters.';
        }
    }

    if (preg_match('/\A[\s\p{Z}]*\z/u', $message) === 1) {
        return 'Write a message after the |, like this:  name|Hello from the burrow!';
    }

    return ['name' => $name, 'message' => preg_replace('/\s+/u', ' ', $message) ?? $message];
}

/** Does the text contain anything that looks like a web, gopher or mail address? */
function guestbook_has_address(string $text): bool
{
    $patterns = [
        '~[a-z][a-z0-9+.-]*://~i',                         // http://, gopher://, ...
        '~\b(?:https?|gophers?|ftp|mailto|url|www)\s*:~i', // URL:..., mailto:..., http: without //
        '~\bwww\d*\.~i',                                   // www.example
        '~[a-z0-9.!#$%&\'*+/=?^_`{|}\~-]+@[a-z0-9-]+~i', // mailboxes, including name@host
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $text)) {
            return true;
        }
    }
    if (preg_match_all('~(?<![\p{L}\p{N}-])[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.(?:xn--[a-z0-9-]+|\p{L}{2,})(?![\p{L}\p{N}-])~iu', $text, $domains)) {
        foreach ($domains[0] as $domain) {
            if (!in_array(strtolower($domain), ['e.g', 'i.e'], true)) {
                return true;
            }
        }
    }
    return false;
}

// --------------------------------------------------------------------------
// Swear filter
// --------------------------------------------------------------------------

/**
 * Words masked when an entry is shown. Matching ignores case, repeated
 * letters ("fuuuck"), look-alike characters ("sh1t", "@ss", "$hit") and
 * a * standing in for a letter ("f*ck"). Each entry is
 *   word     the whole word only: "ass" masks "ass" but not "assess"
 *   word*    the word and anything after it: "shit*" masks "shitty"
 *   *word*   the word anywhere inside another: "*fuck*" masks "motherfucker"
 * Add to this list as needed.
 */
const GUESTBOOK_BLOCKED_WORDS = [
    '*fuck*', 'shit*', 'bullshit*', 'cunt*', 'bitch*', 'bastard*', 'asshole*', 'arsehole*',
    'ass', 'asses', 'arse', 'dick', 'dicks', 'dickhead*', 'cock', 'cocks', 'cocksucker*',
    'piss', 'pissed', 'pissing', 'prick', 'pricks', 'pussy', 'pussies', 'twat*', 'wank*',
    'bollocks', 'slut*', 'whore*', 'jizz*', 'dildo*', 'douche*',
    'fag', 'fags', 'faggot*', 'nigger*', 'nigga*', 'retard', 'retards', 'retarded',
    'spic', 'spics', 'chink', 'chinks', 'kike', 'kikes', 'tranny', 'trannies',
];

/** Characters that stand in for a letter. */
const GUESTBOOK_LOOKALIKES = [
    'a' => 'a@4', 'e' => 'e3', 'i' => 'i1!', 'o' => 'o0', 's' => 's5$', 't' => 't7', 'g' => 'g9', 'b' => 'b8',
];

/**
 * Find a blocked spelling with at most one state per letter of the rule.
 * Stars can match adjacent letters without exploring exponentially many
 * allocations. Exclamation marks can be either i substitutes or boundaries.
 *
 * @return list<array{int, int}> Byte offsets of words to mask.
 */
function guestbook_word_matches(string $word, string $rule): array
{
    $anyPrefix = str_starts_with($rule, '*');
    $anySuffix = str_ends_with($rule, '*');
    $letters = str_split(trim($rule, '*'));
    $states = [];
    $length = strlen($word);
    $boundaries = [];
    $boundary = 0;
    for ($pos = 0; $pos < $length; $pos++) {
        $boundaries[$pos] = $boundary;
        if ($word[$pos] === '!') {
            $boundary = $pos + 1;
        }
    }
    $matches = [];
    for ($pos = 0; $pos < $length; $pos++) {
        $next = [];
        foreach ($letters as $i => $letter) {
            $letterMatches = str_contains(GUESTBOOK_LOOKALIKES[$letter] ?? $letter, $word[$pos])
                || ($i > 0 && $word[$pos] === '*');
            if (!$letterMatches) {
                continue;
            }
            $start = $states[$i] ?? null; // Repeated letter.
            if ($i > 0 && isset($states[$i - 1])) {
                $start = min($start ?? $pos, $states[$i - 1]);
            } elseif ($i === 0 && ($anyPrefix || $pos === 0 || $word[$pos - 1] === '!')) {
                $start = min($start ?? $pos, $pos);
            }
            if ($start !== null) {
                $next[$i] = $start;
            }
        }
        $states = $next;
        $start = $states[count($letters) - 1] ?? null;
        if ($start === null || (!$anySuffix && $pos + 1 < $length && $word[$pos + 1] !== '!')) {
            continue;
        }
        if ($anyPrefix) {
            $start = $boundaries[$start];
        }
        $end = $anySuffix ? strpos($word, '!', $pos + 1) : $pos + 1;
        $end = $end === false ? $length : $end;
        $matches[] = [$start, $end];
        $pos = $end - 1;
        $states = [];
    }
    return $matches;
}

function guestbook_filter_word(string $word): string
{
    // Rules use ASCII look-alikes; lowercasing ASCII also preserves byte offsets.
    $lower = strtolower($word);
    $matches = [];
    foreach (GUESTBOOK_BLOCKED_WORDS as $rule) {
        foreach (guestbook_word_matches($lower, $rule) as [$start, $end]) {
            $blocked = substr($lower, $start, $end - $start);
            if (ctype_digit($blocked) || in_array($blocked, ['assess', 'assessment', 'shiitake'], true)) {
                continue;
            }
            $matches[] = [$start, $end];
        }
    }
    sort($matches);
    $merged = [];
    foreach ($matches as [$start, $end]) {
        $last = count($merged) - 1;
        if ($last >= 0 && $start < $merged[$last][1]) {
            $merged[$last][1] = max($merged[$last][1], $end);
        } else {
            $merged[] = [$start, $end];
        }
    }
    $result = '';
    $offset = 0;
    foreach ($merged as [$start, $end]) {
        $blocked = substr($word, $start, $end - $start);
        $result .= substr($word, $offset, $start - $offset)
            . u_substr($blocked, 0, 1) . str_repeat('*', max(1, u_strlen($blocked) - 1));
        $offset = $end;
    }
    return $result . substr($word, $offset);
}

/** Mask blocked words: the first letter stays, the rest become *. */
function guestbook_filter(string $text): string
{
    // A "word" here may contain look-alikes and stars, and ! between letters.
    $filtered = preg_replace_callback(
        '/[\p{L}\p{N}@$*]+(?:!+[\p{L}\p{N}@$*]+)*/u',
        static fn(array $m): string => guestbook_filter_word($m[0]),
        $text
    );
    if ($filtered === null) {
        throw new RuntimeException('Guest book filtering failed: ' . preg_last_error_msg());
    }
    return $filtered;
}

// --------------------------------------------------------------------------
// Gopher output
// --------------------------------------------------------------------------

function guestbook_selector(): string
{
    return gopher_selector('cgi-bin/guestbook');
}

/** The PHP binary for the gopher server to run the script with, or null if none is found. */
function guestbook_php_binary(): ?string
{
    $candidates = GUESTBOOK_PHP_BINARY !== '' ? [GUESTBOOK_PHP_BINARY] : ['/usr/local/bin/php', '/usr/bin/php'];
    foreach ($candidates as $path) {
        if (is_file($path) && is_executable($path)) {
            return $path;
        }
    }
    return null;
}

/** The script publish puts at cgi-bin/guestbook in the gopher tree. */
function guestbook_cgi_stub(string $php): string
{
    return '#!' . $php . "\n"
        . "<?php\n"
        . "// Written by the blog's publish button. The gopher server runs this for\n"
        . "// every guest book request; the work is done in guestbook-cgi.php.\n"
        . 'require ' . var_export(APP_ROOT . '/guestbook-cgi.php', true) . ";\n";
}

/** Word-wrap to a width in characters, breaking words longer than the width. */
function guestbook_wrap(string $text, int $width): array
{
    $lines = [];
    $line  = '';
    foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
        while (u_strlen($word) > $width) {
            if ($line !== '') {
                $lines[] = $line;
                $line = '';
            }
            $lines[] = u_substr($word, 0, $width);
            $word    = u_substr($word, $width);
        }
        if ($word === '') {
            continue;
        }
        if ($line === '') {
            $line = $word;
        } elseif (u_strlen($line) + 1 + u_strlen($word) <= $width) {
            $line .= ' ' . $word;
        } else {
            $lines[] = $line;
            $line = $word;
        }
    }
    if ($line !== '') {
        $lines[] = $line;
    }
    return $lines;
}

/** The guest book as a gopher menu, with an optional notice above the entries. */
function guestbook_menu(array $entries, string $notice = ''): string
{
    $title = 'Guest book';
    $menu  = gopher_info(GOPHER_TITLE . ': ' . $title)
        . gopher_info(str_repeat('=', min(u_strlen(GOPHER_TITLE . ': ' . $title), GOPHER_DISPLAY_WIDTH)))
        . gopher_info()
        . gopher_line('7', 'Sign the guest book', guestbook_selector())
        . gopher_info('  Type a message, or name|message. Up to ' . GUESTBOOK_MAX_CHARS . ' characters,')
        . gopher_info('  and no web or gopher addresses, please.')
        . gopher_line('1', 'Back to the blog', gopher_page_selector(1))
        . gopher_info();

    if ($notice !== '') {
        foreach (guestbook_wrap($notice, GOPHER_DISPLAY_WIDTH - 4) as $line) {
            $menu .= gopher_info('>> ' . $line);
        }
        $menu .= gopher_info();
    }

    if ($entries === []) {
        $menu .= gopher_info('No one has signed yet. Be the first!');
    }

    foreach ($entries as $entry) {
        $name = $entry['name'] !== null && $entry['name'] !== '' ? guestbook_filter($entry['name']) : 'Anonymous';
        $menu .= gopher_info(fmt_datetime($entry['created_at'], GOPHER_DATE_FORMAT) . '  ' . $name);
        foreach (guestbook_wrap(guestbook_filter($entry['message']), GOPHER_DISPLAY_WIDTH - 2) as $line) {
            $menu .= gopher_info('  ' . $line);
        }
        $menu .= gopher_info();
    }

    return $menu . ".\r\n";
}

/**
 * Answer one gopher request: sign the book if there is search text, then
 * show the most recent entries.
 */
function guestbook_respond(string $request, string $address): string
{
    $notice = '';

    try {
        if ($request !== '') {
            $checked = guestbook_check($request);
            if (is_string($checked)) {
                $notice = 'Not added: ' . $checked;
            } else {
                $refusal = guestbook_add($checked['name'], $checked['message'], $address);
                $notice  = $refusal !== null
                    ? 'Not added: ' . $refusal
                    : 'Thank you for signing' . ($checked['name'] !== null
                        ? ', ' . guestbook_filter($checked['name']) : '') . '!';
            }
        }
        return guestbook_menu(guestbook_recent(), $notice);
    } catch (GuestbookUnavailable $e) {
        return guestbook_menu([], $e->getMessage());
    }
}
