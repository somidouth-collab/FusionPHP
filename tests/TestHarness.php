<?php

declare(strict_types=1);

namespace FusionTests;

final class HttpClient
{
    private string $baseUrl;
    private bool $follow;
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(string $baseUrl, bool $follow = true)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->follow = $follow;
    }

    /**
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    public function get(string $path): array
    {
        return $this->request('GET', $path, null);
    }

    /**
     * @param array<string, string|int> $data
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    public function post(string $path, array $data): array
    {
        return $this->request('POST', $path, http_build_query($data));
    }

    /**
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    private function request(string $method, string $path, ?string $body, int $redirects = 0): array
    {
        $url = str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
            ? $path
            : $this->baseUrl . (str_starts_with($path, '/') ? $path : '/' . $path);

        $headers = [
            'User-Agent: FusionPHP-TestClient/1.0',
            'Connection: close',
        ];
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = $k . '=' . $v;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $headers[] = 'Content-Length: ' . strlen($body ?? '');
        }

        $opts = [
            'http' => [
                'method'          => $method,
                'header'          => implode("\r\n", $headers) . "\r\n",
                'content'         => $body ?? '',
                'follow_location' => 0,
                'ignore_errors'   => true,
                'timeout'         => 10,
            ],
        ];

        $ctx = stream_context_create($opts);
        $rawBody = @file_get_contents($url, false, $ctx);
        $respBody = $rawBody === false ? '' : $rawBody;
        $respHeadersRaw = $http_response_header ?? [];

        $status = 0;
        $respHeaders = [];
        foreach ($respHeadersRaw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $m)) {
                $status = (int) $m[1];
                $respHeaders = [];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $hk = strtolower(trim(substr($line, 0, $pos)));
            $hv = trim(substr($line, $pos + 1));
            if ($hk === 'set-cookie') {
                $cookiePart = explode(';', $hv, 2)[0];
                $eq = strpos($cookiePart, '=');
                if ($eq !== false) {
                    $ck = trim(substr($cookiePart, 0, $eq));
                    $cv = trim(substr($cookiePart, $eq + 1));
                    if ($cv === '' || strtolower($cv) === 'deleted') {
                        unset($this->cookies[$ck]);
                    } else {
                        $this->cookies[$ck] = $cv;
                    }
                }
            }
            $respHeaders[$hk] = $hv;
        }

        if ($this->follow && in_array($status, [301, 302, 303, 307, 308], true) && isset($respHeaders['location']) && $redirects < 8) {
            $loc = $respHeaders['location'];
            $nextMethod = ($status === 307 || $status === 308) ? $method : 'GET';
            $nextBody = ($nextMethod === 'GET') ? null : $body;
            return $this->request($nextMethod, $loc, $nextBody, $redirects + 1);
        }

        return [$status, $respBody, $respHeaders];
    }
}

final class IsolatedEnv
{
    private string $root;
    private string $dbPath;
    private string $pluginsDir;
    private ?string $snapDir = null;

    public function __construct(string $root)
    {
        $this->root = $root;
        $this->dbPath = $root . '/storage/app.sqlite';
        $this->pluginsDir = $root . '/storage/plugins';
    }

    public function snapshot(): void
    {
        $this->snapDir = sys_get_temp_dir() . '/fb_php_snap_' . bin2hex(random_bytes(5));
        mkdir($this->snapDir, 0775, true);

        if (is_file($this->dbPath)) {
            $pdo = new \PDO('sqlite:' . $this->dbPath);
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE);');
            $pdo = null;
            copy($this->dbPath, $this->snapDir . '/app.sqlite');
        }
        if (is_dir($this->pluginsDir)) {
            self::copyTree($this->pluginsDir, $this->snapDir . '/plugins');
        }
    }

    public function restore(): void
    {
        if ($this->snapDir === null || !is_dir($this->snapDir)) {
            return;
        }
        $snapDb = $this->snapDir . '/app.sqlite';
        if (is_file($snapDb)) {
            copy($snapDb, $this->dbPath);
        }
        foreach ([$this->dbPath . '-wal', $this->dbPath . '-shm'] as $wal) {
            if (is_file($wal)) {
                @unlink($wal);
            }
        }
        if (is_dir($this->pluginsDir)) {
            self::removeTree($this->pluginsDir);
        }
        if (is_dir($this->snapDir . '/plugins')) {
            self::copyTree($this->snapDir . '/plugins', $this->pluginsDir);
        }
        self::removeTree($this->snapDir);
        $this->snapDir = null;
    }

    public static function copyTree(string $src, string $dst): void
    {
        if (!is_dir($dst)) {
            mkdir($dst, 0775, true);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($src) + 1);
            $target = $dst . '/' . $rel;
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0775, true);
                }
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }

    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}

final class LocalServer
{
    /** @var resource|null */
    private $proc = null;
    /** @var array<int, resource> */
    private array $pipes = [];
    public string $baseUrl = '';

    public function start(string $root): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException("Unable to allocate ephemeral port: {$errstr}");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr((string) strrchr((string) $name, ':'), 1);
        $this->baseUrl = "http://127.0.0.1:{$port}";

        $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', 'public', 'public/index.php'];
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
            2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        ];
        $this->proc = proc_open($cmd, $spec, $this->pipes, $root);
        if (!is_resource($this->proc)) {
            throw new \RuntimeException('Failed to start built-in PHP test server.');
        }

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.1);
            if (is_resource($c)) {
                fclose($c);
                return;
            }
            usleep(40000);
        }
        $this->stop();
        throw new \RuntimeException("Timed out waiting for {$this->baseUrl}");
    }

    public function stop(): void
    {
        foreach ($this->pipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        $this->pipes = [];
        if (is_resource($this->proc)) {
            @proc_terminate($this->proc);
            @proc_close($this->proc);
            $this->proc = null;
        }
    }
}

