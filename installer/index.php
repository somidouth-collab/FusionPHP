<?php

declare(strict_types=1);

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
$basePath = BASE_PATH;

require_once $basePath . '/fusionphp/core/ErrorHandler.php';
require_once $basePath . '/fusionphp/core/HttpException.php';
\Fusion\Core\ErrorHandler::register(false);

require_once $basePath . '/app/config.php';
\Fusion\Core\ErrorHandler::setDebug((bool)config('app.debug', false));
require_once $basePath . '/fusionphp/core/PhpCache.php';
require_once $basePath . '/fusionphp/core/Template.php';
require_once $basePath . '/fusionphp/core/Session.php';
require_once $basePath . '/installer/PluginDB.php';
require_once $basePath . '/installer/HookBus.php';
require_once $basePath . '/installer/ExtensionManager.php';
require_once $basePath . '/installer/BaseInstaller.php';

$manager   = new \Installer\ExtensionManager();
$installer = new \BaseInstaller($basePath);
\Fusion\Core\Session::start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_token'];
$baseInstalled = is_file($basePath . '/app/home/HomeController.php');
$hasAdminPanel = is_file($basePath . '/app/admin/AdminController.php');
$adminAuthed   = !empty($_SESSION['fb_admin_authed']) && (($_SESSION['fb_admin_role'] ?? 'admin') === 'admin');
if ($baseInstalled && $hasAdminPanel && !$adminAuthed) {
    throw new \Fusion\Core\HttpException(404, 'Not Found');
}
function verifyInstallerPassword(string $input): bool {
    $authFile = BASE_PATH . '/storage/plugins/installer_auth.json';
    if (is_file($authFile)) {
        $data = json_decode((string)file_get_contents($authFile), true);
        if (!empty($data['hash']) && is_string($data['hash'])) {
            return password_verify($input, $data['hash']);
        }
    }
    $envPass = getenv('FUSION_INSTALLER_PASS');
    $fallback = ($envPass !== false && $envPass !== '') ? $envPass : 'admin1234';
    return hash_equals($fallback, $input);
}
$isUnlocked    = !empty($_SESSION['fusion_installer_unlocked']);
$message       = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = trim((string)($_POST['id'] ?? ''));

    try {
        $postedToken = (string) ($_POST['csrf_token'] ?? '');
        if ($postedToken === '' || !hash_equals($csrfToken, $postedToken)) {
            throw new RuntimeException('Invalid CSRF token. Please reload the page and try again.');
        }
        if ($action === 'installer_login') {
            $pass = (string)($_POST['password'] ?? '');
            if (!verifyInstallerPassword($pass)) {
                throw new RuntimeException('Incorrect installer password.');
            }
            session_regenerate_id(true);
            $_SESSION['fusion_installer_unlocked'] = true;
            $isUnlocked = true;
            $message = 'Installer unlocked.';
        } elseif ($action === 'installer_logout') {
            unset($_SESSION['fusion_installer_unlocked']);
            $isUnlocked = false;
            $message = 'Installer locked.';
        } elseif (!$isUnlocked) {
            throw new RuntimeException('Installer is locked. Please log in first.');
        } else {
            switch ($action) {
            case 'change_installer_password':
                $current = (string)($_POST['current_password'] ?? '');
                $next    = (string)($_POST['new_password'] ?? '');
                $confirm = (string)($_POST['confirm_password'] ?? '');
                if (!verifyInstallerPassword($current)) {
                    throw new RuntimeException('Current installer password is incorrect.');
                }
                if (strlen($next) < 6) {
                    throw new RuntimeException('New password must be at least 6 characters.');
                }
                if (!hash_equals($next, $confirm)) {
                    throw new RuntimeException('New password and confirmation do not match.');
                }
                $authDir = $basePath . '/storage/plugins';
                if (!is_dir($authDir)) {
                    mkdir($authDir, 0775, true);
                }
                file_put_contents(
                    $authDir . '/installer_auth.json',
                    json_encode(['hash' => password_hash($next, PASSWORD_DEFAULT), 'updated_at' => date('c')], JSON_PRETTY_PRINT)
                );
                $message = 'Installer password updated.';
                break;
            case 'install_base':
                if (empty($_FILES['app_zip']['tmp_name'])) {
                    throw new RuntimeException('Please choose a .zip file for the base app.');
                }
                $info = $installer->installFromZip(
                    $_FILES['app_zip']['tmp_name'],
                    $_FILES['app_zip']['name'] ?? 'app.zip'
                );
                $count   = count($info['files']);
                $message = "Installed '{$info['name']}' v{$info['version']} ({$count} files recorded for clean uninstall).";
                break;
            case 'remove_base':
                if (($_POST['confirm_remove'] ?? '') !== 'yes') {
                    throw new RuntimeException('Please check the confirmation box before removing the base app.');
                }
                $installer->remove();
                $message = 'Base application removed cleanly (recorded files and database deleted).';
                break;
            case 'set_theme':
                $manager->setTheme($id !== '' ? $id : null);
                $message = $id !== '' ? "Theme '{$id}' activated." : 'Theme deactivated.';
                break;
            case 'enable_plugin':
                $manager->enablePlugin($id);
                $message = "Plugin '{$id}' enabled.";
                break;
            case 'disable_plugin':
                $manager->disablePlugin($id);
                $message = "Plugin '{$id}' disabled.";
                break;
            case 'uninstall_plugin':
                if (!$manager->uninstallPlugin($id)) {
                    throw new RuntimeException("Plugin '{$id}' not found.");
                }
                $message = "Plugin '{$id}' uninstalled cleanly (files, assets, and plugin DB removed).";
                break;
            case 'uninstall_theme':
                if (!$manager->uninstallTheme($id)) {
                    throw new RuntimeException("Theme '{$id}' not found.");
                }
                $message = "Theme '{$id}' uninstalled cleanly (files and assets removed).";
                break;
            case 'install':
                if (!empty($_FILES['package']['tmp_name'])) {
                    $res = $manager->installFromArchive($_FILES['package']['tmp_name'], (string)($_FILES['package']['name'] ?? ''));
                    $verb = !empty($res['updated']) ? 'Updated' : 'Installed';
                    $message = $res['ok']
                        ? "{$verb} {$res['type']}/{$res['id']} ({$res['format']})."
                        : 'Install failed: ' . ($res['error'] ?? 'unknown error');
                }
                break;
            }
        }
    } catch (Throwable $e) {
        $message = 'Error: ' . $e->getMessage();
    }
}

