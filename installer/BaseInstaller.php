<?php

declare(strict_types=1);

final class BaseInstaller
{
    private string $registryPath;
    private string $dbPath;

    public function __construct(private string $basePath)
    {
        $this->registryPath = $basePath . '/storage/plugins/registry.json';
        $this->dbPath       = $basePath . '/storage/app.sqlite';
    }

    public function status(): ?array
    {
        if (!is_file($this->registryPath)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($this->registryPath), true);
        return is_array($data['base_app'] ?? null) ? $data['base_app'] : null;
    }

    public function installFromZip(string $zipPath, string $originalName = 'app.zip'): array
    {
        $tmpDir = sys_get_temp_dir() . '/fusion_app_' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0775, true);

        $lower = strtolower($originalName !== '' ? $originalName : $zipPath);
        $isTar = str_ends_with($lower, '.tar') || str_ends_with($lower, '.tar.gz') || str_ends_with($lower, '.tgz');

        try {
            if ($isTar) {
                if (!class_exists('PharData')) {
                    throw new RuntimeException('PHP PharData extension is required for .tar/.tar.gz archives.');
                }
                $phar = new PharData($zipPath);
                foreach (new RecursiveIteratorIterator($phar) as $entry) {
                    $entryName = str_replace($phar->getPathName() . '/', '', $entry->getPathName());
                    if (str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_starts_with($entryName, '\\')) {
                        throw new RuntimeException('Unsafe path detected in archive: ' . $entryName);
                    }
                }
                $phar->extractTo($tmpDir, null, true);
            } else {
                if (class_exists('ZipArchive')) {
                    $zip = new ZipArchive();
                    if ($zip->open($zipPath) !== true) {
                        throw new RuntimeException('Could not open zip archive: ' . $originalName);
                    }
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $entryName = (string) $zip->getNameIndex($i);
                        if (str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_starts_with($entryName, '\\') || preg_match('/^[a-zA-Z]:/', $entryName)) {
                            $zip->close();
                            throw new RuntimeException('Unsafe path detected in zip archive: ' . $entryName);
                        }
                    }
                    $zip->extractTo($tmpDir);
                    $zip->close();
                } else {
                    $this->extractZipPurePhp($zipPath, $tmpDir, $originalName);
                }
            }

            // Support zip files wrapped in a single root folder
            $root    = $tmpDir;
            $entries = array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..']));
            if (count($entries) === 1 && is_dir($tmpDir . '/' . $entries[0])) {
                $root = $tmpDir . '/' . $entries[0];
            }

            // Read optional manifest.json for app metadata
            $manifest = [];
            if (is_file($root . '/manifest.json')) {
                $decoded = json_decode((string) file_get_contents($root . '/manifest.json'), true);
                if (is_array($decoded)) {
                    $manifest = $decoded;
                }
            }

            $installedFiles = [];
            $createdDirs    = [];

            // Copy files from package into app/ (skipping manifest.json at root)
            $protected = [
                'app/config.php',
                'app/AppMiddleware.php',
                'app/layouts/main.fpf',
            ];

