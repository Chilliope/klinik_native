<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

// Token keamanan
if (empty($_SESSION['csrf_pasien'])) {
    $_SESSION['csrf_pasien'] = bin2hex(random_bytes(32));
}

// Flash message
function flashPasien($type, $message)
{
    $_SESSION['flash_pasien'] = [
        'type' => $type,
        'message' => $message
    ];
}

// Membuat nomor rekam medis otomatis
function buatNomorRM($conn)
{
    $sql = "
        SELECT NO_RM
        FROM pasien
        WHERE NO_RM REGEXP '^RM[0-9]+$'
        ORDER BY CAST(SUBSTRING(NO_RM, 3) AS UNSIGNED) DESC
        LIMIT 1
    ";

    $result = mysqli_query($conn, $sql);
    $data = mysqli_fetch_assoc($result);

    $nomor = $data
        ? ((int) substr($data['NO_RM'], 2)) + 1
        : 1;

    do {
        $noRM = 'RM' . str_pad($nomor, 3, '0', STR_PAD_LEFT);

        $stmt = mysqli_prepare(
            $conn,
            "SELECT NO_RM FROM pasien WHERE NO_RM = ?"
        );

        mysqli_stmt_bind_param($stmt, "s", $noRM);
        mysqli_stmt_execute($stmt);

        $cek = mysqli_stmt_get_result($stmt);
        $ada = mysqli_num_rows($cek) > 0;

        mysqli_stmt_close($stmt);

        if ($ada) {
            $nomor++;
        }
    } while ($ada);

    return $noRM;
}

