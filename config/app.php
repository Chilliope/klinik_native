<?php
require_once __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();

$baseUrl = trim($_ENV['BASE_URL'] ?? '');
if ($baseUrl === '') {
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '/';
    $normalizedScriptName = str_replace(chr(92), '/', $scriptName);
    $projectRoot = dirname(dirname($normalizedScriptName));
    $baseUrl = ($projectRoot === '/' || $projectRoot === '.') ? '/' : rtrim($projectRoot, '/') . '/';
} else {
    $baseUrl = rtrim($baseUrl, '/') . '/';
}

if (!defined('BASE_URL')) {
    define('BASE_URL', $baseUrl);
}
