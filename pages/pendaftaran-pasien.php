<?php
session_start();

require_once __DIR__ . '/../includes/auth.php';
require_role(["pendaftaran"]);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Makassar');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* =========================================================
   PENGATURAN HALAMAN
   Mengelola pendaftaran pasien baru & pasien lama, serta membuat nomor antrean berdasarkan poli tujuan.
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
   PROSES PENDAFTARAN pasien (BARU / LAMA) DAN PEMBUATAN ANTREAN
   pasien baru/lama + poli -> langsung masuk tabel antrian.
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lockDidapat = false;
    $lockRMDidapat = false;
    $transaksiAktif = false;
    $lockNama = '';
    $lockRM = 'klinik_rm_pasien';
    $jenisPasien = ($_POST['jenis_pasien'] ?? 'baru') === 'lama' ? 'lama' : 'baru';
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
        if (!$poliDipilih) throw new Exception('poli tujuan tidak ditemukan.');

        mysqli_begin_transaction($conn);
        $transaksiAktif = true;

        if ($jenisPasien === 'lama') {
            // =====================================================
            // ALUR pasien LAMA: CUKUP CARI NO. RM / NIK / NAMA LENGKAP
            // =====================================================
            $noRMLama = trim((string) ($_POST['no_rm_lama'] ?? ''));
            $kataCariLama = trim((string) ($_POST['cari_pasien_lama'] ?? ''));

            if ($noRMLama !== '') {
                $stmt = mysqli_prepare($conn, 'SELECT NO_RM, NIK, NAMA_PASIEN FROM pasien WHERE NO_RM = ? LIMIT 1');
                mysqli_stmt_bind_param($stmt, 's', $noRMLama);
                mysqli_stmt_execute($stmt);
                $pasien = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
            } elseif ($kataCariLama !== '') {
                $stmt = mysqli_prepare($conn, 'SELECT NO_RM, NIK, NAMA_PASIEN FROM pasien WHERE NO_RM = ? OR NIK = ? LIMIT 1');
                mysqli_stmt_bind_param($stmt, 'ss', $kataCariLama, $kataCariLama);
                mysqli_stmt_execute($stmt);
                $pasien = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
                mysqli_stmt_close($stmt);
            } else {
                throw new Exception('Silakan cari dan pilih data pasien lama berdasarkan No. RM, NIK, atau Nama Lengkap.');
            }

            if (!$pasien) {
                throw new Exception('Data pasien lama tidak ditemukan. Pastikan pasien sudah terdaftar atau gunakan pilihan pasien Baru.');
            }

            $noRM = $pasien['NO_RM'];

        } else {
            // =====================================================
            // ALUR pasien BARU: SIMPAN IDENTITAS BARU + TERBITKAN NO. RM
            // =====================================================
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
            if ($pasienNIK) throw new Exception('NIK sudah terdaftar dengan No. RM ' . $pasienNIK['NO_RM'] . '. Silakan gunakan pilihan pasien Lama untuk mengambil antrean.');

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
        }

        // =========================================================
        // PEMBUATAN NOMOR ANTREAN OTOMATIS (BERLAKU UNTUK pasien BARU & LAMA)
        // =========================================================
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
        $stmt = mysqli_prepare($conn, "SELECT ID_ANTRIAN, NOMOR_ANTRIAN, STATUS_ANTRIAN FROM antrian WHERE NO_RM = ? AND ID_POLI = ? AND TANGGAL_ANTRIAN = ? AND STATUS_ANTRIAN <> 'Batal' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'sis', $noRM, $idPoli, $tanggalAntrian);
        mysqli_stmt_execute($stmt);
        $antreanAda = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($antreanAda) {
            throw new Exception('pasien dengan No. RM ' . $noRM . ' sudah memiliki nomor antrean ' . $antreanAda['NOMOR_ANTRIAN'] . ' (' . $antreanAda['STATUS_ANTRIAN'] . ') di poli tersebut hari ini.');
        }

        // Prefix antrean: A untuk poli Umum, B untuk poli Gigi, C untuk poli Anak.
        $prefix = [1 => 'A', 2 => 'B', 3 => 'C'];
        if (isset($prefix[$idPoli])) {
            $kode = $prefix[$idPoli];
        } elseif ($idPoli >= 1 && $idPoli <= 26) {
            $kode = chr(64 + $idPoli);
        } else {
            throw new Exception('Kode antrean untuk poli ini belum tersedia.');
        }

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
            'jenis' => $jenisPasien,
            'no_rm' => $noRM,
            'nama' => $pasien['NAMA_PASIEN'],
            'nik' => $pasien['NIK'],
            'poli' => $poliDipilih['NAMA_POLI'],
            'nomor_antrian' => $nomorAntrian,
            'tanggal' => $tanggalAntrian,
            'waktu' => date('H:i')
        ];
        $labelJenis = $jenisPasien === 'lama' ? 'pasien lama' : 'pasien baru';
        flashPendaftaran('success', 'Pendaftaran ' . $labelJenis . ' berhasil. Nomor antrean Anda: ' . $nomorAntrian);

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

