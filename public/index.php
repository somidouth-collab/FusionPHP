<?php

define("BASE_PATH", dirname(__DIR__));

$reqPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if (PHP_SAPI === 'cli-server' && $reqPath !== '/' && is_file(__DIR__ . $reqPath)) {
    return false;
}
if ($reqPath === '/installer' || !is_file(BASE_PATH . "/app/home/HomeController.php")) {
    require BASE_PATH . "/installer/index.php";
    exit;
}

require_once BASE_PATH . "/fusionphp/core/ErrorHandler.php";
\Fusion\Core\ErrorHandler::register(false);

require BASE_PATH . "/app/config.php";
$dev = config("app.debug");
\Fusion\Core\ErrorHandler::setDebug($dev);

require_once BASE_PATH . "/fusionphp/core/PhpCache.php";
require_once BASE_PATH . "/fusionphp/core/Autoloader.php";
\Fusion\Core\Autoloader::register($dev);

require_once BASE_PATH . "/fusionphp/core/Debugger.php";
\Fusion\Core\Debugger::boot($dev);

require_once BASE_PATH . "/fusionphp/helpers/view.php";

require_once BASE_PATH . "/installer/PluginDB.php";
require_once BASE_PATH . "/installer/HookBus.php";
require_once BASE_PATH . "/installer/ExtensionManager.php";
(new \Installer\ExtensionManager())->bootEnabled();

(new \Fusion\Core\Router($dev))->dispatch();