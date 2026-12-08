<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title = 'Dokter dan Jadwal Praktik';

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// =========================================================================
// PROSES AKSI FORM (POST) - DOKTER & JADWAL PRAKTIK
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. TAMBAH DOKTER
    if ($action === 'tambah_dokter') {
        $id_poli       = (int) ($_POST['id_poli'] ?? 0);
        $sip           = trim($_POST['sip'] ?? '');
        $nama_dokter   = trim($_POST['nama_dokter'] ?? '');
        $jenis_kelamin = $_POST['jenis_kelamin'] ?? '';
        $spesialisasi  = trim($_POST['spesialisasi'] ?? '');
        $no_telepon    = trim($_POST['no_telepon'] ?? '');
        $biaya_jasa    = (float) ($_POST['biaya_jasa'] ?? 0);

        if ($id_poli <= 0 || $sip === '' || $nama_dokter === '' || !in_array($jenis_kelamin, ['L', 'P']) || $spesialisasi === '' || $no_telepon === '') {
            $_SESSION['flash_error'] = 'Semua kolom data dokter wajib diisi dengan benar.';
        } else {
            // Cek duplikat SIP
            $cek = mysqli_prepare($conn, 'SELECT ID_DOKTER FROM DOKTER WHERE SIP = ? LIMIT 1');
            mysqli_stmt_bind_param($cek, 's', $sip);
            mysqli_stmt_execute($cek);
            mysqli_stmt_store_result($cek);

            if (mysqli_stmt_num_rows($cek) > 0) {
                $_SESSION['flash_error'] = 'Nomor SIP sudah terdaftar pada dokter lain.';
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    'INSERT INTO DOKTER (ID_POLI, SIP, NAMA_DOKTER, JENIS_KELAMIN, SPESIALISASI, NO_TELEPON, BIAYA_JASA)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param($stmt, 'isssssd', $id_poli, $sip, $nama_dokter, $jenis_kelamin, $spesialisasi, $no_telepon, $biaya_jasa);
                if (mysqli_stmt_execute($stmt)) {
                    $_SESSION['flash_success'] = 'Data dokter berhasil ditambahkan.';
                } else {
                    $_SESSION['flash_error'] = 'Gagal menambahkan data dokter.';
                }
                mysqli_stmt_close($stmt);
            }
            mysqli_stmt_close($cek);
        }
        redirect('pages/dokter.php');
    }

    // 2. EDIT DOKTER
    if ($action === 'edit_dokter') {
        $id_dokter     = (int) ($_POST['id_dokter'] ?? 0);
        $id_poli       = (int) ($_POST['id_poli'] ?? 0);
        $sip           = trim($_POST['sip'] ?? '');
        $nama_dokter   = trim($_POST['nama_dokter'] ?? '');
        $jenis_kelamin = $_POST['jenis_kelamin'] ?? '';
        $spesialisasi  = trim($_POST['spesialisasi'] ?? '');
        $no_telepon    = trim($_POST['no_telepon'] ?? '');
        $biaya_jasa    = (float) ($_POST['biaya_jasa'] ?? 0);

        if ($id_dokter <= 0 || $id_poli <= 0 || $sip === '' || $nama_dokter === '' || !in_array($jenis_kelamin, ['L', 'P']) || $spesialisasi === '' || $no_telepon === '') {
            $_SESSION['flash_error'] = 'Semua kolom perubahan data dokter wajib diisi.';
        } else {
            // Cek duplikat SIP selain milik dokter ini sendiri
            $cek = mysqli_prepare($conn, 'SELECT ID_DOKTER FROM DOKTER WHERE SIP = ? AND ID_DOKTER != ? LIMIT 1');
            mysqli_stmt_bind_param($cek, 'si', $sip, $id_dokter);
            mysqli_stmt_execute($cek);
            mysqli_stmt_store_result($cek);

            if (mysqli_stmt_num_rows($cek) > 0) {
                $_SESSION['flash_error'] = 'Nomor SIP tersebut sudah digunakan oleh dokter lain.';
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    'UPDATE DOKTER 
                     SET ID_POLI = ?, SIP = ?, NAMA_DOKTER = ?, JENIS_KELAMIN = ?, SPESIALISASI = ?, NO_TELEPON = ?, BIAYA_JASA = ?
                     WHERE ID_DOKTER = ?'
                );
                mysqli_stmt_bind_param($stmt, 'isssssdi', $id_poli, $sip, $nama_dokter, $jenis_kelamin, $spesialisasi, $no_telepon, $biaya_jasa, $id_dokter);
                if (mysqli_stmt_execute($stmt)) {
                    $_SESSION['flash_success'] = 'Data dokter berhasil diperbarui.';
                } else {
                    $_SESSION['flash_error'] = 'Gagal memperbarui data dokter.';
                }
                mysqli_stmt_close($stmt);
            }
            mysqli_stmt_close($cek);
        }
        redirect('pages/dokter.php');
    }

    // 3. HAPUS DOKTER
    if ($action === 'hapus_dokter') {
        $id_dokter = (int) ($_POST['id_dokter'] ?? 0);
        if ($id_dokter > 0) {
            try {
                $stmt = mysqli_prepare($conn, 'DELETE FROM DOKTER WHERE ID_DOKTER = ?');
                mysqli_stmt_bind_param($stmt, 'i', $id_dokter);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                $_SESSION['flash_success'] = 'Data dokter berhasil dihapus.';
            } catch (mysqli_sql_exception $e) {
                $_SESSION['flash_error'] = 'Dokter tidak dapat dihapus karena masih memiliki jadwal praktik atau riwayat kunjungan pasien.';
            }
        }
        redirect('pages/dokter.php');
    }

    // 4. TAMBAH JADWAL PRAKTIK
    if ($action === 'tambah_jadwal') {
        $id_dokter   = (int) ($_POST['id_dokter'] ?? 0);
        $hari        = trim($_POST['hari'] ?? '');
        $jam_mulai   = trim($_POST['jam_mulai'] ?? '');
        $jam_selesai = trim($_POST['jam_selesai'] ?? '');

        $daftar_hari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];

        if ($id_dokter <= 0 || !in_array($hari, $daftar_hari) || $jam_mulai === '' || $jam_selesai === '') {
            $_SESSION['flash_error'] = 'Semua kolom jadwal praktik wajib diisi.';
        } elseif ($jam_selesai <= $jam_mulai) {
            $_SESSION['flash_error'] = 'Jam selesai harus lebih akhir daripada jam mulai.';
        } else {
            // Cek bentrok jadwal dokter pada hari yang sama
            $cek = mysqli_prepare(
                $conn,
                'SELECT ID_JADWAL FROM JADWAL_PRAKTIK 
                 WHERE ID_DOKTER = ? AND HARI = ? AND (? < JAM_SELESAI AND ? > JAM_MULAI) LIMIT 1'
            );
            mysqli_stmt_bind_param($cek, 'isss', $id_dokter, $hari, $jam_mulai, $jam_selesai);
            mysqli_stmt_execute($cek);
            mysqli_stmt_store_result($cek);

            if (mysqli_stmt_num_rows($cek) > 0) {
                $_SESSION['flash_error'] = 'Jadwal bentrok! Dokter tersebut sudah memiliki jadwal di jam yang beririsan pada hari ' . $hari . '.';
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    'INSERT INTO JADWAL_PRAKTIK (ID_DOKTER, HARI, JAM_MULAI, JAM_SELESAI) VALUES (?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param($stmt, 'isss', $id_dokter, $hari, $jam_mulai, $jam_selesai);
                if (mysqli_stmt_execute($stmt)) {
                    $_SESSION['flash_success'] = 'Jadwal praktik berhasil ditambahkan.';
                } else {
                    $_SESSION['flash_error'] = 'Gagal menambahkan jadwal praktik.';
                }
                mysqli_stmt_close($stmt);
            }
            mysqli_stmt_close($cek);
        }
        redirect('pages/dokter.php');
    }

    // 5. EDIT JADWAL PRAKTIK
    if ($action === 'edit_jadwal') {
        $id_jadwal   = (int) ($_POST['id_jadwal'] ?? 0);
        $id_dokter   = (int) ($_POST['id_dokter'] ?? 0);
        $hari        = trim($_POST['hari'] ?? '');
        $jam_mulai   = trim($_POST['jam_mulai'] ?? '');
        $jam_selesai = trim($_POST['jam_selesai'] ?? '');

        $daftar_hari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];

        if ($id_jadwal <= 0 || $id_dokter <= 0 || !in_array($hari, $daftar_hari) || $jam_mulai === '' || $jam_selesai === '') {
            $_SESSION['flash_error'] = 'Semua kolom perubahan jadwal praktik wajib diisi.';
        } elseif ($jam_selesai <= $jam_mulai) {
            $_SESSION['flash_error'] = 'Jam selesai harus lebih akhir daripada jam mulai.';
        } else {
            $cek = mysqli_prepare(
                $conn,
                'SELECT ID_JADWAL FROM JADWAL_PRAKTIK 
                 WHERE ID_DOKTER = ? AND HARI = ? AND ID_JADWAL != ? AND (? < JAM_SELESAI AND ? > JAM_MULAI) LIMIT 1'
            );
            mysqli_stmt_bind_param($cek, 'isiss', $id_dokter, $hari, $id_jadwal, $jam_mulai, $jam_selesai);
            mysqli_stmt_execute($cek);
            mysqli_stmt_store_result($cek);

            if (mysqli_stmt_num_rows($cek) > 0) {
                $_SESSION['flash_error'] = 'Perubahan jadwal bentrok dengan jadwal dokter lain yang sudah ada di hari ' . $hari . '.';
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    'UPDATE JADWAL_PRAKTIK SET ID_DOKTER = ?, HARI = ?, JAM_MULAI = ?, JAM_SELESAI = ? WHERE ID_JADWAL = ?'
                );
                mysqli_stmt_bind_param($stmt, 'isssi', $id_dokter, $hari, $jam_mulai, $jam_selesai, $id_jadwal);
                if (mysqli_stmt_execute($stmt)) {
                    $_SESSION['flash_success'] = 'Jadwal praktik berhasil diperbarui.';
                } else {
                    $_SESSION['flash_error'] = 'Gagal memperbarui jadwal praktik.';
                }
                mysqli_stmt_close($stmt);
            }
            mysqli_stmt_close($cek);
        }
        redirect('pages/dokter.php');
    }

    // 6. HAPUS JADWAL PRAKTIK
    if ($action === 'hapus_jadwal') {
        $id_jadwal = (int) ($_POST['id_jadwal'] ?? 0);
        if ($id_jadwal > 0) {
            $stmt = mysqli_prepare($conn, 'DELETE FROM JADWAL_PRAKTIK WHERE ID_JADWAL = ?');
            mysqli_stmt_bind_param($stmt, 'i', $id_jadwal);
            if (mysqli_stmt_execute($stmt)) {
                $_SESSION['flash_success'] = 'Jadwal praktik berhasil dihapus.';
            } else {
                $_SESSION['flash_error'] = 'Gagal menghapus jadwal praktik.';
            }
            mysqli_stmt_close($stmt);
        }
        redirect('pages/dokter.php');
    }
}

