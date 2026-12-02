<?php

declare(strict_types=1);

/**
 * GreenTDS Management API — class autoloader.
 *
 * Maps the GreenTds\ManagementApi namespace onto this directory (PSR-4).
 * The file only registers the autoloader and produces no output.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'GreenTds\\ManagementApi\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__ . DIRECTORY_SEPARATOR . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
