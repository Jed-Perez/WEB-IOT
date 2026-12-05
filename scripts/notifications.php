<?php
declare(strict_types=1);

// Hostinger PHP cron entry point. Schedule this file by filesystem path.
// Never expose a public URL that triggers delivery.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$argv = [dirname(__DIR__) . '/spark', 'greenpulse:notifications'];
$argc = count($argv);
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = $argc;
require $argv[0];
