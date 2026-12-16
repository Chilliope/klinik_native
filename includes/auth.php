<?php
/*
 * Autentikasi dan otorisasi berbasis nama role dari tabel ROLE.
 * Role yang dikenali: Pendaftaran, Dokter, Administrator, Kasir.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../config/app.php';

function get_current_role_name() {
    static $role_name = null;

    if ($role_name !== null) {
        return $role_name;
    }

    if (!isset($_SESSION['id_role'])) {
        return null;
    }

    global $conn;
    $role_id = (int) $_SESSION['id_role'];
    $stmt = mysqli_prepare($conn, 'SELECT NAMA_ROLE FROM ROLE WHERE ID_ROLE = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }

    mysqli_stmt_bind_param($stmt, 'i', $role_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = $result ? mysqli_fetch_assoc($result) : null;
    mysqli_stmt_close($stmt);

    $role_name = $row['NAMA_ROLE'] ?? null;
    return $role_name;
}

function normalize_role_name($role_name) {
    $normalized = strtolower(trim((string) $role_name));
    $normalized = preg_replace('/\\s+/', ' ', $normalized);

    $aliases = [
        'admin' => 'administrator',
        'administrator' => 'administrator',
        'pendaftaran' => 'pendaftaran',
        'petugas pendaftaran' => 'pendaftaran',
        'dokter' => 'dokter',
        'kasir' => 'kasir',
    ];

    return $aliases[$normalized] ?? $normalized;
}

function current_user_role() {
    return normalize_role_name(get_current_role_name());
}

function require_role($allowed_roles) {
    require_login();

    $current_role = current_user_role();
    $allowed_roles = array_map('normalize_role_name', $allowed_roles);

    // Administrator dapat mengakses seluruh modul selama masa pengembangan.
    if ($current_role === 'administrator') {
        return;
    }

    if ($current_role === null || !in_array($current_role, $allowed_roles, true)) {
        http_response_code(403);
        $page_title = 'Akses Ditolak';
        require_once __DIR__ . '/header.php';
        echo '<main class="flex-1 p-8"><div class="mx-auto max-w-xl rounded-xl border border-rose-200 bg-white p-8 text-center shadow-sm"><h1 class="text-xl font-bold text-rose-700">403 - Akses Ditolak</h1><p class="mt-2 text-sm text-slate-600">Akun Anda tidak memiliki izin untuk membuka halaman ini.</p><a href="' . e(defined('BASE_URL') ? BASE_URL . 'dashboard.php' : '../dashboard.php') . '" class="mt-5 inline-block rounded-lg bg-teal-700 px-4 py-2 text-white">Kembali ke Dashboard</a></div></main>';
        require_once __DIR__ . '/footer.php';
        exit;
    }
}
