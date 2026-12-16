<?php
require_once __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();

$baseUrl = trim($_ENV['BASE_URL'] ?? '');
if ($baseUrl === '') {
    $scriptName = str_replace('\\\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/');
    $projectRoot = dirname(dirname($scriptName));
    $baseUrl = ($projectRoot === '/' || $projectRoot === '.') ? '/' : rtrim($projectRoot, '/') . '/';
} else {
    $baseUrl = rtrim($baseUrl, '/') . '/';
}

if (!defined('BASE_URL')) {
    define('BASE_URL', $baseUrl);
}
