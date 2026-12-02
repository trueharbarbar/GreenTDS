<?php

// Router for the PHP built-in server used by ManagementApiHttpTest. It reproduces
// the web server rule that sends everything under /api/v1/ to the front controller.
$root = getenv('GTDS_TEST_ROOT');
if (!is_string($root) || !is_dir($root)) {
    http_response_code(500);
    exit('GTDS_TEST_ROOT is not set');
}

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (preg_match('#^/api/v1(/|$)#', $path) === 1) {
    $_SERVER['SCRIPT_FILENAME'] = $root . '/api/v1/index.php';
    require $_SERVER['SCRIPT_FILENAME'];
    return true;
}

http_response_code(404);
echo 'Not Found';
return true;
