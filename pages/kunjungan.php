<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/auth.php';
require_role([1, 2, 3]); // 1: Administrator, 2: Pendaftaran, 3: Dokter

date_default_timezone_set('Asia/Makassar');

if (!function_exists('e')) {
    function e($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('redirect')) {
    function redirect(string $url): void {
        header("Location: {$url}");
        exit;
    }
}

// Deteksi role pengguna secara akurat dari session
$raw_role = $_SESSION['id_role']
    ?? $_SESSION['ID_ROLE']
    ?? $_SESSION['role_id']
    ?? $_SESSION['user']['id_role']
    ?? $_SESSION['user']['ID_ROLE']
    ?? 0;

$role_id        = (int) $raw_role;
$id_akun_login  = !empty($_SESSION['id_akun'])
    ? (int) $_SESSION['id_akun']
    : (!empty($_SESSION['ID_AKUN']) ? (int) $_SESSION['ID_AKUN'] : null);

$is_admin       = ($role_id === 1);
$is_pendaftaran = ($role_id === 2);
$is_dokter      = ($role_id === 3);

// Pemisahan tegas ranah administrasi/pendaftaran vs ranah klinis dokter
$kelola_pendaftaran = ($is_admin || $is_pendaftaran);
$kelola_pemeriksaan = $is_dokter;

$label_role = match ($role_id) {
    1 => 'Administrator',
    2 => 'Petugas Pendaftaran',
    3 => 'Dokter Pemeriksa',
    default => 'Pengguna',
};

$page_title    = $is_dokter ? 'Pemeriksaan Poli' : 'Pendaftaran Poli';
$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$opsi_bayar  = ['Umum', 'BPJS'];
$opsi_status = ['Menunggu', 'Dalam Proses', 'Selesai'];

function db_exec($conn, $sql, $types = '', ...$params) {
    $stmt = mysqli_prepare($conn, $sql);
    if ($types) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

function db_all($conn, $sql) {
    return mysqli_fetch_all(mysqli_query($conn, $sql), MYSQLI_ASSOC);
}

/**
 * Menautkan antrean yang sudah dibuat di pendaftaran-pasien.php (pasien baru),
 * atau membuatkan nomor antrean otomatis (A001/B001/C001) jika pasien lama belum punya antrean hari ini.
 */
function proses_antrian_kunjungan($conn, string $no_rm, int $id_dokter, string $tanggal, ?int $id_akun): array {
    $stmt_poli = mysqli_prepare(
        $conn,
        'SELECT d.ID_POLI, p.NAMA_POLI FROM DOKTER d JOIN POLI p ON d.ID_POLI = p.ID_POLI WHERE d.ID_DOKTER = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($stmt_poli, 'i', $id_dokter);
    mysqli_stmt_execute($stmt_poli);
    $poli = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_poli));
    mysqli_stmt_close($stmt_poli);

    if (!$poli) {
        throw new Exception('Data poli dokter tidak ditemukan.');
    }

    $id_poli   = (int) $poli['ID_POLI'];
    $lock_name = "antrian_{$id_poli}_{$tanggal}";
    $locked    = false;

    try {
        $stmt_lock = mysqli_prepare($conn, 'SELECT GET_LOCK(?, 10) AS hasil');
        mysqli_stmt_bind_param($stmt_lock, 's', $lock_name);
        mysqli_stmt_execute($stmt_lock);
        $res_lock = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_lock));
        mysqli_stmt_close($stmt_lock);

        if ((int) ($res_lock['hasil'] ?? 0) !== 1) {
            throw new Exception('Sistem antrean sedang sibuk. Silakan coba beberapa detik lagi.');
        }
        $locked = true;

        // 1. Cek apakah pasien sudah memiliki antrean di poli & tanggal tersebut (misal dari pendaftaran-pasien.php)
        $stmt_cek = mysqli_prepare(
            $conn,
            'SELECT ID_ANTRIAN, NOMOR_ANTRIAN FROM ANTRIAN WHERE NO_RM = ? AND ID_POLI = ? AND TANGGAL_ANTRIAN = ? LIMIT 1'
        );
        mysqli_stmt_bind_param($stmt_cek, 'sis', $no_rm, $id_poli, $tanggal);
        mysqli_stmt_execute($stmt_cek);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_cek));
        mysqli_stmt_close($stmt_cek);

        if ($existing) {
            return [
                'id_antrian'    => (int) $existing['ID_ANTRIAN'],
                'nomor_antrian' => $existing['NOMOR_ANTRIAN'],
                'nama_poli'     => $poli['NAMA_POLI'],
                'baru'          => false,
            ];
        }

        // 2. Jika belum ada (Pasien Lama), terbitkan nomor antrean baru
        $prefix_map  = [1 => 'A', 2 => 'B', 3 => 'C'];
        $nama_bersih = trim(preg_replace('/^poli\s+/i', '', $poli['NAMA_POLI']));
        $kode        = $prefix_map[$id_poli] ?? strtoupper(substr($nama_bersih !== '' ? $nama_bersih : 'A', 0, 1));
        $pola        = $kode . '%';

        $stmt_last = mysqli_prepare(
            $conn,
            'SELECT NOMOR_ANTRIAN FROM ANTRIAN
             WHERE ID_POLI = ? AND TANGGAL_ANTRIAN = ? AND NOMOR_ANTRIAN LIKE ?
             ORDER BY CAST(SUBSTRING(NOMOR_ANTRIAN, 2) AS UNSIGNED) DESC LIMIT 1'
        );
        mysqli_stmt_bind_param($stmt_last, 'iss', $id_poli, $tanggal, $pola);
        mysqli_stmt_execute($stmt_last);
        $terakhir = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_last));
        mysqli_stmt_close($stmt_last);

        $angka         = $terakhir ? ((int) substr($terakhir['NOMOR_ANTRIAN'], 1) + 1) : 1;
        $nomor_antrian = $kode . str_pad((string) $angka, 3, '0', STR_PAD_LEFT);
        $waktu_ambil   = date('H:i:s');

        db_exec(
            $conn,
            "INSERT INTO ANTRIAN (ID_AKUN, NO_RM, ID_POLI, NOMOR_ANTRIAN, TANGGAL_ANTRIAN, WAKTU_AMBIL, STATUS_ANTRIAN)
             VALUES (?, ?, ?, ?, ?, ?, 'Menunggu')",
            'isisss',
            $id_akun, $no_rm, $id_poli, $nomor_antrian, $tanggal, $waktu_ambil
        );

        return [
            'id_antrian'    => (int) mysqli_insert_id($conn),
            'nomor_antrian' => $nomor_antrian,
            'nama_poli'     => $poli['NAMA_POLI'],
            'baru'          => true,
        ];
    } finally {
        if ($locked) {
            try {
                $stmt_rel = mysqli_prepare($conn, 'SELECT RELEASE_LOCK(?)');
                mysqli_stmt_bind_param($stmt_rel, 's', $lock_name);
                mysqli_stmt_execute($stmt_rel);
                mysqli_stmt_close($stmt_rel);
            } catch (Throwable $ignored) {
            }
        }
    }
}

