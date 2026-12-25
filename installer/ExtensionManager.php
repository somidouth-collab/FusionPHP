<?php

namespace Installer;

final class ExtensionManager
{
    private string $registryFile;
    private array $registry = ['plugins' => [], 'active_theme' => null];

    public function __construct()
    {
        $dir = \BASE_PATH . '/storage/plugins';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $this->registryFile = $dir . '/registry.json';
        if (is_file($this->registryFile)) {
            $data = json_decode(file_get_contents($this->registryFile), true);
            if (is_array($data)) {
                $this->registry = array_merge($this->registry, $data);
            }
        }
    }

    public function discover(string $type = 'plugins'): array
    {
        $base = \BASE_PATH . '/installer/' . $type;
        if (!is_dir($base)) {
            return [];
        }

        $items = [];
        foreach (scandir($base) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $manifestPath = "{$base}/{$entry}/manifest.json";
            if (!is_file($manifestPath)) {
                continue;
            }
            $manifest = json_decode(file_get_contents($manifestPath), true);
            if (!is_array($manifest) || empty($manifest['id'])) {
                continue;
            }
            $manifest['_path'] = "{$base}/{$entry}";
            $isEnabled = $type === 'plugins'
                ? in_array($manifest['id'], $this->registry['plugins'], true)
                : ($this->registry['active_theme'] === $manifest['id']);
            $testFiles = glob("{$base}/{$entry}/tests/test_*.php") ?: [];
            sort($testFiles);
            $manifest['_enabled']   = $isEnabled;
            $manifest['active']     = $isEnabled;
            $manifest['has_tests']  = $testFiles !== [];
            $manifest['test_files'] = $testFiles;
            $items[$manifest['id']] = $manifest;
        }
        return $items;
    }

    public function enablePlugin(string $id): bool
    {
        $plugins = $this->discover('plugins');
        if (!isset($plugins[$id])) {
            return false;
        }

        $pluginPath = $plugins[$id]['_path'];

        $migrationFile = $pluginPath . '/migrations.sql';
        if (is_file($migrationFile)) {
            $sql = file_get_contents($migrationFile);
            if ($sql !== false && trim($sql) !== '') {
                PluginDB::get($id)->exec($sql);
            }
        }

        $this->syncAssets('plugins', $id, $pluginPath);

        if (!in_array($id, $this->registry['plugins'], true)) {
            $this->registry['plugins'][] = $id;
            $this->save();
        }
        return true;
    }

    public function disablePlugin(string $id): void
    {
        $this->registry['plugins'] = array_values(
            array_filter($this->registry['plugins'], fn($p) => $p !== $id)
        );
        $this->save();
    }

    public function uninstallPlugin(string $id): bool
    {
        return $this->uninstallExtension('plugins', $id);
    }

    public function uninstallTheme(string $id): bool
    {
        return $this->uninstallExtension('themes', $id);
    }

