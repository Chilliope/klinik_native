<?php
require_once __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();

$baseUrl = rtrim($_ENV['BASE_URL'] ?? '/', '/') . '/';
if ($baseUrl === '//') {
    $baseUrl = '/';
}
if (!defined('BASE_URL')) {
    define('BASE_URL', $baseUrl);
}