// Proses form
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';
    $aksi = $_POST['aksi'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_pasien'], $token)
    ) {
        flashPasien('error', 'Permintaan tidak valid.');
        redirect('pasien.php');
    }

    $nik = trim($_POST['nik'] ?? '');
    $nama = trim($_POST['nama_pasien'] ?? '');
    $jenisKelamin = $_POST['jenis_kelamin'] ?? '';
    $tanggalLahir = $_POST['tanggal_lahir'] ?? '';
    $golonganDarah = $_POST['golongan_darah'] ?? '';
    $alamat = trim($_POST['alamat'] ?? '');
    $noBPJS = trim($_POST['no_bpjs'] ?? '');

    // Tambah pasien
    if ($aksi === 'tambah') {

        if (
            !preg_match('/^[0-9]{16}$/', $nik) ||
            $nama === '' ||
            !in_array($jenisKelamin, ['L', 'P'], true) ||
            $alamat === '' ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalLahir) ||
            !checkdate(
                (int) substr($tanggalLahir, 5, 2),
                (int) substr($tanggalLahir, 8, 2),
                (int) substr($tanggalLahir, 0, 4)
            ) ||
            !in_array($golonganDarah, ['', 'A', 'B', 'AB', 'O'], true) ||
            ($noBPJS !== '' && !preg_match('/^[0-9]{13}$/', $noBPJS))
        ) {
            flashPasien('error', 'Periksa kembali data pasien. NIK harus 16 digit dan BPJS harus 13 digit.');
            redirect('pasien.php');
        }

        $noRM = buatNomorRM($conn);
        $golonganDarah = $golonganDarah === '' ? null : $golonganDarah;
        $noBPJS = $noBPJS === '' ? null : $noBPJS;

        $stmt = mysqli_prepare($conn, "
            INSERT INTO pasien (
                NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN,
                TANGGAL_LAHIR, GOLONGAN_DARAH, ALAMAT, NO_BPJS
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");

        if ($stmt) {
            mysqli_stmt_bind_param(
                $stmt,
                "ssssssss",
                $noRM,
                $nik,
                $nama,
                $jenisKelamin,
                $tanggalLahir,
                $golonganDarah,
                $alamat,
                $noBPJS
            );

            if (mysqli_stmt_execute($stmt)) {
                flashPasien('success', "Pasien berhasil ditambahkan dengan No. RM $noRM.");
            } else {
                flashPasien('error', 'Gagal menambahkan pasien. Periksa NIK atau nomor BPJS, mungkin sudah digunakan.');
            }

            mysqli_stmt_close($stmt);
        } else {
            flashPasien('error', 'Gagal menyiapkan penyimpanan pasien.');
        }

        redirect('pasien.php');
    }

    // Edit pasien
    elseif ($aksi === 'edit') {

        $noRM = trim($_POST['no_rm'] ?? '');

        if (
            $noRM === '' ||
            !preg_match('/^[0-9]{16}$/', $nik) ||
            $nama === '' ||
            !in_array($jenisKelamin, ['L', 'P'], true) ||
            $alamat === '' ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalLahir) ||
            !checkdate(
                (int) substr($tanggalLahir, 5, 2),
                (int) substr($tanggalLahir, 8, 2),
                (int) substr($tanggalLahir, 0, 4)
            ) ||
            !in_array($golonganDarah, ['', 'A', 'B', 'AB', 'O'], true) ||
            ($noBPJS !== '' && !preg_match('/^[0-9]{13}$/', $noBPJS))
        ) {
            flashPasien('error', 'Data pasien tidak valid.');
            redirect('pasien.php');
        }

        $golonganDarah = $golonganDarah === '' ? null : $golonganDarah;
        $noBPJS = $noBPJS === '' ? null : $noBPJS;

        $stmt = mysqli_prepare($conn, "
            UPDATE pasien
            SET
                NIK = ?,
                NAMA_PASIEN = ?,
                JENIS_KELAMIN = ?,
                TANGGAL_LAHIR = ?,
                GOLONGAN_DARAH = ?,
                ALAMAT = ?,
                NO_BPJS = ?
            WHERE NO_RM = ?
        ");

        if ($stmt) {
            mysqli_stmt_bind_param(
                $stmt,
                "ssssssss",
                $nik,
                $nama,
                $jenisKelamin,
                $tanggalLahir,
                $golonganDarah,
                $alamat,
                $noBPJS,
                $noRM
            );

            if (mysqli_stmt_execute($stmt)) {
                flashPasien('success', 'Data pasien berhasil diperbarui.');
            } else {
                flashPasien('error', 'Gagal memperbarui pasien. NIK atau BPJS mungkin sudah digunakan.');
            }

            mysqli_stmt_close($stmt);
        } else {
            flashPasien('error', 'Gagal menyiapkan perubahan pasien.');
        }

        redirect('pasien.php');
    }

    // Hapus pasien
    elseif ($aksi === 'hapus') {

        $noRM = trim($_POST['no_rm'] ?? '');

        $stmt = mysqli_prepare(
            $conn,
            "DELETE FROM pasien WHERE NO_RM = ?"
        );

        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "s", $noRM);

            if (mysqli_stmt_execute($stmt)) {
                if (mysqli_stmt_affected_rows($stmt) > 0) {
                    flashPasien('success', 'Data pasien berhasil dihapus.');
                } else {
                    flashPasien('error', 'Data pasien tidak ditemukan.');
                }
            } else {
                flashPasien('error', 'Pasien tidak dapat dihapus karena masih memiliki data terkait, seperti kunjungan atau antrean.');
            }

            mysqli_stmt_close($stmt);
        } else {
            flashPasien('error', 'Gagal menyiapkan penghapusan pasien.');
        }

        redirect('pasien.php');
    }

    else {
        flashPasien('error', 'Aksi tidak dikenali.');
        redirect('pasien.php');
    }
}

// Pencarian pasien
$keyword = trim($_GET['cari'] ?? '');

$sql = "
    SELECT
        NO_RM,
        NIK,
        NAMA_PASIEN,
        JENIS_KELAMIN,
        TANGGAL_LAHIR,
        GOLONGAN_DARAH,
        ALAMAT,
        NO_BPJS
    FROM pasien
";

if ($keyword !== '') {
    $sql .= "
        WHERE NO_RM LIKE ?
        OR NIK LIKE ?
        OR NAMA_PASIEN LIKE ?
    ";
}

$sql .= " ORDER BY NO_RM DESC";

$stmtPasien = mysqli_prepare($conn, $sql);

if ($keyword !== '') {
    $cari = "%$keyword%";
    mysqli_stmt_bind_param(
        $stmtPasien,
        "sss",
        $cari,
        $cari,
        $cari
    );
}

mysqli_stmt_execute($stmtPasien);
$queryPasien = mysqli_stmt_get_result($stmtPasien);

