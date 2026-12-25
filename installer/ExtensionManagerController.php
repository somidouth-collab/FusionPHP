<?php

namespace Installer;
require_once __DIR__ . '/BaseInstaller.php';

use Fusion\Core\Controller;

require_once __DIR__ . '/PluginDB.php';
require_once __DIR__ . '/HookBus.php';
require_once __DIR__ . '/ExtensionManager.php';

final class ExtensionManagerController extends Controller
{
    protected function views(): array
    {
        return [
            'index' => [
                'aliases' => ['extensions'],
                'methods' => ['GET', 'POST'],
                'handlers' => ['GET' => 'index', 'POST' => 'handleAction'],
            ],
        ];
    }

    public function index(): void
    {
        $em = new ExtensionManager();
        $em->bootEnabled();

        $plugins = [];
        foreach ($em->discover('plugins') as $p) {
            $enabled = !empty($p['_enabled']);
            $plugins[] = [
                'id' => $p['id'],
                'name' => $p['name'] ?? $p['id'],
                'version' => $p['version'] ?? '1.0.0',
                'description' => $p['description'] ?? '',
                'active' => $enabled,
                'next_action' => $enabled ? 'disable_plugin' : 'enable_plugin',
                'next_label' => $enabled ? 'Disable' : 'Enable',
            ];
        }

        $themes = [];
        foreach ($em->discover('themes') as $t) {
            $enabled = !empty($t['_enabled']);
            $themes[] = [
                'id' => $t['id'],
                'name' => $t['name'] ?? $t['id'],
                'version' => $t['version'] ?? '1.0.0',
                'description' => $t['description'] ?? '',
                'active' => $enabled,
                'next_id' => $enabled ? '' : $t['id'],
                'next_label' => $enabled ? 'Deactivate' : 'Activate',
            ];
        }

        $sidebarLinks = [];
        $rawSidebar = HookBus::render('ui.sidebar');
        if ($rawSidebar !== '' && preg_match_all('/<a[^>]+href="([^"]+)"[^>]*>([^<]+)<\/a>/i', $rawSidebar, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $sidebarLinks[] = ['href' => $m[1], 'label' => $m[2]];
            }
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        $this->view('index', [
            'csrfToken' => (string) $_SESSION['csrf_token'],
            'baseApp' => (new \BaseInstaller(\BASE_PATH))->status(),
            'themeCss' => (function() { $f = \BASE_PATH . '/storage/plugins/registry.json'; if (!is_file($f)) return ''; $r = json_decode(file_get_contents($f), true); $t = $r['active_theme'] ?? null; return $t ? '/assets/themes/' . $t . '/theme.css' : ''; })(),
            'title' => 'Extensions Manager',
            'plugins' => $plugins,
            'themes' => $themes,
            'sidebarLinks' => $sidebarLinks,
            'message' => $_GET['msg'] ?? '',
        ]);
    }

    public function handleAction(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
        $postedToken  = (string) ($_POST['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            header('Location: /extensions?msg=' . urlencode('Invalid CSRF token.'));
            exit;
        }
        $em = new ExtensionManager();
        $action = $_POST['action'] ?? '';
        $id = preg_replace('/[^a-z0-9\-_]/i', '', $_POST['id'] ?? '');
        $msg = 'Done.';

        if ($action === 'enable_plugin' && $id !== '') {
            $msg = $em->enablePlugin($id) ? "Enabled plugin: {$id}" : "Plugin not found: {$id}";
        } elseif ($action === 'disable_plugin' && $id !== '') {
            $em->disablePlugin($id);
            $msg = "Disabled plugin: {$id}";
        } elseif ($action === 'install_base') {
            if (empty($_FILES['app_zip']['tmp_name'])) {
                header('Location: /extensions?msg=' . urlencode('Please choose a .zip file for the base app.'));
                exit;
            }
            $info = (new \BaseInstaller(\BASE_PATH))->installFromZip(
                $_FILES['app_zip']['tmp_name'],
                $_FILES['app_zip']['name'] ?? 'app.zip'
            );
            header('Location: /extensions?msg=' . urlencode("Installed '{$info['name']}' v{$info['version']}."));
            exit;
        }
        if ($action === 'set_theme') {
            $em->setTheme($id !== '' ? $id : null);
            $msg = $id !== '' ? "Active theme: {$id}" : 'Theme cleared.';
        } elseif ($action === 'upload' && isset($_FILES['package']) && $_FILES['package']['error'] === UPLOAD_ERR_OK) {
            $origName = basename($_FILES['package']['name']);
            $tmpPath = sys_get_temp_dir() . '/' . uniqid('ext_', true) . '_' . $origName;
            move_uploaded_file($_FILES['package']['tmp_name'], $tmpPath);
            $res = $em->installFromArchive($tmpPath);
            @unlink($tmpPath);
            $msg = $res['ok']
                ? "Installed {$res['type']}/{$res['id']} ({$res['format']})"
                : "Install failed: {$res['error']}";
        }

        header('Location: /extensions?msg=' . urlencode($msg));
        exit;
    }
}
