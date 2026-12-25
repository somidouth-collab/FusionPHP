<?php

declare(strict_types=1);
ob_start();

$passed = 0;
$failed = 0;

function htest(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  PASS  {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL  {$name} -> {$e->getMessage()}\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($msg !== '' ? "{$msg}: " : '')
            . 'expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true)
        );
    }
}

function assertTrue(bool $cond, string $msg = 'expected true'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function assertThrows(string $class, callable $fn, string $msg = ''): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new RuntimeException("Expected {$class}, got " . get_class($e) . ": {$e->getMessage()}");
    }
    throw new RuntimeException($msg !== '' ? $msg : "Expected {$class} to be thrown");
}

function resetSingleton(string $class, string $prop = 'instance'): void
{
    (new ReflectionProperty($class, $prop))->setValue(null, null);
}

$tmpBase = sys_get_temp_dir() . '/fusion_harsh_' . bin2hex(random_bytes(4));
mkdir($tmpBase . '/storage/cache/templates', 0775, true);
mkdir($tmpBase . '/storage/logs', 0775, true);
mkdir($tmpBase . '/app/layouts', 0775, true);
mkdir($tmpBase . '/app/components', 0775, true);
mkdir($tmpBase . '/migrations', 0775, true);

define('BASE_PATH', $tmpBase);

$GLOBALS['__TEST_CONFIG'] = [
    'app.mode' => 'both',
    'app.base_path' => '',
    'app.debug' => false,
    'app.url' => 'http://localhost',
    'api.prefix' => '/api',
    'database.driver' => 'sqlite',
    'database.path' => $tmpBase . '/storage/harsh.sqlite',
    'session.name' => 'fusion_harsh',
    'session.lifetime' => 0,
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['__TEST_CONFIG'][$key] ?? $default;
}

$coreDir = dirname(__DIR__) . '/fusionphp/core';
foreach ([
    'PhpCache.php', 'Environment.php', 'Autoloader.php', 'HttpException.php',
    'ResponseComplete.php', 'Request.php', 'Session.php', 'Flash.php',
    'Csrf.php', 'Auth.php', 'Debugger.php', 'ErrorHandler.php',
    'Database.php', 'Model.php', 'Migrations.php', 'View.php',
    'Template.php', 'Controller.php', 'Middleware.php', 'Router.php',
] as $file) {
    require_once $coreDir . '/' . $file;
}

use Fusion\Core\Auth;
use Fusion\Core\Controller;
use Fusion\Core\Csrf;
use Fusion\Core\Database;
use Fusion\Core\Debugger;
use Fusion\Core\HttpException;
use Fusion\Core\Migrations;
use Fusion\Core\Model;
use Fusion\Core\Request;
use Fusion\Core\Session;
use Fusion\Core\Template;

