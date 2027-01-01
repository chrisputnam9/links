<?php

declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

if (!defined('DS')) {
    define('DS', DIRECTORY_SEPARATOR);
}

define('DIR_ROOT', realpath(__DIR__ . DS . '..'));
define('DIR_INC', DIR_ROOT . DS . 'inc');
define('DIR_COM', DIR_INC . DS . 'com');
define('DIR_LOG', DIR_INC . DS . 'log');
define('DIR_PUB', DIR_ROOT . DS . 'pub');

require_once DIR_INC . DS . 'config-default.php';
require_once DIR_COM . DS . 'functions.php';
require_once DIR_COM . DS . 'class_logger.php';
require_once DIR_COM . DS . 'class_cloudflare.php';
require_once DIR_COM . DS . 'class_link.php';

class FakeStatement
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private FakeDb $db;
    private string $sql;

    public function __construct(FakeDb $db, string $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    /** @param array<int, mixed> $params */
    public function execute(array $params = []): bool
    {
        $this->rows = $this->db->executeQuery($this->sql, $params);
        return true;
    }

    /** @return array<int, mixed> */
    public function fetchAll(int $mode = PDO::FETCH_ASSOC, mixed $arg = null): array
    {
        if ($mode === PDO::FETCH_CLASS && is_string($arg)) {
            $result = [];
            foreach ($this->rows as $row) {
                $obj = new $arg();
                foreach ($row as $k => $v) {
                    if ($k === 'id' || $k === 'url_index') {
                        $prop = new ReflectionProperty($arg, $k);
                        $prop->setValue($obj, $v);
                    } else {
                        $obj->$k = $v;
                    }
                }
                $result[] = $obj;
            }
            return $result;
        }
        return $this->rows;
    }
}

class FakeDb
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];
    private int $nextId = 238327;
    private int $lastId = 0;

    public function prepare(string $sql): FakeStatement
    {
        return new FakeStatement($this, $sql);
    }

    public function lastInsertId(): string
    {
        return (string) $this->lastId;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function executeQuery(string $sql, array $params): array
    {
        $normalized = preg_replace('/\s+/', ' ', trim($sql));
        if (str_starts_with($normalized, 'SELECT * FROM link WHERE slug=?')) {
            $slug = $params[0] ?? '';
            return array_values(array_filter(
                $this->rows,
                static fn(array $r): bool => ($r['slug'] ?? '') === $slug
            ));
        }

        if (str_starts_with($normalized, 'SELECT * FROM link WHERE url_index=?')) {
            $idx = $params[0] ?? '';
            return array_values(array_filter(
                $this->rows,
                static fn(array $r): bool => ($r['url_index'] ?? '') === $idx
            ));
        }

        if (str_starts_with($normalized, 'INSERT INTO link')) {
            $id = $this->nextId++;
            $this->lastId = $id;
            $this->rows[$id] = [
                'id' => $id,
                'url_full' => $params[0] ?? null,
                'url_index' => $params[1] ?? '',
                'slug' => null,
                'description' => $params[2] ?? null,
                'type' => $params[3] ?? 'redirect',
            ];
            return [];
        }

        if (str_starts_with($normalized, 'UPDATE link SET slug=? WHERE id=?')) {
            $slug = $params[0] ?? null;
            $id = (int) ($params[1] ?? 0);
            if (isset($this->rows[$id])) {
                $this->rows[$id]['slug'] = $slug;
            }
            return [];
        }

        throw new RuntimeException('Unexpected SQL in FakeDb: ' . $sql);
    }
}

$passed = 0;
$failed = 0;

function run_test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "PASS: {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL: {$name} -> " . $e->getMessage() . "\n";
    }
}

function assert_same(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        $prefix = $msg !== '' ? "{$msg}: " : '';
        throw new RuntimeException(
            $prefix . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assert_true(bool $cond, string $msg = ''): void
{
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true, got false');
    }
}

function assert_throws(string $class, callable $fn, string $msg = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new RuntimeException("Expected {$class}, got " . get_class($e) . ': ' . $e->getMessage());
    }
    throw new RuntimeException($msg !== '' ? $msg : "Expected {$class} to be thrown");
}

// 1. clean_slug tests
run_test('clean_slug trims slashes, query strings, and fragments', static function (): void {
    assert_same('abc123', Link::clean_slug('/abc123'));
    assert_same('abc123', Link::clean_slug('/abc123/'));
    assert_same('abc123', Link::clean_slug('/abc123?utm_source=test'));
    assert_same('abc123', Link::clean_slug('/abc123#section'));
    assert_same('', Link::clean_slug('/'));
    assert_same('', Link::clean_slug(''));
});

