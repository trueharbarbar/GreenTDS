<?php

declare(strict_types=1);

/**
 * GreenTDS Management API v1 — front controller.
 *
 * The whole API is served from this single entry point. See docs/ru/management-api.md
 * (or docs/en/management-api.md) for setup, authentication and the endpoint reference.
 */

use GreenTds\ManagementApi\Kernel;

require_once __DIR__ . '/src/bootstrap.php';

$kernel = Kernel::boot(__DIR__, dirname(__DIR__, 2));
if (!$kernel->authenticate($_SERVER, $_FILES, $_POST)) {
    return;
}

// The tracker declares its globals ($cloSettings, $db) at file scope, so its
// files have to be included from here rather than from inside a method.
require_once __DIR__ . '/../../settings.php';
require_once __DIR__ . '/../../paths.php';

$trackerFiles = $kernel->trackerFiles(get_admin_dir());
if ($trackerFiles === null) {
    return;
}
foreach ($trackerFiles as $trackerFile) {
    require_once $trackerFile;
}

$kernel->dispatch($db, $cloSettings, get_admin_dir());
