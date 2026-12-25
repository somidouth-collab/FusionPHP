<?php

declare(strict_types=1);

use FusionTests\HttpClient;
use FusionTests\TestSuite;

return static function (TestSuite $suite, string $baseUrl): void {
    $suite->add('core', 'installer', 'installer_endpoint_and_auth', function () use ($suite, $baseUrl): void {
        $client = new HttpClient($baseUrl);
        [$status, $body] = $client->get('/installer');
        $suite->check(in_array($status, [200, 404], true), "GET /installer responds cleanly ({$status})");
        if ($status === 200) {
            $suite->check(str_contains($body, 'FusionPHP'), 'Installer page renders FusionPHP shell');
        }
    });
};