// =========================================================================
// EXPORT EXCEL REKAP BULANAN (ADMINISTRATOR & PENDAFTARAN)
// =========================================================================
if ($kelola_pendaftaran && isset($_GET['export_bulan']) && preg_match('/^\d{4}-\d{2}$/', $_GET['export_bulan'])) {
    $bulan = $_GET['export_bulan'];
    $stmt  = mysqli_prepare(
        $conn,
        'SELECT k.TANGGAL_KUNJUNGAN, k.NO_RM, ps.NAMA_PASIEN, pl.NAMA_POLI, d.NAMA_DOKTER,
                k.KELUHAN, k.DIAGNOSIS, k.JENIS_PEMBAYARAN, k.STATUS_KUNJUNGAN, a.NOMOR_ANTRIAN
         FROM KUNJUNGAN k
         JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
         JOIN DOKTER d ON k.ID_DOKTER = d.ID_DOKTER
         JOIN POLI pl ON d.ID_POLI = pl.ID_POLI
         LEFT JOIN ANTRIAN a ON k.ID_ANTRIAN = a.ID_ANTRIAN
         WHERE DATE_FORMAT(k.TANGGAL_KUNJUNGAN, "%Y-%m") = ?
         ORDER BY k.TANGGAL_KUNJUNGAN ASC, k.ID_KUNJUNGAN ASC'
    );
    mysqli_stmt_bind_param($stmt, 's', $bulan);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $tot_umum    = count(array_filter($rows, fn($r) => $r['JENIS_PEMBAYARAN'] === 'Umum'));
    $tot_bpjs    = count(array_filter($rows, fn($r) => $r['JENIS_PEMBAYARAN'] === 'BPJS'));
    $tot_selesai = count(array_filter($rows, fn($r) => $r['STATUS_KUNJUNGAN'] === 'Selesai'));

    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header("Content-Disposition: attachment; filename=Laporan_Rekap_Poli_{$bulan}.xls");
    header('Pragma: no-cache');
    header('Expires: 0');
    ?>
    <table border="1" cellpadding="6" cellspacing="0">
        <tr><th colspan="9" style="font-size:14pt; background:#0f766e; color:#ffffff;">KLINIK SEHAT SENTOSA - LAPORAN REKAPITULASI KUNJUNGAN POLI</th></tr>
        <tr><td colspan="9"><b>Periode Bulan:</b> <?= e($bulan) ?> | <b>Total:</b> <?= count($rows) ?> | <b>Umum:</b> <?= $tot_umum ?> | <b>BPJS:</b> <?= $tot_bpjs ?> | <b>Selesai:</b> <?= $tot_selesai ?></td></tr>
        <tr style="background:#f1f5f9; font-weight:bold;">
            <th>No</th>
            <th>Tanggal</th>
            <th>No. Antrian</th>
            <th>No. RM</th>
            <th>Nama Pasien</th>
            <th>Poli & Dokter</th>
            <th>Keluhan & Diagnosis</th>
            <th>Pembayaran</th>
            <th>Status</th>
        </tr>
        <?php if (empty($rows)): ?>
            <tr><td colspan="9" align="center">Tidak ada data kunjungan pada bulan <?= e($bulan) ?>.</td></tr>
        <?php else: ?>
            <?php foreach ($rows as $i => $r): ?>
                <tr>
                    <td align="center"><?= $i + 1 ?></td>
                    <td><?= e($r['TANGGAL_KUNJUNGAN']) ?></td>
                    <td><?= e($r['NOMOR_ANTRIAN'] ?: '-') ?></td>
                    <td style="mso-number-format:'\@';"><?= e($r['NO_RM']) ?></td>
                    <td><?= e($r['NAMA_PASIEN']) ?></td>
                    <td><?= e($r['NAMA_POLI'] . ' (' . $r['NAMA_DOKTER'] . ')') ?></td>
                    <td><?= e('Keluhan: ' . $r['KELUHAN'] . ($r['DIAGNOSIS'] ? ' | Diagnosis: ' . $r['DIAGNOSIS'] : '')) ?></td>
                    <td align="center"><?= e($r['JENIS_PEMBAYARAN']) ?></td>
                    <td align="center"><?= e($r['STATUS_KUNJUNGAN']) ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <?php
    exit;
}

