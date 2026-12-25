<?php
declare(strict_types=1);

/**
 * Shared by the site tests: what the test entries contain, and small HTTP
 * and gopher clients. The tests run in this order, on one fresh blog:
 *
 *   content.php     adds entries through the app's own functions
 *   web.php         signs in, edits entries in the admin pages, publishes
 *   gopher.php      reads the published site from the gopher server
 *   guestbook.php   signs and reads the guest book over gopher
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

ini_set('display_errors', 'stderr');
error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if ((error_reporting() & $level) === 0) {
        return false;    // silenced with @
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

const SAMPLES = __DIR__ . '/..';

const MEDIA_TITLE  = 'Pictures and sound';
const MEDIA_BODY   = "The highway runs straight across the valley floor.\n\nA second paragraph, with an accent: café.";
const HTTPS_URL    = 'https://example.org/tide-tables?month=8';
const HTTPS_LABEL  = 'Tide tables';
const GOPHER_URL   = 'gopher://gopher.example.org/1/friends/blog';
const GOPHER_LABEL = 'A friend\'s gopher hole';
const PRE_TITLE    = 'Preformatted';
const PRE_BODY     = "  /\\_/\\\n ( o.o )   keeps   its   spaces\n  > ^ <";
const DRAFT_TITLE  = 'Unfinished draft';
const DRAFT_BODY   = 'Nobody should read this yet.';

const WEB_TITLE    = 'Written in the browser';
const WEB_OLD_BODY = 'The first version of this text.';
const WEB_BODY     = 'The corrected version of this text.';
const GONE_TITLE   = 'Soon to be deleted';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function same(mixed $expected, mixed $actual, string $message): void
{
    check($expected === $actual, $message . "\n  expected: " . json_encode($expected, JSON_INVALID_UTF8_SUBSTITUTE)
        . "\n  actual:   " . json_encode($actual, JSON_INVALID_UTF8_SUBSTITUTE));
}

function passed(string $what): void
{
    echo "ok  $what\n";
}

function setting(string $name, string $default = ''): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $default;
    }
    check($value !== '', "Set $name.");
    return $value;
}

// --------------------------------------------------------------------------
// HTTP
// --------------------------------------------------------------------------

/** A browser, as far as the admin pages can tell: keeps cookies, follows no redirect by itself. */
final class Browser
{
    private CurlHandle $curl;
    private string $base;

    public int $status = 0;
    public string $body = '';
    public string $location = '';
    /** @var array<string, string> */
    public array $headers = [];

    public function __construct()
    {
        $this->base = rtrim(setting('BLOG_URL', 'http://127.0.0.1:8080'), '/') . '/';
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE     => '',    // keep cookies in memory
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_PROXY          => '',
        ]);
    }

    /** @param array<string, mixed>|null $post null for GET */
    private function send(string $path, ?array $post, bool $multipart = false): void
    {
        $this->headers = [];
        $options = [
            CURLOPT_URL            => $this->base . $path,
            CURLOPT_HEADERFUNCTION => function ($curl, string $line): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $this->headers[strtolower($name)] = trim($value);
                }
                return strlen($line);
            },
        ];
        if ($post === null) {
            $options[CURLOPT_HTTPGET] = true;
        } else {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $multipart ? $post : http_build_query($post);
        }
        curl_setopt_array($this->curl, $options);

        $body = curl_exec($this->curl);
        check($body !== false, "Request for $path failed: " . curl_error($this->curl));
        $this->body     = (string) $body;
        $this->status   = (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        $this->location = $this->headers['location'] ?? '';
        check($this->status !== 500, "$path answered 500: " . $this->body);
    }

    public function get(string $path): string
    {
        $this->send($path, null);
        return $this->body;
    }

    /** Load a page, then post to it with the CSRF token from its form. */
    public function submit(string $path, array $fields, bool $multipart = false): void
    {
        $page = $this->get($path);
        same(200, $this->status, "$path should show its form.");
        check(preg_match('/name="csrf" value="([0-9a-f]+)"/', $page, $m) === 1, "$path has no form token.");
        $this->send($path, ['csrf' => $m[1]] + $fields, $multipart);
    }

    /** Post as a forged form would, without a token. */
    public function forge(string $path, array $fields): void
    {
        $this->send($path, $fields);
    }

    /** Follow the redirect that a successful form ends with. */
    public function follow(): string
    {
        same(302, $this->status, 'The form should end in a redirect. It showed: ' . strip_tags($this->body));
        return $this->get($this->location);
    }

    public function login(): void
    {
        $this->submit('login.php', [
            'username' => setting('BLOG_USER'),
            'password' => setting('BLOG_PASSWORD'),
        ]);
        same('index.php', $this->location, 'Signing in should lead to the entry list.');
        $this->follow();
        same(200, $this->status, 'The entry list should open after signing in.');
    }
}

// --------------------------------------------------------------------------
// Gopher
// --------------------------------------------------------------------------

/**
 * Send one request and return everything the server answers.
 *
 * @param string|null $search text for a type 7 item
 * @param string $from local address to connect from; anything in 127.0.0.0/8
 *                     works, and the guest book sees each as another visitor
 */
function gopher(string $selector, ?string $search = null, string $from = '127.0.0.1'): string
{
    // The server may have been started a moment ago.
    for ($try = 1; ; $try++) {
        $socket = @stream_socket_client(
            'tcp://127.0.0.1:70', $errno, $error, 10, STREAM_CLIENT_CONNECT,
            stream_context_create(['socket' => ['bindto' => $from . ':0']])
        );
        if ($socket !== false || $try === 20) {
            break;
        }
        usleep(250000);
    }
    check($socket !== false, "Cannot connect to the gopher server: $error");
    stream_set_timeout($socket, 30);
    fwrite($socket, $selector . ($search === null ? '' : "\t" . $search) . "\r\n");
    $answer = stream_get_contents($socket);
    check(!stream_get_meta_data($socket)['timed_out'], "No complete answer for '$selector'.");
    fclose($socket);
    return (string) $answer;
}

/**
 * Split a menu into its items, checking every line on the way.
 *
 * @return list<array{type: string, text: string, selector: string, host: string, port: string}>
 */
function gopher_menu(string $answer): array
{
    check(str_ends_with($answer, "\r\n.\r\n"), "The menu does not end with a period:\n$answer");
    $items = [];
    foreach (explode("\r\n", substr($answer, 0, -5)) as $line) {
        $fields = explode("\t", $line);
        check(count($fields) === 4 && $fields[0] !== '', 'Not a menu line: ' . json_encode($line));
        check($fields[0][0] !== '3', "The server answered with an error: $line");
        $items[] = [
            'type' => $fields[0][0], 'text' => trim(substr($fields[0], 1)),
            'selector' => $fields[1], 'host' => $fields[2], 'port' => $fields[3],
        ];
    }
    return $items;
}

/** The one item with this text. */
function gopher_item(array $menu, string $text): array
{
    $found = array_values(array_filter($menu, static fn(array $item): bool => $item['text'] === $text));
    same(1, count($found), "Menu items called '$text'.");
    return $found[0];
}

/** All the text of a menu, one item per line. */
function gopher_text(array $menu): string
{
    return implode("\n", array_column($menu, 'text'));
}
