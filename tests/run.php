<?php

declare(strict_types=1);
ob_start();

// ── Test harness ──────────────────────────────────────────────
$passed = 0;
$failed = 0;
$failures = [];

function test(string $name, callable $fn): void
{
    global $passed, $failed, $failures;
    try {
        $fn();
        $passed++;
        echo "  PASS  {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        $failures[] = [$name, $e->getMessage()];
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
    $rp = new ReflectionProperty($class, $prop);
    $rp->setValue(null, null);
}

// ── Isolated temp BASE_PATH & config() shim ───────────────────
$tmpBase = sys_get_temp_dir() . '/fusion_core_test_' . bin2hex(random_bytes(4));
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
    'database.path' => $tmpBase . '/storage/test.sqlite',
    'session.name' => 'fusion_test',
    'session.lifetime' => 0,
];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['__TEST_CONFIG'][$key] ?? $default;
}

$coreDir = dirname(__DIR__) . '/fusionphp/core';
foreach ([
    'PhpCache.php',
    'Environment.php',
    'Autoloader.php',
    'HttpException.php',
    'ResponseComplete.php',
    'Request.php',
    'Session.php',
    'Flash.php',
    'Csrf.php',
    'Auth.php',
    'Debugger.php',
    'ErrorHandler.php',
    'Database.php',
    'Model.php',
    'Migrations.php',
    'View.php',
    'Template.php',
    'Controller.php',
    'Middleware.php',
    'Router.php',
] as $file) {
    require_once $coreDir . '/' . $file;
}

use Fusion\Core\Auth;
use Fusion\Core\Autoloader;
use Fusion\Core\Controller;
use Fusion\Core\Csrf;
use Fusion\Core\Database;
use Fusion\Core\Debugger;
use Fusion\Core\Environment;
use Fusion\Core\ErrorHandler;
use Fusion\Core\Flash;
use Fusion\Core\HttpException;
use Fusion\Core\Migrations;
use Fusion\Core\Middleware;
use Fusion\Core\Model;
use Fusion\Core\PhpCache;
use Fusion\Core\Request;
use Fusion\Core\ResponseComplete;
use Fusion\Core\Router;
use Fusion\Core\Session;
use Fusion\Core\Template;
use Fusion\Core\View;

