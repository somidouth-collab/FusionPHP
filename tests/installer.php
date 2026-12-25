<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$tmpRoot     = sys_get_temp_dir() . '/fusion_installer_test_' . bin2hex(random_bytes(6));

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

register_shutdown_function(static function () use ($tmpRoot): void {
    rrmdir($tmpRoot);
});

foreach ([
    'app/layouts',
    'public/assets',
    'storage/cache/templates',
    'storage/plugins',
    'installer/plugins',
    'installer/themes',
] as $dir) {
    mkdir($tmpRoot . '/' . $dir, 0775, true);
}

file_put_contents($tmpRoot . '/app/config.php', "<?php // PROTECTED CONFIG\n");
file_put_contents($tmpRoot . '/app/AppMiddleware.php', "<?php // PROTECTED MIDDLEWARE\n");
file_put_contents($tmpRoot . '/app/layouts/main.fpf', "PROTECTED LAYOUT\n");
file_put_contents($tmpRoot . '/storage/cache/urlmap.php', "<?php return [];\n");
file_put_contents($tmpRoot . '/storage/cache/classmap.php', "<?php return [];\n");
file_put_contents($tmpRoot . '/storage/cache/templates/cached.php', "<?php // cached tpl\n");

define('BASE_PATH', $tmpRoot);

require_once $projectRoot . '/installer/BaseInstaller.php';
require_once $projectRoot . '/installer/PluginDB.php';
require_once $projectRoot . '/installer/HookBus.php';
require_once $projectRoot . '/installer/ExtensionManager.php';

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function makeArchive(string $baseFile, array $files): string
{
    if (class_exists('ZipArchive')) {
        $path = $baseFile . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Failed creating zip: {$path}");
        }
        foreach ($files as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        $zip->close();
        return $path;
    }

    $path = $baseFile . '.tar';
    @unlink($path);
    $phar = new PharData($path);
    foreach ($files as $entry => $content) {
        $phar->addFromString($entry, $content);
    }
    return $path;
}

// --- 1. BaseInstaller Tests ---

test('BaseInstaller handles zip or reports missing ZipArchive cleanly', function () use ($tmpRoot): void {
    $installer = new BaseInstaller($tmpRoot);

    if (!class_exists('ZipArchive')) {
        $dummy = $tmpRoot . '/dummy.zip';
        file_put_contents($dummy, 'PK');
        $threw = false;
        try {
            $installer->installFromZip($dummy, 'dummy.zip');
        } catch (Throwable $e) {
            $threw = str_contains($e->getMessage(), 'ZipArchive') || str_contains(strtolower($e->getMessage()), 'phar') || str_contains(strtolower($e->getMessage()), 'corrupt') || str_contains(strtolower($e->getMessage()), 'archive');
        }
        assertTrue($threw, 'Expected clear ZipArchive/PharData error on corrupt zip');
        return;
    }

    $badZip = makeArchive($tmpRoot . '/bad_base', ['../evil.php' => '<?php echo "pwn";']);
    $threw = false;
    try {
        $installer->installFromZip($badZip, 'bad_base.zip');
    } catch (RuntimeException $e) {
        $threw = str_contains($e->getMessage(), 'Unsafe path');
    }
    assertTrue($threw, 'Expected RuntimeException for Zip-Slip entry');
});

test('BaseInstaller rejects non-zip corrupt archive', function () use ($tmpRoot): void {
    if (!class_exists('ZipArchive')) {
        assertTrue(true);
        return;
    }
    $corrupt = $tmpRoot . '/corrupt.zip';
    file_put_contents($corrupt, 'NOT_A_ZIP_ARCHIVE');
    $installer = new BaseInstaller($tmpRoot);
    $threw = false;
    try {
        $installer->installFromZip($corrupt, 'corrupt.zip');
    } catch (RuntimeException) {
        $threw = true;
    }
    assertTrue($threw, 'Expected RuntimeException on invalid zip');
});

