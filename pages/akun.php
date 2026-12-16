<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_role(['administrator']);

$page_title = 'Manajemen akun';
$success = '';
$error = '';

if (empty($_SESSION['csrf_akun'])) {
    $_SESSION['csrf_akun'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_akun'];

function akun_redirect() {
    redirect('akun.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrf_token, $submitted_token)) {
        $error = 'Permintaan tidak valid. Muat ulang halaman dan coba lagi.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'create' || $action === 'update') {
            $id_akun = (int) ($_POST['id_akun'] ?? 0);
            $nama_lengkap = trim($_POST['nama_lengkap'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $id_role = (int) ($_POST['id_role'] ?? 0);
            $password = $_POST['password'] ?? '';

            if ($nama_lengkap === '' || $username === '' || $id_role < 1) {
                $error = 'Nama lengkap, username, dan role wajib diisi.';
            } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username)) {
                $error = 'Username harus 3-50 karakter dan hanya boleh berisi huruf, angka, titik, garis bawah, atau strip.';
            } elseif ($action === 'create' && strlen($password) < 8) {
                $error = 'Password akun baru minimal 8 karakter.';
            } elseif ($action === 'update' && $id_akun < 1) {
                $error = 'akun yang akan diperbarui tidak valid.';
            } else {
                $role_stmt = mysqli_prepare($conn, 'SELECT ID_ROLE FROM role WHERE ID_ROLE = ? LIMIT 1');
                mysqli_stmt_bind_param($role_stmt, 'i', $id_role);
                mysqli_stmt_execute($role_stmt);
                $role_result = mysqli_stmt_get_result($role_stmt);
                $role_exists = $role_result && mysqli_fetch_assoc($role_result);
                mysqli_stmt_close($role_stmt);

                if (!$role_exists) {
                    $error = 'role yang dipilih tidak tersedia.';
                } else {
                    $check_stmt = mysqli_prepare($conn, 'SELECT ID_AKUN FROM akun WHERE USERNAME = ? AND ID_AKUN <> ? LIMIT 1');
                    mysqli_stmt_bind_param($check_stmt, 'si', $username, $id_akun);
                    mysqli_stmt_execute($check_stmt);
                    $duplicate = mysqli_stmt_get_result($check_stmt);
                    $username_exists = $duplicate && mysqli_fetch_assoc($duplicate);
                    mysqli_stmt_close($check_stmt);

                    if ($username_exists) {
                        $error = 'Username sudah digunakan akun lain.';
                    } elseif ($action === 'create') {
                        $password_hash = password_hash($password, PASSWORD_DEFAULT);
                        $stmt = mysqli_prepare($conn, 'INSERT INTO akun (ID_ROLE, USERNAME, PASSWORD, NAMA_LENGKAP) VALUES (?, ?, ?, ?)');
                        mysqli_stmt_bind_param($stmt, 'isss', $id_role, $username, $password_hash, $nama_lengkap);
                        if (mysqli_stmt_execute($stmt)) {
                            $success = 'akun baru berhasil ditambahkan.';
                        } else {
                            $error = 'akun gagal ditambahkan. Silakan periksa kembali data.';
                        }
                        mysqli_stmt_close($stmt);
                    } else {
                        if ($password !== '') {
                            if (strlen($password) < 8) {
                                $error = 'Password baru minimal 8 karakter.';
                            } else {
                                $password_hash = password_hash($password, PASSWORD_DEFAULT);
                                $stmt = mysqli_prepare($conn, 'UPDATE akun SET ID_ROLE = ?, USERNAME = ?, PASSWORD = ?, NAMA_LENGKAP = ? WHERE ID_AKUN = ?');
                                mysqli_stmt_bind_param($stmt, 'isssi', $id_role, $username, $password_hash, $nama_lengkap, $id_akun);
                            }
                        } else {
                            $stmt = mysqli_prepare($conn, 'UPDATE akun SET ID_ROLE = ?, USERNAME = ?, NAMA_LENGKAP = ? WHERE ID_AKUN = ?');
                            mysqli_stmt_bind_param($stmt, 'issi', $id_role, $username, $nama_lengkap, $id_akun);
                        }

                        if ($error === '' && mysqli_stmt_execute($stmt)) {
                            $success = 'Data akun berhasil diperbarui.';
                        } elseif ($error === '') {
                            $error = 'Data akun gagal diperbarui.';
                        }
                        if (isset($stmt)) {
                            mysqli_stmt_close($stmt);
                            unset($stmt);
                        }
                    }
                }
            }
        } elseif ($action === 'delete') {
            $id_akun = (int) ($_POST['id_akun'] ?? 0);

            if ($id_akun < 1) {
                $error = 'akun yang akan dihapus tidak valid.';
            } elseif ($id_akun === (int) ($_SESSION['id_akun'] ?? 0)) {
                $error = 'akun yang sedang digunakan tidak dapat dihapus.';
            } else {
                $stmt = mysqli_prepare($conn, 'DELETE FROM akun WHERE ID_AKUN = ?');
                mysqli_stmt_bind_param($stmt, 'i', $id_akun);
                if (mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0) {
                    $success = 'akun berhasil dihapus.';
                } else {
                    $error = 'akun gagal dihapus. Pastikan akun tidak sedang digunakan pada transaksi.';
                }
                mysqli_stmt_close($stmt);
            }
        } else {
            $error = 'Aksi tidak dikenali.';
        }
    }
}

$roles_result = mysqli_query($conn, 'SELECT ID_ROLE, NAMA_ROLE FROM role ORDER BY NAMA_ROLE ASC');
$roles = [];
if ($roles_result) {
    while ($role_row = mysqli_fetch_assoc($roles_result)) {
        $roles[] = $role_row;
    }
}

$accounts_result = mysqli_query(
    $conn,
    'SELECT A.ID_AKUN, A.ID_ROLE, A.USERNAME, A.NAMA_LENGKAP, R.NAMA_ROLE
     FROM akun A
     INNER JOIN role R ON R.ID_ROLE = A.ID_ROLE
     ORDER BY A.ID_AKUN DESC'
);
$accounts = [];
if ($accounts_result) {
    while ($account_row = mysqli_fetch_assoc($accounts_result)) {
        $accounts[] = $account_row;
    }
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>
<main class="min-w-0 flex-1 p-5 md:p-8">
    <div class="mb-7 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Administrator</p>
            <h1 class="text-2xl font-bold text-slate-900">Manajemen akun</h1>
            <p class="mt-1 text-sm text-slate-500">Tambah, ubah, dan hapus akun pengguna klinik.</p>
        </div>
        <span class="rounded-full bg-teal-50 px-3 py-1.5 text-xs font-semibold text-teal-700">
            <?= count($accounts) ?> akun terdaftar
        </span>
    </div>

    <?php if ($success !== ''): ?>
        <div class="mb-5 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= e($success) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="mb-5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="mb-8 rounded-xl border border-slate-200 bg-white p-5 shadow-sm md:p-6">
        <h2 class="mb-5 text-lg font-semibold">Tambah akun</h2>

        <?php if (!$roles): ?>
            <p class="rounded-lg bg-amber-50 p-4 text-sm text-amber-800">
                Data role belum tersedia. Tambahkan role pendaftaran, dokter, Administrator, dan Kasir pada tabel role terlebih dahulu.
            </p>
        <?php else: ?>
            <form method="POST" class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                <input type="hidden" name="action" value="create">

                <div>
                    <label for="nama_lengkap" class="mb-1.5 block text-sm font-medium">Nama Lengkap</label>
                    <input id="nama_lengkap" name="nama_lengkap" required maxlength="100"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100">
                </div>
                <div>
                    <label for="username" class="mb-1.5 block text-sm font-medium">Username</label>
                    <input id="username" name="username" required minlength="3" maxlength="50"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100">
                </div>
                <div>
                    <label for="password" class="mb-1.5 block text-sm font-medium">Password</label>
                    <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100">
                </div>
                <div>
                    <label for="id_role" class="mb-1.5 block text-sm font-medium">role</label>
                    <select id="id_role" name="id_role" required
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-teal-600 focus:ring-2 focus:ring-teal-100">
                        <option value="">Pilih role</option>
                        <?php foreach ($roles as $role): ?>
                            <option value="<?= (int) $role['ID_ROLE'] ?>"><?= e($role['NAMA_ROLE']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="md:col-span-2 xl:col-span-4">
                    <button type="submit" class="rounded-lg bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">
                        Tambah akun
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </section>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-5 py-4">
            <h2 class="text-lg font-semibold">Daftar akun</h2>
            <p class="mt-1 text-sm text-slate-500">Password tidak ditampilkan dan selalu disimpan dalam bentuk hash.</p>
        </div>

        <?php if (!$accounts): ?>
            <p class="p-6 text-sm text-slate-500">Belum ada akun yang dapat ditampilkan.</p>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-3">Nama Lengkap</th>
                            <th class="px-5 py-3">Username</th>
                            <th class="px-5 py-3">role</th>
                            <th class="px-5 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach ($accounts as $account): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-4 font-medium text-slate-800"><?= e($account['NAMA_LENGKAP']) ?></td>
                                <td class="px-5 py-4 text-slate-600"><?= e($account['USERNAME']) ?></td>
                                <td class="px-5 py-4">
                                    <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-700"><?= e($account['NAMA_ROLE']) ?></span>
                                </td>
                                <td class="px-5 py-4">
                                    <div class="flex justify-end gap-2">
                                        <button type="button"
                                            onclick="openEditModal(this)"
                                            data-id="<?= (int) $account['ID_AKUN'] ?>"
                                            data-name="<?= e($account['NAMA_LENGKAP']) ?>"
                                            data-username="<?= e($account['USERNAME']) ?>"
                                            data-role="<?= (int) $account['ID_ROLE'] ?>"
                                            class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100">
                                            Edit
                                        </button>
                                        <?php if ((int) $account['ID_AKUN'] !== (int) ($_SESSION['id_akun'] ?? 0)): ?>
                                            <form method="POST" onsubmit="return confirm('Yakin ingin menghapus akun ini?')">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id_akun" value="<?= (int) $account['ID_AKUN'] ?>">
                                                <button type="submit" class="rounded-lg border border-rose-200 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50">Hapus</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="px-2 py-1.5 text-xs text-slate-400">akun aktif</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>

<div id="editModal" class="fixed inset-0 z-[60] hidden items-center justify-center bg-slate-950/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-5 flex items-center justify-between">
            <h2 class="text-lg font-bold">Edit akun</h2>
            <button type="button" onclick="closeEditModal()" class="rounded-lg px-2 py-1 text-slate-500 hover:bg-slate-100">✕</button>
        </div>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id_akun" id="edit_id_akun">
            <div>
                <label for="edit_nama_lengkap" class="mb-1.5 block text-sm font-medium">Nama Lengkap</label>
                <input id="edit_nama_lengkap" name="nama_lengkap" required maxlength="100"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm">
            </div>
            <div>
                <label for="edit_username" class="mb-1.5 block text-sm font-medium">Username</label>
                <input id="edit_username" name="username" required minlength="3" maxlength="50"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm">
            </div>
            <div>
                <label for="edit_password" class="mb-1.5 block text-sm font-medium">Password Baru <span class="font-normal text-slate-400">(kosongkan jika tidak diubah)</span></label>
                <input id="edit_password" name="password" type="password" minlength="8" autocomplete="new-password"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm">
            </div>
            <div>
                <label for="edit_id_role" class="mb-1.5 block text-sm font-medium">role</label>
                <select id="edit_id_role" name="id_role" required class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm">
                    <?php foreach ($roles as $role): ?>
                        <option value="<?= (int) $role['ID_ROLE'] ?>"><?= e($role['NAMA_ROLE']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="closeEditModal()" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium">Batal</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<script>
function openEditModal(button) {
    document.getElementById('edit_id_akun').value = button.dataset.id;
    document.getElementById('edit_nama_lengkap').value = button.dataset.name;
    document.getElementById('edit_username').value = button.dataset.username;
    document.getElementById('edit_id_role').value = button.dataset.role;
    document.getElementById('edit_password').value = '';

    const modal = document.getElementById('editModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
}
function closeEditModal() {
    const modal = document.getElementById('editModal');
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}
document.getElementById('editModal').addEventListener('click', function (event) {
    if (event.target === this) closeEditModal();
});
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