// 2. set_slug tests (PHP 8.4 intdiv + empty base_digits check)
run_test('set_slug encodes base-62 IDs cleanly without float warnings', static function (): void {
    Config::$base_digits = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $link = new Link();
    $prop = new ReflectionProperty(Link::class, 'id');

    $prop->setValue($link, 0);
    $link->set_slug();
    assert_same('0', $link->slug);

    $prop->setValue($link, 62);
    $link->set_slug();
    assert_same('10', $link->slug);

    $prop->setValue($link, 238328);
    $link->set_slug();
    assert_same('1000', $link->slug);

    Config::$base_digits = '';
    assert_throws(RuntimeException::class, static function () use ($link): void {
        $link->set_slug();
    });
});

// 3. get_url_index tests
run_test('get_url_index normalizes and truncates to 255 chars', static function (): void {
    $link = new Link();
    $link->url_full = 'HTTPS://Example.COM/Path?a=1&b=2#frag';
    assert_same('https//examplecom/path?a1&b2frag', $link->get_url_index());

    $empty = new Link();
    assert_throws(Exception::class, static function () use ($empty): void {
        $empty->get_url_index();
    });
});

// 4. is_safe_redirect_url tests (XSS / open redirect / CRLF protection)
run_test('is_safe_redirect_url allows http/https and rejects unsafe schemes and CRLF', static function (): void {
    assert_true(Link::is_safe_redirect_url('https://example.com/path?x=1&y=2'));
    assert_true(Link::is_safe_redirect_url('http://example.org'));

    assert_same(false, Link::is_safe_redirect_url(''));
    assert_same(false, Link::is_safe_redirect_url('javascript:alert(1)'));
    assert_same(false, Link::is_safe_redirect_url('data:text/html,<script>alert(1)</script>'));
    assert_same(false, Link::is_safe_redirect_url('file:///etc/passwd'));
    assert_same(false, Link::is_safe_redirect_url("https://example.com/\r\nSet-Cookie: a=b"));
    assert_same(false, Link::is_safe_redirect_url("https://example.com/\nLocation: https://evil.test"));
    assert_same(false, Link::is_safe_redirect_url('not-a-url'));
});

// 5. resolve_serve_path tests (path traversal, dotfiles, php files, symlinks)
run_test('resolve_serve_path blocks traversal, dotfiles, PHP files, and escaping symlinks', static function (): void {
    $tmp = sys_get_temp_dir() . DS . 'links_test_' . bin2hex(random_bytes(6));
    mkdir($tmp . DS . 'pub' . DS . 'image', 0755, true);
    mkdir($tmp . DS . 'inc', 0755, true);

    file_put_contents($tmp . DS . 'pub' . DS . 'image' . DS . 'hello.txt', 'hello');
    file_put_contents($tmp . DS . 'pub' . DS . 'index.php', '<?php echo 1;');
    file_put_contents($tmp . DS . 'pub' . DS . 'image' . DS . '.gitignore', "*\n");
    file_put_contents($tmp . DS . 'inc' . DS . 'secret.txt', 'secret');
    symlink($tmp . DS . 'inc' . DS . 'secret.txt', $tmp . DS . 'pub' . DS . 'image' . DS . 'escape.txt');

    try {
        $pub = $tmp . DS . 'pub';
        $valid = Link::resolve_serve_path('image/hello.txt', $pub);
        assert_same(realpath($pub . DS . 'image' . DS . 'hello.txt'), $valid);

        assert_same(null, Link::resolve_serve_path('../inc/secret.txt', $pub), 'traversal must be blocked');
        assert_same(null, Link::resolve_serve_path('image/../../inc/secret.txt', $pub), 'nested traversal must be blocked');
        assert_same(null, Link::resolve_serve_path('index.php', $pub), 'php files must be blocked');
        assert_same(null, Link::resolve_serve_path('image/.gitignore', $pub), 'dotfiles must be blocked');
        assert_same(null, Link::resolve_serve_path('image/escape.txt', $pub), 'escaping symlinks must be blocked');
        assert_same(null, Link::resolve_serve_path('image/missing.txt', $pub), 'missing file returns null');
        assert_same(null, Link::resolve_serve_path("image/hello.txt\0.png", $pub), 'null byte must be blocked');
    } finally {
        @unlink($tmp . DS . 'pub' . DS . 'image' . DS . 'escape.txt');
        @unlink($tmp . DS . 'pub' . DS . 'image' . DS . '.gitignore');
        @unlink($tmp . DS . 'pub' . DS . 'image' . DS . 'hello.txt');
        @unlink($tmp . DS . 'pub' . DS . 'index.php');
        @unlink($tmp . DS . 'inc' . DS . 'secret.txt');
        @rmdir($tmp . DS . 'pub' . DS . 'image');
        @rmdir($tmp . DS . 'pub');
        @rmdir($tmp . DS . 'inc');
        @rmdir($tmp);
    }
});