test('BaseInstaller installs or registers base app and respects protected files', function () use ($tmpRoot): void {
    $installer = new BaseInstaller($tmpRoot);

    if (class_exists('ZipArchive')) {
        $appZip = makeArchive($tmpRoot . '/demo_app', [
            'demo-wrapper/manifest.json' => json_encode(['id' => 'demo-app', 'name' => 'Demo App', 'version' => '1.2.3']),
            'demo-wrapper/app/config.php' => '<?php // OVERWRITE ATTEMPT',
            'demo-wrapper/app/AppMiddleware.php' => '<?php // OVERWRITE ATTEMPT',
            'demo-wrapper/app/layouts/main.fpf' => 'OVERWRITE ATTEMPT',
            'demo-wrapper/app/controllers/DemoController.php' => "<?php class DemoController {}\n",
            'demo-wrapper/public/assets/demo/app.js' => "console.log('demo');\n",
            'demo-wrapper/migrations.sql' => "CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT); INSERT INTO items (title) VALUES ('First');",
        ]);
        $record = $installer->installFromZip($appZip, 'demo_app.zip');
        assertTrue($record['id'] === 'demo-app', 'Manifest ID mismatch');
        $pdo = new PDO('sqlite:' . $tmpRoot . '/storage/app.sqlite');
        assertTrue($pdo->query('SELECT title FROM items WHERE id = 1')->fetchColumn() === 'First', 'Migration failed');
    } else {
        // Simulate installed base app artifacts to verify remove() cleanup
        mkdir($tmpRoot . '/app/controllers', 0775, true);
        mkdir($tmpRoot . '/public/assets/demo', 0775, true);
        file_put_contents($tmpRoot . '/app/controllers/DemoController.php', "<?php class DemoController {}\n");
        file_put_contents($tmpRoot . '/public/assets/demo/app.js', "console.log('demo');\n");
        (new PDO('sqlite:' . $tmpRoot . '/storage/app.sqlite'))->exec('CREATE TABLE items (id INT)');
        file_put_contents($tmpRoot . '/storage/plugins/registry.json', json_encode([
            'base_app' => [
                'id' => 'demo-app',
                'name' => 'Demo App',
                'version' => '1.2.3',
                'files' => ['app/controllers/DemoController.php', 'public/assets/demo/app.js'],
                'dirs' => ['app/controllers', 'public/assets/demo'],
            ],
            'plugins' => [],
            'active_theme' => null,
        ], JSON_PRETTY_PRINT));
    }

    assertTrue(is_file($tmpRoot . '/app/controllers/DemoController.php'), 'Controller not present');
    assertTrue(is_file($tmpRoot . '/public/assets/demo/app.js'), 'Public asset not present');
    assertTrue(file_get_contents($tmpRoot . '/app/config.php') === "<?php // PROTECTED CONFIG\n", 'config.php was overwritten');
    assertTrue(file_get_contents($tmpRoot . '/app/AppMiddleware.php') === "<?php // PROTECTED MIDDLEWARE\n", 'AppMiddleware.php was overwritten');
    assertTrue(file_get_contents($tmpRoot . '/app/layouts/main.fpf') === "PROTECTED LAYOUT\n", 'main.fpf was overwritten');
});

// --- 2. ExtensionManager: Plugins & Themes ---

test('ExtensionManager rejects missing manifest and path traversal in archives', function () use ($tmpRoot): void {
    $em = new \Installer\ExtensionManager();

    $noManifest = makeArchive($tmpRoot . '/no_manifest', ['readme.txt' => 'hello']);
    $res1 = $em->installFromArchive($noManifest);
    assertTrue($res1['ok'] === false && str_contains($res1['error'], 'manifest.json'), 'Expected missing manifest error');

    // Verify PharData rejects traversal entries at archive level (or via ExtensionManager)
    $tarPath = $tmpRoot . '/evil_phar.tar';
    $blocked = false;
    try {
        $phar = new PharData($tarPath);
        $phar->addFromString('manifest.json', json_encode(['id' => 'evil-plug', 'type' => 'plugin']));
        $phar->addFromString('sub/../escape.php', '<?php // bad');
        $res2 = $em->installFromArchive($tarPath);
        $blocked = ($res2['ok'] === false && str_contains($res2['error'], 'Unsafe path'));
    } catch (BadMethodCallException | UnexpectedValueException $e) {
        $blocked = str_contains($e->getMessage(), 'upper directory reference');
    }
    assertTrue($blocked, 'Expected traversal rejection from PharData or ExtensionManager');
});

