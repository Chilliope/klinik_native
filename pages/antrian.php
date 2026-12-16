<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_role(["pendaftaran"]);

date_default_timezone_set('Asia/Makassar');

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

// Tanggal hari ini
$tanggalHariIni = date('Y-m-d');

// Token keamanan form
if (empty($_SESSION['csrf_antrian'])) {
    $_SESSION['csrf_antrian'] = bin2hex(random_bytes(32));
}

// Penyimpanan jumlah pemanggilan sementara
if (isset($_GET['reset_panggilan'])) {
    $_SESSION['jumlah_panggilan'] = [];
    redirect('antrian.php');
}

// Urutan pasien yang dipanggil kembali
if (!isset($_SESSION['urutan_panggil_kembali'])) {
    $_SESSION['urutan_panggil_kembali'] = [];
}

// Sinkronisasi: pastikan status antrean yang sudah diperiksa dokter tetap tercatat sebagai 'Hadir'
$stmtSyncHadir = mysqli_prepare($conn, "
    UPDATE antrian
    SET STATUS_ANTRIAN = 'Hadir'
    WHERE TANGGAL_ANTRIAN = ?
      AND STATUS_ANTRIAN = 'Selesai'
");
if ($stmtSyncHadir) {
    mysqli_stmt_bind_param($stmtSyncHadir, "s", $tanggalHariIni);
    mysqli_stmt_execute($stmtSyncHadir);
    mysqli_stmt_close($stmtSyncHadir);
}

// Proses aksi antrean
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $idAntrian = filter_input(INPUT_POST, 'id_antrian', FILTER_VALIDATE_INT);
    $aksi = $_POST['aksi'] ?? '';
    $token = $_POST['csrf_token'] ?? '';

    if (
        !$idAntrian ||
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_antrian'], $token)
    ) {
        set_flash('error', 'Permintaan tidak valid.');
        redirect('antrian.php');
    }

    // Mengambil status dan informasi pasien
    $stmtPasien = mysqli_prepare($conn, "
        SELECT
            a.STATUS_ANTRIAN,
            a.NOMOR_ANTRIAN,
            p.NAMA_PASIEN,
            po.NAMA_POLI
        FROM antrian a
        JOIN pasien p ON a.NO_RM = p.NO_RM
        JOIN poli po ON a.ID_POLI = po.ID_POLI
        WHERE a.ID_ANTRIAN = ?
        AND a.TANGGAL_ANTRIAN = ?
    ");

    if (!$stmtPasien) {
        set_flash('error', 'Gagal mengambil data antrean.');
        redirect('antrian.php');
    }

    mysqli_stmt_bind_param(
        $stmtPasien,
        "is",
        $idAntrian,
        $tanggalHariIni
    );

    mysqli_stmt_execute($stmtPasien);
    $resultPasien = mysqli_stmt_get_result($stmtPasien);
    $pasien = mysqli_fetch_assoc($resultPasien);
    mysqli_stmt_close($stmtPasien);

    if (!$pasien) {
        set_flash('error', 'Data antrean tidak ditemukan.');
        redirect('antrian.php');
    }

    $statusLama = $pasien['STATUS_ANTRIAN'];
    $statusBaru = '';
    $pesan = '';
    $teksSuara = '';

    // Aksi memanggil pasien
    if ($aksi === 'panggil') {

        if (!in_array($statusLama, ['Menunggu', 'Dipanggil'], true)) {
            set_flash('error', 'Pasien tidak dapat dipanggil pada status ini.');
            redirect('antrian.php');
        }

        $jumlah = $_SESSION['jumlah_panggilan'][$idAntrian] ?? 0;
        $jumlah++;

        $_SESSION['jumlah_panggilan'][$idAntrian] = $jumlah;

        $teksSuara = "Nomor antrean "
            . $pasien['NOMOR_ANTRIAN']
            . ", "
            . $pasien['NAMA_PASIEN']
            . ", silakan menuju "
            . $pasien['NAMA_POLI'];

        if ($jumlah >= 3) {
            $statusBaru = 'Terlewat';
            $pesan = 'Pasien telah dipindahkan ke daftar antrean terlewat setelah 3 kali pemanggilan.';
        } else {
            $statusBaru = 'Dipanggil';
            $pesan = 'Pasien berhasil dipanggil. Pemanggilan ke-'
                . $jumlah . ' dari 3 kali.';
        }

    // Aksi konfirmasi pasien hadir
    } elseif ($aksi === 'hadir') {

        if (!in_array($statusLama, ['Dipanggil', 'Terlewat'], true)) {
            set_flash('error', 'Pasien tidak dapat dikonfirmasi hadir pada status ini.');
            redirect('antrian.php');
        }

        $statusBaru = 'Hadir';
        $pesan = 'Kehadiran pasien berhasil dikonfirmasi.';

    // Aksi memanggil kembali pasien terlewat
    } elseif ($aksi === 'panggil_kembali') {

        if ($statusLama !== 'Terlewat') {
            set_flash('error', 'Pasien tidak ditemukan dalam daftar terlewat.');
            redirect('antrian.php');
        }

        $teksSuara = "Panggilan kembali. Nomor antrean "
            . $pasien['NOMOR_ANTRIAN']
            . ", "
            . $pasien['NAMA_PASIEN']
            . ", silakan menuju "
            . $pasien['NAMA_POLI'];

        // Status tetap Terlewat
        $_SESSION['flash'] = [
            'type' => 'success',
            'message' => 'Pengumuman panggilan kembali berhasil dilakukan.',
            'voice' => $teksSuara
        ];

        redirect('antrian.php');

    } else {
        set_flash('error', 'Aksi antrean tidak dikenali.');
        redirect('antrian.php');
    }

    // Memperbarui status di database
    $stmtUpdate = mysqli_prepare($conn, "
        UPDATE antrian
        SET STATUS_ANTRIAN = ?
        WHERE ID_ANTRIAN = ?
        AND TANGGAL_ANTRIAN = ?
        AND STATUS_ANTRIAN = ?
    ");

    if (!$stmtUpdate) {
        set_flash('error', 'Gagal menyiapkan perubahan status.');
        redirect('antrian.php');
    }

    mysqli_stmt_bind_param(
        $stmtUpdate,
        "siss",
        $statusBaru,
        $idAntrian,
        $tanggalHariIni,
        $statusLama
    );

    mysqli_stmt_execute($stmtUpdate);

    if (
        mysqli_stmt_affected_rows($stmtUpdate) > 0 ||
        (
            $aksi === 'panggil' &&
            $statusLama === 'Dipanggil' &&
            $statusBaru === 'Dipanggil'
        )
    ) {

        $_SESSION['flash'] = [
            'type' => 'success',
            'message' => $pesan,
            'voice' => $aksi === 'panggil' ? $teksSuara : ''
        ];

        // Hapus penghitung jika pasien sudah hadir
        if ($aksi === 'hadir') {
            unset($_SESSION['jumlah_panggilan'][$idAntrian]);
        }

    } else {
        set_flash('error', 'Status gagal diperbarui. Data mungkin sudah berubah.');
    }

    mysqli_stmt_close($stmtUpdate);
    redirect('antrian.php');
}

// Fungsi menghitung antrean
function hitungAntrian($conn, $tanggal, $status = null)
{
    $sql = "SELECT COUNT(*) AS total
            FROM antrian
            WHERE TANGGAL_ANTRIAN = ?";

    if ($status !== null) {
        $sql .= " AND STATUS_ANTRIAN = ?";
    }

    $stmt = mysqli_prepare($conn, $sql);

    if ($status !== null) {
        mysqli_stmt_bind_param($stmt, "ss", $tanggal, $status);
    } else {
        mysqli_stmt_bind_param($stmt, "s", $tanggal);
    }

    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $data = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    return (int) ($data['total'] ?? 0);
}

// Statistik antrean
$totalAntrian = hitungAntrian($conn, $tanggalHariIni);
$totalMenunggu = hitungAntrian($conn, $tanggalHariIni, 'Menunggu');
$totalDipanggil = hitungAntrian($conn, $tanggalHariIni, 'Dipanggil');
$totalHadir = hitungAntrian($conn, $tanggalHariIni, 'Hadir');
$totalTerlewat = hitungAntrian($conn, $tanggalHariIni, 'Terlewat');

// Mengambil urutan pasien yang dipanggil kembali
$urutanKembali = array_map(
    'intval',
    $_SESSION['urutan_panggil_kembali']
);

$urutanKembali = array_filter($urutanKembali, function ($id) {
    return $id > 0;
});

// Menampilkan antrean aktif
$sqlAktif = "
    SELECT
        a.ID_ANTRIAN,
        a.NOMOR_ANTRIAN,
        a.WAKTU_AMBIL,
        a.STATUS_ANTRIAN,
        p.NO_RM,
        p.NAMA_PASIEN,
        po.NAMA_POLI
    FROM antrian a
    JOIN pasien p ON a.NO_RM = p.NO_RM
    JOIN poli po ON a.ID_POLI = po.ID_POLI
    WHERE a.TANGGAL_ANTRIAN = ?
    AND a.STATUS_ANTRIAN IN ('Menunggu', 'Dipanggil')
";

if (!empty($urutanKembali)) {
    $daftarID = implode(',', $urutanKembali);

    $sqlAktif .= "
        ORDER BY
        CASE WHEN a.ID_ANTRIAN IN ($daftarID)
        THEN 1 ELSE 0 END ASC,
        a.WAKTU_AMBIL ASC
    ";
} else {
    $sqlAktif .= " ORDER BY a.WAKTU_AMBIL ASC";
}

$stmtAktif = mysqli_prepare($conn, $sqlAktif);
mysqli_stmt_bind_param($stmtAktif, "s", $tanggalHariIni);
mysqli_stmt_execute($stmtAktif);
$queryAktif = mysqli_stmt_get_result($stmtAktif);

// Mengambil daftar pasien yang sudah hadir
$stmtHadir = mysqli_prepare($conn, "
    SELECT
        a.ID_ANTRIAN,
        a.NOMOR_ANTRIAN,
        a.WAKTU_AMBIL,
        a.STATUS_ANTRIAN,
        p.NO_RM,
        p.NAMA_PASIEN,
        po.NAMA_POLI
    FROM antrian a
    JOIN pasien p ON a.NO_RM = p.NO_RM
    JOIN poli po ON a.ID_POLI = po.ID_POLI
    WHERE a.TANGGAL_ANTRIAN = ?
    AND a.STATUS_ANTRIAN = 'Hadir'
    ORDER BY a.WAKTU_AMBIL ASC
");

mysqli_stmt_bind_param($stmtHadir, "s", $tanggalHariIni);
mysqli_stmt_execute($stmtHadir);
$queryHadir = mysqli_stmt_get_result($stmtHadir);

// Mengambil daftar antrean terlewat
$stmtTerlewat = mysqli_prepare($conn, "
    SELECT
        a.ID_ANTRIAN,
        a.NOMOR_ANTRIAN,
        a.WAKTU_AMBIL,
        a.STATUS_ANTRIAN,
        p.NO_RM,
        p.NAMA_PASIEN,
        po.NAMA_POLI
    FROM antrian a
    JOIN pasien p ON a.NO_RM = p.NO_RM
    JOIN poli po ON a.ID_POLI = po.ID_POLI
    WHERE a.TANGGAL_ANTRIAN = ?
    AND a.STATUS_ANTRIAN = 'Terlewat'
    ORDER BY a.WAKTU_AMBIL ASC
");

mysqli_stmt_bind_param($stmtTerlewat, "s", $tanggalHariIni);
mysqli_stmt_execute($stmtTerlewat);
$queryTerlewat = mysqli_stmt_get_result($stmtTerlewat);

// Mengambil notifikasi
$flash = get_flash();

$page_title = 'Manajemen Antrian';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8 p-5 md:p-8">

    <!-- Judul Halaman -->
    <div class="mb-6">
        <p class="text-sm text-slate-500">Manajemen Klinik</p>
        <h1 class="text-2xl font-bold text-slate-800">
            Manajemen Antrian
        </h1>
        <p class="text-sm text-slate-500 mt-1">
            Kelola dan pantau antrean pasien hari ini.
        </p>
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

    <!-- Statistik Antrean -->
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5 mb-6">

        <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
            <p class="text-sm text-slate-500">Total Antrean</p>
            <h2 class="mt-2 text-3xl font-bold text-slate-800">
                <?= e($totalAntrian); ?>
            </h2>
        </div>

        <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
            <p class="text-sm text-slate-500">Menunggu</p>
            <h2 class="mt-2 text-3xl font-bold text-amber-500">
                <?= e($totalMenunggu); ?>
            </h2>
        </div>

        <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
            <p class="text-sm text-slate-500">Sedang Dipanggil</p>
            <h2 class="mt-2 text-3xl font-bold text-blue-600">
                <?= e($totalDipanggil); ?>
            </h2>
        </div>

        <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
            <p class="text-sm text-slate-500">Pasien Hadir</p>
            <h2 class="mt-2 text-3xl font-bold text-green-600">
                <?= e($totalHadir); ?>
            </h2>
        </div>

        <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
            <p class="text-sm text-slate-500">Antrean Terlewat</p>
            <h2 class="mt-2 text-3xl font-bold text-red-500">
                <?= e($totalTerlewat); ?>
            </h2>
        </div>

    </div>

    <!-- Daftar Antrean Aktif -->
    <div class="rounded-xl border border-slate-200 bg-white shadow-sm mb-8">

        <div class="border-b border-slate-200 p-5">
            <h2 class="text-lg font-bold text-slate-800">
                Daftar Antrean Aktif
            </h2>
            <p class="text-sm text-slate-500">
                Tanggal <?= date('d-m-Y'); ?>
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">

                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="px-5 py-4">No.</th>
                        <th class="px-5 py-4">Nomor Antrean</th>
                        <th class="px-5 py-4">Nama Pasien</th>
                        <th class="px-5 py-4">Poli</th>
                        <th class="px-5 py-4">Waktu Ambil</th>
                        <th class="px-5 py-4">Status</th>
                        <th class="px-5 py-4">Pemanggilan</th>
                        <th class="px-5 py-4">Aksi</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-slate-100">

                    <?php if ($queryAktif && mysqli_num_rows($queryAktif) > 0): ?>

                        <?php $no = 1; ?>

                        <?php while ($row = mysqli_fetch_assoc($queryAktif)): ?>

                            <?php
                            $id = (int) $row['ID_ANTRIAN'];
                            $status = $row['STATUS_ANTRIAN'];
                            $jumlahPanggilan = $_SESSION['jumlah_panggilan'][$id] ?? 0;

                            $warnaStatus = [
                                'Menunggu' => 'bg-amber-100 text-amber-700',
                                'Dipanggil' => 'bg-blue-100 text-blue-700',
                                'Hadir' => 'bg-green-100 text-green-700'
                            ];

                            $warna = $warnaStatus[$status]
                                ?? 'bg-slate-100 text-slate-600';
                            ?>

                            <tr class="hover:bg-slate-50">

                                <td class="px-5 py-4 text-slate-500">
                                    <?= $no++; ?>
                                </td>

                                <td class="px-5 py-4 font-semibold text-slate-800">
                                    <?= e($row['NOMOR_ANTRIAN']); ?>
                                </td>

                                <td class="px-5 py-4 text-slate-700">
                                    <div class="font-medium text-slate-800"><?= e($row['NAMA_PASIEN']); ?></div>
                                    <div class="font-mono text-xs text-slate-400"><?= e($row['NO_RM']); ?></div>
                                </td>

                                <td class="px-5 py-4 text-slate-700">
                                    <?= e($row['NAMA_POLI']); ?>
                                </td>

                                <td class="px-5 py-4 text-slate-600">
                                    <?= e($row['WAKTU_AMBIL']); ?>
                                </td>

                                <td class="px-5 py-4">
                                    <span class="rounded-full px-3 py-1 text-xs font-semibold <?= $warna; ?>">
                                        <?= e($status); ?>
                                    </span>
                                </td>

                                <td class="px-5 py-4 text-slate-600">
                                    <?= e($jumlahPanggilan); ?> / 3
                                </td>

                                <td class="px-5 py-4">

                                    <?php if ($status === 'Menunggu' || $status === 'Dipanggil'): ?>

                                        <form method="POST" class="inline">
                                            <input type="hidden" name="csrf_token"
                                                value="<?= e($_SESSION['csrf_antrian']); ?>">
                                            <input type="hidden" name="id_antrian"
                                                value="<?= e($id); ?>">
                                            <input type="hidden" name="aksi" value="panggil">

                                            <button type="submit"
                                                class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white hover:bg-blue-700">
                                                🔊 Panggil
                                            </button>
                                        </form>

                                        <?php if ($status === 'Dipanggil'): ?>

                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?= e($_SESSION['csrf_antrian']); ?>">
                                                <input type="hidden" name="id_antrian"
                                                    value="<?= e($id); ?>">
                                                <input type="hidden" name="aksi" value="hadir">

                                                <button type="submit"
                                                    class="rounded-lg bg-green-600 px-3 py-2 text-xs font-semibold text-white hover:bg-green-700">
                                                    Pasien Hadir
                                                </button>
                                            </form>

                                        <?php endif; ?>

                                    <?php else: ?>

                                        <span class="text-xs text-slate-400">
                                            Tidak ada aksi
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8" class="px-5 py-8 text-center text-slate-500">
                                Belum ada antrean aktif hari ini.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>
            </table>
        </div>
    </div>

    <!-- Daftar Pasien Hadir -->
    <div class="rounded-xl border border-green-200 bg-white shadow-sm mb-8">

        <div class="border-b border-green-100 bg-green-50 p-5">
            <h2 class="text-lg font-bold text-green-700">
                Daftar Pasien Hadir
            </h2>
            <p class="text-sm text-green-600">
                Pasien yang sudah dikonfirmasi hadir dan siap menunggu pemeriksaan.
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="px-5 py-4">No.</th>
                        <th class="px-5 py-4">Nomor Antrean</th>
                        <th class="px-5 py-4">Nama Pasien</th>
                        <th class="px-5 py-4">Poli</th>
                        <th class="px-5 py-4">Waktu Ambil</th>
                        <th class="px-5 py-4">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if ($queryHadir && mysqli_num_rows($queryHadir) > 0): ?>
                        <?php $noHadir = 1; ?>
                        <?php while ($row = mysqli_fetch_assoc($queryHadir)): ?>
                            <tr class="hover:bg-green-50">
                                <td class="px-5 py-4 text-slate-500"><?= $noHadir++; ?></td>
                                <td class="px-5 py-4 font-semibold text-slate-800"><?= e($row['NOMOR_ANTRIAN']); ?></td>
                                <td class="px-5 py-4 text-slate-700">
                                    <div class="font-medium text-slate-800"><?= e($row['NAMA_PASIEN']); ?></div>
                                    <div class="font-mono text-xs text-slate-400"><?= e($row['NO_RM']); ?></div>
                                </td>
                                <td class="px-5 py-4 text-slate-700"><?= e($row['NAMA_POLI']); ?></td>
                                <td class="px-5 py-4 text-slate-600"><?= e($row['WAKTU_AMBIL']); ?></td>
                                <td class="px-5 py-4">
                                    <span class="rounded-full bg-green-100 px-3 py-1 text-xs font-semibold text-green-700">Hadir</span>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="px-5 py-8 text-center text-slate-500">
                                Belum ada pasien yang dikonfirmasi hadir.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Daftar Antrean Terlewat -->
    <div class="rounded-xl border border-red-200 bg-white shadow-sm">

        <div class="border-b border-red-100 bg-red-50 p-5">
            <h2 class="text-lg font-bold text-red-700">
                Daftar Antrean Terlewat
            </h2>
            <p class="text-sm text-red-600">
                Pasien yang belum merespons setelah 3 kali pemanggilan.
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">

                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="px-5 py-4">No.</th>
                        <th class="px-5 py-4">Nomor Antrean</th>
                        <th class="px-5 py-4">Nama Pasien</th>
                        <th class="px-5 py-4">Poli</th>
                        <th class="px-5 py-4">Waktu Ambil</th>
                        <th class="px-5 py-4">Status</th>
                        <th class="px-5 py-4">Aksi</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-slate-100">

                    <?php if ($queryTerlewat && mysqli_num_rows($queryTerlewat) > 0): ?>

                        <?php $noTerlewat = 1; ?>

                        <?php while ($row = mysqli_fetch_assoc($queryTerlewat)): ?>

                            <tr class="hover:bg-red-50">

                                <td class="px-5 py-4 text-slate-500">
                                    <?= $noTerlewat++; ?>
                                </td>

                                <td class="px-5 py-4 font-semibold text-slate-800">
                                    <?= e($row['NOMOR_ANTRIAN']); ?>
                                </td>

                                <td class="px-5 py-4 text-slate-700">
                                    <div class="font-medium text-slate-800"><?= e($row['NAMA_PASIEN']); ?></div>
                                    <div class="font-mono text-xs text-slate-400"><?= e($row['NO_RM']); ?></div>
                                </td>

                                <td class="px-5 py-4 text-slate-700">
                                    <?= e($row['NAMA_POLI']); ?>
                                </td>

                                <td class="px-5 py-4 text-slate-600">
                                    <?= e($row['WAKTU_AMBIL']); ?>
                                </td>

                                <td class="px-5 py-4">
                                    <span class="rounded-full bg-red-100 px-3 py-1 text-xs font-semibold text-red-700">
                                        Terlewat
                                    </span>
                                </td>

                                <td class="px-5 py-4">
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token"
                                            value="<?= e($_SESSION['csrf_antrian']); ?>">
                                        <input type="hidden" name="id_antrian"
                                            value="<?= e($row['ID_ANTRIAN']); ?>">
                                        <input type="hidden" name="aksi" value="panggil_kembali">

                                        <button type="submit"
                                            class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-700">
                                            Panggil Kembali
                                        </button>
                                    </form>

                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token"
                                            value="<?= e($_SESSION['csrf_antrian']); ?>">
                                        <input type="hidden" name="id_antrian"
                                            value="<?= e($row['ID_ANTRIAN']); ?>">
                                        <input type="hidden" name="aksi" value="hadir">

                                        <button type="submit"
                                            class="rounded-lg bg-green-600 px-3 py-2 text-xs font-semibold text-white hover:bg-green-700">
                                            ✓ Tandai Hadir
                                        </button>
                                    </form>
                                </td>

                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7" class="px-5 py-8 text-center text-slate-500">
                                Belum ada antrean yang terlewat.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>
            </table>
        </div>
    </div>

</main>

<!-- Fitur Pemanggilan Suara -->
<script>
const teksPengumuman = <?= json_encode(
    $flash['voice'] ?? '',
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
); ?>;

// Membacakan pengumuman
function bicara(teks) {
    if (!teks || !('speechSynthesis' in window)) {
        alert('Fitur suara tidak didukung oleh browser ini.');
        return;
    }

    const teksSuara = teks.replace(
        /Nomor antrean ([A-J])(\d{3})/i,
        function(match, huruf, angka) {
            const nomor = angka.split('').map(angka =>
                angka === '0' ? 'kosong' : angka
            ).join(' ');

            return 'Nomor antrean ' + huruf + ' ' + nomor;
        }
    );

    window.speechSynthesis.cancel();

    const suara = new SpeechSynthesisUtterance(teksSuara);
    suara.lang = 'id-ID';
    suara.rate = 0.9;
    suara.pitch = 1;
    suara.volume = 1;

    window.speechSynthesis.speak(suara);
}

// Pengumuman otomatis setelah pasien dipanggil
if (teksPengumuman) {
    window.addEventListener('load', function () {
        setTimeout(function () {
            bicara(teksPengumuman);
        }, 700);
    });
}
</script>

<?php
mysqli_stmt_close($stmtAktif);
mysqli_stmt_close($stmtHadir);
mysqli_stmt_close($stmtTerlewat);
require_once __DIR__ . '/../includes/footer.php';
?>