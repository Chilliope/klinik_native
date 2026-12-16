<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/auth.php';
require_role(["pendaftaran","dokter"]);

date_default_timezone_set('Asia/Makassar');

if (!function_exists('e')) {
    function e($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('redirect')) {
    function redirect(string $url): void {
        header("Location: {$url}");
        exit;
    }
}

function rupiah($angka): string {
    return 'Rp ' . number_format((float) $angka, 0, ',', '.');
}

function db_all($conn, string $sql): array {
    $res = mysqli_query($conn, $sql);
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}

function kolom_tabel($conn, string $table): array {
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $cols = [];
    $res  = @mysqli_query($conn, "SHOW COLUMNS FROM `{$table}`");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $cols[strtoupper($row['Field'])] = $row['Field'];
        }
    }
    return $cache[$table] = $cols;
}

/**
 * Mengambil peta status pelunasan pembayaran per ID_KUNJUNGAN dalam 1 query batch (khusus pasien Umum).
 */
function get_map_pembayaran_kunjungan($conn, array $kunjungan_ids = []): array {
    $cek_tbl = @mysqli_query($conn, "SHOW TABLES LIKE 'PEMBAYARAN'");
    if (!$cek_tbl || mysqli_num_rows($cek_tbl) === 0) {
        return [];
    }

    $cols = kolom_tabel($conn, 'PEMBAYARAN');
    if (!isset($cols['ID_KUNJUNGAN'])) {
        return [];
    }

    $status_col = $cols['STATUS_PEMBAYARAN'] ?? ($cols['STATUS_BAYAR'] ?? ($cols['STATUS'] ?? null));
    $order_col  = isset($cols['ID_PEMBAYARAN']) ? 'ID_PEMBAYARAN DESC' : 'ID_KUNJUNGAN DESC';

    $where = '';
    if (!empty($kunjungan_ids)) {
        $ids_clean = implode(',', array_unique(array_map('intval', $kunjungan_ids)));
        $where     = "WHERE ID_KUNJUNGAN IN ({$ids_clean})";
    }

    $select_status = $status_col ? "`{$status_col}` AS STATUS_VAL" : "'Lunas' AS STATUS_VAL";
    $rows = db_all($conn, "SELECT ID_KUNJUNGAN, {$select_status} FROM PEMBAYARAN {$where} ORDER BY {$order_col}");

    $map = [];
    foreach ($rows as $r) {
        $kid = (int) $r['ID_KUNJUNGAN'];
        if (!isset($map[$kid])) {
            $val       = strtolower(trim((string) ($r['STATUS_VAL'] ?? '')));
            $map[$kid] = in_array($val, ['lunas', 'sudah bayar', 'selesai', 'paid'], true);
        }
    }
    return $map;
}

$page_title = 'Kunjungan & Pemeriksaan Dokter';

if (empty($_SESSION['csrf_kunjungan'])) {
    $_SESSION['csrf_kunjungan'] = bin2hex(random_bytes(32));
}

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$kol_pasien    = kolom_tabel($conn, 'PASIEN');
$kol_kunjungan = kolom_tabel($conn, 'KUNJUNGAN');
$kol_antrian   = kolom_tabel($conn, 'ANTRIAN');
$kol_resep     = kolom_tabel($conn, 'RESEP');

$col_tindakan   = $kol_kunjungan['TINDAKAN'] ?? ($kol_kunjungan['CATATAN_DOKTER'] ?? ($kol_kunjungan['CATATAN'] ?? null));
$col_kunj_resep = $kol_kunjungan['ID_RESEP'] ?? null;
$col_ant_stat   = $kol_antrian['STATUS_ANTRIAN'] ?? ($kol_antrian['STATUS'] ?? null);
$col_ant_rm     = $kol_antrian['NO_RM'] ?? null;
$col_ant_tgl    = $kol_antrian['TANGGAL_ANTRIAN'] ?? ($kol_antrian['TANGGAL'] ?? ($kol_antrian['CREATED_AT'] ?? null));
$col_ant_poli   = $kol_antrian['ID_POLI'] ?? null;
$col_ant_dok    = $kol_antrian['ID_DOKTER'] ?? null;
$col_rsp_tgl    = $kol_resep['TANGGAL_RESEP'] ?? null;
$col_rsp_dok    = $kol_resep['ID_DOKTER'] ?? null;
$col_psn_bpjs   = $kol_pasien['NO_BPJS'] ?? ($kol_pasien['NOMOR_BPJS'] ?? null);
$col_psn_hp     = $kol_pasien['NO_HP'] ?? ($kol_pasien['NO_TELP'] ?? ($kol_pasien['TELEPON'] ?? null));

// =========================================================================
// EVALUASI STATE MACHINE OTOMATIS PER KUNJUNGAN
// Aturan Kunci Terpadu:
// - Pasien Umum: Dokter bebas edit pemeriksaan & resep selama kasir BELUM Lunas.
// - Pasien BPJS: Bebas kasir; dokter bebas edit pemeriksaan & resep selama
//                farmasi BELUM menyerahkan obat (STATUS_RESEP <> 'Selesai').
// =========================================================================
function evaluasi_state_kunjungan(array $row, bool $is_lunas_kasir = false): array {
    $status_raw    = trim((string) ($row['STATUS_KUNJUNGAN'] ?? 'Menunggu'));
    $diagnosis     = trim((string) ($row['DIAGNOSIS'] ?? ''));
    $id_resep      = (int) ($row['ID_RESEP_AKTIF'] ?? 0);
    $status_resep  = trim((string) ($row['STATUS_RESEP_AKTIF'] ?? ''));
    $is_bpjs       = (strcasecmp(trim((string) ($row['JENIS_PEMBAYARAN'] ?? 'Umum')), 'BPJS') === 0);
    $resep_selesai = ($id_resep > 0 && strcasecmp($status_resep, 'Selesai') === 0);

    $sudah_selesai = (strcasecmp($status_raw, 'Selesai') === 0 && $diagnosis !== '');
    $dalam_proses  = (!$sudah_selesai && strcasecmp($status_raw, 'Dalam Proses') === 0);

    if ($is_bpjs) {
        $terkunci     = $resep_selesai;
        $alasan_kunci = $terkunci
            ? "Kunjungan pasien BPJS dikunci otomatis karena Resep #R{$id_resep} sudah berstatus Selesai dan diserahkan oleh Instalasi Farmasi."
            : '';
    } else {
        $terkunci     = $is_lunas_kasir;
        $alasan_kunci = $terkunci
            ? 'Data pemeriksaan dan resep dikunci otomatis karena tagihan pasien Umum sudah berstatus Lunas di Kasir.'
            : '';
    }

    if ($terkunci) {
        $tahap        = 4;
        $status_label = 'Selesai';
    } elseif ($sudah_selesai) {
        $tahap        = 3;
        $status_label = 'Selesai';
    } elseif ($dalam_proses) {
        $tahap        = 2;
        $status_label = 'Dalam Proses';
    } else {
        $tahap        = 1;
        $status_label = 'Menunggu';
    }

    $info_bayar_teks = $is_bpjs
        ? 'Ditanggung BPJS (Bebas Kasir)'
        : ($is_lunas_kasir ? 'Kasir: Lunas' : 'Kasir: Belum Lunas');
    $info_resep_teks = $id_resep > 0 ? "Resep #R{$id_resep} ({$status_resep})" : 'Resep: Belum ada';

    if ($tahap === 1) {
        $pill_label = 'Menunggu Poli';
        $pill_cls   = 'border-slate-200 bg-slate-100 text-slate-700';
        $dot_cls    = 'bg-slate-500';
        $sub_status = "{$info_resep_teks} • {$info_bayar_teks}";
    } elseif ($tahap === 2) {
        $pill_label = 'Sedang Diperiksa';
        $pill_cls   = 'border-amber-200 bg-amber-50 text-amber-800';
        $dot_cls    = 'bg-amber-500';
        $sub_status = "{$info_resep_teks} • {$info_bayar_teks}";
    } elseif ($tahap === 3) {
        if ($id_resep > 0 && strcasecmp($status_resep, 'Selesai') !== 0) {
            $pill_label = "Proses Farmasi (#R{$id_resep})";
            $pill_cls   = 'border-blue-200 bg-blue-50 text-blue-800';
            $dot_cls    = 'bg-blue-600';
            $sub_status = "Dapat diedit dokter • {$info_bayar_teks}";
        } elseif ($is_bpjs) {
            $pill_label = 'Selesai (Ditanggung BPJS)';
            $pill_cls   = 'border-emerald-200 bg-emerald-50 text-emerald-800';
            $dot_cls    = 'bg-emerald-600';
            $sub_status = "Poli: Selesai • {$info_resep_teks}";
        } else {
            $pill_label = 'Selesai Diperiksa';
            $pill_cls   = 'border-teal-200 bg-teal-50 text-teal-800';
            $dot_cls    = 'bg-teal-600';
            $sub_status = "{$info_resep_teks} • {$info_bayar_teks}";
        }
    } else {
        if ($is_bpjs) {
            $pill_label = 'Selesai & Obat Diserahkan';
            $pill_cls   = 'border-emerald-200 bg-emerald-50 text-emerald-800';
            $dot_cls    = 'bg-emerald-600';
            $sub_status = "BPJS • Resep #R{$id_resep}: Selesai";
        } else {
            $pill_label = 'Selesai & Lunas';
            $pill_cls   = 'border-emerald-200 bg-emerald-50 text-emerald-800';
            $dot_cls    = 'bg-emerald-600';
            $resep_teks = $id_resep > 0 ? "Resep #R{$id_resep}: {$status_resep}" : 'Tanpa Resep';
            $sub_status = "Poli: Selesai • {$resep_teks}";
        }
    }

    return [
        'tahap'         => $tahap,
        'status_label'  => $status_label,
        'sudah_selesai' => $sudah_selesai,
        'dalam_proses'  => $dalam_proses,
        'terkunci'      => $terkunci,
        'alasan_kunci'  => $alasan_kunci,
        'pill_label'    => $pill_label,
        'pill_cls'      => $pill_cls,
        'dot_cls'       => $dot_cls,
        'sub_status'    => $sub_status,
    ];
}

// =========================================================================
// 0. POST MODAL 0: INPUT KUNJUNGAN BARU (WAJIB TERHUBUNG KE NOMOR ANTREAN)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'tambah_kunjungan') {
    $in_tx = false;
    try {
        if (!hash_equals($_SESSION['csrf_kunjungan'], $_POST['csrf_token'] ?? '')) {
            throw new Exception('Sesi formulir tidak valid. Silakan muat ulang halaman.');
        }

        $no_rm             = trim((string) ($_POST['no_rm'] ?? ''));
        $id_antrian        = (int) ($_POST['id_antrian'] ?? 0);
        $id_dokter         = (int) ($_POST['id_dokter'] ?? 0);
        $tanggal_kunjungan = trim((string) ($_POST['tanggal_kunjungan'] ?? date('Y-m-d')));
        $jenis_pembayaran  = trim((string) ($_POST['jenis_pembayaran'] ?? 'Umum'));
        $keluhan           = trim((string) ($_POST['keluhan'] ?? ''));

        if ($id_antrian <= 0) {
            throw new Exception('Nomor antrean tidak tersedia. Sesuai alur klinik, setiap pasien baru maupun lama wajib mengambil nomor antrean terlebih dahulu.');
        }
        if ($no_rm === '') {
            throw new Exception('Data pasien (No. RM) tidak valid.');
        }
        if ($id_dokter <= 0) {
            throw new Exception('Silakan pilih dokter dan poli tujuan pemeriksaan.');
        }
        if ($tanggal_kunjungan === '') {
            throw new Exception('Tanggal kunjungan wajib diisi.');
        }
        if (!in_array($jenis_pembayaran, ['Umum', 'BPJS'], true)) {
            $jenis_pembayaran = 'Umum';
        }

        mysqli_begin_transaction($conn);
        $in_tx = true;

        $stmt_p = mysqli_prepare($conn, 'SELECT NO_RM, NAMA_PASIEN FROM PASIEN WHERE NO_RM = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt_p, 's', $no_rm);
        mysqli_stmt_execute($stmt_p);
        $pasien = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_p));
        mysqli_stmt_close($stmt_p);

        if (!$pasien) {
            throw new Exception("Pasien dengan No. RM {$no_rm} tidak ditemukan di data pendaftaran pasien.");
        }

        $stmt_d = mysqli_prepare($conn, 'SELECT d.ID_DOKTER, d.NAMA_DOKTER, pl.NAMA_POLI FROM DOKTER d JOIN POLI pl ON pl.ID_POLI = d.ID_POLI WHERE d.ID_DOKTER = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt_d, 'i', $id_dokter);
        mysqli_stmt_execute($stmt_d);
        $dokter = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_d));
        mysqli_stmt_close($stmt_d);

        if (!$dokter) {
            throw new Exception('Dokter tujuan pemeriksaan tidak valid.');
        }

        $sel_ant_rm_sql = $col_ant_rm !== null ? ", `{$col_ant_rm}` AS NO_RM_ANT" : '';
        $stmt_a = mysqli_prepare($conn, "SELECT ID_ANTRIAN, NOMOR_ANTRIAN{$sel_ant_rm_sql} FROM ANTRIAN WHERE ID_ANTRIAN = ? LIMIT 1 FOR UPDATE");
        mysqli_stmt_bind_param($stmt_a, 'i', $id_antrian);
        mysqli_stmt_execute($stmt_a);
        $ant = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_a));
        mysqli_stmt_close($stmt_a);

        if (!$ant) {
            throw new Exception('Data nomor antrean tidak ditemukan.');
        }
        if (!empty($ant['NO_RM_ANT']) && strcasecmp(trim((string) $ant['NO_RM_ANT']), $no_rm) !== 0) {
            throw new Exception("Nomor antrean {$ant['NOMOR_ANTRIAN']} terdaftar untuk No. RM {$ant['NO_RM_ANT']}, tidak sesuai dengan pasien {$no_rm}.");
        }

        $cek_dup = mysqli_prepare($conn, 'SELECT ID_KUNJUNGAN FROM KUNJUNGAN WHERE ID_ANTRIAN = ? LIMIT 1');
        mysqli_stmt_bind_param($cek_dup, 'i', $id_antrian);
        mysqli_stmt_execute($cek_dup);
        $sudah_ada = mysqli_fetch_assoc(mysqli_stmt_get_result($cek_dup));
        mysqli_stmt_close($cek_dup);

        if ($sudah_ada) {
            throw new Exception("Nomor antrean {$ant['NOMOR_ANTRIAN']} sudah terdaftar pada Kunjungan #K{$sudah_ada['ID_KUNJUNGAN']}.");
        }

        $ins = mysqli_prepare($conn, "
            INSERT INTO KUNJUNGAN (NO_RM, ID_DOKTER, ID_ANTRIAN, TANGGAL_KUNJUNGAN, KELUHAN, JENIS_PEMBAYARAN, STATUS_KUNJUNGAN)
            VALUES (?, ?, ?, ?, ?, ?, 'Menunggu')
        ");
        mysqli_stmt_bind_param($ins, 'siisss', $no_rm, $id_dokter, $id_antrian, $tanggal_kunjungan, $keluhan, $jenis_pembayaran);
        mysqli_stmt_execute($ins);
        $id_kunjungan_baru = (int) mysqli_insert_id($conn);
        mysqli_stmt_close($ins);

        if ($col_ant_stat !== null) {
            $upd_ant = mysqli_prepare($conn, "UPDATE ANTRIAN SET `{$col_ant_stat}` = 'Hadir' WHERE ID_ANTRIAN = ? AND `{$col_ant_stat}` IN ('Menunggu', 'Dipanggil', 'Terlewat')");
            mysqli_stmt_bind_param($upd_ant, 'i', $id_antrian);
            mysqli_stmt_execute($upd_ant);
            mysqli_stmt_close($upd_ant);
        }

        mysqli_commit($conn);
        $in_tx = false;

        $_SESSION['flash_success'] = "Kunjungan #K{$id_kunjungan_baru} untuk pasien {$pasien['NAMA_PASIEN']} ({$pasien['NO_RM']}) — Antrean {$ant['NOMOR_ANTRIAN']} ke {$dokter['NAMA_POLI']} ({$dokter['NAMA_DOKTER']}) dengan pembayaran {$jenis_pembayaran} berhasil ditambahkan.";
        redirect('kunjungan.php');

    } catch (Throwable $e) {
        if ($in_tx) {
            @mysqli_rollback($conn);
        }
        $_SESSION['flash_error'] = $e->getMessage();
        redirect('kunjungan.php');
    }
}