// Statistik pasien
$statistik = mysqli_query($conn, "
    SELECT
        COUNT(*) AS total,
        SUM(JENIS_KELAMIN = 'L') AS laki,
        SUM(JENIS_KELAMIN = 'P') AS perempuan
    FROM pasien
");

$dataStatistik = mysqli_fetch_assoc($statistik);

// Notifikasi
$flash = $_SESSION['flash_pasien'] ?? null;
unset($_SESSION['flash_pasien']);

$page_title = 'Data Pasien';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8 p-5 md:p-8">

    <!-- Judul -->
    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="text-sm text-slate-500">Manajemen Klinik</p>
            <h1 class="text-2xl font-bold text-slate-800">Data Pasien</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kelola data pendaftaran dan informasi pasien klinik.
            </p>
        </div>

        <button onclick="bukaModal('modalTambah')"
            class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">
            + Tambah Pasien
        </button>
    </div>

    <!-- Notifikasi -->
    <?php if ($flash): ?>
        <div class="mb-5 rounded-lg p-4 text-sm font-medium
            <?= $flash['type'] === 'success'
                ? 'bg-green-100 text-green-700'
                : 'bg-red-100 text-red-700'; ?>">
            <?= e($flash['message']); ?>
        </div>
    <?php endif; ?>

    <!-- Statistik -->
    <div class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-3">

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Total Pasien</p>
            <h2 class="mt-2 text-3xl font-bold text-slate-800">
                <?= e($dataStatistik['total'] ?? 0); ?>
            </h2>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Pasien Laki-laki</p>
            <h2 class="mt-2 text-3xl font-bold text-blue-600">
                <?= e($dataStatistik['laki'] ?? 0); ?>
            </h2>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Pasien Perempuan</p>
            <h2 class="mt-2 text-3xl font-bold text-pink-500">
                <?= e($dataStatistik['perempuan'] ?? 0); ?>
            </h2>
        </div>

    </div>

    <!-- Tabel Pasien -->
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">

        <div class="flex flex-col gap-3 border-b border-slate-200 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-lg font-bold text-slate-800">Daftar Pasien</h2>
                <p class="text-sm text-slate-500">
                    Data seluruh pasien yang terdaftar.
                </p>
            </div>

            <form method="GET" class="flex gap-2">
                <input
                    type="text"
                    name="cari"
                    value="<?= e($keyword); ?>"
                    placeholder="Cari No. RM, NIK, nama..."
                    class="w-full rounded-lg border border-slate-300 px-4 py-2 text-sm outline-none focus:border-blue-500 sm:w-64">

                <button type="submit"
                    class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700">
                    Cari
                </button>

                <?php if ($keyword !== ''): ?>
                    <a href="pasien.php"
                        class="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-600">
                        Reset
                    </a>
                <?php endif; ?>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">

                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="px-5 py-4">No.</th>
                        <th class="px-5 py-4">No. RM</th>
                        <th class="px-5 py-4">NIK</th>
                        <th class="px-5 py-4">Nama Pasien</th>
                        <th class="px-5 py-4">Jenis Kelamin</th>
                        <th class="px-5 py-4">Tanggal Lahir</th>
                        <th class="px-5 py-4">Golongan Darah</th>
                        <th class="px-5 py-4">Aksi</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-slate-100">

                    <?php if (mysqli_num_rows($queryPasien) > 0): ?>

                        <?php $no = 1; ?>

                        <?php while ($row = mysqli_fetch_assoc($queryPasien)): ?>

                            <tr class="hover:bg-slate-50">

                                <td class="px-5 py-4 text-slate-500">
                                    <?= $no++; ?>
                                </td>

                                <td class="px-5 py-4 font-semibold text-slate-800">
                                    <?= e($row['NO_RM']); ?>
                                </td>

                                <td class="px-5 py-4 text-slate-600">
                                    <?= e($row['NIK']); ?>
                                </td>

                                <td class="px-5 py-4 font-medium text-slate-800">
                                    <?= e($row['NAMA_PASIEN']); ?>
                                </td>

                                <td class="px-5 py-4">
                                    <?= $row['JENIS_KELAMIN'] === 'L'
                                        ? 'Laki-laki'
                                        : 'Perempuan'; ?>
                                </td>

                                <td class="px-5 py-4 text-slate-600">
                                    <?= date('d-m-Y', strtotime($row['TANGGAL_LAHIR'])); ?>
                                </td>

                                <td class="px-5 py-4 text-slate-600">
                                    <?= e($row['GOLONGAN_DARAH'] ?: '-'); ?>
                                </td>

                                <td class="px-5 py-4">
                                    <div class="flex flex-wrap gap-2">

                                        <button
                                            type="button"
                                            onclick="lihatDetail(this)"
                                            data-rm="<?= e($row['NO_RM']); ?>"
                                            data-nik="<?= e($row['NIK']); ?>"
                                            data-nama="<?= e($row['NAMA_PASIEN']); ?>"
                                            data-jk="<?= e($row['JENIS_KELAMIN']); ?>"
                                            data-tanggal="<?= e($row['TANGGAL_LAHIR']); ?>"
                                            data-darah="<?= e($row['GOLONGAN_DARAH'] ?? ''); ?>"
                                            data-alamat="<?= e($row['ALAMAT']); ?>"
                                            data-bpjs="<?= e($row['NO_BPJS'] ?? ''); ?>"
                                            class="rounded-lg bg-slate-100 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-200">
                                            Detail
                                        </button>

                                        <button
                                            type="button"
                                            onclick="bukaEdit(this)"
                                            data-rm="<?= e($row['NO_RM']); ?>"
                                            data-nik="<?= e($row['NIK']); ?>"
                                            data-nama="<?= e($row['NAMA_PASIEN']); ?>"
                                            data-jk="<?= e($row['JENIS_KELAMIN']); ?>"
                                            data-tanggal="<?= e($row['TANGGAL_LAHIR']); ?>"
                                            data-darah="<?= e($row['GOLONGAN_DARAH'] ?? ''); ?>"
                                            data-alamat="<?= e($row['ALAMAT']); ?>"
                                            data-bpjs="<?= e($row['NO_BPJS'] ?? ''); ?>"
                                            title="Edit Pasien"
                                            aria-label="Edit Pasien"
                                            class="rounded-lg bg-blue-100 p-2 text-blue-700 hover:bg-blue-200">
                                            <svg xmlns="http://www.w3.org/2000/svg"
                                                width="17" height="17" viewBox="0 0 24 24"
                                                fill="none" stroke="currentColor" stroke-width="2"
                                                stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M12 20h9"/>
                                                <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/>
                                            </svg>
                                        </button>

                                        <button
                                            type="button"
                                            onclick="bukaHapus(this)"
                                            data-rm="<?= e($row['NO_RM']); ?>"
                                            data-nama="<?= e($row['NAMA_PASIEN']); ?>"
                                            title="Hapus Pasien"
                                            aria-label="Hapus Pasien"
                                            class="rounded-lg bg-red-100 p-2 text-red-700 hover:bg-red-200">
                                            <svg xmlns="http://www.w3.org/2000/svg"
                                                width="17" height="17" viewBox="0 0 24 24"
                                                fill="none" stroke="currentColor" stroke-width="2"
                                                stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M3 6h18"/>
                                                <path d="M8 6V4h8v2"/>
                                                <path d="m19 6-1 14H6L5 6"/>
                                                <path d="M10 11v5"/>
                                                <path d="M14 11v5"/>
                                            </svg>
                                        </button>

                                    </div>
                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8" class="px-5 py-10 text-center text-slate-500">
                                Data pasien tidak ditemukan.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>
            </table>
        </div>
    </div>

</main>

<!-- MODAL TAMBAH PASIEN -->
<div id="modalTambah" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
    <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white shadow-xl">

        <div class="flex items-center justify-between border-b p-5">
            <h2 class="text-lg font-bold text-slate-800">Tambah Pasien</h2>
            <button onclick="tutupModal('modalTambah')" class="text-2xl text-slate-400">&times;</button>
        </div>

        <form method="POST" class="space-y-4 p-5">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pasien']); ?>">
            <input type="hidden" name="aksi" value="tambah">

            <div class="rounded-lg bg-blue-50 p-3 text-sm text-blue-700">
                Nomor rekam medis akan dibuat otomatis oleh sistem.
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">NIK</label>
                <input type="text" name="nik" maxlength="16" pattern="[0-9]{16}"
                    inputmode="numeric" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2">
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">Nama Pasien</label>
                <input type="text" name="nama_pasien" maxlength="100" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2">
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">Jenis Kelamin</label>
                    <select name="jenis_kelamin" required
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                        <option value="">Pilih jenis kelamin</option>
                        <option value="L">Laki-laki</option>
                        <option value="P">Perempuan</option>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium">Tanggal Lahir</label>
                    <input type="date" name="tanggal_lahir" required
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">Golongan Darah</label>
                    <select name="golongan_darah"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                        <option value="">Belum diketahui</option>
                        <option value="A">A</option>
                        <option value="B">B</option>
                        <option value="AB">AB</option>
                        <option value="O">O</option>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium">Nomor BPJS</label>
                    <input type="text" name="no_bpjs" maxlength="13"
                        pattern="[0-9]{13}" inputmode="numeric"
                        placeholder="Opsional"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">Alamat</label>
                <textarea name="alamat" maxlength="255" rows="3" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2"></textarea>
            </div>

            <div class="flex justify-end gap-2 border-t pt-4">
                <button type="button" onclick="tutupModal('modalTambah')"
                    class="rounded-lg border px-4 py-2 text-sm">Batal</button>
                <button type="submit"
                    class="rounded-lg bg-blue-600 px-5 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                    Simpan Pasien
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL EDIT PASIEN -->
<div id="modalEdit" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
    <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white shadow-xl">

        <div class="flex items-center justify-between border-b p-5">
            <h2 class="text-lg font-bold text-slate-800">Edit Data Pasien</h2>
            <button onclick="tutupModal('modalEdit')" class="text-2xl text-slate-400">&times;</button>
        </div>

        <form method="POST" class="space-y-4 p-5">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pasien']); ?>">
            <input type="hidden" name="aksi" value="edit">

            <div>
                <label class="mb-1 block text-sm font-medium">Nomor Rekam Medis</label>
                <input type="text" id="edit_rm" name="no_rm" readonly
                    class="w-full rounded-lg border bg-slate-100 px-4 py-2">
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">NIK</label>
                <input type="text" id="edit_nik" name="nik" maxlength="16"
                    pattern="[0-9]{16}" inputmode="numeric" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2">
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">Nama Pasien</label>
                <input type="text" id="edit_nama" name="nama_pasien" maxlength="100" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2">
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">Jenis Kelamin</label>
                    <select id="edit_jk" name="jenis_kelamin" required
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                        <option value="L">Laki-laki</option>
                        <option value="P">Perempuan</option>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium">Tanggal Lahir</label>
                    <input type="date" id="edit_tanggal" name="tanggal_lahir" required
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">Golongan Darah</label>
                    <select id="edit_darah" name="golongan_darah"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                        <option value="">Belum diketahui</option>
                        <option value="A">A</option>
                        <option value="B">B</option>
                        <option value="AB">AB</option>
                        <option value="O">O</option>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium">Nomor BPJS</label>
                    <input type="text" id="edit_bpjs" name="no_bpjs" maxlength="13"
                        pattern="[0-9]{13}" inputmode="numeric"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">Alamat</label>
                <textarea id="edit_alamat" name="alamat" maxlength="255" rows="3" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2"></textarea>
            </div>

            <div class="flex justify-end gap-2 border-t pt-4">
                <button type="button" onclick="tutupModal('modalEdit')"
                    class="rounded-lg border px-4 py-2 text-sm">Batal</button>
                <button type="submit"
                    class="rounded-lg bg-blue-600 px-5 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                    Simpan Perubahan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL DETAIL -->
<div id="modalDetail" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
    <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white shadow-xl">

        <div class="flex items-center justify-between border-b p-5">
            <h2 class="text-lg font-bold text-slate-800">Detail Pasien</h2>
            <button onclick="tutupModal('modalDetail')" class="text-2xl text-slate-400">&times;</button>
        </div>

        <div class="space-y-4 p-5">

            <div class="rounded-lg bg-blue-50 p-4">
                <p class="text-xs text-blue-600">Nomor Rekam Medis</p>
                <h3 id="detail_rm" class="mt-1 text-xl font-bold text-blue-800"></h3>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <p class="text-xs text-slate-500">NIK</p>
                    <p id="detail_nik" class="mt-1 break-all font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Nama Pasien</p>
                    <p id="detail_nama" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Jenis Kelamin</p>
                    <p id="detail_jk" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Tanggal Lahir</p>
                    <p id="detail_tanggal" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Golongan Darah</p>
                    <p id="detail_darah" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Nomor BPJS</p>
                    <p id="detail_bpjs" class="mt-1 font-medium"></p>
                </div>
            </div>

            <div>
                <p class="text-xs text-slate-500">Alamat</p>
                <p id="detail_alamat" class="mt-1 font-medium"></p>
            </div>

            <div class="flex justify-end border-t pt-4">
                <button onclick="tutupModal('modalDetail')"
                    class="rounded-lg bg-slate-800 px-5 py-2 text-sm font-semibold text-white">
                    Tutup
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL HAPUS -->
<div id="modalHapus" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl">

        <div class="mb-4 flex items-center justify-between">
            <h2 class="text-lg font-bold text-red-600">Hapus Pasien</h2>
            <button onclick="tutupModal('modalHapus')" class="text-2xl text-slate-400">&times;</button>
        </div>

        <p class="text-sm text-slate-600">
            Apakah kamu yakin ingin menghapus data pasien:
        </p>

        <p id="hapus_nama" class="my-3 font-bold text-slate-800"></p>

        <p class="mb-5 text-xs text-red-500">
            Pasien yang masih memiliki data kunjungan atau antrean terkait tidak dapat dihapus.
        </p>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pasien']); ?>">
            <input type="hidden" name="aksi" value="hapus">
            <input type="hidden" id="hapus_rm" name="no_rm">

            <div class="flex justify-end gap-2">
                <button type="button" onclick="tutupModal('modalHapus')"
                    class="rounded-lg border px-4 py-2 text-sm">
                    Batal
                </button>

                <button type="submit"
                    class="rounded-lg bg-red-600 px-5 py-2 text-sm font-semibold text-white hover:bg-red-700">
                    Ya, Hapus
                </button>
            </div>
        </form>
    </div>
</div>

<script>
// Membuka modal
function bukaModal(id) {
    const modal = document.getElementById(id);
    modal.classList.remove('hidden');
    modal.classList.add('flex');
}

// Menutup modal
function tutupModal(id) {
    const modal = document.getElementById(id);
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

// Mengisi detail pasien
function lihatDetail(button) {
    const data = button.dataset;

    document.getElementById('detail_rm').textContent = data.rm;
    document.getElementById('detail_nik').textContent = data.nik;
    document.getElementById('detail_nama').textContent = data.nama;
    document.getElementById('detail_jk').textContent =
        data.jk === 'L' ? 'Laki-laki' : 'Perempuan';

    document.getElementById('detail_tanggal').textContent =
        new Date(data.tanggal + 'T00:00:00').toLocaleDateString('id-ID');

    document.getElementById('detail_darah').textContent =
        data.darah || '-';

    document.getElementById('detail_bpjs').textContent =
        data.bpjs || '-';

    document.getElementById('detail_alamat').textContent =
        data.alamat;

    bukaModal('modalDetail');
}

// Mengisi form edit pasien
function bukaEdit(button) {
    const data = button.dataset;

    document.getElementById('edit_rm').value = data.rm;
    document.getElementById('edit_nik').value = data.nik;
    document.getElementById('edit_nama').value = data.nama;
    document.getElementById('edit_jk').value = data.jk;
    document.getElementById('edit_tanggal').value = data.tanggal;
    document.getElementById('edit_darah').value = data.darah;
    document.getElementById('edit_bpjs').value = data.bpjs;
    document.getElementById('edit_alamat').value = data.alamat;

    bukaModal('modalEdit');
}

// Konfirmasi hapus pasien
function bukaHapus(button) {
    const data = button.dataset;

    document.getElementById('hapus_rm').value = data.rm;
    document.getElementById('hapus_nama').textContent =
        data.nama + ' (' + data.rm + ')';

    bukaModal('modalHapus');
}

// Menutup modal jika klik bagian luar
document.querySelectorAll('[id^="modal"]').forEach(modal => {
    modal.addEventListener('click', function(event) {
        if (event.target === modal) {
            tutupModal(modal.id);
        }
    });
});

// Menutup modal menggunakan tombol Escape
document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        document.querySelectorAll('[id^="modal"]').forEach(modal => {
            tutupModal(modal.id);
        });
    }
});
</script>

<?php
mysqli_stmt_close($stmtPasien);
require_once __DIR__ . '/../includes/footer.php';
?>