final class TestSuite
{
    /** @var array<int, array{scope: string, module: string, name: string, fn: callable}> */
    public array $tests = [];
    public int $passed = 0;
    public int $failed = 0;
    public string $root;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    public function add(string $scope, string $module, string $name, callable $fn): void
    {
        $this->tests[] = [
            'scope'  => $scope,
            'module' => $module,
            'name'   => $name,
            'fn'     => $fn,
        ];
    }

    public function check(bool $cond, string $msg): void
    {
        if ($cond) {
            $this->passed++;
            echo "    [PASS] {$msg}\n";
            return;
        }
        $this->failed++;
        echo "    [FAIL] {$msg}\n";
        throw new \RuntimeException($msg);
    }

    public static function extractInput(string $html, string $name): string
    {
        $q = preg_quote($name, '/');
        if (preg_match('/name="' . $q . '"[^>]*value="([^"]*)"/i', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (preg_match('/value="([^"]*)"[^>]*name="' . $q . '"/i', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return '';
    }

    public function phpEval(string $code): string
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
        $cwd = getcwd();
        chdir($this->root);
        $out = shell_exec($cmd);
        if ($cwd !== false) {
            chdir($cwd);
        }
        return trim((string) $out);
    }

    /**
     * Allows any module test file (`php tests/core/test_base_app.php` or
     * `php installer/plugins/<slug>/tests/test_*.php`) to run completely standalone.
     */
    public static function runStandalone(string $root, callable $registrar): int
    {
        $server = new LocalServer();
        $server->start($root);
        register_shutdown_function(static function () use ($server): void {
            $server->stop();
        });

        $suite = new self($root);
        $registrar($suite, $server->baseUrl);

        $t0 = microtime(true);
        foreach ($suite->tests as $t) {
            echo "==> [{$t['scope']}] {$t['module']} :: {$t['name']}\n";
            $env = new IsolatedEnv($root);
            $env->snapshot();
            $ts = microtime(true);
            try {
                ($t['fn'])();
            } catch (\Throwable $e) {
                if ($suite->failed === 0) {
                    $suite->failed++;
                    echo "    [ERROR] {$e->getMessage()}\n";
                }
            } finally {
                $env->restore();
                $ms = (int) round((microtime(true) - $ts) * 1000);
                echo "    (isolated rollback complete in {$ms} ms)\n";
            }
        }

        $totalMs = (int) round((microtime(true) - $t0) * 1000);
        $count = count($suite->tests);
        if ($suite->failed > 0) {
            echo "\nFAILED: {$suite->failed} assertion(s) failed, {$suite->passed} passed across {$count} tests in {$totalMs} ms.\n";
            return 1;
        }
        echo "\nALL {$count} ATOMIC TESTS ({$suite->passed} ASSERTIONS) PASSED IN {$totalMs} ms!\n";
        return 0;
    }
}