// =========================================================================
// 1. AJAX OTOMATIS: SAAT DOKTER KLIK PERIKSA -> STATUS JADI "DALAM PROSES"
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mulai_periksa') {
    header('Content-Type: application/json; charset=utf-8');
    $id_kunjungan = (int) ($_POST['id_kunjungan'] ?? 0);

    if ($id_kunjungan > 0) {
        $stmt = mysqli_prepare($conn, 'SELECT ID_KUNJUNGAN, ID_ANTRIAN, STATUS_KUNJUNGAN FROM KUNJUNGAN WHERE ID_KUNJUNGAN = ? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'i', $id_kunjungan);
        mysqli_stmt_execute($stmt);
        $k = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if ($k && strcasecmp(trim((string) $k['STATUS_KUNJUNGAN']), 'Selesai') !== 0) {
            $upd = mysqli_prepare($conn, "UPDATE KUNJUNGAN SET STATUS_KUNJUNGAN = 'Dalam Proses' WHERE ID_KUNJUNGAN = ? AND STATUS_KUNJUNGAN <> 'Selesai'");
            mysqli_stmt_bind_param($upd, 'i', $id_kunjungan);
            mysqli_stmt_execute($upd);
            mysqli_stmt_close($upd);

            $id_ant = (int) ($k['ID_ANTRIAN'] ?? 0);
            if ($id_ant > 0 && $col_ant_stat !== null) {
                $upd_a = mysqli_prepare($conn, "UPDATE ANTRIAN SET `{$col_ant_stat}` = 'Hadir' WHERE ID_ANTRIAN = ? AND `{$col_ant_stat}` IN ('Menunggu', 'Dipanggil', 'Terlewat')");
                mysqli_stmt_bind_param($upd_a, 'i', $id_ant);
                mysqli_stmt_execute($upd_a);
                mysqli_stmt_close($upd_a);
            }
        }
    }

    echo json_encode(['ok' => true, 'status' => 'Dalam Proses']);
    exit;
}

