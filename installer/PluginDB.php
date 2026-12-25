<?php

namespace Installer;

final class PluginDB
{
    private static array $connections = [];

    public static function get(string $pluginId): \PDO
    {
        if (!isset(self::$connections[$pluginId])) {
            $safeId = preg_replace('/[^a-z0-9\-_]/i', '', $pluginId);
            $dir = \BASE_PATH . '/storage/plugins';
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $pdo = new \PDO("sqlite:{$dir}/{$safeId}.sqlite");
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
            $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
            self::$connections[$pluginId] = $pdo;
        }
        return self::$connections[$pluginId];
    }
}