// =========================================================================
// AMBIL DATA UNTUK DITAMPILKAN (READ)
// =========================================================================
$poli_list = [];
$res_poli = mysqli_query($conn, 'SELECT ID_POLI, NAMA_POLI FROM POLI ORDER BY NAMA_POLI ASC');
if ($res_poli) {
    while ($p = mysqli_fetch_assoc($res_poli)) {
        $poli_list[] = $p;
    }
}

$dokter_list = [];
$res_dokter = mysqli_query(
    $conn,
    'SELECT d.*, p.NAMA_POLI 
     FROM DOKTER d 
     JOIN POLI p ON d.ID_POLI = p.ID_POLI 
     ORDER BY d.NAMA_DOKTER ASC'
);
if ($res_dokter) {
    while ($d = mysqli_fetch_assoc($res_dokter)) {
        $dokter_list[] = $d;
    }
}

$jadwal_list = [];
$res_jadwal = mysqli_query(
    $conn,
    "SELECT j.*, d.NAMA_DOKTER, d.SPESIALISASI, p.NAMA_POLI 
     FROM JADWAL_PRAKTIK j
     JOIN DOKTER d ON j.ID_DOKTER = d.ID_DOKTER
     JOIN POLI p ON d.ID_POLI = p.ID_POLI
     ORDER BY FIELD(j.HARI, 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'), j.JAM_MULAI ASC"
);
if ($res_jadwal) {
    while ($j = mysqli_fetch_assoc($res_jadwal)) {
        $jadwal_list[] = $j;
    }
}

$daftar_hari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="flex-1 p-5 md:p-8">
    <!-- Header Halaman -->
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Manajemen Tenaga Medis</p>
            <h1 class="text-2xl font-bold text-slate-900">Dokter dan Jadwal Praktik</h1>
        </div>
    </div>

    <!-- Notifikasi Sukses / Error -->
    <?php if ($flash_success !== ''): ?>
        <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <?= e($flash_success) ?>
        </div>
    <?php endif; ?>

    <?php if ($flash_error !== ''): ?>
        <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
            <?= e($flash_error) ?>
        </div>
    <?php endif; ?>

    <!-- =================================================================== -->
    <!-- BAGIAN 1: TABEL DATA DOKTER                                         -->
    <!-- =================================================================== -->
    <section class="mb-8 rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <div>
                <h2 class="text-lg font-semibold text-slate-800">Daftar Dokter</h2>
                <p class="text-xs text-slate-500">Total <?= count($dokter_list) ?> dokter terdaftar</p>
            </div>
            <button type="button" onclick="openModal('modalTambahDokter')"
                class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">
                + Tambah Dokter
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-6 py-3">SIP</th>
                        <th class="px-6 py-3">Nama Dokter</th>
                        <th class="px-6 py-3">Poli</th>
                        <th class="px-6 py-3">Spesialisasi</th>
                        <th class="px-6 py-3">No. Telepon</th>
                        <th class="px-6 py-3 text-right">Biaya Jasa</th>
                        <th class="px-6 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($dokter_list)): ?>
                        <tr>
                            <td colspan="7" class="px-6 py-8 text-center text-slate-500">Belum ada data dokter.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($dokter_list as $d): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="px-6 py-4 font-mono text-xs text-slate-600"><?= e($d['SIP']) ?></td>
                                <td class="px-6 py-4 font-medium text-slate-900">
                                    <?= e($d['NAMA_DOKTER']) ?>
                                    <span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">
                                        <?= e($d['JENIS_KELAMIN']) ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4">
                                    <span class="rounded-full bg-teal-50 px-2.5 py-1 text-xs font-medium text-teal-700">
                                        <?= e($d['NAMA_POLI']) ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-slate-600"><?= e($d['SPESIALISASI']) ?></td>
                                <td class="px-6 py-4 text-slate-600"><?= e($d['NO_TELEPON']) ?></td>
                                <td class="px-6 py-4 text-right font-medium text-slate-800">
                                    Rp <?= number_format((float) $d['BIAYA_JASA'], 0, ',', '.') ?>
                                </td>
                                <td class="px-6 py-4 text-center">
                                    <div class="inline-flex items-center gap-2">
                                        <button type="button"
                                            onclick='openEditDokter(<?= json_encode($d, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                                            class="rounded-md border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100">
                                            Edit
                                        </button>
                                        <form method="POST" class="inline" onsubmit="return confirm('Yakin ingin menghapus dokter <?= e($d['NAMA_DOKTER']) ?>?');">
                                            <input type="hidden" name="action" value="hapus_dokter">
                                            <input type="hidden" name="id_dokter" value="<?= (int) $d['ID_DOKTER'] ?>">
                                            <button type="submit"
                                                class="rounded-md border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100">
                                                Hapus
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- =================================================================== -->
    <!-- BAGIAN 2: TABEL JADWAL PRAKTIK DOKTER                               -->
    <!-- =================================================================== -->
    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <div>
                <h2 class="text-lg font-semibold text-slate-800">Jadwal Praktik Dokter</h2>
                <p class="text-xs text-slate-500">Total <?= count($jadwal_list) ?> sesi jadwal aktif</p>
            </div>
            <button type="button" onclick="openModal('modalTambahJadwal')"
                class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">
                + Tambah Jadwal
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-6 py-3">Hari</th>
                        <th class="px-6 py-3">Jam Praktik</th>
                        <th class="px-6 py-3">Nama Dokter</th>
                        <th class="px-6 py-3">Poli / Spesialisasi</th>
                        <th class="px-6 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($jadwal_list)): ?>
                        <tr>
                            <td colspan="5" class="px-6 py-8 text-center text-slate-500">Belum ada jadwal praktik terdaftar.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($jadwal_list as $j): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="px-6 py-4 font-semibold text-slate-800"><?= e($j['HARI']) ?></td>
                                <td class="px-6 py-4 font-mono text-xs text-slate-700">
                                    <?= e(substr($j['JAM_MULAI'], 0, 5)) ?> - <?= e(substr($j['JAM_SELESAI'], 0, 5)) ?> WITA
                                </td>
                                <td class="px-6 py-4 font-medium text-slate-900"><?= e($j['NAMA_DOKTER']) ?></td>
                                <td class="px-6 py-4 text-slate-600">
                                    <span class="font-medium text-teal-700"><?= e($j['NAMA_POLI']) ?></span>
                                    <span class="text-xs text-slate-400"> • <?= e($j['SPESIALISASI']) ?></span>
                                </td>
                                <td class="px-6 py-4 text-center">
                                    <div class="inline-flex items-center gap-2">
                                        <button type="button"
                                            onclick='openEditJadwal(<?= json_encode($j, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                                            class="rounded-md border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100">
                                            Edit
                                        </button>
                                        <form method="POST" class="inline" onsubmit="return confirm('Yakin ingin menghapus jadwal praktik ini?');">
                                            <input type="hidden" name="action" value="hapus_jadwal">
                                            <input type="hidden" name="id_jadwal" value="<?= (int) $j['ID_JADWAL'] ?>">
                                            <button type="submit"
                                                class="rounded-md border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100">
                                                Hapus
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- ======================================================================= -->
<!-- MODAL 1: TAMBAH DOKTER                                                  -->
<!-- ======================================================================= -->
<div id="modalTambahDokter" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <h3 class="text-lg font-bold text-slate-900">Tambah Dokter Baru</h3>
            <button type="button" onclick="closeModal('modalTambahDokter')" class="text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="tambah_dokter">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Nomor SIP</label>
                    <input type="text" name="sip" required placeholder="Contoh: SIP-005-2026"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Poli</label>
                    <select name="id_poli" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                        <option value="">-- Pilih Poli --</option>
                        <?php foreach ($poli_list as $p): ?>
                            <option value="<?= (int) $p['ID_POLI'] ?>"><?= e($p['NAMA_POLI']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Nama Lengkap & Gelar</label>
                <input type="text" name="nama_dokter" required placeholder="Contoh: dr. Siti Aminah"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jenis Kelamin</label>
                    <select name="jenis_kelamin" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                        <option value="L">Laki-laki (L)</option>
                        <option value="P">Perempuan (P)</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Spesialisasi</label>
                    <input type="text" name="spesialisasi" required placeholder="Contoh: Dokter Umum"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">No. Telepon</label>
                    <input type="text" name="no_telepon" required placeholder="0812xxxxxxxx"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Biaya Jasa (Rp)</label>
                    <input type="number" name="biaya_jasa" required min="0" step="1000" placeholder="75000"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="closeModal('modalTambahDokter')"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Simpan Dokter</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL 2: EDIT DOKTER                                                    -->
<!-- ======================================================================= -->
<div id="modalEditDokter" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <h3 class="text-lg font-bold text-slate-900">Edit Data Dokter</h3>
            <button type="button" onclick="closeModal('modalEditDokter')" class="text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="edit_dokter">
            <input type="hidden" name="id_dokter" id="edit_id_dokter">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Nomor SIP</label>
                    <input type="text" name="sip" id="edit_sip" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Poli</label>
                    <select name="id_poli" id="edit_id_poli" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                        <?php foreach ($poli_list as $p): ?>
                            <option value="<?= (int) $p['ID_POLI'] ?>"><?= e($p['NAMA_POLI']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Nama Lengkap & Gelar</label>
                <input type="text" name="nama_dokter" id="edit_nama_dokter" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jenis Kelamin</label>
                    <select name="jenis_kelamin" id="edit_jenis_kelamin" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                        <option value="L">Laki-laki (L)</option>
                        <option value="P">Perempuan (P)</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Spesialisasi</label>
                    <input type="text" name="spesialisasi" id="edit_spesialisasi" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">No. Telepon</label>
                    <input type="text" name="no_telepon" id="edit_no_telepon" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Biaya Jasa (Rp)</label>
                    <input type="number" name="biaya_jasa" id="edit_biaya_jasa" required min="0" step="1000"
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="closeModal('modalEditDokter')"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL 3: TAMBAH JADWAL PRAKTIK                                          -->
<!-- ======================================================================= -->
<div id="modalTambahJadwal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <h3 class="text-lg font-bold text-slate-900">Tambah Jadwal Praktik</h3>
            <button type="button" onclick="closeModal('modalTambahJadwal')" class="text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="tambah_jadwal">
            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Pilih Dokter</label>
                <select name="id_dokter" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                    <option value="">-- Pilih Dokter --</option>
                    <?php foreach ($dokter_list as $d): ?>
                        <option value="<?= (int) $d['ID_DOKTER'] ?>">
                            <?= e($d['NAMA_DOKTER']) ?> (<?= e($d['NAMA_POLI']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Hari Praktik</label>
                <select name="hari" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                    <?php foreach ($daftar_hari as $h): ?>
                        <option value="<?= $h ?>"><?= $h ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jam Mulai</label>
                    <input type="time" name="jam_mulai" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jam Selesai</label>
                    <input type="time" name="jam_selesai" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="closeModal('modalTambahJadwal')"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Simpan Jadwal</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL 4: EDIT JADWAL PRAKTIK                                            -->
<!-- ======================================================================= -->
<div id="modalEditJadwal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <h3 class="text-lg font-bold text-slate-900">Edit Jadwal Praktik</h3>
            <button type="button" onclick="closeModal('modalEditJadwal')" class="text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="edit_jadwal">
            <input type="hidden" name="id_jadwal" id="edit_id_jadwal">
            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Pilih Dokter</label>
                <select name="id_dokter" id="edit_jadwal_id_dokter" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                    <?php foreach ($dokter_list as $d): ?>
                        <option value="<?= (int) $d['ID_DOKTER'] ?>">
                            <?= e($d['NAMA_DOKTER']) ?> (<?= e($d['NAMA_POLI']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Hari Praktik</label>
                <select name="hari" id="edit_jadwal_hari" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                    <?php foreach ($daftar_hari as $h): ?>
                        <option value="<?= $h ?>"><?= $h ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jam Mulai</label>
                    <input type="time" name="jam_mulai" id="edit_jadwal_jam_mulai" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jam Selesai</label>
                    <input type="time" name="jam_selesai" id="edit_jadwal_jam_selesai" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="closeModal('modalEditJadwal')"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.remove('hidden');
        el.classList.add('flex');
    }
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.add('hidden');
        el.classList.remove('flex');
    }
}

function openEditDokter(data) {
    document.getElementById('edit_id_dokter').value = data.ID_DOKTER;
    document.getElementById('edit_sip').value = data.SIP;
    document.getElementById('edit_id_poli').value = data.ID_POLI;
    document.getElementById('edit_nama_dokter').value = data.NAMA_DOKTER;
    document.getElementById('edit_jenis_kelamin').value = data.JENIS_KELAMIN;
    document.getElementById('edit_spesialisasi').value = data.SPESIALISASI;
    document.getElementById('edit_no_telepon').value = data.NO_TELEPON;
    document.getElementById('edit_biaya_jasa').value = parseFloat(data.BIAYA_JASA);
    openModal('modalEditDokter');
}

function openEditJadwal(data) {
    document.getElementById('edit_id_jadwal').value = data.ID_JADWAL;
    document.getElementById('edit_jadwal_id_dokter').value = data.ID_DOKTER;
    document.getElementById('edit_jadwal_hari').value = data.HARI;
    document.getElementById('edit_jadwal_jam_mulai').value = data.JAM_MULAI.substring(0, 5);
    document.getElementById('edit_jadwal_jam_selesai').value = data.JAM_SELESAI.substring(0, 5);
    openModal('modalEditJadwal');
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>