// =========================================================================
// 2. POST MODAL 1: SIMPAN / EDIT HASIL PEMERIKSAAN (STATUS OTOMATIS -> SELESAI)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'simpan_pemeriksaan') {
    $in_tx = false;
    try {
        if (!hash_equals($_SESSION['csrf_kunjungan'], $_POST['csrf_token'] ?? '')) {
            throw new Exception('Sesi formulir tidak valid. Silakan muat ulang halaman.');
        }

        $id_kunjungan = (int) ($_POST['id_kunjungan'] ?? 0);
        $keluhan      = trim((string) ($_POST['keluhan'] ?? ''));
        $diagnosis    = trim((string) ($_POST['diagnosis'] ?? ''));
        $tindakan     = trim((string) ($_POST['tindakan'] ?? ''));

        if ($id_kunjungan <= 0) {
            throw new Exception('Data kunjungan pasien tidak valid.');
        }
        if ($diagnosis === '') {
            throw new Exception('Diagnosis dokter wajib diisi sebelum menyimpan hasil pemeriksaan.');
        }

        mysqli_begin_transaction($conn);
        $in_tx = true;

        $stmt = mysqli_prepare($conn, "
            SELECT k.ID_KUNJUNGAN, k.ID_ANTRIAN, k.DIAGNOSIS, k.STATUS_KUNJUNGAN, k.JENIS_PEMBAYARAN,
                   p.NAMA_PASIEN, p.NO_RM,
                   (SELECT r.ID_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS ID_RESEP_AKTIF,
                   (SELECT r.STATUS_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS STATUS_RESEP_AKTIF
            FROM KUNJUNGAN k
            JOIN PASIEN p ON p.NO_RM = k.NO_RM
            WHERE k.ID_KUNJUNGAN = ?
            FOR UPDATE
        ");
        mysqli_stmt_bind_param($stmt, 'i', $id_kunjungan);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$row) {
            throw new Exception('Data kunjungan pasien tidak ditemukan.');
        }

        $map_bayar = get_map_pembayaran_kunjungan($conn, [$id_kunjungan]);
        $eval      = evaluasi_state_kunjungan($row, $map_bayar[$id_kunjungan] ?? false);

        if ($eval['terkunci']) {
            throw new Exception($eval['alasan_kunci']);
        }

        if ($col_tindakan !== null) {
            $upd = mysqli_prepare($conn, "
                UPDATE KUNJUNGAN
                SET KELUHAN = ?, DIAGNOSIS = ?, `{$col_tindakan}` = ?, STATUS_KUNJUNGAN = 'Selesai'
                WHERE ID_KUNJUNGAN = ?
            ");
            mysqli_stmt_bind_param($upd, 'sssi', $keluhan, $diagnosis, $tindakan, $id_kunjungan);
        } else {
            $upd = mysqli_prepare($conn, "
                UPDATE KUNJUNGAN
                SET KELUHAN = ?, DIAGNOSIS = ?, STATUS_KUNJUNGAN = 'Selesai'
                WHERE ID_KUNJUNGAN = ?
            ");
            mysqli_stmt_bind_param($upd, 'ssi', $keluhan, $diagnosis, $id_kunjungan);
        }
        mysqli_stmt_execute($upd);
        mysqli_stmt_close($upd);

        $id_antrian = (int) ($row['ID_ANTRIAN'] ?? 0);
        if ($id_antrian > 0 && $col_ant_stat !== null) {
            $upd_ant = mysqli_prepare($conn, "UPDATE ANTRIAN SET `{$col_ant_stat}` = 'Hadir' WHERE ID_ANTRIAN = ? AND `{$col_ant_stat}` IN ('Menunggu', 'Dipanggil', 'Terlewat', 'Selesai')");
            mysqli_stmt_bind_param($upd_ant, 'i', $id_antrian);
            mysqli_stmt_execute($upd_ant);
            mysqli_stmt_close($upd_ant);
        }

        mysqli_commit($conn);
        $in_tx = false;

        $is_bpjs = (strcasecmp(trim((string) ($row['JENIS_PEMBAYARAN'] ?? '')), 'BPJS') === 0);
        $_SESSION['flash_success'] = $is_bpjs
            ? "Hasil pemeriksaan pasien BPJS {$row['NAMA_PASIEN']} ({$row['NO_RM']}) berhasil disimpan. Anda tetap dapat mengedit pemeriksaan atau resep sebelum obat diserahkan oleh Farmasi."
            : "Hasil pemeriksaan pasien {$row['NAMA_PASIEN']} ({$row['NO_RM']}) berhasil disimpan. Anda tetap dapat mengedit pemeriksaan atau resep sebelum pembayaran Lunas di Kasir.";
        redirect('kunjungan.php');

    } catch (Throwable $e) {
        if ($in_tx) {
            @mysqli_rollback($conn);
        }
        $_SESSION['flash_error'] = $e->getMessage();
        redirect('kunjungan.php');
    }
}

// =========================================================================
// 3. POST MODAL 2: BUAT / EDIT RESEP OBAT UNTUK KUNJUNGAN
//    (Menggunakan Trigger Database trg_kembalikan_stok_obat & trg_kurangi_stok_obat
//     di dalam 1 START TRANSACTION + ROLLBACK otomatis jika stok kurang)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'simpan_resep_kunjungan') {
    $in_tx = false;
    try {
        if (!hash_equals($_SESSION['csrf_kunjungan'], $_POST['csrf_token'] ?? '')) {
            throw new Exception('Sesi formulir tidak valid. Silakan muat ulang halaman.');
        }

        $id_kunjungan  = (int) ($_POST['id_kunjungan'] ?? 0);
        $tanggal_resep = trim((string) ($_POST['tanggal_resep'] ?? date('Y-m-d')));

        if ($id_kunjungan <= 0 || $tanggal_resep === '') {
            throw new Exception('Kunjungan pasien dan tanggal resep wajib diisi.');
        }

        $obat_ids     = $_POST['id_obat'] ?? [];
        $jumlahs      = $_POST['jumlah'] ?? [];
        $aturans      = $_POST['aturan_pakai'] ?? [];
        $items_bersih = [];
        $count_rows   = max(count($obat_ids), count($jumlahs), count($aturans));

        for ($i = 0; $i < $count_rows; $i++) {
            $oid = (int) ($obat_ids[$i] ?? 0);
            $qty = (int) ($jumlahs[$i] ?? 0);
            $atr = trim((string) ($aturans[$i] ?? ''));

            if ($oid <= 0 && $qty <= 0 && $atr === '') {
                continue;
            }
            if ($oid <= 0 || $qty <= 0 || $atr === '') {
                throw new Exception('Setiap baris obat wajib memilih obat dari hasil pencarian, jumlah minimal 1, dan aturan pakai terisi.');
            }
            if (isset($items_bersih[$oid])) {
                $items_bersih[$oid]['jumlah'] += $qty;
                if (!str_contains($items_bersih[$oid]['aturan'], $atr)) {
                    $items_bersih[$oid]['aturan'] .= '; ' . $atr;
                }
            } else {
                $items_bersih[$oid] = [
                    'id_obat' => $oid,
                    'jumlah'  => $qty,
                    'aturan'  => $atr,
                ];
            }
        }

        if (empty($items_bersih)) {
            throw new Exception('Minimal satu item obat wajib ditambahkan ke dalam resep.');
        }

        mysqli_begin_transaction($conn);
        $in_tx = true;

        $stmt = mysqli_prepare($conn, "
            SELECT k.ID_KUNJUNGAN, k.ID_DOKTER, k.DIAGNOSIS, k.STATUS_KUNJUNGAN, k.JENIS_PEMBAYARAN,
                   p.NAMA_PASIEN, p.NO_RM,
                   (SELECT r.ID_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS ID_RESEP_AKTIF,
                   (SELECT r.STATUS_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS STATUS_RESEP_AKTIF
            FROM KUNJUNGAN k
            JOIN PASIEN p ON p.NO_RM = k.NO_RM
            WHERE k.ID_KUNJUNGAN = ?
            FOR UPDATE
        ");
        mysqli_stmt_bind_param($stmt, 'i', $id_kunjungan);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$row) {
            throw new Exception('Data kunjungan pasien tidak ditemukan.');
        }

        if (strcasecmp(trim((string) $row['STATUS_KUNJUNGAN']), 'Selesai') !== 0 || trim((string) $row['DIAGNOSIS']) === '') {
            throw new Exception('Pemeriksaan dokter harus berstatus Selesai dan memiliki diagnosis sebelum membuat resep.');
        }

        $map_bayar = get_map_pembayaran_kunjungan($conn, [$id_kunjungan]);
        $eval      = evaluasi_state_kunjungan($row, $map_bayar[$id_kunjungan] ?? false);

        if ($eval['terkunci']) {
            throw new Exception($eval['alasan_kunci']);
        }

        $id_resep_aktif = (int) ($row['ID_RESEP_AKTIF'] ?? 0);
        $mode_edit      = ($id_resep_aktif > 0);

        // Jika mode edit resep: hapus detail lama (trigger trg_kembalikan_stok_obat otomatis mengembalikan stok lama)
        if ($mode_edit) {
            $del_det = mysqli_prepare($conn, 'DELETE FROM RESEP_DETAIL WHERE ID_RESEP = ?');
            mysqli_stmt_bind_param($del_det, 'i', $id_resep_aktif);
            mysqli_stmt_execute($del_det);
            mysqli_stmt_close($del_det);

            if ($col_rsp_tgl !== null) {
                $upd_r = mysqli_prepare($conn, "UPDATE RESEP SET `{$col_rsp_tgl}` = ? WHERE ID_RESEP = ?");
                mysqli_stmt_bind_param($upd_r, 'si', $tanggal_resep, $id_resep_aktif);
                mysqli_stmt_execute($upd_r);
                mysqli_stmt_close($upd_r);
            }
            $id_resep_target = $id_resep_aktif;
        } else {
            $cols_ins = ['ID_KUNJUNGAN', 'STATUS_RESEP'];
            $vals_ins = ['?', "'Menunggu'"];
            $types_r  = 'i';
            $params_r = [$id_kunjungan];

            if ($col_rsp_tgl !== null) {
                $cols_ins[] = "`{$col_rsp_tgl}`";
                $vals_ins[] = '?';
                $types_r   .= 's';
                $params_r[] = $tanggal_resep;
            }
            if ($col_rsp_dok !== null) {
                $cols_ins[] = "`{$col_rsp_dok}`";
                $vals_ins[] = '?';
                $types_r   .= 'i';
                $params_r[] = (int) $row['ID_DOKTER'];
            }

            $ins_r = mysqli_prepare($conn, 'INSERT INTO RESEP (' . implode(', ', $cols_ins) . ') VALUES (' . implode(', ', $vals_ins) . ')');
            mysqli_stmt_bind_param($ins_r, $types_r, ...$params_r);
            mysqli_stmt_execute($ins_r);
            $id_resep_target = (int) mysqli_insert_id($conn);
            mysqli_stmt_close($ins_r);
        }

        // Validasi stok dengan FOR UPDATE & INSERT item baru (trigger trg_kurangi_stok_obat otomatis memotong stok)
        $stmt_ob = mysqli_prepare($conn, 'SELECT NAMA_OBAT, STOK, SATUAN FROM OBAT WHERE ID_OBAT = ? FOR UPDATE');
        foreach ($items_bersih as $it) {
            mysqli_stmt_bind_param($stmt_ob, 'i', $it['id_obat']);
            mysqli_stmt_execute($stmt_ob);
            $ob = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_ob));
            if (!$ob) {
                mysqli_stmt_close($stmt_ob);
                throw new Exception('Salah satu obat yang dipilih tidak ditemukan di master data.');
            }
            if ((int) $ob['STOK'] < $it['jumlah']) {
                mysqli_stmt_close($stmt_ob);
                throw new Exception("Stok {$ob['NAMA_OBAT']} hanya tersisa {$ob['STOK']} {$ob['SATUAN']}, tidak mencukupi untuk jumlah {$it['jumlah']}. Transaksi dibatalkan (ROLLBACK).");
            }
        }
        mysqli_stmt_close($stmt_ob);

        $ins_det = mysqli_prepare($conn, 'INSERT INTO RESEP_DETAIL (ID_RESEP, ID_OBAT, JUMLAH, ATURAN_PAKAI) VALUES (?, ?, ?, ?)');
        foreach ($items_bersih as $it) {
            mysqli_stmt_bind_param($ins_det, 'iiis', $id_resep_target, $it['id_obat'], $it['jumlah'], $it['aturan']);
            mysqli_stmt_execute($ins_det);
        }
        mysqli_stmt_close($ins_det);

        if ($col_kunj_resep !== null) {
            $upd_kr = mysqli_prepare($conn, "UPDATE KUNJUNGAN SET `{$col_kunj_resep}` = ? WHERE ID_KUNJUNGAN = ?");
            mysqli_stmt_bind_param($upd_kr, 'ii', $id_resep_target, $id_kunjungan);
            mysqli_stmt_execute($upd_kr);
            mysqli_stmt_close($upd_kr);
        }

        mysqli_commit($conn);
        $in_tx = false;

        $_SESSION['flash_success'] = $mode_edit
            ? "Perubahan Resep #R{$id_resep_target} untuk pasien {$row['NAMA_PASIEN']} ({$row['NO_RM']}) berhasil disimpan dan stok obat telah disesuaikan otomatis."
            : "Resep #R{$id_resep_target} untuk pasien {$row['NAMA_PASIEN']} ({$row['NO_RM']}) berhasil dikirim ke Instalasi Farmasi.";
        redirect('kunjungan.php');

    } catch (Throwable $e) {
        if ($in_tx) {
            @mysqli_rollback($conn);
        }
        $_SESSION['flash_error'] = $e->getMessage();
        redirect('kunjungan.php');
    }
}

// =========================================================================
// 4. POST: HAPUS KUNJUNGAN (HANYA JIKA BELUM SELESAI / BELUM ADA RESEP)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hapus_kunjungan') {
    $in_tx = false;
    try {
        if (!hash_equals($_SESSION['csrf_kunjungan'], $_POST['csrf_token'] ?? '')) {
            throw new Exception('Sesi formulir tidak valid.');
        }

        $id_kunjungan = (int) ($_POST['id_kunjungan'] ?? 0);
        if ($id_kunjungan <= 0) {
            throw new Exception('ID kunjungan tidak valid.');
        }

        mysqli_begin_transaction($conn);
        $in_tx = true;

        $stmt = mysqli_prepare($conn, "
            SELECT k.ID_KUNJUNGAN, k.ID_ANTRIAN, k.STATUS_KUNJUNGAN,
                   (SELECT COUNT(*) FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN) AS JML_RESEP
            FROM KUNJUNGAN k
            WHERE k.ID_KUNJUNGAN = ?
            FOR UPDATE
        ");
        mysqli_stmt_bind_param($stmt, 'i', $id_kunjungan);
        mysqli_stmt_execute($stmt);
        $k = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$k) {
            throw new Exception('Data kunjungan tidak ditemukan.');
        }

        $map_bayar = get_map_pembayaran_kunjungan($conn, [$id_kunjungan]);
        if ((int) $k['JML_RESEP'] > 0 || ($map_bayar[$id_kunjungan] ?? false) || strcasecmp(trim((string) $k['STATUS_KUNJUNGAN']), 'Selesai') === 0) {
            throw new Exception('Kunjungan yang sudah selesai diperiksa, memiliki resep, atau tercatat di kasir tidak dapat dihapus.');
        }

        $del = mysqli_prepare($conn, 'DELETE FROM KUNJUNGAN WHERE ID_KUNJUNGAN = ?');
        mysqli_stmt_bind_param($del, 'i', $id_kunjungan);
        mysqli_stmt_execute($del);
        mysqli_stmt_close($del);

        $id_ant = (int) ($k['ID_ANTRIAN'] ?? 0);
        if ($id_ant > 0 && $col_ant_stat !== null) {
            $upd_a = mysqli_prepare($conn, "UPDATE ANTRIAN SET `{$col_ant_stat}` = 'Menunggu' WHERE ID_ANTRIAN = ?");
            mysqli_stmt_bind_param($upd_a, 'i', $id_ant);
            mysqli_stmt_execute($upd_a);
            mysqli_stmt_close($upd_a);
        }

        mysqli_commit($conn);
        $in_tx = false;

        $_SESSION['flash_success'] = 'Data kunjungan yang belum diperiksa berhasil dihapus.';
        redirect('kunjungan.php');

    } catch (Throwable $e) {
        if ($in_tx) {
            @mysqli_rollback($conn);
        }
        $_SESSION['flash_error'] = $e->getMessage();
        redirect('kunjungan.php');
    }
}

// =========================================================================
// AMBIL DATA MASTER UNTUK INPUT KUNJUNGAN (PASIEN, ANTREAN, DOKTER & POLI)
// =========================================================================
$sel_bpjs = $col_psn_bpjs !== null ? "p.`{$col_psn_bpjs}` AS NO_BPJS," : "'' AS NO_BPJS,";
$sel_hp   = $col_psn_hp !== null ? "p.`{$col_psn_hp}` AS NO_HP," : "'' AS NO_HP,";

$daftar_pasien = db_all(
    $conn,
    "SELECT p.NO_RM, p.NAMA_PASIEN, p.NIK, {$sel_bpjs} {$sel_hp} 1 AS OK
     FROM PASIEN p
     ORDER BY p.NO_RM DESC"
);

$daftar_dokter = db_all(
    $conn,
    "SELECT d.ID_DOKTER, d.NAMA_DOKTER, d.ID_POLI, pl.NAMA_POLI
     FROM DOKTER d
     JOIN POLI pl ON pl.ID_POLI = d.ID_POLI
     ORDER BY pl.NAMA_POLI ASC, d.NAMA_DOKTER ASC"
);

$daftar_poli = db_all($conn, 'SELECT ID_POLI, NAMA_POLI FROM POLI ORDER BY NAMA_POLI ASC');

$antrean_aktif = [];
$cek_ant_tbl   = @mysqli_query($conn, "SHOW TABLES LIKE 'ANTRIAN'");
if ($cek_ant_tbl && mysqli_num_rows($cek_ant_tbl) > 0) {
    $sel_a_rm    = $col_ant_rm !== null ? "a.`{$col_ant_rm}` AS NO_RM," : "'' AS NO_RM,";
    $sel_a_stat  = $col_ant_stat !== null ? "a.`{$col_ant_stat}` AS STATUS_ANTRIAN," : "'Menunggu' AS STATUS_ANTRIAN,";
    $sel_a_poli  = $col_ant_poli !== null ? "a.`{$col_ant_poli}` AS ID_POLI," : "0 AS ID_POLI,";
    $sel_a_dok   = $col_ant_dok !== null ? "a.`{$col_ant_dok}` AS ID_DOKTER," : "0 AS ID_DOKTER,";
    $join_p      = $col_ant_rm !== null ? "LEFT JOIN PASIEN p ON p.NO_RM = a.`{$col_ant_rm}`" : '';
    $sel_p_nama  = $col_ant_rm !== null ? 'p.NAMA_PASIEN, p.NIK,' : "'' AS NAMA_PASIEN, '' AS NIK,";
    $join_pl     = $col_ant_poli !== null ? "LEFT JOIN POLI pl_a ON pl_a.ID_POLI = a.`{$col_ant_poli}`" : '';
    $sel_pl_nama = $col_ant_poli !== null ? 'pl_a.NAMA_POLI,' : "'' AS NAMA_POLI,";

    $where_tgl = $col_ant_tgl !== null ? "AND DATE(a.`{$col_ant_tgl}`) = CURDATE()" : '';
    $where_st  = $col_ant_stat !== null ? "AND (a.`{$col_ant_stat}` IS NULL OR a.`{$col_ant_stat}` NOT IN ('Selesai', 'Batal'))" : '';

    $antrean_aktif = db_all(
        $conn,
        "SELECT a.ID_ANTRIAN, a.NOMOR_ANTRIAN, {$sel_a_rm} {$sel_a_stat} {$sel_a_poli} {$sel_a_dok} {$sel_p_nama} {$sel_pl_nama} 1 AS OK
         FROM ANTRIAN a
         {$join_p}
         {$join_pl}
         WHERE NOT EXISTS (SELECT 1 FROM KUNJUNGAN k WHERE k.ID_ANTRIAN = a.ID_ANTRIAN)
         {$where_tgl}
         {$where_st}
         ORDER BY FIELD(UPPER(COALESCE(" . ($col_ant_stat ? "a.`{$col_ant_stat}`" : "'Menunggu'") . ", 'Menunggu')), 'HADIR', 'DIPANGGIL', 'MENUNGGU', 'TERLEWAT'), a.ID_ANTRIAN ASC"
    );
}

// =========================================================================
// AMBIL DATA KUNJUNGAN, RINCIAN RESEP, & MASTER OBAT
// =========================================================================
$filter_tanggal = trim((string) ($_GET['tanggal'] ?? ''));
$filter_status  = trim((string) ($_GET['status'] ?? ''));
$filter_cari    = trim((string) ($_GET['keyword'] ?? ''));

$select_tindakan = $col_tindakan !== null ? "k.`{$col_tindakan}` AS TINDAKAN_KLINIS," : "'' AS TINDAKAN_KLINIS,";

$sql_list = "
    SELECT k.ID_KUNJUNGAN, k.NO_RM, k.ID_DOKTER, k.ID_ANTRIAN,
           k.TANGGAL_KUNJUNGAN, k.KELUHAN, k.DIAGNOSIS, {$select_tindakan}
           k.JENIS_PEMBAYARAN, k.STATUS_KUNJUNGAN,
           p.NAMA_PASIEN, p.NIK AS NIK_PASIEN,
           d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN,
           (SELECT r.ID_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS ID_RESEP_AKTIF,
           (SELECT r.STATUS_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS STATUS_RESEP_AKTIF
    FROM KUNJUNGAN k
    JOIN PASIEN p ON p.NO_RM = k.NO_RM
    JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
    JOIN POLI pl ON pl.ID_POLI = d.ID_POLI
    LEFT JOIN ANTRIAN a ON a.ID_ANTRIAN = k.ID_ANTRIAN
    WHERE 1=1
";

$params = [];
$types  = '';

if ($filter_tanggal !== '') {
    $sql_list .= ' AND DATE(k.TANGGAL_KUNJUNGAN) = ?';
    $params[]  = $filter_tanggal;
    $types    .= 's';
}

if ($filter_status !== '') {
    if ($filter_status === 'Menunggu') {
        $sql_list .= " AND (k.STATUS_KUNJUNGAN IS NULL OR k.STATUS_KUNJUNGAN = '' OR k.STATUS_KUNJUNGAN = 'Menunggu')";
    } elseif ($filter_status === 'Dalam Proses') {
        $sql_list .= " AND k.STATUS_KUNJUNGAN = 'Dalam Proses'";
    } elseif ($filter_status === 'Selesai') {
        $sql_list .= " AND k.STATUS_KUNJUNGAN = 'Selesai' AND k.DIAGNOSIS IS NOT NULL AND TRIM(k.DIAGNOSIS) <> ''";
    }
}

if ($filter_cari !== '') {
    $sql_list .= ' AND (p.NAMA_PASIEN LIKE ? OR p.NO_RM LIKE ? OR d.NAMA_DOKTER LIKE ? OR pl.NAMA_POLI LIKE ? OR k.DIAGNOSIS LIKE ?)';
    $like      = "%{$filter_cari}%";
    array_push($params, $like, $like, $like, $like, $like);
    $types    .= 'sssss';
}

$sql_list .= ' ORDER BY (DATE(k.TANGGAL_KUNJUNGAN) = CURDATE()) DESC, k.TANGGAL_KUNJUNGAN DESC, k.ID_KUNJUNGAN DESC';
$stmt_l = mysqli_prepare($conn, $sql_list);
if ($types !== '') {
    mysqli_stmt_bind_param($stmt_l, $types, ...$params);
}
mysqli_stmt_execute($stmt_l);
$kunjungan_rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt_l), MYSQLI_ASSOC);
mysqli_stmt_close($stmt_l);

$kunjungan_ids  = array_map(fn($r) => (int) $r['ID_KUNJUNGAN'], $kunjungan_rows);
$map_pembayaran = get_map_pembayaran_kunjungan($conn, $kunjungan_ids);

$detail_resep_map = [];
if (!empty($kunjungan_ids)) {
    $kids     = implode(',', array_unique($kunjungan_ids));
    $det_rows = db_all(
        $conn,
        "SELECT r.ID_KUNJUNGAN, r.ID_RESEP, r.STATUS_RESEP,
                rd.ID_OBAT, rd.JUMLAH, rd.ATURAN_PAKAI,
                o.NAMA_OBAT, o.SATUAN, o.HARGA,
                (rd.JUMLAH * o.HARGA) AS SUBTOTAL
         FROM RESEP r
         JOIN RESEP_DETAIL rd ON rd.ID_RESEP = r.ID_RESEP
         JOIN OBAT o ON o.ID_OBAT = rd.ID_OBAT
         WHERE r.ID_KUNJUNGAN IN ({$kids})
         ORDER BY r.ID_RESEP ASC, rd.ID_RESEP_DETAIL ASC"
    );
    foreach ($det_rows as $dr) {
        $detail_resep_map[(int) $dr['ID_KUNJUNGAN']][] = $dr;
    }
}

$kunjungan_payload = [];
$stat_menunggu     = 0;
$stat_proses       = 0;
$stat_selesai      = 0;

foreach ($kunjungan_rows as &$r) {
    $kid      = (int) $r['ID_KUNJUNGAN'];
    $is_lunas = $map_pembayaran[$kid] ?? false;
    $eval     = evaluasi_state_kunjungan($r, $is_lunas);

    $r['_eval']     = $eval;
    $r['_is_lunas'] = $is_lunas;

    if ($eval['tahap'] === 1) {
        $stat_menunggu++;
    } elseif ($eval['tahap'] === 2) {
        $stat_proses++;
    } else {
        $stat_selesai++;
    }

    $kunjungan_payload[$kid] = [
        'id_kunjungan'     => $kid,
        'tanggal'          => date('Y-m-d', strtotime($r['TANGGAL_KUNJUNGAN'])),
        'antrian'          => $r['NOMOR_ANTRIAN'] ?? '',
        'nama_pasien'      => $r['NAMA_PASIEN'],
        'no_rm'            => $r['NO_RM'],
        'nik'              => $r['NIK_PASIEN'] ?? '-',
        'jenis_pembayaran' => $r['JENIS_PEMBAYARAN'],
        'poli'             => $r['NAMA_POLI'],
        'dokter'           => $r['NAMA_DOKTER'],
        'keluhan'          => $r['KELUHAN'] ?? '',
        'diagnosis'        => $r['DIAGNOSIS'] ?? '',
        'tindakan'         => $r['TINDAKAN_KLINIS'] ?? '',
        'id_resep'         => (int) ($r['ID_RESEP_AKTIF'] ?? 0),
        'status_resep'     => $r['STATUS_RESEP_AKTIF'] ?? '',
        'is_lunas'         => $is_lunas,
        'tahap'            => $eval['tahap'],
        'status_label'     => $eval['status_label'],
        'terkunci'         => $eval['terkunci'],
        'alasan_kunci'     => $eval['alasan_kunci'],
        'items_resep'      => $detail_resep_map[$kid] ?? [],
    ];
}
unset($r);

$daftar_obat = db_all(
    $conn,
    'SELECT o.ID_OBAT, o.NAMA_OBAT, o.SATUAN, o.HARGA, o.STOK, g.NAMA_GOLONGAN
     FROM OBAT o
     LEFT JOIN GOLONGAN_OBAT g ON g.ID_GOLONGAN = o.ID_GOLONGAN
     ORDER BY o.NAMA_OBAT ASC'
);

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="min-w-0 flex-1 p-5 md:p-8">

    <!-- HEADER -->
    <header class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <div>
            <p class="text-sm text-slate-500">Pelayanan Rawat Jalan &amp; Rekam Medis</p>
            <h1 class="text-2xl font-bold text-slate-900">Kunjungan &amp; Pemeriksaan Dokter</h1>
            <p class="mt-0.5 text-xs text-slate-500">
                Daftarkan kunjungan pasien yang dipanggil dari antrean/No. RM, tentukan dokter &amp; jenis pembayaran, lalu lanjutkan pemeriksaan hingga resep.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="obat.php?tab=resep"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                Instalasi Farmasi &rarr;
            </a>
            <button type="button" onclick="bukaModalTambahKunjungan()"
                class="inline-flex items-center gap-1.5 rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">
                + Input Kunjungan Baru
            </button>
        </div>
    </header>

    <?php if ($flash_success): ?>
        <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= e($flash_success) ?></div>
    <?php endif; ?>
    <?php if ($flash_error): ?>
        <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($flash_error) ?></div>
    <?php endif; ?>

    <!-- RINGKASAN STATUS OTOMATIS -->
    <section class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Total Kunjungan</p>
            <p class="mt-2 text-2xl font-bold text-slate-900"><?= count($kunjungan_rows) ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Menunggu Periksa</p>
            <p id="stat_kunj_menunggu" class="mt-2 text-2xl font-bold text-slate-800"><?= $stat_menunggu ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-amber-600">Dalam Proses Periksa</p>
            <p id="stat_kunj_proses" class="mt-2 text-2xl font-bold text-amber-600"><?= $stat_proses ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-emerald-700">Selesai Diperiksa</p>
            <p class="mt-2 text-2xl font-bold text-emerald-700"><?= $stat_selesai ?></p>
        </div>
    </section>

    <!-- FILTER KUNJUNGAN -->
    <section class="mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="GET" class="grid gap-3 md:grid-cols-12">
            <div class="md:col-span-5">
                <input type="text" name="keyword" value="<?= e($filter_cari) ?>" placeholder="Cari nama pasien, No. RM, poli, dokter, atau diagnosis..."
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
            </div>
            <div class="md:col-span-3">
                <input type="date" name="tanggal" value="<?= e($filter_tanggal) ?>"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
            </div>
            <div class="md:col-span-2">
                <select name="status" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none focus:border-teal-600">
                    <option value="">Semua Status</option>
                    <option value="Menunggu" <?= $filter_status === 'Menunggu' ? 'selected' : '' ?>>Menunggu</option>
                    <option value="Dalam Proses" <?= $filter_status === 'Dalam Proses' ? 'selected' : '' ?>>Dalam Proses</option>
                    <option value="Selesai" <?= $filter_status === 'Selesai' ? 'selected' : '' ?>>Selesai</option>
                </select>
            </div>
            <div class="flex gap-2 md:col-span-2">
                <button type="submit" class="w-full rounded-lg bg-slate-800 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-900">
                    Filter
                </button>
                <?php if ($filter_cari !== '' || $filter_tanggal !== '' || $filter_status !== ''): ?>
                    <a href="kunjungan.php" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <!-- TABEL DAFTAR KUNJUNGAN -->
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-6 py-4">
            <h2 class="text-base font-bold text-slate-900">Daftar Kunjungan &amp; Pemeriksaan Poli</h2>
            <p class="text-xs text-slate-500">Dokter dapat mengedit pemeriksaan &amp; resep sebelum kasir melunasi tagihan (Umum) atau sebelum obat diserahkan farmasi (BPJS).</p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-5 py-3.5">Tanggal &amp; Antrean</th>
                        <th class="px-5 py-3.5">Pasien</th>
                        <th class="px-5 py-3.5">Poli &amp; Dokter</th>
                        <th class="px-5 py-3.5">Keluhan &amp; Diagnosis</th>
                        <th class="px-5 py-3.5">Status Pemeriksaan &amp; Resep</th>
                        <th class="px-5 py-3.5 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($kunjungan_rows)): ?>
                        <tr>
                            <td colspan="6" class="px-6 py-10 text-center text-slate-400">
                                Tidak ada data kunjungan yang sesuai filter. Klik <b>+ Input Kunjungan Baru</b> untuk mendaftarkan kunjungan pasien.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($kunjungan_rows as $r):
                            $kid     = (int) $r['ID_KUNJUNGAN'];
                            $eval    = $r['_eval'];
                            $tahap   = $eval['tahap'];
                            $id_rsp  = (int) ($r['ID_RESEP_AKTIF'] ?? 0);
                            $is_bpjs = strcasecmp(trim((string) $r['JENIS_PEMBAYARAN']), 'BPJS') === 0;
                        ?>
                        <tr id="row-kunjungan-<?= $kid ?>" class="hover:bg-slate-50/80">
                            <td class="whitespace-nowrap px-5 py-4">
                                <div class="font-medium text-slate-800"><?= date('d/m/Y', strtotime($r['TANGGAL_KUNJUNGAN'])) ?></div>
                                <div class="mt-0.5 flex items-center gap-1.5 font-mono text-[11px] text-slate-500">
                                    <span>#K<?= $kid ?></span>
                                    <?php if (!empty($r['NOMOR_ANTRIAN'])): ?>
                                        <span class="rounded bg-slate-100 px-1.5 py-0.5 font-semibold text-slate-700"><?= e($r['NOMOR_ANTRIAN']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>

                            <td class="px-5 py-4">
                                <div class="font-semibold text-slate-900"><?= e($r['NAMA_PASIEN']) ?></div>
                                <div class="mt-0.5 flex items-center gap-1.5 text-xs">
                                    <span class="rounded bg-emerald-700 px-1.5 py-0.5 font-mono text-[10px] font-bold text-white"><?= e($r['NO_RM']) ?></span>
                                    <span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold <?= $is_bpjs ? 'border-sky-200 bg-sky-50 text-sky-700' : 'border-amber-200 bg-amber-50 text-amber-800' ?>">
                                        <?= e($r['JENIS_PEMBAYARAN']) ?>
                                    </span>
                                </div>
                            </td>

                            <td class="px-5 py-4">
                                <div class="font-semibold text-teal-700"><?= e($r['NAMA_POLI']) ?></div>
                                <div class="text-xs text-slate-500"><?= e($r['NAMA_DOKTER']) ?></div>
                            </td>

                            <td class="max-w-xs px-5 py-4 text-xs">
                                <div class="truncate text-slate-500" title="<?= e($r['KELUHAN'] ?? '-') ?>">
                                    Keluhan: <span class="text-slate-700"><?= e($r['KELUHAN'] ?: '-') ?></span>
                                </div>
                                <div class="mt-0.5 truncate font-medium text-slate-900" title="<?= e($r['DIAGNOSIS'] ?? '-') ?>">
                                    Diagnosis: <?= e($r['DIAGNOSIS'] ?: 'Belum diisi') ?>
                                </div>
                            </td>

                            <td class="whitespace-nowrap px-5 py-4 text-xs">
                                <span id="badge-kunjungan-<?= $kid ?>" class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 font-semibold <?= $eval['pill_cls'] ?>">
                                    <span class="h-1.5 w-1.5 rounded-full <?= $eval['dot_cls'] ?>"></span>
                                    <span class="pill-text"><?= e($eval['pill_label']) ?></span>
                                </span>
                                <div id="substatus-kunjungan-<?= $kid ?>" class="mt-1 text-[11px] text-slate-500">
                                    <?= e($eval['sub_status']) ?>
                                </div>
                            </td>

                            <td id="aksi-kunjungan-<?= $kid ?>" class="whitespace-nowrap px-5 py-4 text-center">
                                <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                                    <?php if ($tahap === 1): ?>
                                        <button type="button" onclick="bukaModalPemeriksaan(<?= $kid ?>)"
                                            class="rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-teal-800">
                                            Periksa Pasien
                                        </button>
                                        <form method="POST" class="inline" onsubmit="return confirm('Hapus pendaftaran kunjungan <?= e($r['NAMA_PASIEN']) ?> ini?');">
                                            <input type="hidden" name="action" value="hapus_kunjungan">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_kunjungan']) ?>">
                                            <input type="hidden" name="id_kunjungan" value="<?= $kid ?>">
                                            <button type="submit" title="Hapus Kunjungan"
                                                class="rounded-lg border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100">
                                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                            </button>
                                        </form>

                                    <?php elseif ($tahap === 2): ?>
                                        <button type="button" onclick="bukaModalPemeriksaan(<?= $kid ?>)"
                                            class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-amber-700">
                                            Lanjutkan Periksa
                                        </button>
                                        <form method="POST" class="inline" onsubmit="return confirm('Hapus kunjungan <?= e($r['NAMA_PASIEN']) ?> yang belum selesai diperiksa?');">
                                            <input type="hidden" name="action" value="hapus_kunjungan">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_kunjungan']) ?>">
                                            <input type="hidden" name="id_kunjungan" value="<?= $kid ?>">
                                            <button type="submit" title="Hapus Kunjungan"
                                                class="rounded-lg border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100">
                                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                            </button>
                                        </form>

                                    <?php elseif ($tahap === 3): ?>
                                        <button type="button" onclick="bukaModalPemeriksaan(<?= $kid ?>)"
                                            class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-100">
                                            Edit Pemeriksaan
                                        </button>
                                        <?php if ($id_rsp > 0): ?>
                                            <button type="button" onclick="bukaModalBuatResepKunjungan(<?= $kid ?>)"
                                                class="rounded-lg border border-teal-300 bg-teal-50 px-3 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-100">
                                                Edit Resep (#R<?= $id_rsp ?>)
                                            </button>
                                        <?php else: ?>
                                            <button type="button" onclick="bukaModalBuatResepKunjungan(<?= $kid ?>)"
                                                class="rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-teal-800">
                                                + Buat Resep
                                            </button>
                                        <?php endif; ?>

                                    <?php else: ?>
                                        <button type="button" onclick="bukaModalDetailKunjungan(<?= $kid ?>)"
                                            class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                                            Detail
                                        </button>
                                        <?php if ($id_rsp > 0): ?>
                                            <button type="button" onclick="bukaModalDetailKunjungan(<?= $kid ?>)"
                                                class="rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 font-mono text-xs font-bold text-teal-800 hover:bg-teal-100">
                                                Resep #R<?= $id_rsp ?>
                                            </button>
                                        <?php endif; ?>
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

<!-- =========================================================================
     MODAL 0: INPUT KUNJUNGAN BARU (NOMOR ANTREAN OTOMATIS TANPA DROPDOWN)
     ========================================================================= -->
<div id="modalTambahKunjungan" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <h3 class="text-lg font-bold text-slate-900">Input Kunjungan Pasien Baru</h3>
                <p class="mt-0.5 text-xs text-slate-500">Nomor antrean dipanggil/aktif terpilih otomatis, lalu tentukan dokter tujuan &amp; jenis pembayaran.</p>
            </div>
            <button type="button" onclick="toggleModal('modalTambahKunjungan', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <form method="POST" id="formTambahKunjungan" onsubmit="return validasiFormTambahKunjungan(event)" class="space-y-4 text-sm">
            <input type="hidden" name="action" value="tambah_kunjungan">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_kunjungan']) ?>">
            <input type="hidden" name="no_rm" id="tk_no_rm" value="">
            <input type="hidden" name="id_antrian" id="tk_id_antrian" value="">

            <div id="tk_pesan_error" class="hidden rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-700"></div>

            <!-- 1. STATUS NOMOR ANTREAN OTOMATIS -->
            <div id="tk_auto_antrian_box" class="rounded-xl border border-teal-200 bg-teal-50/70 p-3.5 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-semibold text-slate-700">Nomor Antrean Dipanggil / Aktif Hari Ini (Otomatis)</p>
                        <p id="tk_auto_antrian_desc" class="mt-0.5 text-[11px] text-slate-600">Memeriksa antrean aktif...</p>
                    </div>
                    <div id="tk_auto_antrian_badges" class="flex items-center gap-1.5"></div>
                </div>
            </div>

            <!-- 2. CARI & PILIH PASIEN -->
            <div class="relative" id="tk_pasien_search_wrap">
                <label for="tk_cari_pasien" class="mb-1 block text-xs font-semibold text-slate-700">
                    Cari Pasien (No. RM / Nama Pasien / NIK) <span class="text-rose-500">*</span>
                </label>
                <div class="relative flex items-center">
                    <input type="text" id="tk_cari_pasien" autocomplete="off"
                        onfocus="bukaDropdownPasien()"
                        oninput="filterDropdownPasien(this.value)"
                        placeholder="Ketik No. RM (contoh: RM001), nama pasien, atau NIK..."
                        class="w-full rounded-xl border border-slate-300 bg-white py-2.5 pl-3.5 pr-8 text-sm outline-none focus:border-teal-600">
                    <button type="button" id="tk_btn_reset_pasien" onclick="resetPilihanPasienKunjungan()" title="Ganti pasien"
                        class="hidden absolute right-2.5 text-base font-bold text-slate-400 hover:text-rose-600">&times;</button>
                </div>
                <div id="tk_hasil_pasien" class="hidden absolute left-0 right-0 z-30 mt-1 max-h-56 overflow-y-auto divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white shadow-xl"></div>
            </div>

            <!-- PREVIEW IDENTITAS PASIEN TERPILIH -->
            <div id="tk_kartu_pasien" class="hidden rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span id="tk_prev_nama" class="text-sm font-bold text-slate-900">-</span>
                            <span id="tk_prev_rm" class="rounded bg-emerald-700 px-2 py-0.5 font-mono text-[11px] font-bold text-white">-</span>
                            <span id="tk_prev_antrian" class="hidden rounded bg-teal-100 px-2 py-0.5 font-mono text-[11px] font-bold text-teal-800">-</span>
                        </div>
                        <p class="text-slate-600">
                            NIK: <span id="tk_prev_nik" class="font-mono font-medium text-slate-800">-</span>
                            <span id="tk_prev_bpjs_wrap" class="hidden"> &bull; No. BPJS: <span id="tk_prev_bpjs" class="font-mono font-semibold text-sky-800">-</span></span>
                        </p>
                    </div>
                    <button type="button" onclick="resetPilihanPasienKunjungan()"
                        class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-50">
                        Ganti Pasien
                    </button>
                </div>
            </div>

            <!-- 3. PILIH POLI & DOKTER TUJUAN -->
            <div class="grid gap-3 sm:grid-cols-12">
                <div class="sm:col-span-5">
                    <label for="tk_filter_poli" class="mb-1 block text-xs font-semibold text-slate-700">Filter Poli Tujuan</label>
                    <select id="tk_filter_poli" onchange="filterDokterByPoli(this.value)"
                        class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-xs outline-none focus:border-teal-600">
                        <option value="">Semua Poli</option>
                        <?php foreach ($daftar_poli as $pl): ?>
                            <option value="<?= (int) $pl['ID_POLI'] ?>"><?= e($pl['NAMA_POLI']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sm:col-span-7">
                    <label for="tk_id_dokter" class="mb-1 block text-xs font-semibold text-slate-700">
                        Dokter Pemeriksa Tujuan <span class="text-rose-500">*</span>
                    </label>
                    <select name="id_dokter" id="tk_id_dokter" required
                        class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-xs font-medium outline-none focus:border-teal-600">
                        <option value="">-- Pilih Dokter &amp; Poli --</option>
                        <?php foreach ($daftar_dokter as $dk): ?>
                            <option value="<?= (int) $dk['ID_DOKTER'] ?>" data-poli="<?= (int) $dk['ID_POLI'] ?>">
                                <?= e($dk['NAMA_POLI']) ?> — <?= e($dk['NAMA_DOKTER']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- 4. TANGGAL KUNJUNGAN & JENIS PEMBAYARAN -->
            <div class="grid gap-3 sm:grid-cols-12">
                <div class="sm:col-span-5">
                    <label for="tk_tanggal" class="mb-1 block text-xs font-semibold text-slate-700">
                        Tanggal Kunjungan <span class="text-rose-500">*</span>
                    </label>
                    <input type="date" name="tanggal_kunjungan" id="tk_tanggal" value="<?= date('Y-m-d') ?>" required
                        class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs outline-none focus:border-teal-600">
                </div>
                <div class="sm:col-span-7">
                    <label class="mb-1 block text-xs font-semibold text-slate-700">
                        Jenis Pembayaran <span class="text-rose-500">*</span>
                    </label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-800 hover:bg-slate-50 has-[:checked]:border-amber-500 has-[:checked]:bg-amber-50/70 has-[:checked]:text-amber-900">
                            <input type="radio" name="jenis_pembayaran" id="tk_bayar_umum" value="Umum" checked class="accent-amber-600">
                            <span>Pasien Umum</span>
                        </label>
                        <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-800 hover:bg-slate-50 has-[:checked]:border-sky-600 has-[:checked]:bg-sky-50/70 has-[:checked]:text-sky-900">
                            <input type="radio" name="jenis_pembayaran" id="tk_bayar_bpjs" value="BPJS" class="accent-sky-600">
                            <span>Pasien BPJS</span>
                        </label>
                    </div>
                </div>
            </div>

            <!-- 5. KELUHAN AWAL PASIEN -->
            <div>
                <label for="tk_keluhan" class="mb-1 block text-xs font-semibold text-slate-700">Keluhan Awal Pasien (Opsional)</label>
                <textarea name="keluhan" id="tk_keluhan" rows="2"
                    class="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-xs outline-none focus:border-teal-600"
                    placeholder="Keluhan singkat saat pendaftaran (dapat dilengkapi oleh dokter saat pemeriksaan)..."></textarea>
            </div>

            <div class="flex flex-wrap justify-end gap-2 border-t border-slate-200 pt-3">
                <button type="button" onclick="toggleModal('modalTambahKunjungan', 0)"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                    Batal
                </button>
                <button type="submit" id="tk_btn_submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-teal-800">
                    Simpan Kunjungan Pasien &rarr;
                </button>
            </div>
        </form>
    </div>
</div>

<!-- =========================================================================
     MODAL 1: PERIKSA / EDIT PEMERIKSAAN DOKTER
     ========================================================================= -->
<div id="modalPemeriksaan" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h3 id="pm_judul" class="text-lg font-bold text-slate-900">Pemeriksaan Dokter</h3>
                    <span id="pm_badge_status" class="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700">
                        Dalam Proses
                    </span>
                </div>
                <p class="mt-0.5 text-xs text-slate-500">Status otomatis berubah menjadi <b>Selesai</b> saat diagnosis disimpan.</p>
            </div>
            <button type="button" onclick="toggleModal('modalPemeriksaan', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 text-xs">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span id="pm_nama" class="text-sm font-bold text-slate-900">-</span>
                    <span id="pm_rm" class="rounded bg-emerald-700 px-2 py-0.5 font-mono text-[11px] font-bold text-white">-</span>
                    <span id="pm_id_badge" class="rounded bg-teal-100 px-2 py-0.5 font-mono text-[11px] font-bold text-teal-800">-</span>
                </div>
                <p class="text-slate-600">
                    NIK: <span id="pm_nik" class="font-mono font-medium text-slate-800">-</span> &bull;
                    Poli: <span id="pm_poli" class="font-semibold text-teal-800">-</span> &bull;
                    Tanggal: <span id="pm_tanggal" class="font-medium text-slate-800">-</span> (<span id="pm_bayar">-</span>)
                </p>
            </div>
        </div>

        <form method="POST" id="formModalPemeriksaan" class="space-y-4 text-sm">
            <input type="hidden" name="action" value="simpan_pemeriksaan">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_kunjungan']) ?>">
            <input type="hidden" name="id_kunjungan" id="pm_id_kunjungan" value="">

            <div>
                <label for="pm_keluhan" class="mb-1 block text-xs font-semibold text-slate-700">Keluhan Pasien</label>
                <textarea id="pm_keluhan" name="keluhan" rows="3"
                    class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm outline-none focus:border-teal-600"
                    placeholder="Tuliskan keluhan utama atau gejala yang disampaikan pasien..."></textarea>
            </div>

            <div>
                <label for="pm_diagnosis" class="mb-1 block text-xs font-semibold text-slate-700">
                    Diagnosis Dokter <span class="text-rose-500">*</span>
                </label>
                <textarea id="pm_diagnosis" name="diagnosis" rows="3" required
                    class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm outline-none focus:border-teal-600"
                    placeholder="Isi diagnosis medis pasien (wajib diisi)..."></textarea>
            </div>

            <?php if ($col_tindakan !== null): ?>
            <div>
                <label for="pm_tindakan" class="mb-1 block text-xs font-semibold text-slate-700">Tindakan / Anjuran Medis</label>
                <input type="text" id="pm_tindakan" name="tindakan"
                    class="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-sm outline-none focus:border-teal-600"
                    placeholder="Opsional: anjuran istirahat, edukasi, atau kontrol ulang...">
            </div>
            <?php endif; ?>

            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2.5 text-xs text-slate-600">
                Hasil pemeriksaan tetap dapat diedit sebelum pembayaran <b>Lunas</b> di Kasir (Umum) atau sebelum obat diserahkan oleh <b>Farmasi</b> (BPJS).
            </div>

            <div class="flex flex-wrap justify-end gap-2 pt-2">
                <button type="button" onclick="toggleModal('modalPemeriksaan', 0)"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                    Batal
                </button>
                <button type="submit" id="pm_btn_submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                    Simpan Hasil Pemeriksaan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- =========================================================================
     MODAL 2: BUAT / EDIT RESEP OBAT PASIEN
     ========================================================================= -->
<div id="modalBuatResep" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <h3 id="rk_modal_judul" class="text-lg font-bold text-slate-900">Buat Resep Obat Pasien</h3>
                <p class="text-xs text-teal-700">Pilih nama obat dari daftar pencarian, jumlah satuan &amp; aturan pakai (stok otomatis disesuaikan saat disimpan).</p>
            </div>
            <button type="button" onclick="toggleModal('modalBuatResep', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <form method="POST" id="formBuatResepKunjungan" onsubmit="return validasiFormResepKunjungan(event)" class="space-y-4 text-sm">
            <input type="hidden" name="action" value="simpan_resep_kunjungan">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_kunjungan']) ?>">
            <input type="hidden" name="id_kunjungan" id="r_id_kunjungan" value="">

            <div class="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 text-xs">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span id="rk_nama" class="text-sm font-bold text-slate-900">-</span>
                        <span id="rk_rm" class="rounded bg-emerald-700 px-2 py-0.5 font-mono text-[11px] font-bold text-white">-</span>
                        <span id="rk_id_badge" class="rounded bg-teal-100 px-2 py-0.5 font-mono text-[11px] font-bold text-teal-800">-</span>
                    </div>
                    <p class="text-slate-600">
                        NIK: <span id="rk_nik" class="font-mono font-medium text-slate-800">-</span> &bull;
                        Poli: <span id="rk_poli" class="font-semibold text-teal-800">-</span> &bull;
                        Tanggal: <span id="rk_tanggal" class="font-medium text-slate-800">-</span> (<span id="rk_bayar">-</span>)
                    </p>
                    <p class="text-slate-700"><b>Keluhan:</b> <span id="rk_keluhan">-</span></p>
                    <p class="text-slate-700"><b>Diagnosis Dokter:</b> <span id="rk_diagnosis" class="font-medium text-slate-900">-</span></p>
                </div>
            </div>

            <div class="max-w-xs">
                <label for="r_tanggal" class="mb-1 block text-xs font-semibold text-slate-700">
                    Tanggal Resep <span class="text-rose-500">*</span>
                </label>
                <input type="date" name="tanggal_resep" id="r_tanggal" value="<?= date('Y-m-d') ?>" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs outline-none focus:border-teal-600">
            </div>

            <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-3.5">
                <div class="mb-2.5 flex items-center justify-between">
                    <div>
                        <span class="text-xs font-bold uppercase tracking-wider text-slate-700">Rincian Obat yang Diresepkan</span>
                        <p class="text-[11px] text-slate-500">Ketik nama obat lalu pilih dari daftar; satuan obat muncul otomatis di sebelah jumlah.</p>
                    </div>
                    <button type="button" onclick="tambahBarisObat()"
                        class="inline-flex items-center gap-1 rounded-lg bg-slate-800 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-900">
                        + Tambah Baris Obat
                    </button>
                </div>

                <div id="pesanValidasiObat" class="mb-2.5 hidden rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700"></div>
                <div id="containerBarisObat" class="space-y-2.5"></div>

                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-2.5 text-xs">
                    <span class="text-slate-500">Resep terkunci otomatis setelah pembayaran <b>Lunas</b> (Umum) atau obat diserahkan <b>Farmasi</b> (BPJS).</span>
                    <div class="text-right">
                        <span class="text-slate-600">Estimasi Nilai Obat: </span>
                        <span id="estimasiTotalObat" class="text-sm font-bold text-teal-700">Rp 0</span>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap justify-end gap-2 pt-2">
                <button type="button" onclick="toggleModal('modalBuatResep', 0)"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                    Batal
                </button>
                <button type="submit" id="rk_btn_submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                    Simpan Resep ke Farmasi &rarr;
                </button>
            </div>
        </form>
    </div>
</div>

<!-- =========================================================================
     MODAL 3: DETAIL KUNJUNGAN & RESEP TERKUNCI (READ-ONLY)
     ========================================================================= -->
<div id="modalDetailKunjungan" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <div class="flex items-center gap-2">
                    <h3 id="det_judul" class="text-lg font-bold text-slate-900">Detail Kunjungan &amp; Resep</h3>
                    <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700">
                        Selesai &bull; Terkunci
                    </span>
                </div>
                <p class="mt-0.5 text-xs text-slate-500">Data pemeriksaan &amp; peresepan sudah final dan terkunci.</p>
            </div>
            <button type="button" onclick="toggleModal('modalDetailKunjungan', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 text-xs">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span id="det_nama" class="text-sm font-bold text-slate-900">-</span>
                    <span id="det_rm" class="rounded bg-emerald-700 px-2 py-0.5 font-mono text-[11px] font-bold text-white">-</span>
                    <span id="det_id_badge" class="rounded bg-teal-100 px-2 py-0.5 font-mono text-[11px] font-bold text-teal-800">-</span>
                </div>
                <p class="text-slate-600">
                    NIK: <span id="det_nik" class="font-mono font-medium text-slate-800">-</span> &bull;
                    Poli: <span id="det_poli" class="font-semibold text-teal-800">-</span> &bull;
                    Tanggal: <span id="det_tanggal" class="font-medium text-slate-800">-</span> (<span id="det_bayar">-</span>)
                </p>
                <p class="text-slate-700"><b>Keluhan:</b> <span id="det_keluhan">-</span></p>
                <p class="text-slate-700"><b>Diagnosis Dokter:</b> <span id="det_diagnosis" class="font-medium text-slate-900">-</span></p>
                <?php if ($col_tindakan !== null): ?>
                    <p class="text-slate-700"><b>Tindakan / Anjuran:</b> <span id="det_tindakan">-</span></p>
                <?php endif; ?>
            </div>

            <div class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-medium text-amber-900">
                <span id="det_alasan_kunci">-</span>
                <a id="det_link_farmasi" href="obat.php?tab=resep"
                    class="hidden shrink-0 rounded-md bg-amber-700 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-amber-800">
                    Buka di Farmasi &rarr;
                </a>
            </div>
        </div>

        <div class="overflow-x-auto rounded-xl border border-slate-200">
            <table class="w-full text-left text-xs">
                <thead class="border-b border-slate-200 bg-slate-100 uppercase text-slate-600">
                    <tr>
                        <th class="px-3.5 py-2.5">Nama Obat</th>
                        <th class="px-3.5 py-2.5 text-center">Jumlah</th>
                        <th class="px-3.5 py-2.5">Aturan Pakai</th>
                        <th class="px-3.5 py-2.5 text-right">Subtotal</th>
                    </tr>
                </thead>
                <tbody id="det_tbody_obat" class="divide-y divide-slate-200"></tbody>
                <tfoot class="border-t border-slate-200 bg-slate-50 font-bold text-slate-900">
                    <tr>
                        <td id="det_label_total_obat" colspan="3" class="px-3.5 py-2.5 text-right">Total Biaya Obat:</td>
                        <td id="det_total_obat" class="px-3.5 py-2.5 text-right text-teal-700">Rp 0</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div class="mt-4 flex justify-end pt-2">
            <button type="button" onclick="toggleModal('modalDetailKunjungan', 0)"
                class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                Tutup
            </button>
        </div>
    </div>
</div>

<script>
const dataKunjunganMap = <?= json_encode($kunjungan_payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const dataObat         = <?= json_encode($daftar_obat, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const dataPasien       = <?= json_encode($daftar_pasien, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const dataAntreanAktif = <?= json_encode($antrean_aktif, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const csrfKunjungan    = <?= json_encode($_SESSION['csrf_kunjungan']) ?>;

const toggleModal = (id, s) => {
    const el = document.getElementById(id);
    if (el) {
        el.classList.toggle('hidden', !s);
        el.classList.toggle('flex', !!s);
    }
};

const escapeHtml = (str) => String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const formatRupiah = (num) => 'Rp ' + Number(num || 0).toLocaleString('id-ID');

// =========================================================================
// 0. LOGIKA MODAL INPUT KUNJUNGAN BARU
// =========================================================================
function setStatusBoxAntrean(mode, ant = null, namaPasien = '') {
    const box    = document.getElementById('tk_auto_antrian_box');
    const desc   = document.getElementById('tk_auto_antrian_desc');
    const badges = document.getElementById('tk_auto_antrian_badges');
    const hidAnt = document.getElementById('tk_id_antrian');

    if (mode === 'ada' && ant) {
        hidAnt.value = String(ant.ID_ANTRIAN);
        const stLabel = ant.STATUS_ANTRIAN || 'Menunggu';
        const isDipanggil = stLabel.toLowerCase() === 'dipanggil';
        const poliTxt = ant.NAMA_POLI ? ` • Tujuan: ${ant.NAMA_POLI}` : '';

        box.className = 'rounded-xl border border-teal-200 bg-teal-50/70 p-3.5 text-xs';
        desc.innerHTML = `Terhubung otomatis ke antrean <b>${escapeHtml(ant.NOMOR_ANTRIAN)}</b>${escapeHtml(poliTxt)}.`;
        badges.innerHTML = `
            <span class="rounded-lg bg-teal-700 px-2.5 py-1 font-mono text-xs font-extrabold text-white">${escapeHtml(ant.NOMOR_ANTRIAN)}</span>
            <span class="rounded-full border px-2.5 py-0.5 text-[11px] font-semibold ${isDipanggil ? 'border-emerald-200 bg-emerald-100 text-emerald-800' : 'border-amber-200 bg-amber-100 text-amber-800'}">
                ${escapeHtml(stLabel)}
            </span>
        `;
    } else if (mode === 'pasien_tanpa_antrean') {
        hidAnt.value = '';
        box.className = 'rounded-xl border border-rose-200 bg-rose-50/80 p-3.5 text-xs';
        desc.innerHTML = `Pasien <b>${escapeHtml(namaPasien)}</b> belum memiliki nomor antrean aktif hari ini. Silakan daftarkan antrean di menu <b>Pendaftaran Pasien</b> terlebih dahulu.`;
        badges.innerHTML = `<span class="rounded-full border border-rose-200 bg-white px-2.5 py-0.5 text-[11px] font-bold text-rose-700">Belum Ada Antrean</span>`;
    } else {
        hidAnt.value = '';
        box.className = 'rounded-xl border border-amber-200 bg-amber-50/80 p-3.5 text-xs';
        desc.innerHTML = `Belum ada nomor antrean aktif/dipanggil hari ini. Silakan ambil antrean di menu <b>Pendaftaran Pasien</b> terlebih dahulu.`;
        badges.innerHTML = `<span class="rounded-full border border-amber-200 bg-white px-2.5 py-0.5 text-[11px] font-bold text-amber-800">Antrean Kosong</span>`;
    }
}

function terapkanAntreanOtomatis(ant) {
    if (!ant) {
        setStatusBoxAntrean('kosong');
        return;
    }

    setStatusBoxAntrean('ada', ant);

    if (ant.NO_RM) {
        pilihPasienByNoRm(ant.NO_RM, false);
    }

    const badgeAnt = document.getElementById('tk_prev_antrian');
    if (badgeAnt) {
        badgeAnt.textContent = `Antrean ${ant.NOMOR_ANTRIAN}`;
        badgeAnt.classList.remove('hidden');
    }

    if (Number(ant.ID_POLI || 0) > 0) {
        document.getElementById('tk_filter_poli').value = String(ant.ID_POLI);
        filterDokterByPoli(String(ant.ID_POLI));
    }
    if (Number(ant.ID_DOKTER || 0) > 0) {
        document.getElementById('tk_id_dokter').value = String(ant.ID_DOKTER);
    }
}

function bukaModalTambahKunjungan(presetNoRm = '', presetIdAntrian = '') {
    document.getElementById('tk_pesan_error')?.classList.add('hidden');
    document.getElementById('tk_tanggal').value = new Date().toISOString().slice(0, 10);
    document.getElementById('tk_keluhan').value = '';
    document.getElementById('tk_filter_poli').value = '';
    filterDokterByPoli('');
    document.getElementById('tk_id_dokter').value = '';
    document.getElementById('tk_bayar_umum').checked = true;

    resetPilihanPasienKunjungan(false);

    if (presetIdAntrian) {
        const antPreset = dataAntreanAktif.find(a => Number(a.ID_ANTRIAN) === Number(presetIdAntrian));
        terapkanAntreanOtomatis(antPreset || null);
    } else if (presetNoRm) {
        pilihPasienByNoRm(presetNoRm, true);
    } else {
        const antOtomatis = dataAntreanAktif.find(a => String(a.STATUS_ANTRIAN || '').toLowerCase() === 'dipanggil')
            || dataAntreanAktif[0]
            || null;
        terapkanAntreanOtomatis(antOtomatis);
    }

    toggleModal('modalTambahKunjungan', 1);
    if (!document.getElementById('tk_no_rm').value) {
        document.getElementById('tk_cari_pasien')?.focus();
    } else {
        document.getElementById('tk_id_dokter')?.focus();
    }
}

function pilihPasienByNoRm(noRm, autoCariAntrean = true) {
    const pasien = dataPasien.find(p => String(p.NO_RM).toLowerCase() === String(noRm).trim().toLowerCase());
    if (!pasien) return;

    document.getElementById('tk_no_rm').value = pasien.NO_RM;
    const inpCari = document.getElementById('tk_cari_pasien');
    inpCari.value = `${pasien.NO_RM} — ${pasien.NAMA_PASIEN}`;
    inpCari.classList.add('border-emerald-500', 'bg-emerald-50/40', 'font-semibold', 'text-slate-900');

    document.getElementById('tk_btn_reset_pasien')?.classList.remove('hidden');
    document.getElementById('tk_hasil_pasien')?.classList.add('hidden');

    document.getElementById('tk_prev_nama').textContent = pasien.NAMA_PASIEN;
    document.getElementById('tk_prev_rm').textContent   = pasien.NO_RM;
    document.getElementById('tk_prev_nik').textContent  = pasien.NIK || '-';

    const bpjsWrap = document.getElementById('tk_prev_bpjs_wrap');
    const bpjsVal  = String(pasien.NO_BPJS || '').trim();
    if (bpjsVal !== '') {
        document.getElementById('tk_prev_bpjs').textContent = bpjsVal;
        bpjsWrap?.classList.remove('hidden');
        document.getElementById('tk_bayar_bpjs').checked = true;
    } else {
        bpjsWrap?.classList.add('hidden');
    }

    const badgeAnt = document.getElementById('tk_prev_antrian');
    if (autoCariAntrean) {
        const antMatch = dataAntreanAktif.find(a => String(a.NO_RM || '').toLowerCase() === String(pasien.NO_RM).toLowerCase());
        if (antMatch) {
            setStatusBoxAntrean('ada', antMatch);
            badgeAnt.textContent = `Antrean ${antMatch.NOMOR_ANTRIAN}`;
            badgeAnt.classList.remove('hidden');

            if (Number(antMatch.ID_POLI || 0) > 0) {
                document.getElementById('tk_filter_poli').value = String(antMatch.ID_POLI);
                filterDokterByPoli(String(antMatch.ID_POLI));
            }
            if (Number(antMatch.ID_DOKTER || 0) > 0) {
                document.getElementById('tk_id_dokter').value = String(antMatch.ID_DOKTER);
            }
        } else {
            setStatusBoxAntrean('pasien_tanpa_antrean', null, `${pasien.NAMA_PASIEN} (${pasien.NO_RM})`);
            badgeAnt.classList.add('hidden');
        }
    } else {
        const idAntAktif = Number(document.getElementById('tk_id_antrian').value || 0);
        const antSelected = dataAntreanAktif.find(a => Number(a.ID_ANTRIAN) === idAntAktif);
        if (antSelected) {
            badgeAnt.textContent = `Antrean ${antSelected.NOMOR_ANTRIAN}`;
            badgeAnt.classList.remove('hidden');
        } else {
            badgeAnt.classList.add('hidden');
        }
    }

    document.getElementById('tk_kartu_pasien')?.classList.remove('hidden');
    document.getElementById('tk_pesan_error')?.classList.add('hidden');
}

function resetPilihanPasienKunjungan(fokusInput = true) {
    document.getElementById('tk_no_rm').value = '';
    const inpCari = document.getElementById('tk_cari_pasien');
    inpCari.value = '';
    inpCari.classList.remove('border-emerald-500', 'bg-emerald-50/40', 'font-semibold', 'text-slate-900');
    document.getElementById('tk_btn_reset_pasien')?.classList.add('hidden');
    document.getElementById('tk_kartu_pasien')?.classList.add('hidden');
    document.getElementById('tk_prev_antrian')?.classList.add('hidden');

    if (fokusInput) {
        setStatusBoxAntrean('kosong');
        if (dataAntreanAktif.length > 0) {
            const box  = document.getElementById('tk_auto_antrian_box');
            const desc = document.getElementById('tk_auto_antrian_desc');
            const badges = document.getElementById('tk_auto_antrian_badges');
            box.className = 'rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs';
            desc.innerHTML = 'Pilih pasien yang memiliki antrean aktif di bawah untuk menautkan nomor antreannya secara otomatis.';
            badges.innerHTML = `<span class="rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-[11px] font-semibold text-slate-600">Menunggu Pilihan Pasien</span>`;
        }
        inpCari.focus();
    }
}

function renderDropdownPasien(keyword = '') {
    const hasilEl = document.getElementById('tk_hasil_pasien');
    const kata    = keyword.trim().toLowerCase();

    const antByRm = new Map();
    dataAntreanAktif.forEach(a => {
        if (a.NO_RM) antByRm.set(String(a.NO_RM).toLowerCase(), a);
    });

    const filtered = dataPasien
        .filter(p => {
            if (!kata) return true;
            return (
                String(p.NO_RM).toLowerCase().includes(kata) ||
                String(p.NAMA_PASIEN).toLowerCase().includes(kata) ||
                String(p.NIK || '').toLowerCase().includes(kata)
            );
        })
        .sort((a, b) => {
            const aAda = antByRm.has(String(a.NO_RM).toLowerCase()) ? 0 : 1;
            const bAda = antByRm.has(String(b.NO_RM).toLowerCase()) ? 0 : 1;
            return aAda - bAda;
        });

    if (filtered.length === 0) {
        hasilEl.innerHTML = `<div class="px-3.5 py-3 text-xs text-slate-500">Pasien <b>"${escapeHtml(keyword)}"</b> tidak ditemukan. Pastikan sudah didaftarkan di menu <b>Pendaftaran Pasien</b>.</div>`;
    } else {
        hasilEl.innerHTML = filtered.slice(0, 25).map(p => {
            const punyaBpjs = String(p.NO_BPJS || '').trim() !== '';
            const ant       = antByRm.get(String(p.NO_RM).toLowerCase());
            return `
                <button type="button"
                    onmousedown="event.preventDefault(); pilihPasienByNoRm('${escapeHtml(p.NO_RM)}', true)"
                    class="flex w-full items-center justify-between gap-2 px-3.5 py-2.5 text-left text-xs hover:bg-teal-50">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded bg-emerald-700 px-1.5 py-0.5 font-mono text-[10px] font-bold text-white">${escapeHtml(p.NO_RM)}</span>
                            <span class="truncate font-semibold text-slate-900">${escapeHtml(p.NAMA_PASIEN)}</span>
                            ${ant ? `<span class="rounded bg-teal-100 px-1.5 py-0.5 font-mono text-[10px] font-bold text-teal-800">Antrean ${escapeHtml(ant.NOMOR_ANTRIAN)}</span>` : ''}
                        </div>
                        <p class="mt-0.5 text-[11px] text-slate-500">NIK: ${escapeHtml(p.NIK || '-')}</p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1">
                        ${punyaBpjs ? '<span class="rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-[10px] font-semibold text-sky-700">BPJS</span>' : ''}
                    </div>
                </button>
            `;
        }).join('');
    }
    hasilEl.classList.remove('hidden');
}

function bukaDropdownPasien() {
    const sudahTerpilih = document.getElementById('tk_no_rm').value !== '';
    renderDropdownPasien(sudahTerpilih ? '' : document.getElementById('tk_cari_pasien').value);
}

function filterDropdownPasien(val) {
    if (document.getElementById('tk_no_rm').value !== '') {
        document.getElementById('tk_no_rm').value = '';
        document.getElementById('tk_id_antrian').value = '';
        document.getElementById('tk_cari_pasien').classList.remove('border-emerald-500', 'bg-emerald-50/40', 'font-semibold', 'text-slate-900');
        document.getElementById('tk_btn_reset_pasien')?.classList.add('hidden');
        document.getElementById('tk_kartu_pasien')?.classList.add('hidden');
    }
    renderDropdownPasien(val);
}

function filterDokterByPoli(idPoli) {
    const selDok  = document.getElementById('tk_id_dokter');
    const poliStr = String(idPoli || '');
    let firstVisibleVal = '';

    Array.from(selDok.options).forEach(opt => {
        if (!opt.value) return;
        const cocok  = (poliStr === '' || opt.dataset.poli === poliStr);
        opt.hidden   = !cocok;
        opt.disabled = !cocok;
        if (cocok && firstVisibleVal === '') firstVisibleVal = opt.value;
    });

    if (selDok.selectedOptions[0]?.disabled) {
        selDok.value = firstVisibleVal;
    }
}

function validasiFormTambahKunjungan(e) {
    const errEl = document.getElementById('tk_pesan_error');
    if (!document.getElementById('tk_no_rm').value) {
        e.preventDefault();
        errEl.textContent = 'Silakan pilih pasien terlebih dahulu melalui pencarian No. RM / Nama Pasien.';
        errEl.classList.remove('hidden');
        document.getElementById('tk_cari_pasien')?.focus();
        bukaDropdownPasien();
        return false;
    }
    if (!document.getElementById('tk_id_antrian').value) {
        e.preventDefault();
        errEl.textContent = 'Pasien ini belum memiliki nomor antrean aktif hari ini. Silakan daftarkan antrean di menu Pendaftaran Pasien terlebih dahulu.';
        errEl.classList.remove('hidden');
        return false;
    }
    if (!document.getElementById('tk_id_dokter').value) {
        e.preventDefault();
        errEl.textContent = 'Silakan pilih dokter dan poli tujuan pemeriksaan.';
        errEl.classList.remove('hidden');
        document.getElementById('tk_id_dokter')?.focus();
        return false;
    }
    errEl.classList.add('hidden');
    return true;
}

// =========================================================================
// 1. MODAL PEMERIKSAAN DOKTER (PERIKSA / EDIT PEMERIKSAAN)
// =========================================================================
function bukaModalPemeriksaan(idKunjungan) {
    const item = dataKunjunganMap[idKunjungan];
    if (!item) return;

    if (item.terkunci) {
        bukaModalDetailKunjungan(idKunjungan);
        return;
    }

    document.getElementById('pm_id_kunjungan').value = item.id_kunjungan;
    document.getElementById('pm_nama').textContent     = item.nama_pasien;
    document.getElementById('pm_rm').textContent       = item.no_rm;
    document.getElementById('pm_id_badge').textContent = `Kunjungan #K${item.id_kunjungan}` + (item.antrian ? ` (${item.antrian})` : '');
    document.getElementById('pm_nik').textContent      = item.nik || '-';
    document.getElementById('pm_poli').textContent     = `${item.poli} (${item.dokter})`;
    document.getElementById('pm_tanggal').textContent  = item.tanggal;
    document.getElementById('pm_bayar').textContent    = item.jenis_pembayaran;

    document.getElementById('pm_keluhan').value   = item.keluhan || '';
    document.getElementById('pm_diagnosis').value = item.diagnosis || '';
    const elTindakan = document.getElementById('pm_tindakan');
    if (elTindakan) elTindakan.value = item.tindakan || '';

    const badgeEl = document.getElementById('pm_badge_status');
    const judulEl = document.getElementById('pm_judul');
    const btnSub  = document.getElementById('pm_btn_submit');

    if (item.tahap === 3) {
        judulEl.textContent   = 'Edit Pemeriksaan Dokter';
        badgeEl.textContent   = item.id_resep > 0 ? `Selesai • Resep #R${item.id_resep} (${item.status_resep})` : 'Selesai (Belum Ada Resep)';
        badgeEl.className     = 'rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-800';
        btnSub.textContent    = 'Simpan Perubahan Pemeriksaan';
    } else {
        judulEl.textContent   = 'Pemeriksaan Dokter';
        badgeEl.textContent   = 'Dalam Proses';
        badgeEl.className     = 'rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700';
        btnSub.textContent    = 'Simpan Hasil Pemeriksaan';
    }

    if (item.tahap === 1) {
        item.tahap        = 2;
        item.status_label = 'Dalam Proses';

        const pillRow = document.getElementById(`badge-kunjungan-${idKunjungan}`);
        if (pillRow) {
            pillRow.className = 'inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 font-semibold text-amber-800';
            pillRow.innerHTML = '<span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span><span class="pill-text">Sedang Diperiksa</span>';
        }
        const aksiCell = document.getElementById(`aksi-kunjungan-${idKunjungan}`);
        if (aksiCell) {
            aksiCell.innerHTML = `
                <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                    <button type="button" onclick="bukaModalPemeriksaan(${idKunjungan})"
                        class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-amber-700">
                        Lanjutkan Periksa
                    </button>
                    <form method="POST" class="inline" onsubmit="return confirm('Hapus kunjungan ${escapeHtml(item.nama_pasien)} yang belum selesai diperiksa?');">
                        <input type="hidden" name="action" value="hapus_kunjungan">
                        <input type="hidden" name="csrf_token" value="${escapeHtml(csrfKunjungan)}">
                        <input type="hidden" name="id_kunjungan" value="${idKunjungan}">
                        <button type="submit" title="Hapus Kunjungan"
                            class="rounded-lg border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        </button>
                    </form>
                </div>
            `;
        }

        const elWait = document.getElementById('stat_kunj_menunggu');
        const elProc = document.getElementById('stat_kunj_proses');
        if (elWait && Number(elWait.textContent) > 0) elWait.textContent = Number(elWait.textContent) - 1;
        if (elProc) elProc.textContent = Number(elProc.textContent) + 1;

        const fd = new FormData();
        fd.append('action', 'mulai_periksa');
        fd.append('id_kunjungan', String(idKunjungan));
        fetch('kunjungan.php', { method: 'POST', body: fd }).catch(() => {});
    }

    toggleModal('modalPemeriksaan', 1);
    setTimeout(() => document.getElementById('pm_diagnosis')?.focus(), 80);
}

// =========================================================================
// 2. MODAL BUAT / EDIT RESEP OBAT UNTUK KUNJUNGAN
// =========================================================================
function bukaModalBuatResepKunjungan(idKunjungan) {
    const item = dataKunjunganMap[idKunjungan];
    if (!item) return;

    if (item.terkunci) {
        bukaModalDetailKunjungan(idKunjungan);
        return;
    }

    const isEditResep = Number(item.id_resep || 0) > 0;
    document.getElementById('rk_modal_judul').textContent = isEditResep
        ? `Edit Resep Obat #R${item.id_resep}`
        : 'Buat Resep Obat Pasien';
    document.getElementById('rk_btn_submit').innerHTML = isEditResep
        ? 'Simpan Perubahan Resep &rarr;'
        : 'Simpan Resep ke Farmasi &rarr;';

    document.getElementById('r_id_kunjungan').value   = item.id_kunjungan;
    document.getElementById('rk_nama').textContent      = item.nama_pasien;
    document.getElementById('rk_rm').textContent        = item.no_rm;
    document.getElementById('rk_id_badge').textContent  = `Kunjungan #K${item.id_kunjungan}` + (isEditResep ? ` • Resep #R${item.id_resep}` : '');
    document.getElementById('rk_nik').textContent       = item.nik || '-';
    document.getElementById('rk_poli').textContent      = `${item.poli} (${item.dokter})`;
    document.getElementById('rk_tanggal').textContent   = item.tanggal;
    document.getElementById('rk_bayar').textContent     = item.jenis_pembayaran;
    document.getElementById('rk_keluhan').textContent   = item.keluhan || '-';
    document.getElementById('rk_diagnosis').textContent = item.diagnosis || '-';
    document.getElementById('r_tanggal').value        = new Date().toISOString().slice(0, 10);

    document.getElementById('pesanValidasiObat')?.classList.add('hidden');
    const container = document.getElementById('containerBarisObat');
    container.innerHTML = '';

    if (isEditResep && Array.isArray(item.items_resep) && item.items_resep.length > 0) {
        item.items_resep.forEach(d => tambahBarisObat(d));
    } else {
        tambahBarisObat();
    }
    hitungTotalResep();

    toggleModal('modalBuatResep', 1);
}

function tambahBarisObat(preset = null) {
    const container = document.getElementById('containerBarisObat');
    const row = document.createElement('div');
    row.className = 'baris-obat-item relative grid gap-2 rounded-xl border border-slate-200 bg-white p-2.5 sm:grid-cols-12';
    row.innerHTML = `
        <div class="relative sm:col-span-5">
            <input type="hidden" name="id_obat[]" class="inp-id-obat" value="">
            <input type="text" autocomplete="off"
                onfocus="renderDropdownObat(this, this.value)"
                oninput="onInputCariObat(this)"
                placeholder="Ketik nama obat..."
                class="inp-cari-obat w-full rounded-lg border border-slate-300 px-3 py-2 text-xs outline-none focus:border-teal-600">
            <div class="dropdown-obat hidden absolute left-0 right-0 z-30 mt-1 max-h-48 overflow-y-auto divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white shadow-lg"></div>
        </div>
        <div class="flex items-center gap-1.5 sm:col-span-3">
            <input type="number" name="jumlah[]" min="1" value="1" oninput="hitungTotalResep()"
                class="inp-jumlah w-full rounded-lg border border-slate-300 px-2.5 py-2 text-center text-xs font-semibold outline-none focus:border-teal-600">
            <span class="lbl-satuan shrink-0 rounded bg-slate-100 px-2 py-1.5 text-[11px] font-medium text-slate-600">satuan</span>
        </div>
        <div class="flex items-center gap-1.5 sm:col-span-4">
            <input type="text" name="aturan_pakai[]" placeholder="Aturan pakai (mis. 3x1 sesudah makan)"
                class="inp-aturan w-full rounded-lg border border-slate-300 px-3 py-2 text-xs outline-none focus:border-teal-600">
            <button type="button" onclick="hapusBarisObat(this)" title="Hapus baris"
                class="shrink-0 rounded-lg border border-rose-200 bg-rose-50 px-2 py-2 text-xs font-bold text-rose-700 hover:bg-rose-100">&times;</button>
        </div>
    `;
    container.appendChild(row);

    if (preset && Number(preset.ID_OBAT || 0) > 0) {
        const obatMaster = dataObat.find(o => Number(o.ID_OBAT) === Number(preset.ID_OBAT));
        const harga  = obatMaster ? Number(obatMaster.HARGA || 0) : Number(preset.HARGA || 0);
        const satuan = obatMaster ? (obatMaster.SATUAN || 'satuan') : (preset.SATUAN || 'satuan');
        const stokEfektif = obatMaster ? (Number(obatMaster.STOK || 0) + Number(preset.JUMLAH || 0)) : 999;

        row.querySelector('.inp-id-obat').value      = String(preset.ID_OBAT);
        const inpCari = row.querySelector('.inp-cari-obat');
        inpCari.value                                = preset.NAMA_OBAT || (obatMaster?.NAMA_OBAT || '');
        inpCari.dataset.harga                        = String(harga);
        row.querySelector('.lbl-satuan').textContent = satuan;
        const inpJml = row.querySelector('.inp-jumlah');
        inpJml.value                                 = String(preset.JUMLAH || 1);
        inpJml.max                                   = String(stokEfektif);
        row.querySelector('.inp-aturan').value       = preset.ATURAN_PAKAI || '';
    } else {
        row.querySelector('.inp-cari-obat')?.focus();
    }
}

function hapusBarisObat(btn) {
    const container = document.getElementById('containerBarisObat');
    const items     = container.querySelectorAll('.baris-obat-item');
    if (items.length <= 1) {
        const row = items[0];
        row.querySelector('.inp-id-obat').value = '';
        row.querySelector('.inp-cari-obat').value = '';
        row.querySelector('.inp-cari-obat').dataset.harga = '0';
        row.querySelector('.inp-jumlah').value = '1';
        row.querySelector('.lbl-satuan').textContent = 'satuan';
        row.querySelector('.inp-aturan').value = '';
    } else {
        btn.closest('.baris-obat-item')?.remove();
    }
    hitungTotalResep();
}

function onInputCariObat(inputEl) {
    const row = inputEl.closest('.baris-obat-item');
    row.querySelector('.inp-id-obat').value = '';
    inputEl.dataset.harga = '0';
    row.querySelector('.lbl-satuan').textContent = 'satuan';
    hitungTotalResep();
    renderDropdownObat(inputEl, inputEl.value);
}

function renderDropdownObat(inputEl, keyword = '') {
    const row  = inputEl.closest('.baris-obat-item');
    const dd   = row.querySelector('.dropdown-obat');
    const kata = keyword.trim().toLowerCase();

    const matches = dataObat.filter(o => {
        if (!kata) return true;
        return String(o.NAMA_OBAT).toLowerCase().includes(kata) || String(o.NAMA_GOLONGAN || '').toLowerCase().includes(kata);
    });

    if (matches.length === 0) {
        dd.innerHTML = `<div class="px-3 py-2 text-xs text-slate-400">Obat "${escapeHtml(keyword)}" tidak ditemukan.</div>`;
    } else {
        dd.innerHTML = matches.slice(0, 20).map(o => {
            const stok = Number(o.STOK || 0);
            const habis = stok <= 0;
            return `
                <button type="button" ${habis ? 'disabled' : ''}
                    onmousedown="event.preventDefault(); pilihObatItem(this, ${Number(o.ID_OBAT)})"
                    class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-xs ${habis ? 'cursor-not-allowed bg-slate-50 text-slate-400' : 'hover:bg-teal-50'}">
                    <div>
                        <div class="font-semibold text-slate-800">${escapeHtml(o.NAMA_OBAT)}</div>
                        <div class="text-[10px] text-slate-500">${formatRupiah(o.HARGA)} / ${escapeHtml(o.SATUAN)}</div>
                    </div>
                    <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold ${habis ? 'bg-rose-100 text-rose-700' : 'bg-emerald-50 text-emerald-700'}">
                        Stok: ${stok}
                    </span>
                </button>
            `;
        }).join('');
    }
    dd.classList.remove('hidden');
}

function pilihObatItem(btn, idObat) {
    const obat = dataObat.find(o => Number(o.ID_OBAT) === Number(idObat));
    if (!obat) return;

    const row     = btn.closest('.baris-obat-item');
    const inpCari = row.querySelector('.inp-cari-obat');
    row.querySelector('.inp-id-obat').value      = obat.ID_OBAT;
    inpCari.value                                = obat.NAMA_OBAT;
    inpCari.dataset.harga                        = String(obat.HARGA || 0);
    row.querySelector('.lbl-satuan').textContent = obat.SATUAN || 'satuan';
    row.querySelector('.inp-jumlah').max         = String(obat.STOK || 999);
    row.querySelector('.dropdown-obat').classList.add('hidden');

    hitungTotalResep();
    row.querySelector('.inp-aturan')?.focus();
}

function hitungTotalResep() {
    let total = 0;
    document.querySelectorAll('#containerBarisObat .baris-obat-item').forEach(row => {
        const idObat = Number(row.querySelector('.inp-id-obat')?.value || 0);
        const harga  = Number(row.querySelector('.inp-cari-obat')?.dataset.harga || 0);
        const qty    = Number(row.querySelector('.inp-jumlah')?.value || 0);
        if (idObat > 0 && qty > 0) {
            total += harga * qty;
        }
    });
    const elTotal = document.getElementById('estimasiTotalObat');
    if (elTotal) elTotal.textContent = formatRupiah(total);
}

function validasiFormResepKunjungan(e) {
    const errEl = document.getElementById('pesanValidasiObat');
    const rows  = document.querySelectorAll('#containerBarisObat .baris-obat-item');
    let validCount = 0;

    for (const row of rows) {
        const oid = Number(row.querySelector('.inp-id-obat')?.value || 0);
        const qty = Number(row.querySelector('.inp-jumlah')?.value || 0);
        const atr = String(row.querySelector('.inp-aturan')?.value || '').trim();

        if (oid <= 0 && atr === '') continue;

        if (oid <= 0 || qty <= 0 || atr === '') {
            e.preventDefault();
            errEl.textContent = 'Setiap baris obat yang diisi wajib memilih obat dari daftar pencarian, jumlah minimal 1, dan aturan pakai terisi.';
            errEl.classList.remove('hidden');
            return false;
        }
        validCount++;
    }

    if (validCount === 0) {
        e.preventDefault();
        errEl.textContent = 'Tambahkan minimal 1 obat dari daftar pencarian sebelum menyimpan resep.';
        errEl.classList.remove('hidden');
        return false;
    }

    errEl.classList.add('hidden');
    return true;
}

// =========================================================================
// 3. MODAL DETAIL KUNJUNGAN & RESEP TERKUNCI (READ-ONLY)
// =========================================================================
function bukaModalDetailKunjungan(idKunjungan) {
    const item = dataKunjunganMap[idKunjungan];
    if (!item) return;

    const isBpjs = String(item.jenis_pembayaran || '').toLowerCase() === 'bpjs';

    document.getElementById('det_nama').textContent      = item.nama_pasien;
    document.getElementById('det_rm').textContent        = item.no_rm;
    document.getElementById('det_id_badge').textContent  = `Kunjungan #K${item.id_kunjungan}` + (item.id_resep ? ` • Resep #R${item.id_resep}` : '');
    document.getElementById('det_nik').textContent       = item.nik || '-';
    document.getElementById('det_poli').textContent      = `${item.poli} (${item.dokter})`;
    document.getElementById('det_tanggal').textContent   = item.tanggal;
    document.getElementById('det_bayar').textContent     = item.jenis_pembayaran;
    document.getElementById('det_keluhan').textContent   = item.keluhan || '-';
    document.getElementById('det_diagnosis').textContent = item.diagnosis || '-';
    const detTindakan = document.getElementById('det_tindakan');
    if (detTindakan) detTindakan.textContent = item.tindakan || '-';

    document.getElementById('det_alasan_kunci').textContent = item.alasan_kunci || 'Data kunjungan ini sudah terkunci.';
    const linkFarmasi = document.getElementById('det_link_farmasi');
    if (linkFarmasi) {
        if (item.id_resep > 0) {
            linkFarmasi.classList.remove('hidden');
        } else {
            linkFarmasi.classList.add('hidden');
        }
    }

    const tbody = document.getElementById('det_tbody_obat');
    let total   = 0;

    if (!item.items_resep || item.items_resep.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" class="px-3.5 py-4 text-center text-slate-400">Kunjungan ini tidak memiliki resep obat.</td></tr>';
    } else {
        tbody.innerHTML = item.items_resep.map(d => {
            const sub = Number(d.SUBTOTAL || 0);
            total += sub;
            return `
                <tr>
                    <td class="px-3.5 py-2.5 font-medium text-slate-900">${escapeHtml(d.NAMA_OBAT)}</td>
                    <td class="px-3.5 py-2.5 text-center">${Number(d.JUMLAH)} ${escapeHtml(d.SATUAN)}</td>
                    <td class="px-3.5 py-2.5 text-slate-600">${escapeHtml(d.ATURAN_PAKAI)}</td>
                    <td class="px-3.5 py-2.5 text-right font-medium text-slate-800">${formatRupiah(sub)}</td>
                </tr>
            `;
        }).join('');
    }
    document.getElementById('det_label_total_obat').textContent = isBpjs
        ? 'Total Nilai Obat (Ditanggung BPJS — Tagihan Pasien Rp 0):'
        : 'Total Biaya Obat:';
    document.getElementById('det_total_obat').textContent = formatRupiah(total);

    toggleModal('modalDetailKunjungan', 1);
}

document.addEventListener('click', (e) => {
    if (!e.target.closest('#tk_pasien_search_wrap')) {
        document.getElementById('tk_hasil_pasien')?.classList.add('hidden');
    }
    if (!e.target.closest('.baris-obat-item')) {
        document.querySelectorAll('.dropdown-obat').forEach(dd => dd.classList.add('hidden'));
    }
});

document.addEventListener('DOMContentLoaded', () => {
    const params     = new URLSearchParams(window.location.search);
    const presetRm   = params.get('no_rm') || '';
    const presetAnt  = params.get('id_antrian') || '';
    const openTambah = params.get('tambah') === '1';

    if (openTambah || presetRm !== '' || presetAnt !== '') {
        bukaModalTambahKunjungan(presetRm, presetAnt);
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>