            $sourceApp = is_dir($root . '/app') ? $root . '/app' : $root;
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($sourceApp, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($it as $item) {
                $relPath = ltrim(str_replace($sourceApp, '', $item->getPathname()), '/\\');
                if ($relPath === '' || $relPath === 'manifest.json') {
                    continue;
                }

                $targetRel = 'app/' . str_replace('\\', '/', $relPath);
                if (in_array($targetRel, $protected, true)) {
                    continue;
                }

                $targetAbs = $this->basePath . '/' . $targetRel;

                if ($item->isDir()) {
                    if (!is_dir($targetAbs)) {
                        mkdir($targetAbs, 0775, true);
                        $createdDirs[] = $targetRel;
                    }
                } else {
                    $parent = dirname($targetAbs);
                    if (!is_dir($parent)) {
                        mkdir($parent, 0775, true);
                        $createdDirs[] = ltrim(str_replace($this->basePath, '', $parent), '/\\');
                    }
                    copy($item->getPathname(), $targetAbs);
                    $installedFiles[] = $targetRel;
                }
            }

            // Copy optional bundled tests/ from package into app/tests/ (recorded in $installedFiles for clean remove)
            $sourceTests = $root . '/tests';
            if (is_dir($sourceTests)) {
                $tit = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($sourceTests, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($tit as $item) {
                    $relPath   = ltrim(str_replace($sourceTests, '', $item->getPathname()), '/\\');
                    $targetRel = 'app/tests/' . str_replace('\\', '/', $relPath);
                    $targetAbs = $this->basePath . '/' . $targetRel;

                    if ($item->isDir()) {
                        if (!is_dir($targetAbs)) {
                            mkdir($targetAbs, 0775, true);
                            $createdDirs[] = $targetRel;
                        }
                    } else {
                        $parent = dirname($targetAbs);
                        if (!is_dir($parent)) {
                            mkdir($parent, 0775, true);
                            $createdDirs[] = ltrim(str_replace($this->basePath, '', $parent), '/\\');
                        }
                        copy($item->getPathname(), $targetAbs);
                        $installedFiles[] = $targetRel;
                    }
                }
            }

            // Copy optional public/assets/ from package
            $sourceAssets = $root . '/public/assets';
            if (is_dir($sourceAssets)) {
                $ait = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($sourceAssets, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($ait as $item) {
                    $relPath   = ltrim(str_replace($sourceAssets, '', $item->getPathname()), '/\\');
                    $targetRel = 'public/assets/' . str_replace('\\', '/', $relPath);
                    $targetAbs = $this->basePath . '/' . $targetRel;

                    if ($item->isDir()) {
                        if (!is_dir($targetAbs)) {
                            mkdir($targetAbs, 0775, true);
                            $createdDirs[] = $targetRel;
                        }
                    } else {
                        $parent = dirname($targetAbs);
                        if (!is_dir($parent)) {
                            mkdir($parent, 0775, true);
                            $createdDirs[] = ltrim(str_replace($this->basePath, '', $parent), '/\\');
                        }
                        copy($item->getPathname(), $targetAbs);
                        $installedFiles[] = $targetRel;
                    }
                }
            }

            // Ensure storage/app.sqlite exists
            $dbDir = dirname($this->dbPath);
            if (!is_dir($dbDir)) {
                mkdir($dbDir, 0775, true);
            }
            $pdo = new PDO('sqlite:' . $this->dbPath);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            if (is_file($root . '/migrations.sql')) {
                $pdo->exec((string) file_get_contents($root . '/migrations.sql'));
            }

            $record = [
                'id'           => $manifest['id'] ?? pathinfo($originalName, PATHINFO_FILENAME),
                'name'         => $manifest['name'] ?? pathinfo($originalName, PATHINFO_FILENAME),
                'version'      => $manifest['version'] ?? '1.0.0',
                'db'           => 'storage/app.sqlite',
                'installed_at' => date('c'),
                'files'        => array_values(array_unique($installedFiles)),
                'dirs'         => array_values(array_unique($createdDirs)),
            ];

            $this->saveRegistry($record);
            return $record;
        } finally {
            $this->rrmdir($tmpDir);
        }
    }

    public function remove(): void
    {
        $record = $this->status();
        if ($record === null) {
            return;
        }

        // Remove recorded files
        foreach ($record['files'] ?? [] as $relFile) {
            $abs = $this->basePath . '/' . ltrim($relFile, '/\\');
            if (is_file($abs)) {
                unlink($abs);
            }
        }

        // Remove recorded empty directories deepest-first, plus empty app/home and app/admin
        $dirs = array_unique(array_merge($record['dirs'] ?? [], ['app/home', 'app/admin', 'app/tests']));
        usort($dirs, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($dirs as $relDir) {
            $abs = $this->basePath . '/' . ltrim($relDir, '/\\');
            if (is_dir($abs) && count(array_diff(scandir($abs) ?: [], ['.', '..'])) === 0) {
                rmdir($abs);
            }
        }

        if (is_file($this->dbPath)) {
            unlink($this->dbPath);
        }

        // Clear FusionPHP runtime caches without touching plugins or themes
        $cacheDir = $this->basePath . '/storage/cache';
        foreach (['urlmap.php', 'classmap.php'] as $cacheFile) {
            $path = $cacheDir . '/' . $cacheFile;
            if (is_file($path)) {
                unlink($path);
            }
        }
        $tplCacheDir = $cacheDir . '/templates';
        if (is_dir($tplCacheDir)) {
            foreach (glob($tplCacheDir . '/*') ?: [] as $tplFile) {
                if (is_file($tplFile)) {
                    unlink($tplFile);
                }
            }
        }

        $this->saveRegistry(null);
    }

    private function saveRegistry(?array $baseApp): void
    {
        $dir = dirname($this->registryPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $registry = is_file($this->registryPath)
            ? (json_decode((string) file_get_contents($this->registryPath), true) ?: [])
            : [];

        if ($baseApp === null) {
            unset($registry['base_app']);
        } else {
            $registry['base_app'] = $baseApp;
        }

        file_put_contents(
            $this->registryPath,
            json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
        );
    }

    private function rrmdir(string $dir): void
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

    /**
     * Pure-PHP zero-dependency ZIP extractor fallback when ext-zip is not enabled.
     */
    private function extractZipPurePhp(string $zipPath, string $destDir, string $originalName): void
    {
        $data = @file_get_contents($zipPath);
        if ($data === false || strlen($data) < 22) {
            throw new RuntimeException('Could not open zip archive: ' . $originalName);
        }

        $eocdPos = strrpos($data, "\x50\x4b\x05\x06");
        if ($eocdPos === false || strlen($data) - $eocdPos < 22) {
            throw new RuntimeException('Could not open zip archive: ' . $originalName);
        }

        $eocd = unpack('vdisk/vdiskCd/ventriesDisk/ventriesTotal/VcdSize/VcdOffset/vcommentLen', substr($data, $eocdPos + 4, 18));
        $cdOffset = (int) $eocd['cdOffset'];
        $cdSize   = (int) $eocd['cdSize'];
        $entries  = (int) $eocd['entriesTotal'];

        if ($cdOffset < 0 || $cdOffset + $cdSize > strlen($data)) {
            throw new RuntimeException('Corrupt central directory in zip archive: ' . $originalName);
        }

        $pos = $cdOffset;
        for ($i = 0; $i < $entries; $i++) {
            if ($pos + 46 > strlen($data) || substr($data, $pos, 4) !== "\x50\x4b\x01\x02") {
                throw new RuntimeException('Invalid central directory entry in zip archive: ' . $originalName);
            }

            $hdr = unpack(
                'vverMade/vverNeed/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vinternAttr/VextAttr/VlocalOffset',
                substr($data, $pos + 4, 42)
            );

            $nameLen    = (int) $hdr['nameLen'];
            $extraLen   = (int) $hdr['extraLen'];
            $commentLen = (int) $hdr['commentLen'];
            $entryName  = substr($data, $pos + 46, $nameLen);
            $pos += 46 + $nameLen + $extraLen + $commentLen;

            $norm = str_replace('\\', '/', $entryName);
            if (str_contains($norm, '..') || str_starts_with($norm, '/') || preg_match('/^[a-zA-Z]:/', $norm)) {
                throw new RuntimeException('Unsafe path detected in zip archive: ' . $entryName);
            }

            $cleanRel = preg_replace('#^\./+#', '', $norm);
            if ($cleanRel === '' || $cleanRel === '.') {
                continue;
            }

            $targetPath = $destDir . '/' . rtrim($cleanRel, '/');
            if (str_ends_with($norm, '/')) {
                if (!is_dir($targetPath)) {
                    mkdir($targetPath, 0775, true);
                }
                continue;
            }

            $localOffset = (int) $hdr['localOffset'];
            if ($localOffset + 30 > strlen($data) || substr($data, $localOffset, 4) !== "\x50\x4b\x03\x04") {
                throw new RuntimeException('Invalid local file header in zip archive: ' . $originalName);
            }

            $localHdr   = unpack('vver/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen', substr($data, $localOffset + 4, 26));
            $dataStart  = $localOffset + 30 + (int) $localHdr['nameLen'] + (int) $localHdr['extraLen'];
            $compSize   = (int) $hdr['compSize'];
            $method     = (int) $hdr['method'];
            $compressed = substr($data, $dataStart, $compSize);

            if ($method === 0) {
                $content = $compressed;
            } elseif ($method === 8) {
                $content = @gzinflate($compressed);
                if ($content === false) {
                    throw new RuntimeException('Failed to inflate entry in zip archive: ' . $entryName);
                }
            } else {
                throw new RuntimeException('Unsupported compression method (' . $method . ') in zip archive: ' . $entryName);
            }

            $parentDir = dirname($targetPath);
            if (!is_dir($parentDir)) {
                mkdir($parentDir, 0775, true);
            }
            file_put_contents($targetPath, $content);
        }
    }
}
