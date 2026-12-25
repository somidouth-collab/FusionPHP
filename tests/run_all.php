#!/usr/bin/env php
<?php

declare(strict_types=1);

use FusionTests\IsolatedEnv;
use FusionTests\LocalServer;
use FusionTests\TestSuite;

$root = dirname(__DIR__);
if (!defined('BASE_PATH')) {
    define('BASE_PATH', $root);
}

require_once __DIR__ . '/TestHarness.php';
require_once $root . '/installer/PluginDB.php';
require_once $root . '/installer/HookBus.php';
require_once $root . '/installer/ExtensionManager.php';

$listOnly = false;
$scopeFilter = 'all';
$onlyFilters = [];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--list') {
        $listOnly = true;
    } elseif (str_starts_with($arg, '--scope=')) {
        $scopeFilter = substr($arg, 8);
    } elseif (str_starts_with($arg, '--only=')) {
        $onlyFilters[] = strtolower(substr($arg, 7));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "FusionPHP Unified Zero-Dependency PHP Test Runner\n\n";
        echo "Usage:\n";
        echo "  php tests/run_all.php                  Run ALL framework, installer, core, plugin, and theme tests\n";
        echo "  php tests/run_all.php --list           List all discovered test suites\n";
        echo "  php tests/run_all.php --scope=plugins  Filter by: all | framework | installer | core | plugins | themes\n";
        echo "  php tests/run_all.php --only=idor      Filter tests matching substring\n";
        exit(0);
    }
}

$matchesFilter = static function (string $scope, string $module, string $name) use ($scopeFilter, $onlyFilters): bool {
    if ($scopeFilter !== 'all' && $scope !== $scopeFilter) {
        return false;
    }
    if ($onlyFilters === []) {
        return true;
    }
    $hay = strtolower("{$scope} {$module} {$name}");
    foreach ($onlyFilters as $needle) {
        if ($needle !== '' && str_contains($hay, $needle)) {
            return true;
        }
    }
    return false;
};

// 1. Standalone CLI unit suites (FusionPHP Framework + Installer / Extension Hub)
$unitSuites = [
    ['scope' => 'framework', 'module' => 'fusionphp_core',  'name' => 'unit_suite',  'path' => $root . '/tests/run.php'],
    ['scope' => 'framework', 'module' => 'fusionphp_harsh', 'name' => 'harsh_suite', 'path' => $root . '/tests/harsh.php'],
    ['scope' => 'installer', 'module' => 'extension_hub',   'name' => 'hub_suite',   'path' => $root . '/tests/installer.php'],
];

// 2. HTTP / Atomic modular suites (Core App + ExtensionManager-discovered Plugins & Themes)
$modularFiles = [];
$coreFiles = glob($root . '/tests/core/test_*.php') ?: [];
sort($coreFiles);
foreach ($coreFiles as $cf) {
    $modularFiles[] = ['scope' => 'core', 'module' => basename($cf, '.php'), 'path' => $cf];
}

$em = new \Installer\ExtensionManager();
foreach ($em->discoverTests() as $extTest) {
    $modularFiles[] = $extTest;
}

if ($listOnly) {
    foreach ($unitSuites as $u) {
        if ($matchesFilter($u['scope'], $u['module'], $u['name'])) {
            echo "[{$u['scope']}] {$u['module']} :: {$u['name']}\n";
        }
    }
    $dummySuite = new TestSuite($root);
    foreach ($modularFiles as $mf) {
        $reg = require $mf['path'];
        if (is_callable($reg)) {
            $reg($dummySuite, 'http://127.0.0.1:0');
        }
    }
    foreach ($dummySuite->tests as $t) {
        if ($matchesFilter($t['scope'], $t['module'], $t['name'])) {
            echo "[{$t['scope']}] {$t['module']} :: {$t['name']}\n";
        }
    }
    exit(0);
}

$t0 = microtime(true);
$totalSuites = 0;
$totalAssertions = 0;
$totalFailed = 0;

foreach ($unitSuites as $u) {
    if (!is_file($u['path']) || !$matchesFilter($u['scope'], $u['module'], $u['name'])) {
        continue;
    }
    $totalSuites++;
    echo "==> [{$u['scope']}] {$u['module']} :: {$u['name']}\n";
    $ts = microtime(true);
    $out = [];
    $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($u['path']) . ' 2>&1', $out, $rc);
    $ms = (int) round((microtime(true) - $ts) * 1000);
    $summaryLine = '';
    foreach ($out as $line) {
        if (preg_match('/(\d+)\s+passed,\s+(\d+)\s+failed/i', $line, $pm)) {
            $totalAssertions += (int) $pm[1];
            $totalFailed += (int) $pm[2];
            $summaryLine = trim($line);
        }
    }
    if ($rc !== 0) {
        if ($totalFailed === 0) {
            $totalFailed++;
        }
        foreach ($out as $line) {
            echo "    {$line}\n";
        }
        echo "    [FAIL] {$u['name']} exited with code {$rc} ({$ms} ms)\n";
    } else {
        echo "    [PASS] {$summaryLine} ({$ms} ms)\n";
    }
}

$needHttp = false;
foreach ($modularFiles as $mf) {
    if ($scopeFilter === 'all' || $scopeFilter === $mf['scope']) {
        $needHttp = true;
        break;
    }
}

if ($needHttp && $modularFiles !== []) {
    $server = new LocalServer();
    $server->start($root);
    register_shutdown_function(static function () use ($server): void {
        $server->stop();
    });

    $suite = new TestSuite($root);
    foreach ($modularFiles as $mf) {
        $reg = require $mf['path'];
        if (is_callable($reg)) {
            $reg($suite, $server->baseUrl);
        }
    }

    foreach ($suite->tests as $t) {
        if (!$matchesFilter($t['scope'], $t['module'], $t['name'])) {
            continue;
        }
        $totalSuites++;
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

    $totalAssertions += $suite->passed;
    $totalFailed += $suite->failed;
    $server->stop();
}

$totalMs = (int) round((microtime(true) - $t0) * 1000);
if ($totalFailed > 0) {
    echo "\nFAILED: {$totalFailed} assertion(s) failed, {$totalAssertions} passed across {$totalSuites} suites in {$totalMs} ms.\n";
    exit(1);
}

echo "\nALL {$totalSuites} PHP SUITES ({$totalAssertions} ASSERTIONS) PASSED IN {$totalMs} ms!\n";
exit(0);