// =========================================================================
// PROSES CRUD & OTOMATISASI STATUS (POST)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';

    // 0. AJAX OTOMATIS: Ubah Menunggu -> Dalam Proses saat Dokter mengklik tombol Periksa
    if ($act === 'mulai_periksa') {
        header('Content-Type: application/json; charset=utf-8');
        if (!$kelola_pemeriksaan) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'message' => 'Hanya Dokter yang dapat memulai pemeriksaan medis.']);
            exit;
        }
        $id = (int) ($_POST['id_kunjungan'] ?? 0);
        if ($id > 0) {
            db_exec(
                $conn,
                "UPDATE KUNJUNGAN SET STATUS_KUNJUNGAN = 'Dalam Proses' WHERE ID_KUNJUNGAN = ? AND STATUS_KUNJUNGAN = 'Menunggu'",
                'i',
                $id
            );
        }
        echo json_encode(['ok' => true, 'status' => 'Dalam Proses']);
        exit;
    }

    try {
        // 1. SIMPAN PENDAFTARAN POLI + AUTO LINK / CREATE ANTRIAN (PENDAFTARAN & ADMINISTRATOR)
        if ($act === 'simpan_pendaftaran') {
            if (!$kelola_pendaftaran) {
                throw new Exception('Anda tidak memiliki wewenang mengelola data pendaftaran poli.');
            }

            $id        = (int) ($_POST['id_kunjungan'] ?? 0);
            $no_rm     = trim($_POST['no_rm'] ?? '');
            $dokter    = (int) ($_POST['id_dokter'] ?? 0);
            $tanggal   = trim($_POST['tanggal_kunjungan'] ?? '');
            $keluhan   = trim($_POST['keluhan'] ?? '');
            $bayar     = $_POST['jenis_pembayaran'] ?? '';
            $diagnosis = $is_admin ? (trim($_POST['diagnosis'] ?? '') ?: null) : null;
            $status    = $is_admin ? ($_POST['status_kunjungan'] ?? 'Menunggu') : 'Menunggu';

            if (!$no_rm) {
                throw new Exception('Pasien belum dipilih. Cari No. RM, NIK, atau Nama pasien terlebih dahulu.');
            }
            if ($dokter <= 0 || !$tanggal || !$keluhan || !in_array($bayar, $opsi_bayar, true) || !in_array($status, $opsi_status, true)) {
                throw new Exception('Dokter/poli tujuan, tanggal, keluhan, dan jenis pembayaran wajib diisi.');
            }

            $stmt_rm = mysqli_prepare($conn, 'SELECT NO_RM FROM PASIEN WHERE NO_RM = ? LIMIT 1');
            mysqli_stmt_bind_param($stmt_rm, 's', $no_rm);
            mysqli_stmt_execute($stmt_rm);
            $valid_pasien = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_rm));
            mysqli_stmt_close($stmt_rm);

            if (!$valid_pasien) {
                throw new Exception('Nomor Rekam Medis pasien tidak ditemukan di sistem.');
            }

            if ($id === 0) {
                mysqli_begin_transaction($conn);
                $antrian = proses_antrian_kunjungan($conn, $no_rm, $dokter, $tanggal, $id_akun_login);

                db_exec(
                    $conn,
                    'INSERT INTO KUNJUNGAN (NO_RM, ID_DOKTER, ID_ANTRIAN, TANGGAL_KUNJUNGAN, KELUHAN, DIAGNOSIS, JENIS_PEMBAYARAN, STATUS_KUNJUNGAN) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    'siisssss',
                    $no_rm, $dokter, $antrian['id_antrian'], $tanggal, $keluhan, $diagnosis, $bayar, $status
                );
                mysqli_commit($conn);

                $_SESSION['flash_success'] = $antrian['baru']
                    ? "Pasien berhasil didaftarkan ke {$antrian['nama_poli']} dengan Nomor Antrean baru {$antrian['nomor_antrian']}."
                    : "Pasien berhasil didaftarkan ke {$antrian['nama_poli']} dan tertaut ke Nomor Antrean {$antrian['nomor_antrian']}.";
            } else {
                if ($is_admin) {
                    db_exec(
                        $conn,
                        'UPDATE KUNJUNGAN SET NO_RM=?, ID_DOKTER=?, TANGGAL_KUNJUNGAN=?, KELUHAN=?, DIAGNOSIS=?, JENIS_PEMBAYARAN=?, STATUS_KUNJUNGAN=? WHERE ID_KUNJUNGAN=?',
                        'sisssssi',
                        $no_rm, $dokter, $tanggal, $keluhan, $diagnosis, $bayar, $status, $id
                    );
                } else {
                    db_exec(
                        $conn,
                        'UPDATE KUNJUNGAN SET NO_RM=?, ID_DOKTER=?, TANGGAL_KUNJUNGAN=?, KELUHAN=?, JENIS_PEMBAYARAN=? WHERE ID_KUNJUNGAN=? AND STATUS_KUNJUNGAN != "Selesai"',
                        'sisssi',
                        $no_rm, $dokter, $tanggal, $keluhan, $bayar, $id
                    );
                }
                $_SESSION['flash_success'] = 'Data pendaftaran poli berhasil diperbarui.';
            }
        }

        // 2. SIMPAN HASIL PEMERIKSAAN MEDIS (KHUSUS DOKTER)
        if ($act === 'simpan_pemeriksaan') {
            if (!$kelola_pemeriksaan) {
                throw new Exception('Hanya Dokter Pemeriksa yang dapat menginput hasil diagnosis medis.');
            }

            $id          = (int) ($_POST['id_kunjungan'] ?? 0);
            $diagnosis   = trim($_POST['diagnosis'] ?? '');
            $selesaikan  = ($_POST['selesaikan'] ?? '1') === '1';
            $lanjut      = ($_POST['lanjut_resep'] ?? '0') === '1';
            $status_baru = $selesaikan ? 'Selesai' : 'Dalam Proses';

            if ($id <= 0) {
                throw new Exception('Data pemeriksaan tidak valid.');
            }
            if ($selesaikan && $diagnosis === '') {
                throw new Exception('Diagnosis wajib diisi sebelum menyelesaikan pemeriksaan pasien.');
            }

            $diag_val = $diagnosis !== '' ? $diagnosis : null;
            db_exec(
                $conn,
                'UPDATE KUNJUNGAN SET DIAGNOSIS = ?, STATUS_KUNJUNGAN = ? WHERE ID_KUNJUNGAN = ?',
                'ssi',
                $diag_val, $status_baru, $id
            );

            if ($lanjut) {
                $_SESSION['flash_success'] = 'Pemeriksaan selesai & diagnosis tersimpan. Silakan lanjutkan penginputan resep obat pasien.';
                redirect("obat.php?tab=resep&id_kunjungan={$id}");
            }
            $_SESSION['flash_success'] = $selesaikan
                ? 'Pemeriksaan selesai dan diagnosis pasien berhasil disimpan.'
                : 'Catatan diagnosis sementara tersimpan (status tetap Dalam Proses).';
        }

        // 3. HAPUS PENDAFTARAN + ANTRIAN TERKAIT (PENDAFTARAN & ADMINISTRATOR)
        if ($act === 'hapus_kunjungan') {
            if (!$kelola_pendaftaran) {
                throw new Exception('Anda tidak memiliki wewenang menghapus data pendaftaran.');
            }
            $id = (int) ($_POST['id_kunjungan'] ?? 0);
            $stmt_get = mysqli_prepare($conn, 'SELECT ID_ANTRIAN FROM KUNJUNGAN WHERE ID_KUNJUNGAN = ?');
            mysqli_stmt_bind_param($stmt_get, 'i', $id);
            mysqli_stmt_execute($stmt_get);
            $row_k = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_get));
            mysqli_stmt_close($stmt_get);

            mysqli_begin_transaction($conn);
            db_exec($conn, 'DELETE FROM KUNJUNGAN WHERE ID_KUNJUNGAN = ?', 'i', $id);
            if (!empty($row_k['ID_ANTRIAN'])) {
                db_exec($conn, 'DELETE FROM ANTRIAN WHERE ID_ANTRIAN = ?', 'i', (int) $row_k['ID_ANTRIAN']);
            }
            mysqli_commit($conn);

            $_SESSION['flash_success'] = 'Data pendaftaran poli dan nomor antrean terkait berhasil dihapus.';
        }
    } catch (Throwable $e) {
        if (mysqli_errno($conn)) {
            @mysqli_rollback($conn);
        }
        $_SESSION['flash_error'] = str_contains(strtolower($e->getMessage()), 'foreign key')
            ? 'Data tidak bisa dihapus karena sudah memiliki data resep atau pembayaran.'
            : $e->getMessage();
    }
    redirect('kunjungan.php');
}

// =========================================================================
// AMBIL DATA (READ)
// =========================================================================
$preselect_rm = $kelola_pendaftaran ? trim($_GET['no_rm'] ?? '') : '';

$pasien_list = $kelola_pendaftaran
    ? db_all($conn, 'SELECT NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN, TANGGAL_LAHIR, NO_BPJS FROM PASIEN ORDER BY NAMA_PASIEN ASC')
    : [];

$dokter_list = $kelola_pendaftaran
    ? db_all($conn, 'SELECT d.ID_DOKTER, d.ID_POLI, d.NAMA_DOKTER, p.NAMA_POLI FROM DOKTER d JOIN POLI p ON d.ID_POLI = p.ID_POLI ORDER BY p.NAMA_POLI ASC, d.NAMA_DOKTER ASC')
    : [];

$poli_list = db_all($conn, 'SELECT ID_POLI, NAMA_POLI FROM POLI ORDER BY NAMA_POLI ASC');

// Peta antrean aktif hari ini & daftar antrean dari pendaftaran-pasien.php yang belum masuk tabel KUNJUNGAN
$antrian_hari_ini_map = [];
$antrian_belum_poli   = [];
if ($kelola_pendaftaran) {
    $tgl_skrg = date('Y-m-d');
    $stmt_ant = mysqli_prepare(
        $conn,
        "SELECT a.ID_ANTRIAN, a.NO_RM, a.ID_POLI, a.NOMOR_ANTRIAN, a.STATUS_ANTRIAN,
                p.NAMA_POLI, ps.NAMA_PASIEN,
                (SELECT COUNT(*) FROM KUNJUNGAN k WHERE k.ID_ANTRIAN = a.ID_ANTRIAN) AS SUDAH_POLI
         FROM ANTRIAN a
         JOIN POLI p ON a.ID_POLI = p.ID_POLI
         JOIN PASIEN ps ON a.NO_RM = ps.NO_RM
         WHERE a.TANGGAL_ANTRIAN = ? AND a.STATUS_ANTRIAN != 'Terlewat'
         ORDER BY a.ID_ANTRIAN ASC"
    );
    mysqli_stmt_bind_param($stmt_ant, 's', $tgl_skrg);
    mysqli_stmt_execute($stmt_ant);
    $res_ant = mysqli_stmt_get_result($stmt_ant);
    while ($row_a = mysqli_fetch_assoc($res_ant)) {
        $antrian_hari_ini_map[$row_a['NO_RM']] = $row_a;
        if ((int) $row_a['SUDAH_POLI'] === 0) {
            $antrian_belum_poli[] = $row_a;
        }
    }
    mysqli_stmt_close($stmt_ant);
}

