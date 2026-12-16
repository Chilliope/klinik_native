<?php
session_start();

require_once __DIR__ . '/../includes/auth.php';
require_login();

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Makassar');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* =========================================================
   PENGATURAN HALAMAN
   Mengelola pendaftaran pasien baru dan membuat nomor antrean berdasarkan poli tujuan.
========================================================= */

if (!function_exists('e')) {
    function e($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (empty($_SESSION['csrf_pendaftaran'])) {
    $_SESSION['csrf_pendaftaran'] = bin2hex(random_bytes(32));
}

function flashPendaftaran($type, $message) {
    $_SESSION['flash_pendaftaran'] = ['type' => $type, 'message' => $message];
}

function nomorRMBaru($conn) {
    $result = mysqli_query($conn, "
        SELECT NO_RM FROM pasien
        WHERE NO_RM REGEXP '^RM[0-9]+$'
        ORDER BY CAST(SUBSTRING(NO_RM, 3) AS UNSIGNED) DESC LIMIT 1
    ");
    $data = mysqli_fetch_assoc($result);
    $nomor = $data ? ((int) substr($data['NO_RM'], 2) + 1) : 1;
    do {
        $noRM = 'RM' . str_pad((string) $nomor, 3, '0', STR_PAD_LEFT);
        $stmt = mysqli_prepare($conn, 'SELECT 1 FROM pasien WHERE NO_RM = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 's', $noRM);
        mysqli_stmt_execute($stmt);
        $ada = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
        mysqli_stmt_close($stmt);
        if ($ada) $nomor++;
    } while ($ada);
    return $noRM;
}

/* Ambil daftar poli dari database untuk pilihan pada formulir. */
$daftarPoli = [];
$resultPoli = mysqli_query($conn, 'SELECT ID_POLI, NAMA_POLI FROM poli ORDER BY ID_POLI ASC');
while ($rowPoli = mysqli_fetch_assoc($resultPoli)) $daftarPoli[] = $rowPoli;

/* =========================================================
   PROSES PENDAFTARAN PASIEN DAN PEMBUATAN ANTREAN
   Pasien baru/lama + poli -> langsung masuk tabel antrian.
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lockDidapat = false;
    $lockRMDidapat = false;
    $transaksiAktif = false;
    $lockNama = '';
    $lockRM = 'klinik_rm_pasien';
    $idPoli = filter_var($_POST['id_poli'] ?? null, FILTER_VALIDATE_INT);

    try {
        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['csrf_pendaftaran'], $token)) {
            throw new Exception('Sesi formulir tidak valid. Silakan muat ulang halaman.');
        }
        if (!$idPoli) throw new Exception('Silakan pilih poli tujuan.');

        $stmt = mysqli_prepare($conn, 'SELECT ID_POLI, NAMA_POLI FROM poli WHERE ID_POLI = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'i', $idPoli);
        mysqli_stmt_execute($stmt);
        $poliDipilih = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$poliDipilih) throw new Exception('Poli tujuan tidak ditemukan.');

        mysqli_begin_transaction($conn);
        $transaksiAktif = true;

        // Pendaftaran ini khusus pasien baru. Pengelolaan pasien lama dilakukan pada halaman Kunjungan.
        $nik = trim($_POST['nik'] ?? '');
        $nama = trim($_POST['nama_pasien'] ?? '');
        $jk = $_POST['jenis_kelamin'] ?? '';
        $tanggal = $_POST['tanggal_lahir'] ?? '';
        $darah = $_POST['golongan_darah'] ?? '';
        $alamat = trim($_POST['alamat'] ?? '');
        $bpjs = trim($_POST['no_bpjs'] ?? '');

        if (!preg_match('/^[0-9]{16}$/', $nik)) throw new Exception('NIK wajib terdiri dari 16 digit angka.');
        if ($nama === '' || mb_strlen($nama) > 100) throw new Exception('Nama pasien wajib diisi dan maksimal 100 karakter.');
        if (!in_array($jk, ['L', 'P'], true)) throw new Exception('Silakan pilih jenis kelamin pasien.');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || !checkdate((int)substr($tanggal,5,2), (int)substr($tanggal,8,2), (int)substr($tanggal,0,4)) || $tanggal > date('Y-m-d')) {
            throw new Exception('Tanggal lahir tidak valid.');
        }
        if (!in_array($darah, ['', 'A', 'B', 'AB', 'O'], true)) throw new Exception('Pilihan golongan darah tidak valid.');
        if ($alamat === '' || mb_strlen($alamat) > 255) throw new Exception('Alamat wajib diisi dan maksimal 255 karakter.');
        if ($bpjs !== '' && !preg_match('/^[0-9]{13}$/', $bpjs)) throw new Exception('Nomor BPJS harus terdiri dari 13 digit angka.');

        $stmt = mysqli_prepare($conn, 'SELECT GET_LOCK(?, 10) AS hasil');
        mysqli_stmt_bind_param($stmt, 's', $lockRM);
        mysqli_stmt_execute($stmt);
        $hasilLockRM = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ((int)($hasilLockRM['hasil'] ?? 0) !== 1) throw new Exception('Sistem sedang membuat nomor RM. Silakan coba kembali.');
        $lockRMDidapat = true;

        $stmt = mysqli_prepare($conn, 'SELECT NO_RM FROM pasien WHERE NIK = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 's', $nik);
        mysqli_stmt_execute($stmt);
        $pasienNIK = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($pasienNIK) throw new Exception('NIK sudah terdaftar dengan No. RM ' . $pasienNIK['NO_RM'] . '. Silakan lanjutkan melalui halaman Kunjungan.');
        if ($bpjs !== '') {
            $stmt = mysqli_prepare($conn, 'SELECT NO_RM FROM pasien WHERE NO_BPJS = ? LIMIT 1');
            mysqli_stmt_bind_param($stmt, 's', $bpjs);
            mysqli_stmt_execute($stmt);
            $pasienBPJS = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($pasienBPJS) throw new Exception('Nomor BPJS sudah digunakan oleh pasien dengan No. RM ' . $pasienBPJS['NO_RM'] . '.');
        }

        $noRM = nomorRMBaru($conn);
        $darahDB = $darah === '' ? null : $darah;
        $bpjsDB = $bpjs === '' ? null : $bpjs;
        $stmt = mysqli_prepare($conn, 'INSERT INTO pasien (NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN, TANGGAL_LAHIR, GOLONGAN_DARAH, ALAMAT, NO_BPJS) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($stmt, 'ssssssss', $noRM, $nik, $nama, $jk, $tanggal, $darahDB, $alamat, $bpjsDB);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $pasien = ['NO_RM' => $noRM, 'NIK' => $nik, 'NAMA_PASIEN' => $nama];

        // Kunci nomor antrean per poli dan tanggal agar nomor tidak ganda.
        $tanggalAntrian = date('Y-m-d');
        $lockNama = 'antrian_' . $idPoli . '_' . $tanggalAntrian;
        $stmt = mysqli_prepare($conn, 'SELECT GET_LOCK(?, 10) AS hasil');
        mysqli_stmt_bind_param($stmt, 's', $lockNama);
        mysqli_stmt_execute($stmt);
        $hasilLock = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ((int)($hasilLock['hasil'] ?? 0) !== 1) throw new Exception('Antrean sedang diproses. Silakan coba kembali.');
        $lockDidapat = true;

        // Cegah pasien mendapat antrean ganda pada poli yang sama di hari yang sama.
        $stmt = mysqli_prepare($conn, 'SELECT ID_ANTRIAN FROM antrian WHERE NO_RM = ? AND ID_POLI = ? AND TANGGAL_ANTRIAN = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'sis', $noRM, $idPoli, $tanggalAntrian);
        mysqli_stmt_execute($stmt);
        $antreanAda = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($antreanAda) throw new Exception('Pasien ini sudah memiliki antrean di poli tersebut hari ini.');

        // Prefix antrean dibuat otomatis mengikuti urutan data poli di database.
        // Poli pertama mendapat A, poli kedua B, dan seterusnya.
        $prefix = [];
        foreach ($daftarPoli as $indexPoli => $dataPoli) {
            if ($indexPoli >= 26) {
                throw new Exception('Jumlah poli melebihi kode antrean yang didukung.');
            }
            $prefix[(int) $dataPoli['ID_POLI']] = chr(65 + $indexPoli);
        }

        if (!isset($prefix[$idPoli])) {
            throw new Exception('Kode antrean untuk poli ini belum tersedia.');
        }
        $kode = $prefix[$idPoli];
        $pola = $kode . '%';
        $stmt = mysqli_prepare($conn, 'SELECT NOMOR_ANTRIAN FROM antrian WHERE ID_POLI = ? AND TANGGAL_ANTRIAN = ? AND NOMOR_ANTRIAN LIKE ? ORDER BY CAST(SUBSTRING(NOMOR_ANTRIAN, 2) AS UNSIGNED) DESC LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'iss', $idPoli, $tanggalAntrian, $pola);
        mysqli_stmt_execute($stmt);
        $terakhir = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        $angka = $terakhir ? (int)substr($terakhir['NOMOR_ANTRIAN'], 1) + 1 : 1;
        $nomorAntrian = $kode . str_pad((string)$angka, 3, '0', STR_PAD_LEFT);
        $waktu = date('H:i:s');
        $idAkun = null;

        $stmt = mysqli_prepare($conn, "INSERT INTO antrian (ID_AKUN, NO_RM, ID_POLI, NOMOR_ANTRIAN, TANGGAL_ANTRIAN, WAKTU_AMBIL, STATUS_ANTRIAN) VALUES (?, ?, ?, ?, ?, ?, 'Menunggu')");
        mysqli_stmt_bind_param($stmt, 'isisss', $idAkun, $noRM, $idPoli, $nomorAntrian, $tanggalAntrian, $waktu);
        mysqli_stmt_execute($stmt);
        $idAntrian = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        mysqli_commit($conn);
        $transaksiAktif = false;

        $_SESSION['bukti_pendaftaran'] = [
            'jenis' => 'baru',
            'no_rm' => $noRM,
            'nama' => $pasien['NAMA_PASIEN'],
            'nik' => $pasien['NIK'],
            'poli' => $poliDipilih['NAMA_POLI'],
            'nomor_antrian' => $nomorAntrian,
            'tanggal' => $tanggalAntrian,
            'waktu' => date('H:i')
        ];
        flashPendaftaran('success', 'Pendaftaran berhasil. Nomor antrean Anda: ' . $nomorAntrian);

    } catch (Throwable $error) {
        if ($transaksiAktif) mysqli_rollback($conn);
        flashPendaftaran('error', $error->getMessage());
        $_SESSION['old_pendaftaran'] = $_POST;
    } finally {
        foreach ([[$lockDidapat, $lockNama], [$lockRMDidapat, $lockRM]] as [$didapat, $namaLock]) {
            if ($didapat && $namaLock !== '') {
                try {
                    $stmt = mysqli_prepare($conn, 'SELECT RELEASE_LOCK(?)');
                    mysqli_stmt_bind_param($stmt, 's', $namaLock);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                } catch (Throwable $ignored) {}
            }
        }
    }
    header('Location: pendaftaran-pasien.php');
    exit;
}

/* =========================================================
   DATA UNTUK TAMPILAN
========================================================= */

$flash = $_SESSION['flash_pendaftaran'] ?? null;
unset($_SESSION['flash_pendaftaran']);

$bukti = $_SESSION['bukti_pendaftaran'] ?? null;
unset($_SESSION['bukti_pendaftaran']);

$old = $_SESSION['old_pendaftaran'] ?? [];
unset($_SESSION['old_pendaftaran']);

$totalPasien = 0;
$resultTotal = mysqli_query($conn, 'SELECT COUNT(*) AS total FROM pasien');
if ($resultTotal) {
    $rowTotal = mysqli_fetch_assoc($resultTotal);
    $totalPasien = (int) ($rowTotal['total'] ?? 0);
}

$page_title = 'Pendaftaran Pasien';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<style>
    .pendaftaran-page {
        --primary: #2563eb;
        --primary-dark: #1d4ed8;
        color: #172033;
    }
    .pendaftaran-page .panel {
        background: #fff;
        border: 1px solid #e5eaf2;
        border-radius: 20px;
        box-shadow: 0 8px 28px rgba(15, 23, 42, .045);
    }
    .pendaftaran-page .field-label {
        display: block;
        margin-bottom: 8px;
        color: #334155;
        font-size: 13px;
        font-weight: 650;
    }
    .pendaftaran-page .field-control {
        width: 100%;
        min-height: 46px;
        border: 1px solid #dbe2ec;
        border-radius: 11px;
        background: #fff;
        padding: 11px 13px;
        color: #1e293b;
        font-size: 14px;
        outline: none;
        transition: border-color .2s, box-shadow .2s;
    }
    .pendaftaran-page .field-control:focus {
        border-color: #60a5fa;
        box-shadow: 0 0 0 4px rgba(59, 130, 246, .12);
    }
    .pendaftaran-page .field-control::placeholder { color: #9aa6b6; }
    .pendaftaran-page .field-hint { color: #94a3b8; font-size: 11px; margin-top: 6px; }
    .pendaftaran-page .section-number {
        display: inline-flex;
        width: 38px;
        height: 38px;
        align-items: center;
        justify-content: center;
        border-radius: 12px;
        background: #eff6ff;
        color: #1d4ed8;
        font-size: 13px;
        font-weight: 800;
    }
    .pendaftaran-page .btn-primary {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        border-radius: 11px;
        background: #2563eb;
        padding: 12px 20px;
        color: white;
        font-size: 13px;
        font-weight: 700;
        transition: background .2s, transform .2s;
    }
    .pendaftaran-page .btn-primary:hover { background: #1d4ed8; transform: translateY(-1px); }
    .pendaftaran-page .btn-secondary {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #dbe2ec;
        border-radius: 11px;
        background: white;
        padding: 12px 20px;
        color: #475569;
        font-size: 13px;
        font-weight: 700;
    }
    @media print {
        body * { visibility: hidden !important; }
        #buktiCetak, #buktiCetak * { visibility: visible !important; }
        #buktiCetak {
            position: absolute;
            inset: 0;
            width: 100%;
            border: 0 !important;
            box-shadow: none !important;
        }
        .no-print { display: none !important; }
    }
</style>

<main class="pendaftaran-page min-h-screen w-full min-w-0 overflow-x-clip bg-slate-50 px-4 py-6 sm:px-6 lg:px-7 md:ml-20 md:mr-8">
    <div class="w-full min-w-0">

        <div class="mb-7 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <div class="mb-2 inline-flex items-center gap-2 rounded-full bg-blue-50 px-3 py-1 text-xs font-bold text-blue-700">
                    <span class="h-2 w-2 rounded-full bg-blue-600"></span>
                    MANAJEMEN KLINIK
                </div>
                <h1 class="text-2xl font-extrabold tracking-tight text-slate-900 sm:text-3xl">Pendaftaran Pasien</h1>
                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">
                    Daftarkan pasien baru, tentukan poli tujuan, lalu dapatkan nomor antrean otomatis.
                </p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white px-5 py-3 shadow-sm">
                <p class="text-[10px] font-bold uppercase tracking-[.16em] text-slate-400">Tanggal hari ini</p>
                <p class="mt-1 text-sm font-bold text-slate-700"><?= date('d F Y'); ?></p>
                <p class="mt-1 text-xs text-slate-400"><?= date('H:i'); ?> WITA</p>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="mb-6 flex items-start gap-3 rounded-2xl border px-4 py-4 text-sm
                <?= ($flash['type'] ?? '') === 'success'
                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                    : 'border-rose-200 bg-rose-50 text-rose-800'; ?>">
                <span class="text-lg font-black"><?= ($flash['type'] ?? '') === 'success' ? '✓' : '!'; ?></span>
                <div class="font-semibold"><?= e($flash['message'] ?? 'Terjadi kesalahan.'); ?></div>
            </div>
        <?php endif; ?>

        <?php if ($bukti): ?>
            <section id="buktiCetak" class="panel mx-auto max-w-3xl overflow-hidden">
                <div class="bg-gradient-to-r from-emerald-600 to-teal-600 px-6 py-8 text-center text-white sm:px-10">
                    <div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-white/15 text-3xl font-black">✓</div>
                    <h2 class="text-2xl font-extrabold">Pendaftaran dan Antrean Berhasil</h2>
                    <p class="mt-2 text-sm text-emerald-50">Data pasien berhasil diproses dan nomor antrean sudah dibuat.</p>
                </div>
                <div class="p-6 sm:p-8">
                    <div class="rounded-2xl border border-blue-100 bg-blue-50 px-5 py-7 text-center">
                        <p class="text-xs font-extrabold uppercase tracking-[.2em] text-blue-600">Nomor Antrean</p>
                        <p class="my-2 text-5xl font-black tracking-widest text-blue-800 sm:text-6xl"><?= e($bukti['nomor_antrian']); ?></p>
                        <span class="rounded-full bg-white px-4 py-1.5 text-xs font-bold text-blue-700">Pasien Baru · No. RM <?= e($bukti['no_rm']); ?></span>
                    </div>
                    <div class="mt-7">
                        <h3 class="mb-3 text-xs font-extrabold uppercase tracking-wider text-slate-400">Informasi Pasien</h3>
                        <div class="divide-y divide-slate-100 rounded-xl border border-slate-100 px-4">
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Nama Pasien</span><strong class="text-right text-slate-800"><?= e($bukti['nama']); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">NIK</span><strong class="text-right text-slate-800"><?= e($bukti['nik']); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Poli Tujuan</span><strong class="text-right text-slate-800"><?= e($bukti['poli'] ?? '-'); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Tanggal Pendaftaran</span><strong class="text-right text-slate-800"><?= date('d-m-Y', strtotime($bukti['tanggal'])); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Waktu</span><strong class="text-right text-slate-800"><?= e($bukti['waktu']); ?> WITA</strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Status Antrean</span><strong class="text-right text-emerald-700">Menunggu</strong></div>
                        </div>
                    </div>
                    <div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-800">
                        <strong>Berhasil!</strong> Pasien sudah masuk ke daftar antrean dengan status <strong>Menunggu</strong>. Silakan buka halaman Antrian untuk memanggil pasien.
                    </div>
                    <div class="no-print mt-6 flex flex-col gap-3 border-t border-slate-100 pt-6 sm:flex-row">
                        <button type="button" onclick="window.print()" class="btn-primary flex-1">Cetak Bukti</button>
                        <a href="pendaftaran-pasien.php" class="btn-secondary flex-1">Kembali ke Pendaftaran</a>
                    </div>
                </div>
            </section>

        <?php else: ?>

            <div class="mb-6">
                <article class="panel flex items-center justify-between p-5 sm:max-w-md">
                    <div>
                        <p class="text-xs font-semibold text-slate-500">Total Pasien Terdaftar</p>
                        <p class="mt-2 text-3xl font-extrabold tracking-tight text-slate-900"><?= number_format($totalPasien); ?></p>
                        <p class="mt-1 text-xs text-slate-400">Jumlah data yang tersimpan pada database pasien</p>
                    </div>
                    <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-blue-50 text-xl text-blue-700">♙</div>
                </article>
            </div>

            <section class="panel w-full min-w-0 overflow-hidden">
                <div class="border-b border-slate-100 px-6 py-6 sm:px-8">
                    <div class="flex items-center gap-4">
                        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-blue-50 text-2xl font-bold text-blue-700">＋</div>
                        <div>
                            <h2 class="text-lg font-extrabold text-slate-900">Formulir Identitas Pasien</h2>
                            <p class="mt-1 text-sm text-slate-500">Lengkapi data berikut dengan benar dan sesuai identitas pasien.</p>
                        </div>
                    </div>
                </div>

                <form method="POST" id="formPendaftaran" class="p-6 sm:p-8" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pendaftaran']); ?>">

                    <div class="mb-7 rounded-xl border border-blue-100 bg-blue-50/70 p-4 text-xs leading-6 text-blue-800">
                        Halaman ini digunakan untuk mendaftarkan pasien baru. Pasien yang sudah terdaftar dapat melanjutkan proses melalui halaman Kunjungan.
                    </div>

                    <section class="mb-8">
                        <div class="mb-5 flex items-center gap-3 border-b border-slate-100 pb-4">
                            <span class="section-number">01</span>
                            <div><h3 class="font-extrabold text-slate-900">Jenis Pasien</h3><p class="mt-1 text-xs text-slate-400">Pilih sesuai status data pasien.</p></div>
                        </div>
                        <div class="rounded-xl border-2 border-blue-500 bg-blue-50 p-4">
                            <strong class="text-sm text-slate-800">Pasien Baru</strong>
                            <p class="mt-2 text-xs text-slate-500">Pendaftaran untuk pasien yang belum memiliki nomor rekam medis.</p>
                        </div>
                    </section>

                    <section class="mb-8" id="bagianPasienBaru">
                        <div class="mb-5 flex items-center gap-3 border-b border-slate-100 pb-4"><span class="section-number">02</span><div><h3 class="font-extrabold text-slate-900">Identitas Pasien Baru</h3><p class="mt-1 text-xs text-slate-400">Isi sesuai identitas resmi pasien.</p></div></div>
                        <div class="grid gap-x-5 gap-y-5 sm:grid-cols-2">
                            <div><label class="field-label" for="nik">Nomor Induk Kependudukan <span class="text-rose-500">*</span></label><input class="field-control" type="text" id="nik" name="nik" maxlength="16" minlength="16" pattern="[0-9]{16}" inputmode="numeric" placeholder="Masukkan 16 digit NIK" value="<?= e($old['nik'] ?? ''); ?>"><p class="field-hint">NIK harus terdiri dari 16 digit angka.</p></div>
                            <div><label class="field-label" for="nama_pasien">Nama Lengkap Pasien <span class="text-rose-500">*</span></label><input class="field-control" type="text" id="nama_pasien" name="nama_pasien" maxlength="100" placeholder="Masukkan nama lengkap" value="<?= e($old['nama_pasien'] ?? ''); ?>"></div>
                            <div><label class="field-label" for="jenis_kelamin">Jenis Kelamin <span class="text-rose-500">*</span></label><select class="field-control" id="jenis_kelamin" name="jenis_kelamin"><option value="">Pilih jenis kelamin</option><option value="L" <?= ($old['jenis_kelamin'] ?? '') === 'L' ? 'selected' : ''; ?>>Laki-laki</option><option value="P" <?= ($old['jenis_kelamin'] ?? '') === 'P' ? 'selected' : ''; ?>>Perempuan</option></select></div>
                            <div><label class="field-label" for="tanggal_lahir">Tanggal Lahir <span class="text-rose-500">*</span></label><input class="field-control" type="date" id="tanggal_lahir" name="tanggal_lahir" max="<?= date('Y-m-d'); ?>" value="<?= e($old['tanggal_lahir'] ?? ''); ?>"></div>
                            <div><label class="field-label" for="golongan_darah">Golongan Darah <span class="font-normal text-slate-400">(Opsional)</span></label><select class="field-control" id="golongan_darah" name="golongan_darah"><option value="">Belum diketahui</option><?php foreach (['A','B','AB','O'] as $gol): ?><option value="<?= $gol; ?>" <?= ($old['golongan_darah'] ?? '') === $gol ? 'selected' : ''; ?>><?= $gol; ?></option><?php endforeach; ?></select></div>
                            <div><label class="field-label" for="no_bpjs">Nomor BPJS <span class="font-normal text-slate-400">(Opsional)</span></label><input class="field-control" type="text" id="no_bpjs" name="no_bpjs" maxlength="13" minlength="13" pattern="[0-9]{13}" inputmode="numeric" placeholder="Masukkan 13 digit nomor BPJS" value="<?= e($old['no_bpjs'] ?? ''); ?>"><p class="field-hint">Kosongkan jika tidak menggunakan BPJS.</p></div>
                            <div class="sm:col-span-2"><label class="field-label" for="alamat">Alamat Lengkap <span class="text-rose-500">*</span></label><textarea class="field-control resize-y" id="alamat" name="alamat" rows="3" maxlength="255" placeholder="Masukkan alamat lengkap pasien"><?= e($old['alamat'] ?? ''); ?></textarea></div>
                        </div>
                    </section>

                    <section class="mb-8">
                        <div class="mb-5 flex items-center gap-3 border-b border-slate-100 pb-4"><span class="section-number">03</span><div><h3 class="font-extrabold text-slate-900">Poli Tujuan</h3><p class="mt-1 text-xs text-slate-400">Pilih poli yang ingin dituju pasien.</p></div></div>
                        <label class="field-label" for="id_poli">Pilih Poli <span class="text-rose-500">*</span></label>
                        <select class="field-control" id="id_poli" name="id_poli" required>
                            <option value="">-- Pilih poli tujuan --</option>
                            <?php foreach ($daftarPoli as $poli): ?>
                                <option value="<?= (int)$poli['ID_POLI']; ?>" <?= (string)($old['id_poli'] ?? '') === (string)$poli['ID_POLI'] ? 'selected' : ''; ?>><?= e($poli['NAMA_POLI']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="field-hint">Setelah pendaftaran disimpan, nomor antrean akan dibuat otomatis sesuai poli yang dipilih.</p>
                    </section>

                    <div class="flex flex-col-reverse justify-end gap-3 border-t border-slate-100 pt-6 sm:flex-row">
                        <button type="reset" id="btnReset" class="btn-secondary">Reset Formulir</button>
                        <button type="submit" id="btnSimpan" class="btn-primary">
                            <span id="teksTombolSimpan">Simpan Pendaftaran</span>
                            <span aria-hidden="true">→</span>
                        </button>
                    </div>
                </form>
            </section>
        <?php endif; ?>

        <p class="mt-6 text-center text-xs text-slate-400">
            Sistem Informasi Klinik Rawat Jalan Sentosa
        </p>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {
    ['nik', 'no_bpjs'].forEach(id => {
        document.getElementById(id).addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '');
        });
    });

    document.getElementById('formPendaftaran').addEventListener('submit', function (event) {
        if (!this.checkValidity()) {
            event.preventDefault();
            this.reportValidity();
            return;
        }

        if (document.getElementById('nik').value.length !== 16) {
            event.preventDefault();
            alert('NIK harus terdiri dari 16 digit.');
            return;
        }

        const bpjs = document.getElementById('no_bpjs');
        if (bpjs.value !== '' && bpjs.value.length !== 13) {
            event.preventDefault();
            alert('Nomor BPJS harus terdiri dari 13 digit.');
            return;
        }

        const tombol = document.getElementById('btnSimpan');
        tombol.disabled = true;
        tombol.classList.add('opacity-70', 'cursor-not-allowed');
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