register_shutdown_function(function () use ($tmpBase): void {
    if (!is_dir($tmpBase)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpBase, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($tmpBase);
});

Session::start();

echo "\n=== FusionPHP Harsh Stress & Edge-Case Suite ===\n\n";

// ── 1. Template XSS & Parser Torture ─────────────────────────
echo "[Template Security]\n";
foreach ([
    'protocol-relative url' => ['//evil.com/steal', 'href="#"'],
    'backslash url' => ['\\evil.com', 'href="#"'],
    'uppercase JS url' => ['JaVaScRiPt:alert(1)', 'href="#"'],
    'control char in url' => ["java\tscript:alert(1)", 'href="#"'],
    'data uri blocked' => ['data:text/html,<script>alert(1)</script>', 'href="#"'],
    'vbscript blocked' => ['vbscript:msgbox(1)', 'href="#"'],
    'safe https allowed' => ['https://example.com/a?b=1', 'href="https://example.com/a?b=1"'],
    'safe relative allowed' => ['/users/42', 'href="/users/42"'],
] as $label => [$url, $expected]) {
    htest("url sanitizer: {$label}", function () use ($tmpBase, $label, $url, $expected): void {
        $f = $tmpBase . '/url_' . md5($label) . '.fpf';
        file_put_contents($f, '<a href="{{ url target }}">x</a>');
        $out = Template::render($f, ['target' => $url]);
        assertTrue(str_contains($out, $expected), "Expected '{$expected}' in '{$out}'");
    });
}

htest('rejects disallowed tag <svg>', function () use ($tmpBase): void {
    $f = $tmpBase . '/svg.fpf';
    file_put_contents($f, '<svg onload="alert(1)"></svg>');
    assertThrows(RuntimeException::class, fn() => Template::render($f, []));
});

htest('rejects dynamic onclick attribute', function () use ($tmpBase): void {
    $f = $tmpBase . '/onclick.fpf';
    file_put_contents($f, '<a onclick="{{ handler }}">x</a>');
    assertThrows(RuntimeException::class, fn() => Template::render($f, ['handler' => 'alert(1)']));
});

htest('rejects {% inside HTML tag', function () use ($tmpBase): void {
    $f = $tmpBase . '/dirintag.fpf';
    file_put_contents($f, '<div {% if show %}class="a"{% endif %}></div>');
    assertThrows(RuntimeException::class, fn() => Template::render($f, ['show' => true]));
});

htest('deep nesting hits 64-level limit', function () use ($tmpBase): void {
    $f = $tmpBase . '/deep.fpf';
    file_put_contents($f, str_repeat('{% if a %}', 70) . 'x' . str_repeat('{% endif %}', 70));
    assertThrows(RuntimeException::class, fn() => Template::render($f, ['a' => true]));
});

htest('data containing template syntax is never re-parsed', function () use ($tmpBase): void {
    $f = $tmpBase . '/noparse.fpf';
    file_put_contents($f, '<p>{{ text }}</p>');
    $out = Template::render($f, ['text' => '{{ secret }} {% if true %}X{% endif %}']);
    assertSame('<p>{{ secret }} {% if true %}X{% endif %}</p>', $out);
});

// ── 2. CSRF Adversarial Tests ────────────────────────────────
echo "[CSRF Security]\n";
htest('rejects array _csrf[] payload', function (): void {
    $_SESSION = [];
    Csrf::token();
    $_SERVER['REQUEST_URI'] = '/submit';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['_csrf' => ['a', 'b']];
    resetSingleton(Request::class);
    assertThrows(HttpException::class, fn() => Csrf::protect(Request::getInstance()));
});

htest('rejects empty string token', function (): void {
    $_SESSION = [];
    Csrf::token();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['_csrf' => ''];
    resetSingleton(Request::class);
    assertThrows(HttpException::class, fn() => Csrf::protect(Request::getInstance()));
});

htest('accepts valid X-CSRF-Token header', function (): void {
    $_SESSION = [];
    $tok = Csrf::token();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $tok;
    $_POST = [];
    resetSingleton(Request::class);
    Csrf::protect(Request::getInstance());
    unset($_SERVER['HTTP_X_CSRF_TOKEN']);
});

htest('reset() does not fail if session inactive check runs', function (): void {
    Csrf::reset();
    assertSame(null, Session::get('_fusion_csrf'));
});

// ── 3. Auth Edge Cases ───────────────────────────────────────
echo "[Auth Security]\n";
htest('rejects 73-byte bcrypt password', function (): void {
    $_SESSION = [];
    $pw72 = str_repeat('x', 72);
    $acc = ['id' => 1, 'password_hash' => password_hash($pw72, PASSWORD_BCRYPT), 'permissions' => []];
    assertSame(false, Auth::attempt($pw72 . 'Z', $acc));
    assertTrue(Auth::attempt($pw72, $acc));
});

htest('rejects null account or missing id', function (): void {
    $_SESSION = [];
    assertSame(false, Auth::attempt('secret', null));
    assertSame(false, Auth::attempt('secret', ['password_hash' => password_hash('secret', PASSWORD_BCRYPT)]));
});

htest('can() rejects empty permission string', function (): void {
    $_SESSION = ['_user' => ['id' => 1, 'permissions' => ['']]];
    assertSame(false, Auth::can(''));
});

// ── 4. Controller Routing & Validation Edge Cases ────────────
echo "[Controller]\n";
htest('rejects web alias using reserved /api prefix', function (): void {
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    resetSingleton(Request::class);
    $c = new class (Request::getInstance()) extends Controller {
        protected function views(): array { return ['home' => ['aliases' => ['api/hack']]]; }
    };
    assertThrows(LogicException::class, fn() => $c->getRoutes());
});

htest('rejects duplicate route alias', function (): void {
    resetSingleton(Request::class);
    $c = new class (Request::getInstance()) extends Controller {
        protected function views(): array {
            return [
                'a' => ['aliases' => ['same']],
                'b' => ['aliases' => ['same']],
            ];
        }
    };
    assertThrows(LogicException::class, fn() => $c->getRoutes());
});

htest('view() rejects path traversal in template name', function (): void {
    resetSingleton(Request::class);
    $c = new class (Request::getInstance()) extends Controller {};
    assertThrows(InvalidArgumentException::class, fn() => $c->view('../../etc/passwd'));
});

// ── 5. Migrations Tamper Detection ───────────────────────────
echo "[Migrations Integrity]\n";
htest('detects tampered applied migration file', function () use ($tmpBase): void {
    $db = Database::getInstance();
    $f = $tmpBase . '/migrations/20261218010101_tamper.php';
    file_put_contents($f, "<?php return ['up'=>fn(\$d)=>null,'down'=>fn(\$d)=>null];");
    $m = new Migrations($db, $tmpBase);
    $m->apply();
    file_put_contents($f, "<?php return ['up'=>fn(\$d)=>null,'down'=>fn(\$d)=>null]; // altered");
    assertSame(['app/20261218010101_tamper' => 'changed'], $m->status());
    assertThrows(RuntimeException::class, fn() => $m->apply());
    assertThrows(RuntimeException::class, fn() => $m->rollback());
    unlink($f);
    assertSame(['app/20261218010101_tamper' => 'missing'], $m->status());
});

htest('rejects invalid migration filename', function () use ($tmpBase): void {
    $bad = $tmpBase . '/migrations/bad_name.php';
    file_put_contents($bad, "<?php return ['up'=>fn(\$d)=>null,'down'=>fn(\$d)=>null];");
    $m = new Migrations(Database::getInstance(), $tmpBase);
    assertThrows(RuntimeException::class, fn() => $m->status());
    unlink($bad);
});

// ── 6. Debugger Redaction ────────────────────────────────────
echo "[Debugger Redaction]\n";
htest('redacts POST and SESSION in rendered bar', function (): void {
    Debugger::boot(true);
    $_POST = ['password' => 'SUPER_SECRET_PASS'];
    $_SESSION = ['_user' => ['token' => 'TOP_SECRET_TOKEN']];
    $html = Debugger::decorate('<html><body>hi</body></html>');
    assertTrue(!str_contains($html, 'SUPER_SECRET_PASS'), 'POST password leaked!');
    assertTrue(!str_contains($html, 'TOP_SECRET_TOKEN'), 'SESSION token leaked!');
});

echo "\nHarsh Results: {$passed} passed, {$failed} failed\n";
if ($failed > 0) exit(1);