$kunjungan_list = db_all(
    $conn,
    'SELECT k.*, ps.NAMA_PASIEN, ps.NIK AS NIK_PASIEN, ps.JENIS_KELAMIN AS JK_PASIEN, ps.TANGGAL_LAHIR, ps.NO_BPJS,
            d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN, a.STATUS_ANTRIAN
     FROM KUNJUNGAN k
     JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
     JOIN DOKTER d ON k.ID_DOKTER = d.ID_DOKTER
     JOIN POLI pl ON d.ID_POLI = pl.ID_POLI
     LEFT JOIN ANTRIAN a ON k.ID_ANTRIAN = a.ID_ANTRIAN
     ORDER BY k.TANGGAL_KUNJUNGAN DESC, k.ID_KUNJUNGAN DESC'
);

$stat = ['Menunggu' => 0, 'Dalam Proses' => 0, 'Selesai' => 0];
foreach ($kunjungan_list as $row) {
    if (isset($stat[$row['STATUS_KUNJUNGAN']])) {
        $stat[$row['STATUS_KUNJUNGAN']]++;
    }
}

$cards = [
    ['Total Kunjungan', count($kunjungan_list), 'text-slate-500', 'text-slate-900', 'stat_total'],
    ['Menunggu Periksa', $stat['Menunggu'], 'text-slate-500', 'text-slate-700', 'stat_menunggu'],
    ['Dalam Pemeriksaan', $stat['Dalam Proses'], 'text-amber-600', 'text-amber-600', 'stat_proses'],
    ['Selesai Periksa', $stat['Selesai'], 'text-emerald-700', 'text-emerald-700', 'stat_selesai'],
];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="min-w-0 flex-1 p-5 md:p-8">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Pelayanan Medis &bull; <span class="font-medium text-teal-700"><?= e($label_role) ?></span></p>
            <h1 class="text-2xl font-bold text-slate-900"><?= $is_dokter ? 'Pemeriksaan Poli & Diagnosis' : 'Pendaftaran Poli' ?></h1>
        </div>
        <?php if ($kelola_pendaftaran): ?>
            <div class="flex flex-wrap gap-2">
                <a href="antrian.php"
                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Kelola & Panggil Antrean &rarr;
                </a>
                <button type="button" onclick="bukaModalLaporan()"
                    class="inline-flex items-center gap-2 rounded-lg border border-teal-700 bg-white px-4 py-2.5 text-sm font-semibold text-teal-700 hover:bg-teal-50">
                    Rekap Bulanan (Excel)
                </button>
                <button type="button" onclick="formPendaftaran()"
                    class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">
                    + Daftar Poli
                </button>
            </div>
        <?php elseif ($is_dokter): ?>
            <div class="rounded-xl border border-teal-200 bg-teal-50/70 px-4 py-2 text-xs font-medium text-teal-800">
                Mode Dokter &bull; Klik <b>Periksa</b> untuk mengisi diagnosis, lalu lanjutkan ke <b>Resep</b>.
            </div>
        <?php endif; ?>
    </div>

    <?php if ($flash_success): ?><div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= e($flash_success) ?></div><?php endif; ?>
    <?php if ($flash_error): ?><div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($flash_error) ?></div><?php endif; ?>

    <?php if ($kelola_pendaftaran && !empty($antrian_belum_poli)): ?>
        <!-- PINTASAN CEPAT: ANTREAN HARI INI DARI PENDAFTARAN PASIEN BARU YANG BELUM MASUK KE DOKTER -->
        <section class="mb-6 rounded-xl border border-blue-200 bg-blue-50/70 p-4">
            <div class="mb-2.5 flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs font-bold uppercase tracking-wider text-blue-800">
                    Antrean Hari Ini Belum Diteruskan ke Dokter (<?= count($antrian_belum_poli) ?> Pasien)
                </p>
                <span class="text-[11px] text-blue-700">Klik pasien untuk langsung memilih dokter, keluhan & pembayaran</span>
            </div>
            <div class="flex flex-wrap gap-2">
                <?php foreach ($antrian_belum_poli as $ab): ?>
                    <button type="button" onclick="prosesAntrianKePoli(<?= e(json_encode($ab['NO_RM'])) ?>)"
                        class="inline-flex items-center gap-2 rounded-lg border border-blue-200 bg-white px-3 py-2 text-left text-xs shadow-sm hover:border-blue-400 hover:bg-blue-50">
                        <span class="rounded bg-blue-600 px-1.5 py-0.5 font-mono font-bold text-white"><?= e($ab['NOMOR_ANTRIAN']) ?></span>
                        <span class="font-semibold text-slate-900"><?= e($ab['NAMA_PASIEN']) ?></span>
                        <span class="text-slate-500">(<?= e($ab['NAMA_POLI']) ?>)</span>
                        <span class="font-bold text-teal-700">&rarr;</span>
                    </button>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <!-- RINGKASAN STATUS -->
    <section class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <?php foreach ($cards as [$label, $val, $lblColor, $valColor, $statId]): ?>
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-medium uppercase tracking-wider <?= $lblColor ?>"><?= $label ?></p>
                <p id="<?= $statId ?>" class="mt-2 text-2xl font-bold <?= $valColor ?>"><?= $val ?></p>
            </div>
        <?php endforeach; ?>
    </section>

    <!-- TABEL DATA PELAYANAN POLI -->
    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-slate-800">Daftar Pelayanan Poli</h2>
            <div class="flex flex-wrap items-center gap-2">
                <input type="text" id="cariKunjungan" onkeyup="filterTabel()" placeholder="Cari pasien, No. RM, antrean..."
                    class="w-56 rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                <select id="filterPoli" onchange="filterTabel()"
                    class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                    <option value="">Semua Poli</option>
                    <?php foreach ($poli_list as $pl): ?><option value="<?= e($pl['NAMA_POLI']) ?>"><?= e($pl['NAMA_POLI']) ?></option><?php endforeach; ?>
                </select>
                <select id="filterStatus" onchange="filterTabel()"
                    class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                    <option value="">Semua Status</option>
                    <?php foreach ($opsi_status as $st): ?><option value="<?= e($st) ?>"><?= e($st) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-6 py-3">Tanggal & Antrian</th>
                        <th class="px-6 py-3">Pasien</th>
                        <th class="px-6 py-3">Poli & Dokter</th>
                        <th class="px-6 py-3">Keluhan & Diagnosis</th>
                        <th class="px-6 py-3">Pembayaran</th>
                        <th class="px-6 py-3">Status Periksa</th>
                        <th class="px-6 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($kunjungan_list)): ?>
                        <tr><td colspan="7" class="px-6 py-8 text-center text-slate-500">Belum ada data pelayanan poli.</td></tr>
                    <?php else: ?>
                        <?php foreach ($kunjungan_list as $k): ?>
                            <?php
                            $id_kunj      = (int) $k['ID_KUNJUNGAN'];
                            $badge_status = match ($k['STATUS_KUNJUNGAN']) {
                                'Selesai'      => 'border-emerald-200 bg-emerald-50 text-emerald-700',
                                'Dalam Proses' => 'border-amber-200 bg-amber-50 text-amber-700',
                                default        => 'border-slate-200 bg-slate-100 text-slate-700',
                            };
                            $badge_antrian = match ($k['STATUS_ANTRIAN'] ?? '') {
                                'Hadir'     => 'text-emerald-700 font-semibold',
                                'Dipanggil' => 'text-blue-700 font-semibold',
                                'Terlewat'  => 'text-rose-600 font-semibold',
                                default     => 'text-slate-500',
                            };
                            $badge_bayar = $k['JENIS_PEMBAYARAN'] === 'BPJS'
                                ? 'bg-sky-50 text-sky-700 border-sky-200'
                                : 'bg-teal-50 text-teal-700 border-teal-200';
                            ?>
                            <tr id="row-kunjungan-<?= $id_kunj ?>" class="baris-kunjungan hover:bg-slate-50"
                                data-status="<?= e($k['STATUS_KUNJUNGAN']) ?>" data-poli="<?= e($k['NAMA_POLI']) ?>">
                                <td class="whitespace-nowrap px-6 py-4">
                                    <div class="font-medium text-slate-800"><?= e($k['TANGGAL_KUNJUNGAN']) ?></div>
                                    <div class="mt-0.5 flex items-center gap-1.5 font-mono text-xs">
                                        <span class="rounded bg-teal-50 px-1.5 py-0.5 font-bold text-teal-700"><?= e($k['NOMOR_ANTRIAN'] ?: '-') ?></span>
                                        <?php if (!empty($k['STATUS_ANTRIAN'])): ?>
                                            <span class="text-[11px] <?= $badge_antrian ?>">(<?= e($k['STATUS_ANTRIAN']) ?>)</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-6 py-4">
                                    <div class="font-medium text-slate-900"><?= e($k['NAMA_PASIEN']) ?></div>
                                    <div class="font-mono text-xs text-slate-500"><?= e($k['NO_RM']) ?></div>
                                </td>
                                <td class="px-6 py-4">
                                    <div class="font-semibold text-teal-700"><?= e($k['NAMA_POLI']) ?></div>
                                    <div class="text-xs text-slate-600"><?= e($k['NAMA_DOKTER']) ?></div>
                                </td>
                                <td class="max-w-xs px-6 py-4">
                                    <p class="text-slate-800"><span class="font-semibold">Keluhan:</span> <?= e($k['KELUHAN']) ?></p>
                                    <p class="mt-1 text-xs text-slate-500">
                                        <span class="font-semibold">Diagnosis:</span>
                                        <?= $k['DIAGNOSIS'] ? e($k['DIAGNOSIS']) : '<span class="italic text-slate-400">Belum diperiksa dokter</span>' ?>
                                    </p>
                                </td>
                                <td class="whitespace-nowrap px-6 py-4">
                                    <span class="rounded-full border px-2.5 py-0.5 text-xs font-medium <?= $badge_bayar ?>"><?= e($k['JENIS_PEMBAYARAN']) ?></span>
                                </td>
                                <td class="whitespace-nowrap px-6 py-4">
                                    <span id="badge-status-<?= $id_kunj ?>" class="rounded-full border px-2.5 py-0.5 text-xs font-medium <?= $badge_status ?>">
                                        <?= e($k['STATUS_KUNJUNGAN']) ?>
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-6 py-4 text-center">
                                    <div class="inline-flex items-center gap-1.5">
                                        <?php if ($is_dokter): ?>
                                            <!-- KHUSUS ROLE DOKTER: PERIKSA PASIEN & RESEP OBAT -->
                                            <button type="button" title="Periksa Pasien & Isi Diagnosis"
                                                onclick="bukaPemeriksaanById(<?= $id_kunj ?>)"
                                                class="inline-flex items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-xs font-semibold text-teal-700 hover:bg-teal-100">
                                                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                                                Periksa
                                            </button>
                                            <a id="btn-resep-<?= $id_kunj ?>" href="obat.php?tab=resep&id_kunjungan=<?= $id_kunj ?>" title="Buat / Kelola Resep Obat"
                                                class="<?= $k['STATUS_KUNJUNGAN'] === 'Menunggu' ? 'hidden' : 'inline-flex' ?> items-center gap-1 rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1.5 text-xs font-semibold text-sky-700 hover:bg-sky-100">
                                                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"/></svg>
                                                Resep
                                            </a>
                                        <?php elseif ($kelola_pendaftaran): ?>
                                            <!-- KHUSUS ROLE PENDAFTARAN & ADMINISTRATOR: EDIT & HAPUS PENDAFTARAN -->
                                            <?php if ($is_admin || $k['STATUS_KUNJUNGAN'] !== 'Selesai'): ?>
                                                <button type="button" title="Edit Data Pendaftaran"
                                                    onclick="bukaEditPendaftaranById(<?= $id_kunj ?>)"
                                                    class="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100">
                                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                                                    Edit
                                                </button>
                                            <?php endif; ?>
                                            <form method="POST" class="inline" onsubmit="return confirm('Hapus data pendaftaran poli dan antrean ini?');">
                                                <input type="hidden" name="action" value="hapus_kunjungan">
                                                <input type="hidden" name="id_kunjungan" value="<?= $id_kunj ?>">
                                                <button type="submit" title="Hapus Data Pendaftaran"
                                                    class="inline-flex items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                                    Hapus
                                                </button>
                                            </form>
                                        <?php endif; ?>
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