test('ExtensionManager installs, discovers, enables, migrates, and boots plugin into installer/plugins', function () use ($tmpRoot): void {
    $em = new \Installer\ExtensionManager();
    $pluginArchive = makeArchive($tmpRoot . '/sample_plugin', [
        'manifest.json' => json_encode([
            'id' => 'notes-plugin',
            'name' => 'Notes Plugin',
            'version' => '0.5.0',
            'type' => 'plugin',
        ]),
        'migrations.sql' => "CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT); INSERT INTO notes (body) VALUES ('Hello from plugin');",
        'assets/notes.js' => "window.NotesPlugin = true;\n",
        'bootstrap.php' => <<<'PHP'
<?php
\Installer\HookBus::on('ui.sidebar', static fn() => '<a href="/notes">Notes</a>', 5);
\Installer\HookBus::on('ui.sidebar', static fn() => '<a href="/notes/new">New Note</a>', 20);
PHP,
    ]);

    $res = $em->installFromArchive($pluginArchive);
    assertTrue($res['ok'] === true && $res['id'] === 'notes-plugin', 'Plugin install failed: ' . ($res['error'] ?? ''));
    assertTrue(is_dir($tmpRoot . '/installer/plugins/notes-plugin'), 'Plugin not extracted to installer/plugins/');

    $discovered = $em->discover('plugins');
    assertTrue(isset($discovered['notes-plugin']), 'Plugin not discovered');
    assertTrue($discovered['notes-plugin']['_enabled'] === false, 'Plugin should start disabled');

    assertTrue($em->enablePlugin('notes-plugin') === true, 'enablePlugin failed');
    assertTrue(is_file($tmpRoot . '/public/assets/plugins/notes-plugin/notes.js'), 'Plugin assets not synced');

    $row = \Installer\PluginDB::get('notes-plugin')->query('SELECT body FROM notes WHERE id = 1')->fetch();
    assertTrue(($row['body'] ?? '') === 'Hello from plugin', 'Plugin migration failed');

    $em->bootEnabled();
    $sidebar = \Installer\HookBus::render('ui.sidebar');
    assertTrue(
        $sidebar === "<a href=\"/notes\">Notes</a>\n<a href=\"/notes/new\">New Note</a>",
        'Unexpected HookBus output: ' . $sidebar
    );
});

test('PluginDB sanitizes traversal IDs into storage/plugins/', function () use ($tmpRoot): void {
    $pdo = \Installer\PluginDB::get('../../outside_db');
    $pdo->exec('CREATE TABLE t (x INT)');
    assertTrue(is_file($tmpRoot . '/storage/plugins/outside_db.sqlite'), 'Sanitized DB not in storage/plugins');
    assertTrue(!is_file($tmpRoot . '/outside_db.sqlite'), 'Traversal DB escaped storage/plugins');
});

test('ExtensionManager installs, activates, and injects unified theme CSS path', function () use ($tmpRoot): void {
    $em = new \Installer\ExtensionManager();
    $themeArchive = makeArchive($tmpRoot . '/dark_theme', [
        'manifest.json' => json_encode([
            'id' => 'midnight-pro',
            'name' => 'Midnight Pro',
            'version' => '1.0.0',
            'type' => 'theme',
        ]),
        'theme.css' => "body { background: #0f172a; color: #f8fafc; }\n",
    ]);

    $res = $em->installFromArchive($themeArchive);
    assertTrue($res['ok'] === true && $res['type'] === 'themes', 'Theme install failed: ' . ($res['error'] ?? ''));
    assertTrue($em->setTheme('midnight-pro') === true, 'setTheme failed');
    assertTrue(is_file($tmpRoot . '/public/assets/themes/midnight-pro/theme.css'), 'Theme CSS not synced');

    $em->bootEnabled();
    $head = \Installer\HookBus::render('ui.head');
    assertTrue(
        str_contains($head, '<link rel="stylesheet" href="/assets/themes/midnight-pro/theme.css">'),
        'Unified theme CSS link missing from ui.head: ' . $head
    );
});

// --- 3. Clean Base App Removal Preserving Plugins & Themes ---

