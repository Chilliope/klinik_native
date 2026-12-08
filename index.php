<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

if (is_logged_in()) {
    redirect('dashboard.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username_input = trim($_POST['username'] ?? '');
    $password_input = $_POST['password'] ?? '';

    if ($username_input === '' || $password_input === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $stmt = mysqli_prepare(
            $conn,
            'SELECT ID_AKUN, ID_ROLE, USERNAME, PASSWORD, NAMA_LENGKAP
             FROM AKUN WHERE USERNAME = ? LIMIT 1'
        );
        mysqli_stmt_bind_param($stmt, 's', $username_input);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $account = mysqli_fetch_assoc($result);

        if ($account && password_verify($password_input, $account['PASSWORD'])) {
            session_regenerate_id(true);
            $_SESSION['id_akun'] = (int) $account['ID_AKUN'];
            $_SESSION['id_role'] = (int) $account['ID_ROLE'];
            $_SESSION['username'] = $account['USERNAME'];
            $_SESSION['nama_lengkap'] = $account['NAMA_LENGKAP'];
            redirect('dashboard.php');
        }

        $error = 'Username atau password tidak sesuai.';
        mysqli_stmt_close($stmt);
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | Klinik Sehat Sentosa</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="flex min-h-screen items-center justify-center bg-slate-100 px-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-8 shadow-xl">
        <div class="mb-8">
            <p class="text-sm font-semibold text-teal-700">KLINIK SEHAT SENTOSA</p>
            <h1 class="mt-2 text-2xl font-bold text-slate-900">Masuk ke sistem</h1>
            <p class="mt-2 text-sm text-slate-500">Gunakan akun yang telah terdaftar.</p>
        </div>

        <?php if ($error !== ''): ?>
            <div class="mb-4 rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" class="space-y-5">
            <div>
                <label for="username" class="mb-2 block text-sm font-medium">Username</label>
                <input id="username" name="username" type="text" required autocomplete="username"
                    class="w-full rounded-lg border border-slate-300 px-4 py-3 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100">
            </div>
            <div>
                <label for="password" class="mb-2 block text-sm font-medium">Password</label>
                <input id="password" name="password" type="password" required autocomplete="current-password"
                    class="w-full rounded-lg border border-slate-300 px-4 py-3 outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100">
            </div>
            <button type="submit" class="w-full rounded-lg bg-teal-700 px-4 py-3 font-semibold text-white hover:bg-teal-800">
                Login
            </button>
        </form>
        <p class="mt-6 text-xs leading-5 text-slate-400">Akun harus dibuat melalui data AKUN dengan password yang disimpan menggunakan password_hash().</p>
    </div>
</body>
</html>