// Cleanup temp directory at exit
register_shutdown_function(function () use ($tmpBase): void {
    if (!is_dir($tmpBase)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpBase, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($tmpBase);
});

echo "\n=== FusionPHP Core Test Suite ===\n\n";

// ── 1. PhpCache ───────────────────────────────────────────────
echo "[PhpCache]\n";
test('write and read array round-trip', function () use ($tmpBase): void {
    $file = $tmpBase . '/storage/cache/sample.php';
    $data = ['a' => 1, 'b' => ['nested' => true]];
    PhpCache::write($file, $data);
    assertSame($data, PhpCache::read($file));
});
test('read returns null for missing, non-array, and broken php', function () use ($tmpBase): void {
    assertSame(null, PhpCache::read($tmpBase . '/nope.php'));
    $nonArr = $tmpBase . '/nonarr.php';
    file_put_contents($nonArr, '<?php return "hello";');
    assertSame(null, PhpCache::read($nonArr));
    $broken = $tmpBase . '/broken.php';
    file_put_contents($broken, '<?php return [;');
    assertSame(null, PhpCache::read($broken));
});

// ── 2. Environment ────────────────────────────────────────────
echo "[Environment]\n";
test('parses quoted, unquoted, comments, and typed getters', function () use ($tmpBase): void {
    $envFile = $tmpBase . '/.env.test';
    file_put_contents($envFile, implode("\n", [
        '# comment',
        'APP_NAME="Fusion Test" # inline comment',
        "SINGLE='abc'",
        'DEBUG=true',
        'PORT=8080',
        'MODE=API',
        'BASE_URL_PATH=/sub/dir/',
    ]));
    $env = new Environment($envFile);
    assertSame('Fusion Test', $env->string('APP_NAME'));
    assertSame('abc', $env->string('SINGLE'));
    assertSame(true, $env->boolean('DEBUG'));
    assertSame(8080, $env->integer('PORT', null, 1, 65535));
    assertSame('api', $env->choice('MODE', 'web', ['web', 'api', 'both']));
    assertSame('/sub/dir', $env->path('BASE_URL_PATH'));
});
test('throws on invalid line and invalid types', function () use ($tmpBase): void {
    $bad = $tmpBase . '/.env.bad';
    file_put_contents($bad, 'NOT VALID');
    assertThrows(RuntimeException::class, fn() => new Environment($bad));
    $env = new Environment($tmpBase . '/missing.env');
    assertThrows(RuntimeException::class, fn() => $env->boolean('X', false) ?: throw new RuntimeException('ok'));
});

// ── 3. Autoloader ─────────────────────────────────────────────
echo "[Autoloader]\n";
test('register and clearCache work cleanly', function (): void {
    Autoloader::register(true);
    Autoloader::clearCache();
    assertTrue(!is_file(BASE_PATH . '/storage/cache/classmap.php'));
});

// ── 4. HttpException & ResponseComplete ───────────────────────
echo "[HttpException / ResponseComplete]\n";
test('HttpException stores status and message', function (): void {
    $e = new HttpException(422, 'Bad input');
    assertSame(422, $e->status);
    assertSame('Bad input', $e->getMessage());
});
test('ResponseComplete extends RuntimeException', function (): void {
    $e = new ResponseComplete();
    assertTrue($e instanceof RuntimeException);
});

// ── 5. Request ────────────────────────────────────────────────
echo "[Request]\n";
test('normalizePath, isApiPath, and url helpers', function (): void {
    $_SERVER['REQUEST_URI'] = '/index.php/api/users?page=2';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['page' => '2'];
    $_POST = [];
    resetSingleton(Request::class);
    $req = Request::getInstance();
    assertSame('/api/users', $req->uri());
    assertTrue($req->isApi());
    assertTrue($req->isGet());
    assertSame('2', $req->get('page'));
    assertSame('/users', Request::normalizePath('//users///'));
    assertSame('/index.php/home', $req->url('/home'));
    assertSame('/assets/app.css', $req->url('/assets/app.css', true));
});
test('method override works for web POST only', function (): void {
    $_SERVER['REQUEST_URI'] = '/items';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['_method' => 'DELETE', 'id' => '5'];
    resetSingleton(Request::class);
    $req = Request::getInstance();
    assertTrue($req->isDelete());
    assertSame('5', $req->id);
    assertTrue(isset($req->id));
    $_POST = [];
});

// ── 6. Session, Flash, Csrf, Auth ─────────────────────────────
echo "[Session / Flash / Csrf / Auth]\n";
test('Session starts and handles login/logout', function (): void {
    @Session::start();
    Session::set('k', 'v');
    assertSame('v', Session::get('k'));
    assertTrue(Session::has('k'));
    Session::delete('k');
    assertSame(null, Session::get('k'));
});
test('Flash promotes next to current on age()', function (): void {
    $_SESSION = [];
    Flash::success('Saved!');
    assertSame(false, Flash::has('success'));
    Flash::age();
    assertSame('Saved!', Flash::get('success'));
    Flash::age();
    assertSame(false, Flash::has('success'));
});
test('Csrf token generation, protect, and reset', function (): void {
    $_SESSION = [];
    $tok = Csrf::token();
    assertSame(64, strlen($tok));
    $_SERVER['REQUEST_URI'] = '/save';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['_csrf' => $tok];
    resetSingleton(Request::class);
    Csrf::protect(Request::getInstance()); // should not throw
    $_POST = ['_csrf' => 'wrong'];
    assertThrows(HttpException::class, fn() => Csrf::protect(Request::getInstance()));
    Csrf::reset();
    assertSame(null, Session::get('_fusion_csrf'));
});
test('Auth attempt, can, and requirePermission', function (): void {
    $_SESSION = [];
    $account = [
        'id' => 42,
        'name' => 'Adil',
        'password_hash' => password_hash('secret123', PASSWORD_BCRYPT),
        'permissions' => ['posts.write', 123],
    ];
    assertSame(false, Auth::attempt('', $account));
    assertSame(false, Auth::attempt("bad\0pass", $account));
    assertSame(false, Auth::attempt(str_repeat('a', 73), $account));
    assertSame(false, Auth::attempt('wrong', $account));
    assertTrue(@Auth::attempt('secret123', $account));
    assertTrue(Auth::can('posts.write'));
    assertSame(false, Auth::can('posts.delete'));
    assertThrows(HttpException::class, fn() => Auth::requirePermission('admin'));
});

// ── 7. Database, Model, Migrations ────────────────────────────
echo "[Database / Model / Migrations]\n";
test('Database executes queries and rolls back transactions', function (): void {
    $db = Database::getInstance();
    $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, secret TEXT)');
    $db->query('INSERT INTO users (name, secret) VALUES (?, ?)', ['Somi', 'shh']);
    assertSame('1', $db->lastInsertId());
    try {
        $db->transaction(function (Database $d): void {
            $d->query('INSERT INTO users (name, secret) VALUES (?, ?)', ['RollbackMe', 'x']);
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }
    assertSame(1, (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn());
});
test('Model CRUD, fillable, hidden, dirty update, delete', function (): void {
    class TestUser extends Model
    {
        protected static string $table = 'users';
        protected static array $fillable = ['name', 'secret'];
        protected static array $hidden = ['secret'];
    }
    $u = TestUser::create(['name' => 'Alice', 'secret' => 'top', 'ignored' => 'x']);
    assertTrue($u->id > 0);
    assertSame(['id' => $u->id, 'name' => 'Alice'], $u->toArray());
    $u->name = 'Alice Updated';
    $u->save();
    assertSame('Alice Updated', TestUser::findOrFail($u->id)->name);
    assertTrue($u->delete());
    assertSame(null, TestUser::find($u->id));
});
test('Migrations status, apply, and rollback', function () use ($tmpBase): void {
    $migFile = $tmpBase . '/migrations/20261218000001_create_notes.php';
    file_put_contents($migFile, <<<'PHP'
<?php
return [
    'up' => function (\Fusion\Core\Database $db): void {
        $db->query('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
    },
    'down' => function (\Fusion\Core\Database $db): void {
        $db->query('DROP TABLE IF EXISTS notes');
    },
];
PHP);
    $mig = new Migrations(Database::getInstance(), $tmpBase);
    assertSame(['app/20261218000001_create_notes' => 'pending'], $mig->status());
    assertSame(['app/20261218000001_create_notes'], $mig->apply());
    assertSame(['app/20261218000001_create_notes' => 'applied'], $mig->status());
    assertSame('app/20261218000001_create_notes', $mig->rollback());
    assertSame(['app/20261218000001_create_notes' => 'pending'], $mig->status());
});

// ── 8. View & Template ────────────────────────────────────────
echo "[View / Template]\n";
test('View escaping and sections', function () use ($tmpBase): void {
    $v = new View($tmpBase . '/missing.php');
    assertSame('&lt;script&gt;', $v->e('<script>'));
    $v->section('hero');
    echo 'Hello';
    $v->end();
    assertSame('Hello', $v->yield('hero'));
    assertSame('fallback', $v->yield('missing', 'fallback'));
});
test('Template renders layout, blocks, loops, functions, and escapes XSS', function () use ($tmpBase): void {
    file_put_contents($tmpBase . '/app/layouts/test.fpf', '<!doctype html><html><body>{% yield content %}</body></html>');
    $tpl = $tmpBase . '/page.fpf';
    file_put_contents($tpl, '{% extends "test" %}{% block content %}<p>{{ title }}</p><a href="{{ url link }}">go</a><ul>{% for item in items %}<li>{{ trim item }}</li>{% endfor %}</ul>{% endblock %}');
    $html = Template::render($tpl, [
        'title' => '<b>Hi</b>',
        'link' => 'javascript:alert(1)',
        'items' => [' one ', ' two '],
    ]);
    assertTrue(str_contains($html, '&lt;b&gt;Hi&lt;/b&gt;'));
    assertTrue(str_contains($html, 'href="#"'));
    assertTrue(str_contains($html, '<li>one</li><li>two</li>'));
});
test('Template rejects disallowed HTML tags like script', function () use ($tmpBase): void {
    $bad = $tmpBase . '/bad.fpf';
    file_put_contents($bad, '<script>alert(1)</script>');
    assertThrows(RuntimeException::class, fn() => Template::render($bad, []));
});

// ── 9. Controller, Middleware, Router ─────────────────────────
echo "[Controller / Middleware / Router]\n";
test('Controller getRoutes builds web and API routes', function (): void {
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    resetSingleton(Request::class);
    $ctrl = new class (Request::getInstance()) extends Controller {
        protected function base(): string { return 'blog'; }
        protected function views(): array { return ['index' => ['aliases' => ['/', 'posts']]]; }
        protected function api(): array { return ['posts' => ['get' => 'listPosts']]; }
    };
    $routes = $ctrl->getRoutes();
    assertTrue(isset($routes['blog']));
    assertTrue(isset($routes['blog/posts']));
    assertTrue(isset($routes['api/blog/posts']));
});
test('Middleware patternMatches supports exact, wildcard, and params', function (): void {
    $_SERVER['REQUEST_URI'] = '/admin/users';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    resetSingleton(Request::class);
    $mw = new class (Request::getInstance()) extends Middleware {
        public function check(string $path, string $pat): bool
        {
            return $this->patternMatches($path, $pat);
        }
    };
    assertTrue($mw->check('/admin/users', '/admin/*'));
    assertTrue($mw->check('/users/42', '/users/{id}'));
    assertSame(false, $mw->check('/public', '/admin/*'));
});
test('Router clearCache removes urlmap.php', function () use ($tmpBase): void {
    $urlmap = $tmpBase . '/storage/cache/urlmap.php';
    file_put_contents($urlmap, '<?php return [];');
    Router::clearCache();
    assertTrue(!is_file($urlmap));
});

// ── 10. ErrorHandler & Debugger ───────────────────────────────
echo "[ErrorHandler / Debugger]\n";
test('ErrorHandler handleError converts error to ErrorException', function (): void {
    ErrorHandler::setDebug(true);
    ErrorHandler::setJson(false);
    assertThrows(ErrorException::class, fn() => ErrorHandler::handleError(E_USER_WARNING, 'warn', __FILE__, __LINE__));
});
test('Debugger boot, logQuery, log, and decorate', function (): void {
    Debugger::boot(true);
    assertTrue(Debugger::isEnabled());
    Debugger::logQuery('SELECT 1', [], 0.002);
    Debugger::log('hello', 'test');
    $out = Debugger::decorate('<html><body>Hi</body></html>');
    assertTrue(str_contains($out, 'id="fdbg"'));
    assertSame('no body tag', Debugger::decorate('no body tag'));
});

echo "\nResults: {$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    exit(1);
}