    public function uninstallExtension(string $type, string $id): bool
    {
        if (!in_array($type, ['plugins', 'themes'], true)) {
            return false;
        }
        $safeId = preg_replace('/[^a-z0-9\-_]/i', '', $id);
        if ($safeId === '') {
            return false;
        }

        $extDir   = \BASE_PATH . "/installer/{$type}/{$safeId}";
        $assetDir = \BASE_PATH . "/public/assets/{$type}/{$safeId}";
        $dbFile   = \BASE_PATH . "/storage/plugins/{$safeId}.sqlite";

        $existed = is_dir($extDir)
            || is_dir($assetDir)
            || ($type === 'plugins' && in_array($safeId, $this->registry['plugins'], true))
            || ($type === 'themes' && $this->registry['active_theme'] === $safeId);

        if (!$existed) {
            return false;
        }

        if ($type === 'plugins') {
            $this->disablePlugin($safeId);
            foreach ([$dbFile, $dbFile . '-wal', $dbFile . '-shm'] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        } elseif ($this->registry['active_theme'] === $safeId) {
            $this->registry['active_theme'] = null;
            $this->save();
        }

        $this->rrmdir($assetDir);
        $this->rrmdir($extDir);

        $tplCacheDir = \BASE_PATH . '/storage/cache/templates';
        if (is_dir($tplCacheDir)) {
            foreach (glob($tplCacheDir . '/*') ?: [] as $tplFile) {
                if (is_file($tplFile)) {
                    @unlink($tplFile);
                }
            }
        }

        return true;
    }

    public function setTheme(?string $id): bool
    {
        if ($id !== null) {
            $themes = $this->discover('themes');
            if (!isset($themes[$id])) {
                return false;
            }
            $this->syncAssets('themes', $id, $themes[$id]['_path']);
        }
        $this->registry['active_theme'] = $id;
        $this->save();
        return true;
    }

    public function bootEnabled(): void
    {
        foreach ($this->registry['plugins'] as $id) {
            $boot = \BASE_PATH . "/installer/plugins/{$id}/bootstrap.php";
            if (is_file($boot)) {
                require_once $boot;
            }
        }

        $themeId = $this->registry['active_theme'] ?? null;
        if ($themeId) {
            HookBus::on('ui.head', function () use ($themeId) {
                $cssPath = "/assets/themes/{$themeId}/theme.css";
                if (is_file(\BASE_PATH . '/public' . $cssPath)) {
                    return "<link rel=\"stylesheet\" href=\"{$cssPath}\">";
                }
                return '';
            }, 99);
        }
    }

    public function installFromArchive(string $archivePath, string $originalName = ''): array
    {
        if (!is_file($archivePath)) {
            return ['ok' => false, 'error' => 'Archive file not found.'];
        }

        $checkName = $originalName !== '' ? $originalName : $archivePath;
        $lower = strtolower($checkName);

        if (str_ends_with($lower, '.zip') && class_exists(\ZipArchive::class)) {
            return $this->installFromZip($archivePath);
        }

        if (!class_exists(\PharData::class)) {
            return ['ok' => false, 'error' => 'Neither ZipArchive nor PharData is available in this PHP build.'];
        }

        $ext = '.tar.gz';
        if (str_ends_with($lower, '.zip')) {
            $ext = '.zip';
        } elseif (str_ends_with($lower, '.tar')) {
            $ext = '.tar';
        } elseif (str_ends_with($lower, '.tgz') || str_ends_with($lower, '.tar.gz')) {
            $ext = '.tar.gz';
        }

        $tmpWithExt = sys_get_temp_dir() . '/fusion_pkg_' . bin2hex(random_bytes(8)) . $ext;
        if (!copy($archivePath, $tmpWithExt)) {
            return ['ok' => false, 'error' => 'Failed to stage uploaded archive.'];
        }

        $tmpStage = sys_get_temp_dir() . '/fusion_stage_' . bin2hex(random_bytes(8));
        mkdir($tmpStage, 0775, true);

        try {
            $phar = new \PharData($tmpWithExt);
            $it = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it as $entry) {
                $rel = str_replace('\\', '/', (string) $it->getSubPathName());
                if (str_contains($rel, '..') || str_starts_with($rel, '/')) {
                    return ['ok' => false, 'error' => 'Unsafe path detected in archive: ' . $rel];
                }
            }
            $it2 = new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it2 as $entry) {
                $rel = str_replace('\\', '/', (string) $it2->getSubPathName());
                $rel = preg_replace('#^\./+#', '', $rel);
                if ($rel === '' || $rel === '.') {
                    continue;
                }
                $target = $tmpStage . '/' . $rel;
                if ($entry->isDir()) {
                    if (!is_dir($target)) {
                        mkdir($target, 0775, true);
                    }
                } else {
                    $parent = dirname($target);
                    if (!is_dir($parent)) {
                        mkdir($parent, 0775, true);
                    }
                    copy($entry->getPathName(), $target);
                }
            }

            $pkgRoot = $tmpStage;
            if (!is_file($pkgRoot . '/manifest.json')) {
                $entries = array_values(array_diff(scandir($tmpStage) ?: [], ['.', '..']));
                if (count($entries) === 1 && is_dir($tmpStage . '/' . $entries[0]) && is_file($tmpStage . '/' . $entries[0] . '/manifest.json')) {
                    $pkgRoot = $tmpStage . '/' . $entries[0];
                }
            }
            if (!is_file($pkgRoot . '/manifest.json')) {
                return ['ok' => false, 'error' => 'manifest.json missing at archive root.'];
            }
            $manifestRaw = file_get_contents($pkgRoot . '/manifest.json');
            $manifest = json_decode($manifestRaw ?: '', true);
            $id = preg_replace('/[^a-z0-9\-_]/i', '', $manifest['id'] ?? '');
            $type = ($manifest['type'] ?? 'plugin') === 'theme' ? 'themes' : 'plugins';
            if ($id === '') {
                return ['ok' => false, 'error' => 'Invalid manifest id.'];
            }

            return $this->finalizeInstall($pkgRoot, $type, $id, 'phar');
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            $this->rrmdir($tmpStage);
            @unlink($tmpWithExt);
        }
    }

    public function installFromZip(string $zipPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return ['ok' => false, 'error' => 'PHP ZipArchive extension is not enabled. Use .tar or .tar.gz instead.'];
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['ok' => false, 'error' => 'Could not open zip archive.'];
        }

        $manifestRaw = $zip->getFromName('manifest.json');
        if ($manifestRaw === false) {
            $manifestRaw = $zip->getFromName('./manifest.json');
        }
        if ($manifestRaw === false) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = ltrim((string) $zip->getNameIndex($i), './');
                if ($name === 'manifest.json' || preg_match('#^[^/]+/manifest\.json$#', $name)) {
                    $manifestRaw = $zip->getFromIndex($i);
                    break;
                }
            }
        }
        if ($manifestRaw === false) {
            $zip->close();
            return ['ok' => false, 'error' => 'manifest.json missing at zip root.'];
        }

        $manifest = json_decode($manifestRaw, true);
        $id = preg_replace('/[^a-z0-9\-_]/i', '', $manifest['id'] ?? '');
        $type = ($manifest['type'] ?? 'plugin') === 'theme' ? 'themes' : 'plugins';
        if ($id === '') {
            $zip->close();
            return ['ok' => false, 'error' => 'Invalid manifest id.'];
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = (string) $zip->getNameIndex($i);
            if (str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_starts_with($entryName, '\\') || preg_match('/^[a-zA-Z]:/', $entryName)) {
                $zip->close();
                return ['ok' => false, 'error' => 'Unsafe path detected in zip archive: ' . $entryName];
            }
        }

        $tmpStage = sys_get_temp_dir() . '/fusion_stage_' . bin2hex(random_bytes(8));
        mkdir($tmpStage, 0775, true);
        try {
            $zip->extractTo($tmpStage);
            $zip->close();
            return $this->finalizeInstall($tmpStage, $type, $id, 'zip');
        } finally {
            $this->rrmdir($tmpStage);
        }
    }

    private function finalizeInstall(string $stageDir, string $type, string $id, string $format): array
    {
        $target = \BASE_PATH . "/installer/{$type}/{$id}";
        $isUpdate = is_dir($target);

        if ($isUpdate) {
            $this->rrmdir($target);
        }
        if (!is_dir($target)) {
            mkdir($target, 0775, true);
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($stageDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = ltrim(str_replace($stageDir, '', $item->getPathname()), '/\\');
            $dest = $target . '/' . $rel;
            if ($item->isDir()) {
                if (!is_dir($dest)) {
                    mkdir($dest, 0775, true);
                }
            } else {
                $parent = dirname($dest);
                if (!is_dir($parent)) {
                    mkdir($parent, 0775, true);
                }
                copy($item->getPathname(), $dest);
            }
        }

        $isActive = $type === 'plugins'
            ? in_array($id, $this->registry['plugins'], true)
            : ($this->registry['active_theme'] === $id);

        if ($isActive) {
            $this->rrmdir(\BASE_PATH . "/public/assets/{$type}/{$id}");
            $this->syncAssets($type, $id, $target);
            if ($type === 'plugins' && is_file($target . '/migrations.sql')) {
                $sql = file_get_contents($target . '/migrations.sql');
                if ($sql !== false && trim($sql) !== '') {
                    PluginDB::get($id)->exec($sql);
                }
            }
        }

        return ['ok' => true, 'id' => $id, 'type' => $type, 'format' => $format, 'updated' => $isUpdate];
    }

    /**
     * Discover all pure-PHP test suites bundled by installed plugins and themes.
     *
     * @return array<int, array{scope: string, module: string, path: string}>
     */
    public function discoverTests(): array
    {
        $found = [];

        // 1. Installed base_app bundled tests (extracted from its .zip/.tar/.tar.gz into app/tests/)
        $baseFiles = glob(\BASE_PATH . '/app/tests/test_*.php') ?: [];
        sort($baseFiles);
        if ($baseFiles !== []) {
            $baseId = 'base_app';
            if (is_file($this->registryFile)) {
                $reg = json_decode((string) file_get_contents($this->registryFile), true);
                if (!empty($reg['base_app']['id'])) {
                    $baseId = preg_replace('/[^a-z0-9\-_]/i', '', (string) $reg['base_app']['id']) ?: 'base_app';
                }
            }
            foreach ($baseFiles as $bf) {
                $found[] = [
                    'scope'  => 'base_app',
                    'module' => $baseId,
                    'path'   => $bf,
                ];
            }
        }

        // 2. Installed plugins and themes bundled tests (extracted from their .zip/.tar/.tar.gz)
        foreach (['plugins', 'themes'] as $type) {
            foreach ($this->discover($type) as $ext) {
                $slug = (string) ($ext['id'] ?? basename((string) ($ext['_path'] ?? '')));
                foreach (($ext['test_files'] ?? []) as $tf) {
                    $found[] = [
                        'scope'  => $type,
                        'module' => $slug,
                        'path'   => $tf,
                    ];
                }
            }
        }
        return $found;
    }

    private function syncAssets(string $type, string $id, string $sourceDir): void
    {
        $dest = \BASE_PATH . "/public/assets/{$type}/{$id}";
        $assetDir = $sourceDir . '/assets';

        if (is_dir($assetDir)) {
            if (!is_dir($dest)) {
                mkdir($dest, 0775, true);
            }
            foreach (scandir($assetDir) as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }
                if (is_file("{$assetDir}/{$file}")) {
                    copy("{$assetDir}/{$file}", "{$dest}/{$file}");
                }
            }
        }

        if ($type === 'themes' && is_file("{$sourceDir}/theme.css")) {
            if (!is_dir($dest)) {
                mkdir($dest, 0775, true);
            }
            copy("{$sourceDir}/theme.css", "{$dest}/theme.css");
        }
    }

    private function save(): void
    {
        file_put_contents(
            $this->registryFile,
            json_encode($this->registry, JSON_PRETTY_PRINT)
        );
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