$jenisAktif = ($old['jenis_pasien'] ?? 'baru') === 'lama' ? 'lama' : 'baru';

/* Ambil daftar pasien terdaftar untuk pencarian cepat pasien Lama */
$daftarPasienLama = [];
$resultPasien = mysqli_query($conn, "
    SELECT NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN, TANGGAL_LAHIR, GOLONGAN_DARAH, ALAMAT, NO_BPJS
    FROM pasien
    ORDER BY CAST(SUBSTRING(NO_RM, 3) AS UNSIGNED) DESC, NO_RM DESC
");
if ($resultPasien) {
    while ($rowPasien = mysqli_fetch_assoc($resultPasien)) {
        $daftarPasienLama[] = $rowPasien;
    }
}
$totalPasien = count($daftarPasienLama);

$page_title = 'Pendaftaran pasien';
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
    .pendaftaran-page .jenis-card {
        cursor: pointer;
        border-radius: 14px;
        border: 2px solid #e2e8f0;
        background: #ffffff;
        padding: 16px;
        text-align: left;
        transition: all .18s ease;
    }
    .pendaftaran-page .jenis-card:hover {
        border-color: #93c5fd;
        background: #f8fafc;
    }
    .pendaftaran-page .jenis-card.active {
        border-color: #2563eb;
        background: #eff6ff;
        box-shadow: 0 4px 14px rgba(37, 99, 235, .10);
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
                <h1 class="text-2xl font-extrabold tracking-tight text-slate-900 sm:text-3xl">Pendaftaran pasien</h1>
                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">
                    Daftarkan pasien baru atau pilih pasien lama terdaftar, tentukan poli tujuan, lalu dapatkan nomor antrean otomatis.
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
            <?php $isBuktiLama = ($bukti['jenis'] ?? 'baru') === 'lama'; ?>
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
                        <span class="rounded-full bg-white px-4 py-1.5 text-xs font-bold text-blue-700">
                            <?= $isBuktiLama ? 'pasien Lama' : 'pasien Baru'; ?> · No. RM <?= e($bukti['no_rm']); ?>
                        </span>
                    </div>
                    <div class="mt-7">
                        <h3 class="mb-3 text-xs font-extrabold uppercase tracking-wider text-slate-400">Informasi pasien</h3>
                        <div class="divide-y divide-slate-100 rounded-xl border border-slate-100 px-4">
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Nama pasien</span><strong class="text-right text-slate-800"><?= e($bukti['nama']); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">NIK</span><strong class="text-right text-slate-800"><?= e($bukti['nik']); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">poli Tujuan</span><strong class="text-right text-slate-800"><?= e($bukti['poli'] ?? '-'); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Tanggal Pendaftaran</span><strong class="text-right text-slate-800"><?= date('d-m-Y', strtotime($bukti['tanggal'])); ?></strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Waktu</span><strong class="text-right text-slate-800"><?= e($bukti['waktu']); ?> WITA</strong></div>
                            <div class="flex justify-between gap-4 py-3 text-sm"><span class="text-slate-500">Status Antrean</span><strong class="text-right text-emerald-700">Menunggu</strong></div>
                        </div>
                    </div>
                    <div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-800">
                        <strong>Berhasil!</strong> pasien sudah masuk ke daftar antrean dengan status <strong>Menunggu</strong>. Silakan buka halaman antrian untuk memanggil pasien.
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
                        <p class="text-xs font-semibold text-slate-500">Total pasien Terdaftar</p>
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
                            <h2 class="text-lg font-extrabold text-slate-900">Formulir Pendaftaran &amp; Antrean pasien</h2>
                            <p class="mt-1 text-sm text-slate-500">Pilih status pasien (Baru atau Lama) lalu tentukan poli tujuan pemeriksaan.</p>
                        </div>
                    </div>
                </div>

                <form method="POST" id="formPendaftaran" class="p-6 sm:p-8" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pendaftaran']); ?>">
                    <input type="hidden" name="jenis_pasien" id="jenis_pasien" value="<?= e($jenisAktif); ?>">

                    <div class="mb-7 rounded-xl border border-blue-100 bg-blue-50/70 p-4 text-xs leading-6 text-blue-800">
                        Pilih <strong>pasien Baru</strong> untuk membuat Nomor Rekam Medis (No. RM) otomatis, atau pilih <strong>pasien Lama</strong> untuk langsung mengambil nomor antrean poli menggunakan <strong>No. RM, NIK, atau Nama Lengkap</strong>.
                    </div>

                    <!-- BAGIAN 01: PILIH JENIS pasien (BARU / LAMA) -->
                    <section class="mb-8">
                        <div class="mb-5 flex items-center gap-3 border-b border-slate-100 pb-4">
                            <span class="section-number">01</span>
                            <div><h3 class="font-extrabold text-slate-900">Jenis pasien</h3><p class="mt-1 text-xs text-slate-400">Pilih sesuai status kunjungan pasien.</p></div>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <button type="button" id="cardJenisBaru" onclick="pilihJenisPasien('baru')" class="jenis-card <?= $jenisAktif === 'baru' ? 'active' : ''; ?>">
                                <div class="flex items-center justify-between gap-2">
                                    <strong class="text-sm text-slate-900">pasien Baru</strong>
                                    <span id="badgeJenisBaru" class="rounded-full px-2.5 py-0.5 text-[11px] font-bold <?= $jenisAktif === 'baru' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-500'; ?>">
                                        No. RM Baru
                                    </span>
                                </div>
                                <p class="mt-2 text-xs leading-5 text-slate-500">Pendaftaran untuk pasien yang belum memiliki nomor rekam medis.</p>
                            </button>

                            <button type="button" id="cardJenisLama" onclick="pilihJenisPasien('lama')" class="jenis-card <?= $jenisAktif === 'lama' ? 'active' : ''; ?>">
                                <div class="flex items-center justify-between gap-2">
                                    <strong class="text-sm text-slate-900">pasien Lama</strong>
                                    <span id="badgeJenisLama" class="rounded-full px-2.5 py-0.5 text-[11px] font-bold <?= $jenisAktif === 'lama' ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-500'; ?>">
                                        Sudah Punya RM
                                    </span>
                                </div>
                                <p class="mt-2 text-xs leading-5 text-slate-500">Cukup cari No. RM, NIK, atau Nama Lengkap lalu pilih poli tujuan untuk masuk antrean.</p>
                            </button>
                        </div>
                    </section>

                    <!-- BAGIAN 02A: IDENTITAS pasien BARU -->
                    <section class="mb-8 <?= $jenisAktif === 'lama' ? 'hidden' : ''; ?>" id="bagianPasienBaru">
                        <div class="mb-5 flex items-center gap-3 border-b border-slate-100 pb-4"><span class="section-number">02</span><div><h3 class="font-extrabold text-slate-900">Identitas pasien Baru</h3><p class="mt-1 text-xs text-slate-400">Isi sesuai identitas resmi pasien.</p></div></div>
                        <div class="grid gap-x-5 gap-y-5 sm:grid-cols-2">
                            <div><label class="field-label" for="nik">Nomor Induk Kependudukan <span class="text-rose-500">*</span></label><input class="field-control" type="text" id="nik" name="nik" maxlength="16" minlength="16" pattern="[0-9]{16}" inputmode="numeric" placeholder="Masukkan 16 digit NIK" value="<?= e($old['nik'] ?? ''); ?>"><p class="field-hint">NIK harus terdiri dari 16 digit angka.</p></div>
                            <div><label class="field-label" for="nama_pasien">Nama Lengkap pasien <span class="text-rose-500">*</span></label><input class="field-control" type="text" id="nama_pasien" name="nama_pasien" maxlength="100" placeholder="Masukkan nama lengkap" value="<?= e($old['nama_pasien'] ?? ''); ?>"></div>
                            <div><label class="field-label" for="jenis_kelamin">Jenis Kelamin <span class="text-rose-500">*</span></label><select class="field-control" id="jenis_kelamin" name="jenis_kelamin"><option value="">Pilih jenis kelamin</option><option value="L" <?= ($old['jenis_kelamin'] ?? '') === 'L' ? 'selected' : ''; ?>>Laki-laki</option><option value="P" <?= ($old['jenis_kelamin'] ?? '') === 'P' ? 'selected' : ''; ?>>Perempuan</option></select></div>
                            <div><label class="field-label" for="tanggal_lahir">Tanggal Lahir <span class="text-rose-500">*</span></label><input class="field-control" type="date" id="tanggal_lahir" name="tanggal_lahir" max="<?= date('Y-m-d'); ?>" value="<?= e($old['tanggal_lahir'] ?? ''); ?>"></div>
                            <div><label class="field-label" for="golongan_darah">Golongan Darah <span class="font-normal text-slate-400">(Opsional)</span></label><select class="field-control" id="golongan_darah" name="golongan_darah"><option value="">Belum diketahui</option><?php foreach (['A','B','AB','O'] as $gol): ?><option value="<?= $gol; ?>" <?= ($old['golongan_darah'] ?? '') === $gol ? 'selected' : ''; ?>><?= $gol; ?></option><?php endforeach; ?></select></div>
                            <div><label class="field-label" for="no_bpjs">Nomor BPJS <span class="font-normal text-slate-400">(Opsional)</span></label><input class="field-control" type="text" id="no_bpjs" name="no_bpjs" maxlength="13" minlength="13" pattern="[0-9]{13}" inputmode="numeric" placeholder="Masukkan 13 digit nomor BPJS" value="<?= e($old['no_bpjs'] ?? ''); ?>"><p class="field-hint">Kosongkan jika tidak menggunakan BPJS.</p></div>
                            <div class="sm:col-span-2"><label class="field-label" for="alamat">Alamat Lengkap <span class="text-rose-500">*</span></label><textarea class="field-control resize-y" id="alamat" name="alamat" rows="3" maxlength="255" placeholder="Masukkan alamat lengkap pasien"><?= e($old['alamat'] ?? ''); ?></textarea></div>
                        </div>
                    </section>

                    <!-- BAGIAN 02B: IDENTITAS pasien LAMA (CARI NO. RM / NIK / NAMA LENGKAP) -->
                    <section class="mb-8 <?= $jenisAktif === 'baru' ? 'hidden' : ''; ?>" id="bagianPasienLama">
                        <div class="mb-5 flex items-center gap-3 border-b border-slate-100 pb-4">
                            <span class="section-number">02</span>
                            <div>
                                <h3 class="font-extrabold text-slate-900">Identitas pasien Lama</h3>
                                <p class="mt-1 text-xs text-slate-400">Cari data pasien berdasarkan No. RM, NIK, atau Nama Lengkap.</p>
                            </div>
                        </div>

                        <input type="hidden" name="no_rm_lama" id="no_rm_lama" value="<?= e($old['no_rm_lama'] ?? ''); ?>">

                        <div class="relative" id="wrapCariPasienLama">
                            <label class="field-label" for="cari_pasien_lama">
                                Cari pasien (No. RM / NIK / Nama Lengkap) <span class="text-rose-500">*</span>
                            </label>
                            <div class="relative flex items-center">
                                <input class="field-control pr-10" type="text" id="cari_pasien_lama" name="cari_pasien_lama"
                                    value="<?= e($old['cari_pasien_lama'] ?? ''); ?>"
                                    onfocus="bukaDropdownPasienLama()"
                                    oninput="onInputCariPasienLama(this.value)"
                                    placeholder="Ketik No. RM (contoh: RM001), 16 digit NIK, atau Nama Lengkap pasien...">
                                <button type="button" id="btnResetPasienLama" onclick="resetPasienLama()" title="Ganti pasien"
                                    class="hidden absolute right-3 text-lg font-bold text-slate-400 hover:text-rose-600">&times;</button>
                            </div>
                            <p class="field-hint">Pilih pasien dari daftar hasil pencarian agar No. RM terhubung otomatis ke antrean.</p>

                            <!-- DROPDOWN HASIL PENCARIAN pasien LAMA -->
                            <div id="dropdownPasienLama" class="hidden absolute left-0 right-0 z-30 mt-1 max-h-64 overflow-y-auto divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white shadow-xl"></div>
                        </div>

                        <!-- KARTU IDENTITAS pasien LAMA TERPILIH -->
                        <div id="kartuPasienLama" class="hidden mt-4 rounded-2xl border border-emerald-200 bg-emerald-50/70 p-4 text-xs">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="space-y-1.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span id="prevLamaNama" class="text-sm font-extrabold text-slate-900">-</span>
                                        <span id="prevLamaRM" class="rounded-md bg-emerald-700 px-2 py-0.5 font-mono text-[11px] font-bold text-white">-</span>
                                        <span id="prevLamaJK" class="rounded-full bg-white px-2.5 py-0.5 text-[11px] font-semibold text-slate-700">-</span>
                                    </div>
                                    <p class="text-slate-600">
                                        NIK: <span id="prevLamaNIK" class="font-mono font-semibold text-slate-800">-</span>
                                        &bull; Tgl. Lahir: <span id="prevLamaTgl" class="font-medium text-slate-800">-</span>
                                        <span id="prevLamaBpjsWrap" class="hidden"> &bull; No. BPJS: <span id="prevLamaBpjs" class="font-mono font-semibold text-blue-700">-</span></span>
                                    </p>
                                    <p class="text-slate-600">Alamat: <span id="prevLamaAlamat" class="text-slate-800">-</span></p>
                                </div>
                                <button type="button" onclick="resetPasienLama()"
                                    class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-[11px] font-bold text-slate-700 hover:bg-slate-50">
                                    Ganti pasien
                                </button>
                            </div>
                        </div>
                    </section>

                    <!-- BAGIAN 03: poli TUJUAN (UNTUK pasien BARU MAUPUN pasien LAMA) -->
                    <section class="mb-8">
                        <div class="mb-5 flex items-center gap-3 border-b border-slate-100 pb-4"><span class="section-number">03</span><div><h3 class="font-extrabold text-slate-900">poli Tujuan</h3><p class="mt-1 text-xs text-slate-400">Pilih poli yang ingin dituju pasien.</p></div></div>
                        <label class="field-label" for="id_poli">Pilih poli <span class="text-rose-500">*</span></label>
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
                            <span id="teksTombolSimpan"><?= $jenisAktif === 'lama' ? 'Simpan & Ambil Antrean' : 'Simpan Pendaftaran'; ?></span>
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
const daftarPasienLama = <?= json_encode($daftarPasienLama, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

const escapeHtml = (str) => String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

function pilihJenisPasien(jenis) {
    const mode = (jenis === 'lama') ? 'lama' : 'baru';
    document.getElementById('jenis_pasien').value = mode;

    const cardBaru  = document.getElementById('cardJenisBaru');
    const cardLama  = document.getElementById('cardJenisLama');
    const badgeBaru = document.getElementById('badgeJenisBaru');
    const badgeLama = document.getElementById('badgeJenisLama');
    const secBaru   = document.getElementById('bagianPasienBaru');
    const secLama   = document.getElementById('bagianPasienLama');
    const teksBtn   = document.getElementById('teksTombolSimpan');

    const wajibBaruIds = ['nik', 'nama_pasien', 'jenis_kelamin', 'tanggal_lahir', 'alamat'];

    if (mode === 'lama') {
        cardLama.classList.add('active');
        cardBaru.classList.remove('active');
        badgeLama.className = 'rounded-full px-2.5 py-0.5 text-[11px] font-bold bg-blue-600 text-white';
        badgeBaru.className = 'rounded-full px-2.5 py-0.5 text-[11px] font-bold bg-slate-100 text-slate-500';

        secBaru.classList.add('hidden');
        secLama.classList.remove('hidden');
        teksBtn.textContent = 'Simpan & Ambil Antrean';

        wajibBaruIds.forEach(id => {
            const el = document.getElementById(id);
            if (el) el.required = false;
        });

        if (!document.getElementById('no_rm_lama').value) {
            document.getElementById('cari_pasien_lama')?.focus();
        }
    } else {
        cardBaru.classList.add('active');
        cardLama.classList.remove('active');
        badgeBaru.className = 'rounded-full px-2.5 py-0.5 text-[11px] font-bold bg-blue-600 text-white';
        badgeLama.className = 'rounded-full px-2.5 py-0.5 text-[11px] font-bold bg-slate-100 text-slate-500';

        secLama.classList.add('hidden');
        secBaru.classList.remove('hidden');
        teksBtn.textContent = 'Simpan Pendaftaran';

        wajibBaruIds.forEach(id => {
            const el = document.getElementById(id);
            if (el) el.required = true;
        });
    }
}

function renderDropdownPasienLama(keyword = '') {
    const dd   = document.getElementById('dropdownPasienLama');
    const kata = keyword.trim().toLowerCase();

    const matches = daftarPasienLama.filter(p => {
        if (!kata) return true;
        return (
            String(p.NO_RM || '').toLowerCase().includes(kata) ||
            String(p.NIK || '').toLowerCase().includes(kata) ||
            String(p.NAMA_PASIEN || '').toLowerCase().includes(kata)
        );
    });

    if (matches.length === 0) {
        dd.innerHTML = `<div class="px-4 py-3.5 text-xs text-slate-500">pasien <b>"${escapeHtml(keyword)}"</b> tidak ditemukan. Silakan pilih mode <b>pasien Baru</b> jika belum pernah terdaftar.</div>`;
    } else {
        dd.innerHTML = matches.slice(0, 25).map(p => {
            const jkLabel = p.JENIS_KELAMIN === 'L' ? 'Laki-laki' : (p.JENIS_KELAMIN === 'P' ? 'Perempuan' : '-');
            const bpjs    = String(p.NO_BPJS || '').trim();
            return `
                <button type="button"
                    onmousedown="event.preventDefault(); pilihPasienLamaItem('${escapeHtml(p.NO_RM)}')"
                    class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left text-xs hover:bg-blue-50/80">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded bg-emerald-700 px-2 py-0.5 font-mono text-[11px] font-bold text-white">${escapeHtml(p.NO_RM)}</span>
                            <span class="truncate text-sm font-bold text-slate-900">${escapeHtml(p.NAMA_PASIEN)}</span>
                            <span class="text-[11px] text-slate-400">(${escapeHtml(jkLabel)})</span>
                        </div>
                        <p class="mt-1 text-[11px] text-slate-500">NIK: <span class="font-mono text-slate-700">${escapeHtml(p.NIK || '-')}</span> &bull; ${escapeHtml(p.ALAMAT || '-')}</p>
                    </div>
                    ${bpjs !== '' ? '<span class="shrink-0 rounded-full border border-blue-200 bg-blue-50 px-2.5 py-0.5 text-[10px] font-bold text-blue-700">BPJS</span>' : ''}
                </button>
            `;
        }).join('');
    }
    dd.classList.remove('hidden');
}

function bukaDropdownPasienLama() {
    const sudahTerpilih = document.getElementById('no_rm_lama').value !== '';
    renderDropdownPasienLama(sudahTerpilih ? '' : document.getElementById('cari_pasien_lama').value);
}

function onInputCariPasienLama(val) {
    if (document.getElementById('no_rm_lama').value !== '') {
        document.getElementById('no_rm_lama').value = '';
        document.getElementById('cari_pasien_lama').classList.remove('border-emerald-500', 'bg-emerald-50/40', 'font-semibold');
        document.getElementById('btnResetPasienLama')?.classList.add('hidden');
        document.getElementById('kartuPasienLama')?.classList.add('hidden');
    }
    renderDropdownPasienLama(val);
}

function pilihPasienLamaItem(noRM) {
    const pasien = daftarPasienLama.find(p => String(p.NO_RM).toLowerCase() === String(noRM).trim().toLowerCase());
    if (!pasien) return;

    document.getElementById('no_rm_lama').value = pasien.NO_RM;
    const inpCari = document.getElementById('cari_pasien_lama');
    inpCari.value = `${pasien.NO_RM} — ${pasien.NAMA_PASIEN} (${pasien.NIK})`;
    inpCari.classList.add('border-emerald-500', 'bg-emerald-50/40', 'font-semibold');

    document.getElementById('btnResetPasienLama')?.classList.remove('hidden');
    document.getElementById('dropdownPasienLama')?.classList.add('hidden');

    document.getElementById('prevLamaNama').textContent   = pasien.NAMA_PASIEN;
    document.getElementById('prevLamaRM').textContent     = pasien.NO_RM;
    document.getElementById('prevLamaJK').textContent     = pasien.JENIS_KELAMIN === 'L' ? 'Laki-laki' : (pasien.JENIS_KELAMIN === 'P' ? 'Perempuan' : '-');
    document.getElementById('prevLamaNIK').textContent    = pasien.NIK || '-';
    document.getElementById('prevLamaTgl').textContent    = pasien.TANGGAL_LAHIR || '-';
    document.getElementById('prevLamaAlamat').textContent = pasien.ALAMAT || '-';

    const bpjsWrap = document.getElementById('prevLamaBpjsWrap');
    const bpjsVal  = String(pasien.NO_BPJS || '').trim();
    if (bpjsVal !== '') {
        document.getElementById('prevLamaBpjs').textContent = bpjsVal;
        bpjsWrap?.classList.remove('hidden');
    } else {
        bpjsWrap?.classList.add('hidden');
    }

    document.getElementById('kartuPasienLama')?.classList.remove('hidden');
}

function resetPasienLama(fokus = true) {
    document.getElementById('no_rm_lama').value = '';
    const inpCari = document.getElementById('cari_pasien_lama');
    inpCari.value = '';
    inpCari.classList.remove('border-emerald-500', 'bg-emerald-50/40', 'font-semibold');
    document.getElementById('btnResetPasienLama')?.classList.add('hidden');
    document.getElementById('kartuPasienLama')?.classList.add('hidden');
    if (fokus) inpCari.focus();
}

document.addEventListener('click', function (e) {
    if (!e.target.closest('#wrapCariPasienLama')) {
        document.getElementById('dropdownPasienLama')?.classList.add('hidden');
    }
});

document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('formPendaftaran');
    if (!form) return;

    // Inisialisasi mode awal & pulihkan pilihan pasien lama jika ada old input
    const modeAwal = document.getElementById('jenis_pasien').value;
    pilihJenisPasien(modeAwal);
    const oldNoRmLama = document.getElementById('no_rm_lama').value;
    if (modeAwal === 'lama' && oldNoRmLama) {
        pilihPasienLamaItem(oldNoRmLama);
    }

    ['nik', 'no_bpjs'].forEach(id => {
        document.getElementById(id)?.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '');
        });
    });

    form.addEventListener('reset', function () {
        setTimeout(() => {
            resetPasienLama(false);
            pilihJenisPasien('baru');
        }, 0);
    });

    form.addEventListener('submit', function (event) {
        const mode = document.getElementById('jenis_pasien').value;

        if (mode === 'lama') {
            const noRmTerpilih = document.getElementById('no_rm_lama').value.trim();
            const kataKetik    = document.getElementById('cari_pasien_lama').value.trim();

            if (!noRmTerpilih && !kataKetik) {
                event.preventDefault();
                alert('Silakan cari dan pilih data pasien lama (No. RM, NIK, atau Nama Lengkap) terlebih dahulu.');
                document.getElementById('cari_pasien_lama')?.focus();
                bukaDropdownPasienLama();
                return;
            }
        } else {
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
        }

        if (!document.getElementById('id_poli').value) {
            event.preventDefault();
            alert('Silakan pilih poli tujuan terlebih dahulu.');
            document.getElementById('id_poli')?.focus();
            return;
        }

        const tombol = document.getElementById('btnSimpan');
        tombol.disabled = true;
        tombol.classList.add('opacity-70', 'cursor-not-allowed');
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>