<?php if ($kelola_pendaftaran): ?>
<!-- MODAL 1: FORM PENDAFTARAN POLI (DENGAN PENCARIAN NO. RM / NIK / NAMA) -->
<div id="modalPendaftaran" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <h3 id="titlePendaftaran" class="text-lg font-bold text-slate-900">Pendaftaran Poli Baru</h3>
                <p id="subPendaftaran" class="text-xs text-teal-700">Cari pasien menggunakan No. RM, NIK, atau Nama lalu tekan Enter.</p>
            </div>
            <button type="button" onclick="toggleModal('modalPendaftaran', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <form method="POST" id="formPendaftaranPoli" onsubmit="return validasiFormPendaftaran(event)" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_pendaftaran">
            <input type="hidden" name="id_kunjungan" id="p_id" value="0">
            <input type="hidden" name="no_rm" id="p_rm" value="">

            <!-- KOLOM PENCARIAN PASIEN (NO. RM / NIK / NAMA) -->
            <div>
                <label for="p_cari_pasien" class="mb-1 block text-xs font-semibold text-slate-700">
                    Cari Pasien (No. RM / NIK / Nama) <span class="text-rose-500">*</span>
                </label>
                <div class="flex gap-2">
                    <input type="text" id="p_cari_pasien" autocomplete="off"
                        onkeydown="if(event.key === 'Enter'){ event.preventDefault(); cariPasienKunjungan(); }"
                        placeholder="Ketik No. RM (RM001), 16 digit NIK, atau Nama lalu Enter..."
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                    <button type="button" onclick="cariPasienKunjungan()"
                        class="shrink-0 rounded-lg bg-slate-800 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-900">
                        Cari
                    </button>
                </div>
                <p class="mt-1 text-[11px] text-slate-400">Tekan <b>Enter</b> setelah mengetik untuk menampilkan identitas pasien.</p>

                <div id="pesanCariPasien" class="mt-2 hidden rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700"></div>
                <div id="hasilCariPasien" class="mt-2 hidden max-h-44 overflow-y-auto divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white shadow-sm"></div>

                <!-- Kartu Identitas Pasien Terverifikasi -->
                <div id="kartuPasienTerpilih" class="mt-2.5 hidden rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 text-xs">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span id="kp_nama" class="text-sm font-bold text-slate-900">-</span>
                                <span id="kp_rm" class="rounded bg-emerald-700 px-2 py-0.5 font-mono text-[11px] font-bold text-white">-</span>
                            </div>
                            <p class="mt-1 text-slate-600">NIK: <span id="kp_nik" class="font-mono font-medium text-slate-800">-</span> &bull; <span id="kp_bio">-</span></p>
                            <p class="mt-0.5 text-slate-600">Status Jaminan: <span id="kp_bpjs" class="font-semibold text-teal-800">-</span></p>
                        </div>
                        <button type="button" onclick="resetPilihanPasien()"
                            class="shrink-0 rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-100">
                            Ganti Pasien
                        </button>
                    </div>
                    <div id="kp_antrian_wrap" class="mt-2 hidden rounded-lg border border-blue-200 bg-blue-50 px-2.5 py-1.5 text-[11px] font-medium text-blue-800"></div>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Poli & Dokter Tujuan <span class="text-rose-500">*</span></label>
                    <select name="id_dokter" id="p_dokter" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <option value="">-- Pilih Poli / Dokter --</option>
                        <?php foreach ($dokter_list as $d): ?>
                            <option value="<?= (int) $d['ID_DOKTER'] ?>" data-poli="<?= (int) $d['ID_POLI'] ?>">
                                <?= e($d['NAMA_POLI'] . ' - ' . $d['NAMA_DOKTER']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Tanggal Pelayanan <span class="text-rose-500">*</span></label>
                    <input type="date" name="tanggal_kunjungan" id="p_tanggal" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Keluhan Utama (Input Petugas Loket) <span class="text-rose-500">*</span></label>
                <textarea name="keluhan" id="p_keluhan" rows="2" required placeholder="Tuliskan keluhan pasien saat mendaftar..." class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600"></textarea>
            </div>

            <?php if ($is_admin): ?>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Diagnosis Medis (Koreksi Data Administrator)</label>
                    <textarea name="diagnosis" id="p_diagnosis" rows="2" placeholder="Kosongkan jika belum diperiksa dokter..." class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600"></textarea>
                </div>
            <?php endif; ?>

            <div class="grid gap-3 <?= $is_admin ? 'sm:grid-cols-2' : '' ?>">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jenis Pembayaran <span class="text-rose-500">*</span></label>
                    <select name="jenis_pembayaran" id="p_bayar" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <?php foreach ($opsi_bayar as $b): ?><option value="<?= e($b) ?>"><?= e($b) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php if ($is_admin): ?>
                    <div>
                        <label class="mb-1 block text-xs font-semibold text-slate-700">Status Pemeriksaan</label>
                        <select name="status_kunjungan" id="p_status" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                            <?php foreach ($opsi_status as $st): ?><option value="<?= e($st) ?>"><?= e($st) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="toggleModal('modalPendaftaran', 0)" class="rounded-lg border border-slate-300 px-4 py-2 font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white hover:bg-teal-800">Simpan Pendaftaran Poli</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 2: REKAP KUNJUNGAN PER BULAN & EXPORT EXCEL -->
<div id="modalLaporan" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 p-4">
    <div class="max-h-[92vh] w-full max-w-4xl overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-4">
            <div class="flex flex-wrap items-center gap-2">
                <label for="inputBulan" class="text-sm font-semibold text-slate-700">Pilih Bulan:</label>
                <input type="month" id="inputBulan" onchange="renderLaporan()" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
            </div>
            <div class="flex gap-2">
                <button type="button" onclick="downloadExcelBulanan()" class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                    Download Excel (.xls)
                </button>
                <button type="button" onclick="toggleModal('modalLaporan', 0)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Tutup</button>
            </div>
        </div>

        <div class="rounded-xl border border-slate-200 bg-slate-50/50 p-5 text-slate-900">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-base font-bold text-slate-900">Pratinjau Rekapitulasi Pendaftaran Poli Bulanan</h3>
                    <p id="lap_subjudul" class="text-xs text-slate-600">-</p>
                </div>
                <span id="lap_periode_label" class="rounded-full bg-teal-100 px-3 py-1 text-xs font-bold text-teal-800">Bulan: -</span>
            </div>

            <div class="mb-4 grid grid-cols-2 gap-3 text-center text-xs sm:grid-cols-4">
                <div class="rounded-lg border border-slate-200 bg-white p-2.5"><span class="text-slate-500">Total Kunjungan</span><p id="lap_tot" class="mt-0.5 text-lg font-bold">0</p></div>
                <div class="rounded-lg border border-slate-200 bg-white p-2.5"><span class="text-slate-500">Pasien Umum</span><p id="lap_umum" class="mt-0.5 text-lg font-bold text-teal-700">0</p></div>
                <div class="rounded-lg border border-slate-200 bg-white p-2.5"><span class="text-slate-500">Pasien BPJS</span><p id="lap_bpjs" class="mt-0.5 text-lg font-bold text-sky-700">0</p></div>
                <div class="rounded-lg border border-slate-200 bg-white p-2.5"><span class="text-slate-500">Selesai Periksa</span><p id="lap_selesai" class="mt-0.5 text-lg font-bold text-emerald-700">0</p></div>
            </div>

            <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                <table class="w-full text-left text-xs">
                    <thead class="border-b bg-slate-100 uppercase text-slate-700">
                        <tr>
                            <th class="px-3 py-2 text-center w-8">No</th>
                            <th class="px-3 py-2 w-24">Tanggal</th>
                            <th class="px-3 py-2">No. RM & Nama Pasien</th>
                            <th class="px-3 py-2">Poli & Dokter</th>
                            <th class="px-3 py-2">Diagnosis</th>
                            <th class="px-3 py-2 text-center w-16">Bayar</th>
                            <th class="px-3 py-2 text-center w-20">Status</th>
                        </tr>
                    </thead>
                    <tbody id="lap_tbody" class="divide-y divide-slate-200"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($kelola_pemeriksaan): ?>
<!-- MODAL 3: PEMERIKSAAN MEDIS & DIAGNOSIS (KHUSUS ROLE DOKTER) -->
<div id="modalPemeriksaan" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <div class="flex items-center gap-2">
                    <h3 class="text-lg font-bold text-slate-900">Pemeriksaan Medis Pasien</h3>
                    <span id="med_badge_status" class="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700">
                        Dalam Proses
                    </span>
                </div>
                <p id="med_sub" class="mt-0.5 text-xs text-slate-500">-</p>
            </div>
            <button type="button" onclick="toggleModal('modalPemeriksaan', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <div class="mb-4 rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs space-y-1.5">
            <div class="flex flex-wrap justify-between gap-2">
                <span class="font-bold text-slate-900" id="med_pasien">-</span>
                <span class="rounded-full bg-teal-100 px-2.5 py-0.5 font-semibold text-teal-800" id="med_poli">-</span>
            </div>
            <p class="text-slate-600"><b>Keluhan Awal (Loket):</b> <span id="med_keluhan" class="text-slate-900">-</span></p>
        </div>

        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_pemeriksaan">
            <input type="hidden" name="id_kunjungan" id="med_id" value="0">
            <input type="hidden" name="selesaikan" id="med_selesaikan" value="1">
            <input type="hidden" name="lanjut_resep" id="med_lanjut_resep" value="0">

            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Diagnosis Medis Dokter <span class="text-rose-500">*</span></label>
                <textarea name="diagnosis" id="med_diagnosis" rows="4" placeholder="Tuliskan hasil pemeriksaan dan diagnosis pasien..."
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600"></textarea>
                <p class="mt-1 text-[11px] text-slate-400">Status otomatis berubah menjadi <b>Selesai</b> saat tombol penyelesaian di bawah diklik.</p>
            </div>

            <div class="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-3">
                <button type="button" onclick="toggleModal('modalPemeriksaan', 0)"
                    class="rounded-lg border border-slate-300 px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                    Batal
                </button>
                <button type="submit"
                    onclick="document.getElementById('med_selesaikan').value='0'; document.getElementById('med_lanjut_resep').value='0'; document.getElementById('med_diagnosis').required=false;"
                    class="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-100">
                    Simpan Sementara
                </button>
                <button type="submit"
                    onclick="document.getElementById('med_selesaikan').value='1'; document.getElementById('med_lanjut_resep').value='0'; document.getElementById('med_diagnosis').required=true;"
                    class="rounded-lg border border-teal-700 bg-white px-3.5 py-2 text-xs font-semibold text-teal-700 hover:bg-teal-50">
                    Simpan & Selesai
                </button>
                <button type="submit"
                    onclick="document.getElementById('med_selesaikan').value='1'; document.getElementById('med_lanjut_resep').value='1'; document.getElementById('med_diagnosis').required=true;"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                    Selesai & Buat Resep &rarr;
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const dataKunjungan  = <?= json_encode($kunjungan_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const dataPasien     = <?= json_encode($pasien_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const antrianHariIni = <?= json_encode($antrian_hari_ini_map, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

const toggleModal = (id, s) => {
    const el = document.getElementById(id);
    if (el) {
        el.classList.toggle('hidden', !s);
        el.classList.toggle('flex', !!s);
    }
};

function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function cariPasienKunjungan() {
    const inputEl = document.getElementById('p_cari_pasien');
    const pesanEl = document.getElementById('pesanCariPasien');
    const hasilEl = document.getElementById('hasilCariPasien');
    const kata    = inputEl.value.trim();

    pesanEl.classList.add('hidden');
    hasilEl.classList.add('hidden');
    hasilEl.innerHTML = '';

    if (!kata) {
        pesanEl.textContent = 'Masukkan No. RM, NIK, atau Nama pasien terlebih dahulu.';
        pesanEl.classList.remove('hidden');
        inputEl.focus();
        return;
    }

    const kataLower = kata.toLowerCase();
    const kataUpper = kata.toUpperCase();

    const exactMatch = dataPasien.find(p =>
        String(p.NO_RM).toUpperCase() === kataUpper ||
        String(p.NIK || '') === kata
    );
    if (exactMatch) {
        pilihPasien(exactMatch, true);
        return;
    }

    const matches = dataPasien.filter(p =>
        String(p.NO_RM).toLowerCase().includes(kataLower) ||
        String(p.NIK || '').includes(kata) ||
        String(p.NAMA_PASIEN).toLowerCase().includes(kataLower)
    );

    if (matches.length === 0) {
        pesanEl.innerHTML = `Pasien dengan kata kunci <b>"${escapeHtml(kata)}"</b> tidak ditemukan. Pastikan No. RM / NIK benar, atau <a href="pendaftaran-pasien.php" class="font-bold underline">daftarkan pasien baru</a>.`;
        pesanEl.classList.remove('hidden');
        return;
    }

    if (matches.length === 1) {
        pilihPasien(matches[0], true);
        return;
    }

    hasilEl.innerHTML = matches.slice(0, 15).map(p => `
        <button type="button" onclick='pilihPasien(${JSON.stringify(p).replace(/'/g, "&#39;")}, true)'
            class="flex w-full items-center justify-between px-3.5 py-2.5 text-left hover:bg-teal-50">
            <div>
                <p class="font-semibold text-slate-900">${escapeHtml(p.NAMA_PASIEN)}</p>
                <p class="text-[11px] text-slate-500">NIK: ${escapeHtml(p.NIK || '-')} &bull; Lahir: ${escapeHtml(p.TANGGAL_LAHIR || '-')}</p>
            </div>
            <span class="rounded bg-teal-50 px-2 py-0.5 font-mono text-xs font-bold text-teal-700">${escapeHtml(p.NO_RM)}</span>
        </button>
    `).join('');
    hasilEl.classList.remove('hidden');
}

function pilihPasien(p, autoSetDefaults = true) {
    document.getElementById('p_rm').value          = p.NO_RM;
    document.getElementById('p_cari_pasien').value = `${p.NO_RM} - ${p.NAMA_PASIEN}`;
    document.getElementById('hasilCariPasien').classList.add('hidden');
    document.getElementById('pesanCariPasien').classList.add('hidden');

    document.getElementById('kp_nama').textContent = p.NAMA_PASIEN;
    document.getElementById('kp_rm').textContent   = p.NO_RM;
    document.getElementById('kp_nik').textContent  = p.NIK || '-';
    document.getElementById('kp_bio').textContent  = `${p.JENIS_KELAMIN === 'L' ? 'Laki-laki' : 'Perempuan'} • Lahir: ${p.TANGGAL_LAHIR || '-'}`;
    document.getElementById('kp_bpjs').textContent = p.NO_BPJS ? `BPJS (${p.NO_BPJS})` : 'Umum (Non-BPJS)';

    const antWrap = document.getElementById('kp_antrian_wrap');
    const antData = antrianHariIni[p.NO_RM] || null;
    if (antData) {
        antWrap.innerHTML = `Antrean aktif hari ini: <b>${escapeHtml(antData.NOMOR_ANTRIAN)}</b> (${escapeHtml(antData.NAMA_POLI)} - ${escapeHtml(antData.STATUS_ANTRIAN)})`;
        antWrap.classList.remove('hidden');

        if (autoSetDefaults) {
            const selDokter = document.getElementById('p_dokter');
            if (!selDokter.value) {
                const optPoli = Array.from(selDokter.options).find(o => o.dataset.poli === String(antData.ID_POLI));
                if (optPoli) selDokter.value = optPoli.value;
            }
        }
    } else {
        antWrap.classList.add('hidden');
    }

    if (autoSetDefaults) {
        document.getElementById('p_bayar').value = p.NO_BPJS ? 'BPJS' : 'Umum';
    }

    document.getElementById('kartuPasienTerpilih').classList.remove('hidden');
}

function resetPilihanPasien() {
    document.getElementById('p_rm').value          = '';
    document.getElementById('p_cari_pasien').value = '';
    document.getElementById('kartuPasienTerpilih').classList.add('hidden');
    document.getElementById('hasilCariPasien').classList.add('hidden');
    document.getElementById('pesanCariPasien').classList.add('hidden');
    document.getElementById('p_cari_pasien').focus();
}

function validasiFormPendaftaran(e) {
    if (!document.getElementById('p_rm').value) {
        e.preventDefault();
        const pesanEl = document.getElementById('pesanCariPasien');
        pesanEl.textContent = 'Pasien belum dipilih. Masukkan No. RM, NIK, atau Nama pasien lalu tekan Enter.';
        pesanEl.classList.remove('hidden');
        document.getElementById('p_cari_pasien').focus();
        return false;
    }
    return true;
}

function formPendaftaran(k = null) {
    document.getElementById('titlePendaftaran').textContent = k ? 'Edit Data Pendaftaran Poli' : 'Pendaftaran Poli Baru';
    document.getElementById('subPendaftaran').textContent   = k
        ? 'Nomor Antrean: ' + (k.NOMOR_ANTRIAN || '-')
        : 'Cari pasien menggunakan No. RM, NIK, atau Nama lalu tekan Enter.';

    document.getElementById('p_id').value      = k ? k.ID_KUNJUNGAN : 0;
    document.getElementById('p_dokter').value  = k ? k.ID_DOKTER : '';
    document.getElementById('p_tanggal').value = k ? k.TANGGAL_KUNJUNGAN : new Date().toISOString().slice(0, 10);
    document.getElementById('p_keluhan').value = k ? k.KELUHAN : '';
    document.getElementById('p_bayar').value   = k ? k.JENIS_PEMBAYARAN : 'Umum';

    if (document.getElementById('p_diagnosis')) document.getElementById('p_diagnosis').value = k?.DIAGNOSIS || '';
    if (document.getElementById('p_status')) document.getElementById('p_status').value = k ? k.STATUS_KUNJUNGAN : 'Menunggu';

    toggleModal('modalPendaftaran', 1);

    if (k) {
        const pasienObj = dataPasien.find(p => p.NO_RM === k.NO_RM) || {
            NO_RM: k.NO_RM,
            NIK: k.NIK_PASIEN || '-',
            NAMA_PASIEN: k.NAMA_PASIEN,
            JENIS_KELAMIN: k.JK_PASIEN || 'L',
            TANGGAL_LAHIR: k.TANGGAL_LAHIR || '-',
            NO_BPJS: k.NO_BPJS || ''
        };
        pilihPasien(pasienObj, false);
    } else {
        resetPilihanPasien();
    }
}

function bukaEditPendaftaranById(idKunjungan) {
    const k = dataKunjungan.find(item => Number(item.ID_KUNJUNGAN) === Number(idKunjungan));
    if (k) formPendaftaran(k);
}

function prosesAntrianKePoli(noRm) {
    formPendaftaran();
    document.getElementById('p_cari_pasien').value = noRm;
    cariPasienKunjungan();
    setTimeout(() => document.getElementById('p_keluhan').focus(), 100);
}

function perbaruiKartuStatistik() {
    const cMenunggu = dataKunjungan.filter(x => x.STATUS_KUNJUNGAN === 'Menunggu').length;
    const cProses   = dataKunjungan.filter(x => x.STATUS_KUNJUNGAN === 'Dalam Proses').length;
    const cSelesai  = dataKunjungan.filter(x => x.STATUS_KUNJUNGAN === 'Selesai').length;

    const elM = document.getElementById('stat_menunggu');
    const elP = document.getElementById('stat_proses');
    const elS = document.getElementById('stat_selesai');
    if (elM) elM.textContent = cMenunggu;
    if (elP) elP.textContent = cProses;
    if (elS) elS.textContent = cSelesai;
}

function bukaPemeriksaanById(idKunjungan) {
    const k = dataKunjungan.find(item => Number(item.ID_KUNJUNGAN) === Number(idKunjungan));
    if (!k) return;

    // Jika status masih 'Menunggu', otomatis ubah ke 'Dalam Proses' saat dokter membuka pemeriksaan
    if (k.STATUS_KUNJUNGAN === 'Menunggu') {
        k.STATUS_KUNJUNGAN = 'Dalam Proses';

        const rowEl   = document.getElementById(`row-kunjungan-${idKunjungan}`);
        const badgeEl = document.getElementById(`badge-status-${idKunjungan}`);
        const resepEl = document.getElementById(`btn-resep-${idKunjungan}`);

        if (rowEl) rowEl.dataset.status = 'Dalam Proses';
        if (badgeEl) {
            badgeEl.textContent = 'Dalam Proses';
            badgeEl.className   = 'rounded-full border px-2.5 py-0.5 text-xs font-medium border-amber-200 bg-amber-50 text-amber-700';
        }
        if (resepEl) {
            resepEl.classList.remove('hidden');
            resepEl.classList.add('inline-flex');
        }
        perbaruiKartuStatistik();

        const body = new URLSearchParams();
        body.append('action', 'mulai_periksa');
        body.append('id_kunjungan', String(idKunjungan));
        fetch('kunjungan.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).catch(() => {});
    }

    const medBadge = document.getElementById('med_badge_status');
    if (medBadge) {
        const isDone         = k.STATUS_KUNJUNGAN === 'Selesai';
        medBadge.textContent = k.STATUS_KUNJUNGAN;
        medBadge.className   = isDone
            ? 'rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700'
            : 'rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700';
    }

    document.getElementById('med_id').value           = k.ID_KUNJUNGAN;
    document.getElementById('med_sub').textContent      = `Antrean: ${k.NOMOR_ANTRIAN || '-'} • Status Antrean: ${k.STATUS_ANTRIAN || '-'} • ${k.JENIS_PEMBAYARAN}`;
    document.getElementById('med_pasien').textContent   = `${k.NO_RM} - ${k.NAMA_PASIEN} (${k.JK_PASIEN}, Lahir: ${k.TANGGAL_LAHIR})`;
    document.getElementById('med_poli').textContent     = `${k.NAMA_POLI} • ${k.NAMA_DOKTER}`;
    document.getElementById('med_keluhan').textContent  = k.KELUHAN || '-';
    document.getElementById('med_diagnosis').value      = k.DIAGNOSIS || '';
    document.getElementById('med_selesaikan').value   = '1';
    document.getElementById('med_lanjut_resep').value   = '0';
    toggleModal('modalPemeriksaan', 1);
}

function filterTabel() {
    const kata   = document.getElementById('cariKunjungan').value.toLowerCase();
    const poli   = document.getElementById('filterPoli').value;
    const status = document.getElementById('filterStatus').value;
    document.querySelectorAll('.baris-kunjungan').forEach(tr => {
        const okKata   = tr.textContent.toLowerCase().includes(kata);
        const okPoli   = !poli || tr.dataset.poli === poli;
        const okStatus = !status || tr.dataset.status === status;
        tr.style.display = (okKata && okPoli && okStatus) ? '' : 'none';
    });
}

function bukaModalLaporan() {
    document.getElementById('inputBulan').value = new Date().toISOString().slice(0, 7);
    renderLaporan();
    toggleModal('modalLaporan', 1);
}

function renderLaporan() {
    const bln   = document.getElementById('inputBulan').value;
    const hasil = dataKunjungan.filter(item => item.TANGGAL_KUNJUNGAN?.startsWith(bln));

    document.getElementById('lap_periode_label').textContent = 'Bulan: ' + (bln || '-');
    document.getElementById('lap_subjudul').textContent      = `Data Pelayanan Poli Periode ${bln || '-'}`;
    document.getElementById('lap_tot').textContent           = hasil.length;
    document.getElementById('lap_umum').textContent          = hasil.filter(x => x.JENIS_PEMBAYARAN === 'Umum').length;
    document.getElementById('lap_bpjs').textContent          = hasil.filter(x => x.JENIS_PEMBAYARAN === 'BPJS').length;
    document.getElementById('lap_selesai').textContent       = hasil.filter(x => x.STATUS_KUNJUNGAN === 'Selesai').length;

    document.getElementById('lap_tbody').innerHTML = hasil.length ? hasil.map((k, idx) => `
        <tr>
            <td class="px-3 py-2 text-center">${idx + 1}</td>
            <td class="px-3 py-2">${k.TANGGAL_KUNJUNGAN}</td>
            <td class="px-3 py-2"><span class="font-mono font-semibold">${k.NO_RM}</span> - ${k.NAMA_PASIEN}</td>
            <td class="px-3 py-2">${k.NAMA_POLI} (${k.NAMA_DOKTER})</td>
            <td class="px-3 py-2">${k.DIAGNOSIS || '-'}</td>
            <td class="px-3 py-2 text-center">${k.JENIS_PEMBAYARAN}</td>
            <td class="px-3 py-2 text-center">${k.STATUS_KUNJUNGAN}</td>
        </tr>`).join('') : '<tr><td colspan="7" class="px-3 py-6 text-center text-slate-500">Tidak ada data kunjungan pada bulan ini.</td></tr>';
}

function downloadExcelBulanan() {
    const bln = document.getElementById('inputBulan').value;
    if (bln) window.location.href = `kunjungan.php?export_bulan=${encodeURIComponent(bln)}`;
}

<?php if ($kelola_pendaftaran && $preselect_rm !== ''): ?>
prosesAntrianKePoli(<?= json_encode($preselect_rm) ?>);
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>