// 6. is_acceptable_mime tests
run_test('is_acceptable_mime allows configured MIME patterns and rejects others', static function (): void {
    assert_true(Link::is_acceptable_mime('image/png'));
    assert_true(Link::is_acceptable_mime('text/plain'));
    assert_true(Link::is_acceptable_mime('application/pdf'));
    assert_same(false, Link::is_acceptable_mime('application/x-httpd-php'));
    assert_same(false, Link::is_acceptable_mime('application/octet-stream'));
    assert_same(false, Link::is_acceptable_mime(''));
});

// 7. Link::shorten() end-to-end with FakeDb (redirects, dedupe, text snippets, empty Config::$url)
run_test('Link::shorten creates, deduplicates, supports text snippets, and avoids dynamic property warnings', static function (): void {
    $db = new FakeDb();
    _db($db);

    Config::$base_digits = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    Config::$url = 'https://short.example';
    Config::$cloudflare_api_email = '';
    Config::$cloudflare_api_key = '';
    Config::$cloudflare_api_zone = '';
    Config::$logging = 0;

    $link = new Link();
    $link->url_full = 'https://example.com/article';
    $link->description = 'Example article';
    $saved = $link->shorten();
    $saved->short_url = Config::$url . '/' . $saved->slug;

    assert_true(!empty($saved->slug), 'slug generated');
    assert_same('https://short.example/' . $saved->slug, $saved->short_url);

    // Duplicate URL returns same slug
    $dup = new Link();
    $dup->url_full = 'https://example.com/article';
    $saved_dup = $dup->shorten();
    assert_same($saved->slug, $saved_dup->slug, 'duplicate URL returns existing slug');

    // Already-shortened URL is not re-shortened
    $already = new Link();
    $already->url_full = 'https://short.example/' . $saved->slug;
    $existing = $already->shorten();
    assert_same($saved->slug, $existing->slug, 'already shortened URL returns existing row');

    // Empty Config::$url does not falsely match stripos($url, '') === 0
    Config::$url = '';
    $link2 = new Link();
    $link2->url_full = 'https://example.org/other';
    $saved2 = $link2->shorten();
    assert_true($saved2->slug !== $saved->slug, 'new URL gets distinct slug when Config::$url is empty');

    // Raw text snippet (Issue #1 - Start simple: Raw Text)
    $snippet = new Link();
    $snippet->type = 'text';
    $snippet->url_full = "Hello world\nLine 2";
    $snippet->description = 'Sample note';
    $saved_text = $snippet->shorten();
    assert_same('text', $saved_text->type);
    assert_same("Hello world\nLine 2", $saved_text->url_full);
    assert_true(!empty($saved_text->slug));

    // Invalid redirect URL is rejected
    $bad = new Link();
    $bad->type = 'redirect';
    $bad->url_full = 'javascript:alert(1)';
    assert_throws(InvalidArgumentException::class, static function () use ($bad): void {
        $bad->shorten();
    });

    // Invalid type is rejected
    $bad_type = new Link();
    $bad_type->type = 'eval';
    $bad_type->url_full = 'https://example.com';
    assert_throws(InvalidArgumentException::class, static function () use ($bad_type): void {
        $bad_type->shorten();
    });

    _db(null, true);
});

// 8. 404.php XSS escaping and malformed attribute fix
run_test('404.php escapes XSS payloads in REQUEST_URI and has valid favicon markup', static function (): void {
    $_SERVER['REQUEST_SCHEME'] = 'https';
    $_SERVER['HTTP_HOST'] = 'example.com';
    $_SERVER['REQUEST_URI'] = "/'><script>alert(1)</script>";

    ob_start();
    include DIR_INC . DS . '404.php';
    $html = ob_get_clean();

    assert_true(is_string($html));
    assert_same(false, strpos($html, '<script>alert(1)</script>'), 'raw script tag must not appear');
    assert_true(strpos($html, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false, 'escaped payload expected');
    assert_true(strpos($html, 'href="/favicon/favicon-16x16.png"') !== false, 'favicon href fixed');
});

// 9. config-sample.php parses cleanly without fatal E_NONE error
run_test('config-sample.php loads cleanly under PHP 8.4 and uses example.com placeholder', static function (): void {
    $sample = file_get_contents(DIR_INC . DS . 'config-sample.php');
    assert_true(is_string($sample));
    assert_same(false, strpos($sample, 'E_NONE'), 'E_NONE must not be present');
    assert_true(strpos($sample, 'https://example.com') !== false, 'placeholder URL expected in sample config');

    require_once DIR_INC . DS . 'config-sample.php';
});

// 10. _stamp() works without warnings
run_test('_stamp returns formatted timestamp without type warnings', static function (): void {
    $stamp = _stamp();
    assert_true(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \d+$/', $stamp) === 1);
});

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