$registryPath = $basePath . '/storage/plugins/registry.json';
$registry     = is_file($registryPath) ? (json_decode((string)file_get_contents($registryPath), true) ?: []) : [];
$activeTheme  = $registry['active_theme'] ?? null;
$themeCss     = $activeTheme ? "/assets/themes/{$activeTheme}/theme.css" : null;
if ($themeCss && !file_exists($basePath . '/public' . $themeCss)) {
    $themeCss = null;
}

$html = \Fusion\Core\Template::render($basePath . '/installer/views/index.fpf', [
    'isUnlocked'    => $isUnlocked,
    'showInstaller' => $isUnlocked,
    'title'       => 'FusionPHP Installer',
    'csrfToken'   => $csrfToken,
    'message'     => $message,
    'baseApp'     => $installer->status(),
    'themes'      => $manager->discover('themes'),
    'plugins'     => $manager->discover('plugins'),
    'activeTheme' => $activeTheme,
    'themeCss'    => $themeCss,
]);
if (str_contains($html, 'fb-theme-toggle')) {
    $headScript = '<script>(function(){try{var m=localStorage.getItem("fb_theme_mode");if(m==="dark"||m==="light"){document.documentElement.setAttribute("data-theme",m);}}catch(e){}})();</script>';
    $bodyScript = '<script>(function(){try{var t=document.getElementById("fb-theme-toggle");if(!t)return;var lbl=t.querySelector(".theme-toggle-label-text");function cur(){var a=document.documentElement.getAttribute("data-theme");if(a==="dark"||a==="light")return a;return window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";}function sync(mode){document.documentElement.setAttribute("data-theme",mode);t.setAttribute("aria-pressed",mode==="dark"?"true":"false");t.classList.toggle("is-dark",mode==="dark");if(lbl)lbl.textContent=mode==="dark"?"Dark":"Light";}sync(cur());t.addEventListener("click",function(){var next=cur()==="dark"?"light":"dark";try{localStorage.setItem("fb_theme_mode",next);}catch(e){}sync(next);});}catch(e){}})();</script>';
    $html = str_replace('</head>', $headScript . "\n</head>", $html);
    $html = str_replace('</body>', $bodyScript . "\n</body>", $html);
}
echo $html;