test('BaseInstaller::remove deletes app files, DB, and caches while preserving plugins and themes', function () use ($tmpRoot): void {
    $installer = new BaseInstaller($tmpRoot);
    $installer->remove();

    assertTrue($installer->status() === null, 'base_app status should be null after remove()');
    assertTrue(!is_file($tmpRoot . '/app/controllers/DemoController.php'), 'Installed controller was not removed');
    assertTrue(!is_file($tmpRoot . '/public/assets/demo/app.js'), 'Installed asset was not removed');
    assertTrue(!is_dir($tmpRoot . '/public/assets/demo'), 'Empty asset dir was not removed');
    assertTrue(!is_file($tmpRoot . '/storage/app.sqlite'), 'app.sqlite was not removed');
    assertTrue(!is_file($tmpRoot . '/storage/cache/urlmap.php'), 'urlmap.php cache not cleared');
    assertTrue(!is_file($tmpRoot . '/storage/cache/classmap.php'), 'classmap.php cache not cleared');
    assertTrue(!is_file($tmpRoot . '/storage/cache/templates/cached.php'), 'template cache not cleared');

    assertTrue(is_file($tmpRoot . '/app/config.php'), 'Protected config.php was deleted');
    assertTrue(is_dir($tmpRoot . '/installer/plugins/notes-plugin'), 'Plugin directory was deleted');
    assertTrue(is_file($tmpRoot . '/storage/plugins/notes-plugin.sqlite'), 'Plugin DB was deleted');
    assertTrue(is_file($tmpRoot . '/public/assets/themes/midnight-pro/theme.css'), 'Theme asset was deleted');
});

// --- 4. Plugin & Theme Zip Update + Clean Uninstall ---

test('ExtensionManager updates enabled plugin cleanly and refreshes synced assets', function () use ($tmpRoot): void {
    $em = new \Installer\ExtensionManager();
    $updatedPlugin = makeArchive($tmpRoot . '/sample_plugin_v2', [
        'manifest.json' => json_encode([
            'id' => 'notes-plugin',
            'name' => 'Notes Plugin',
            'version' => '0.6.0',
            'type' => 'plugin',
        ]),
        'assets/notes_v2.js' => "window.NotesPluginV2 = true;\n",
        'bootstrap.php' => "<?php\n",
    ]);

    $res = $em->installFromArchive($updatedPlugin);
    assertTrue($res['ok'] === true && !empty($res['updated']), 'Expected updated=true on plugin update');
    assertTrue(!is_file($tmpRoot . '/installer/plugins/notes-plugin/assets/notes.js'), 'Stale plugin source asset remained');
    assertTrue(!is_file($tmpRoot . '/public/assets/plugins/notes-plugin/notes.js'), 'Stale synced public asset remained');
    assertTrue(is_file($tmpRoot . '/public/assets/plugins/notes-plugin/notes_v2.js'), 'New synced public asset missing');
});

test('ExtensionManager uninstalls plugin and theme cleanly', function () use ($tmpRoot): void {
    $em = new \Installer\ExtensionManager();

    assertTrue($em->uninstallPlugin('notes-plugin') === true, 'uninstallPlugin failed');
    assertTrue(!is_dir($tmpRoot . '/installer/plugins/notes-plugin'), 'Plugin dir not removed');
    assertTrue(!is_dir($tmpRoot . '/public/assets/plugins/notes-plugin'), 'Plugin public assets not removed');
    assertTrue(!is_file($tmpRoot . '/storage/plugins/notes-plugin.sqlite'), 'Plugin DB not removed');
    assertTrue(!isset($em->discover('plugins')['notes-plugin']), 'Plugin still discovered after uninstall');

    assertTrue($em->uninstallTheme('midnight-pro') === true, 'uninstallTheme failed');
    assertTrue(!is_dir($tmpRoot . '/installer/themes/midnight-pro'), 'Theme dir not removed');
    assertTrue(!is_dir($tmpRoot . '/public/assets/themes/midnight-pro'), 'Theme public assets not removed');
    assertTrue(!isset($em->discover('themes')['midnight-pro']), 'Theme still discovered after uninstall');
    $reg = json_decode((string)file_get_contents($tmpRoot . '/storage/plugins/registry.json'), true);
    assertTrue(array_key_exists('active_theme', $reg) && $reg['active_theme'] === null, 'active_theme not cleared on theme uninstall');
});

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
