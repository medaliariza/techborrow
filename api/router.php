<?php

$requestedPath = $_GET['path'] ?? '';
if (!is_string($requestedPath) || !preg_match('/^[A-Za-z0-9._\/-]+\.php$/D', $requestedPath)) {
    http_response_code(404);
    exit('Not found.');
}

$projectRoot = realpath(__DIR__ . '/..');
$scriptPath = realpath($projectRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $requestedPath));
if (
    $scriptPath === false
    || !is_file($scriptPath)
    || strpos($scriptPath, $projectRoot . DIRECTORY_SEPARATOR) !== 0
) {
    http_response_code(404);
    exit('Not found.');
}

unset($_GET['path'], $_REQUEST['path']);
require $scriptPath;
