<?php

namespace Installer;

final class HookBus
{
    private static array $listeners = [];

    public static function on(string $hook, callable $callback, int $priority = 10): void
    {
        self::$listeners[$hook][$priority][] = $callback;
    }

    public static function trigger(string $hook, mixed $payload = null): array
    {
        if (empty(self::$listeners[$hook])) {
            return [];
        }
        ksort(self::$listeners[$hook]);
        $results = [];
        foreach (self::$listeners[$hook] as $callbacks) {
            foreach ($callbacks as $callback) {
                $results[] = $callback($payload);
            }
        }
        return $results;
    }

    public static function render(string $hook, mixed $payload = null): string
    {
        return implode("\n", array_filter(self::trigger($hook, $payload), 'is_string'));
    }
}
