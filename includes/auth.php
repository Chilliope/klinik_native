<?php
/*
 * Proteksi halaman dan pemeriksaan hak akses.
 * ID role perlu disesuaikan dengan data ROLE di database.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../config/app.php';

function require_role($allowed_roles) {
    require_login();

    $current_role = $_SESSION['id_role'] ?? null;
    if (!in_array((int) $current_role, $allowed_roles, true)) {
        http_response_code(403);
        exit('403 - Anda tidak memiliki hak akses ke halaman ini.');
    }
}
