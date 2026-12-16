<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/auth.php';
require_role([1, 3]); // 1: Administrator, 3: Dokter / Farmasi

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

$raw_role = $_SESSION['id_role']
    ?? $_SESSION['ID_ROLE']
    ?? $_SESSION['role_id']
    ?? $_SESSION['user']['id_role']
    ?? $_SESSION['user']['ID_ROLE']
    ?? 0;

$role_id       = (int) $raw_role;
$kelola_master = ($role_id === 1); // Master Obat & Golongan khusus Administrator

$label_role = match ($role_id) {
    1       => 'Administrator',
    3       => 'Dokter Pemeriksa',
    default => 'Pengguna',
};

$allowed_tabs = ['resep', 'obat', 'golongan'];
$active_tab   = in_array($_GET['tab'] ?? '', $allowed_tabs, true) ? $_GET['tab'] : 'resep';
$page_title   = match ($active_tab) {
    'obat'     => 'Data Master Obat',
    'golongan' => 'Golongan Obat',
    default    => 'Peresepan & Farmasi',
};

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$opsi_satuan = ['Tablet', 'Kapsul', 'Kaplet', 'Sirup', 'Botol', 'Salep', 'Tube', 'Ampul', 'Strip', 'Sachet', 'Tetes', 'Pcs'];

// =========================================================================
// HELPER DATABASE & VALIDASI TERPUSAT
// =========================================================================
function db_exec($conn, string $sql, string $types = '', ...$params): bool {
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

function db_all($conn, string $sql): array {
    $res = mysqli_query($conn, $sql);
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}

function rupiah($angka): string {
    return 'Rp ' . number_format((float) $angka, 0, ',', '.');
}

function has_column($conn, string $table, string $column): bool {
    $res = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
    return $res && mysqli_num_rows($res) > 0;
}

function require_master_access(bool $kelola_master, string $aksi_label): void {
    if (!$kelola_master) {
        throw new Exception("Hanya Administrator yang memiliki wewenang {$aksi_label}.");
    }
}

/**
 * Mengunci baris OBAT (FOR UPDATE) dan memvalidasi kecukupan stok sebelum transaksi resep.
 */
function validasi_dan_kunci_stok_obat($conn, array $items): void {
    $stmt = mysqli_prepare($conn, 'SELECT NAMA_OBAT, STOK, SATUAN FROM OBAT WHERE ID_OBAT = ? FOR UPDATE');
    foreach ($items as $item) {
        $id_obat = (int) $item['id_obat'];
        $jumlah  = (int) $item['jumlah'];
        mysqli_stmt_bind_param($stmt, 'i', $id_obat);
        mysqli_stmt_execute($stmt);
        $obat = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if (!$obat) {
            mysqli_stmt_close($stmt);
            throw new Exception('Salah satu obat yang dipilih tidak ditemukan di master data.');
        }
        if ((int) $obat['STOK'] < $jumlah) {
            mysqli_stmt_close($stmt);
            throw new Exception("Stok {$obat['NAMA_OBAT']} hanya tersisa {$obat['STOK']} {$obat['SATUAN']}, tidak mencukupi untuk jumlah {$jumlah}.");
        }
    }
    mysqli_stmt_close($stmt);
}

/**
 * Mengambil peta kelunasan pembayaran per ID_KUNJUNGAN dalam 1 query (menghindari N+1 query).
 */
function get_map_pembayaran_kunjungan($conn, array $kunjungan_ids = []): array {
    $cek_tbl = mysqli_query($conn, "SHOW TABLES LIKE 'PEMBAYARAN'");
    if (!$cek_tbl || mysqli_num_rows($cek_tbl) === 0) {
        return [];
    }

    $cols = [];
    $res_col = mysqli_query($conn, 'SHOW COLUMNS FROM PEMBAYARAN');
    while ($res_col && ($c = mysqli_fetch_assoc($res_col))) {
        $cols[] = strtoupper($c['Field']);
    }

    if (!in_array('ID_KUNJUNGAN', $cols, true)) {
        return [];
    }

    $status_col = null;
    foreach (['STATUS_PEMBAYARAN', 'STATUS_BAYAR', 'STATUS'] as $kandidat) {
        if (in_array($kandidat, $cols, true)) {
            $status_col = $kandidat;
            break;
        }
    }

    $order_col = in_array('ID_PEMBAYARAN', $cols, true) ? 'ID_PEMBAYARAN DESC' : 'ID_KUNJUNGAN DESC';
    $where     = '';
    if (!empty($kunjungan_ids)) {
        $ids_clean = implode(',', array_unique(array_map('intval', $kunjungan_ids)));
        $where     = "WHERE ID_KUNJUNGAN IN ({$ids_clean})";
    }

    $select_status = $status_col ? "{$status_col} AS STATUS_VAL" : "'Lunas' AS STATUS_VAL";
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

function evaluasi_status_bayar(string $jenis_pembayaran, bool $is_lunas_db): array {
    $is_umum = (strcasecmp(trim($jenis_pembayaran), 'Umum') === 0);
    if (!$is_umum) {
        return [
            'is_umum'      => false,
            'is_lunas'     => true,
            'status_label' => 'Ditanggung ' . ($jenis_pembayaran ?: 'Non-Umum'),
        ];
    }
    return [
        'is_umum'      => true,
        'is_lunas'     => $is_lunas_db,
        'status_label' => $is_lunas_db ? 'Lunas' : 'Belum Lunas',
    ];
}

function get_info_resep_pembayaran($conn, int $id_resep): ?array {
    $stmt = mysqli_prepare(
        $conn,
        'SELECT r.ID_RESEP, r.ID_KUNJUNGAN, r.STATUS_RESEP,
                k.NO_RM, k.JENIS_PEMBAYARAN, ps.NAMA_PASIEN
         FROM RESEP r
         JOIN KUNJUNGAN k ON r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
         JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
         WHERE r.ID_RESEP = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($stmt, 'i', $id_resep);
    mysqli_stmt_execute($stmt);
    $info = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!$info) {
        return null;
    }

    $kid       = (int) $info['ID_KUNJUNGAN'];
    $map_bayar = get_map_pembayaran_kunjungan($conn, [$kid]);
    $bayar     = evaluasi_status_bayar((string) ($info['JENIS_PEMBAYARAN'] ?? 'Umum'), $map_bayar[$kid] ?? false);

    return array_merge($info, $bayar);
}

// =========================================================================
// LEMBAR CETAK RESEP (DIMUAT DI IFRAME TERSEMBUNYI AGAR TETAP DI TAB SAMA)
// =========================================================================
if (isset($_GET['print_resep'])) {
    $id_print = (int) $_GET['print_resep'];
    $stmt_p = mysqli_prepare(
        $conn,
        'SELECT r.ID_RESEP, r.ID_KUNJUNGAN, r.TANGGAL_RESEP, r.STATUS_RESEP,
                k.NO_RM, k.TANGGAL_KUNJUNGAN, k.KELUHAN, k.DIAGNOSIS, k.JENIS_PEMBAYARAN,
                ps.NAMA_PASIEN, ps.NIK AS NIK_PASIEN,
                d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN
         FROM RESEP r
         JOIN KUNJUNGAN k ON r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
         JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
         JOIN DOKTER d ON k.ID_DOKTER = d.ID_DOKTER
         JOIN POLI pl ON d.ID_POLI = pl.ID_POLI
         LEFT JOIN ANTRIAN a ON k.ID_ANTRIAN = a.ID_ANTRIAN
         WHERE r.ID_RESEP = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($stmt_p, 'i', $id_print);
    mysqli_stmt_execute($stmt_p);
    $resep_cetak = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_p));
    mysqli_stmt_close($stmt_p);

    if (!$resep_cetak || $resep_cetak['STATUS_RESEP'] !== 'Selesai') {
        http_response_code(403);
        exit('Resep belum berstatus Selesai atau tidak ditemukan.');
    }

    $stmt_d = mysqli_prepare(
        $conn,
        'SELECT rd.JUMLAH, rd.ATURAN_PAKAI, o.NAMA_OBAT, o.SATUAN, o.HARGA,
                (rd.JUMLAH * o.HARGA) AS SUBTOTAL
         FROM RESEP_DETAIL rd
         JOIN OBAT o ON rd.ID_OBAT = o.ID_OBAT
         WHERE rd.ID_RESEP = ?
         ORDER BY rd.ID_RESEP_DETAIL ASC'
    );
    mysqli_stmt_bind_param($stmt_d, 'i', $id_print);
    mysqli_stmt_execute($stmt_d);
    $items_cetak = mysqli_fetch_all(mysqli_stmt_get_result($stmt_d), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt_d);

    $kid_cetak          = (int) $resep_cetak['ID_KUNJUNGAN'];
    $map_bayar_cetak    = get_map_pembayaran_kunjungan($conn, [$kid_cetak]);
    $status_bayar_cetak = evaluasi_status_bayar((string) $resep_cetak['JENIS_PEMBAYARAN'], $map_bayar_cetak[$kid_cetak] ?? false);
    $total_cetak        = array_sum(array_column($items_cetak, 'SUBTOTAL'));
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title>Cetak Resep #R<?= $id_print ?> - Klinik Sehat Sentosa</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <style>
            @page { size: A4; margin: 14mm; }
            @media print {
                body { background: #fff !important; padding: 0 !important; }
                .sheet-print { box-shadow: none !important; border: none !important; max-width: 100% !important; margin: 0 !important; padding: 0 !important; }
            }
        </style>
    </head>
    <body class="bg-white p-6 text-slate-800 antialiased">
        <div class="sheet-print mx-auto max-w-2xl bg-white">
            <div class="flex items-start justify-between border-b-2 border-slate-800 pb-4">
                <div>
                    <h1 class="text-xl font-extrabold tracking-tight text-slate-900">KLINIK SEHAT SENTOSA</h1>
                    <p class="text-xs font-medium text-teal-700">Instalasi Farmasi &amp; Pelayanan Rawat Jalan</p>
                    <p class="mt-0.5 text-[11px] text-slate-500">Jl. Kesehatan Utama No. 10, Banjarmasin &bull; Telp. (0511) 325-8890</p>
                </div>
                <div class="text-right">
                    <span class="inline-block rounded-md border border-slate-800 px-2.5 py-1 font-mono text-sm font-bold text-slate-900">
                        RESEP #R<?= $id_print ?>
                    </span>
                    <p class="mt-1 text-[11px] text-slate-500">Tanggal: <b><?= e($resep_cetak['TANGGAL_RESEP']) ?></b></p>
                    <?php if (!empty($resep_cetak['NOMOR_ANTRIAN'])): ?>
                        <p class="text-[11px] text-slate-500">No. Antrean: <b><?= e($resep_cetak['NOMOR_ANTRIAN']) ?></b></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="my-5 grid grid-cols-2 gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 text-xs">
                <div class="space-y-1">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Data Pasien</p>
                    <p class="text-sm font-bold text-slate-900"><?= e($resep_cetak['NAMA_PASIEN']) ?></p>
                    <p class="text-slate-600">No. RM: <span class="font-mono font-semibold text-slate-800"><?= e($resep_cetak['NO_RM']) ?></span></p>
                    <p class="text-slate-600">NIK: <span class="font-mono"><?= e($resep_cetak['NIK_PASIEN'] ?: '-') ?></span></p>
                    <p class="text-slate-600">
                        Kategori: <b><?= e($resep_cetak['JENIS_PEMBAYARAN']) ?></b>
                        <span class="ml-1 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-800">
                            <?= e($status_bayar_cetak['status_label']) ?>
                        </span>
                    </p>
                </div>
                <div class="space-y-1">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Pemeriksaan Klinis</p>
                    <p class="font-bold text-teal-800"><?= e($resep_cetak['NAMA_POLI']) ?></p>
                    <p class="text-slate-700">Dokter: <b><?= e($resep_cetak['NAMA_DOKTER']) ?></b></p>
                    <p class="text-slate-700">Diagnosis: <b><?= e($resep_cetak['DIAGNOSIS'] ?: '-') ?></b></p>
                    <p class="text-slate-600">Status Resep: <b class="text-emerald-700">SELESAI DISIAPKAN</b></p>
                </div>
            </div>

            <div class="mb-2 flex items-center gap-2">
                <span class="font-serif text-lg font-extrabold italic text-slate-800">R/</span>
                <span class="text-xs font-bold uppercase tracking-wider text-slate-600">Rincian Obat &amp; Aturan Pakai</span>
            </div>

            <table class="w-full border-collapse border border-slate-300 text-xs">
                <thead>
                    <tr class="bg-slate-100 text-left text-[11px] uppercase text-slate-700">
                        <th class="border border-slate-300 px-3 py-2 text-center w-10">No</th>
                        <th class="border border-slate-300 px-3 py-2">Nama Obat</th>
                        <th class="border border-slate-300 px-3 py-2 text-center">Jumlah</th>
                        <th class="border border-slate-300 px-3 py-2">Aturan Pakai</th>
                        <th class="border border-slate-300 px-3 py-2 text-right">Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items_cetak as $idx => $it): ?>
                        <tr>
                            <td class="border border-slate-300 px-3 py-2 text-center"><?= $idx + 1 ?></td>
                            <td class="border border-slate-300 px-3 py-2 font-semibold text-slate-900"><?= e($it['NAMA_OBAT']) ?></td>
                            <td class="border border-slate-300 px-3 py-2 text-center font-medium"><?= (int) $it['JUMLAH'] ?> <?= e($it['SATUAN']) ?></td>
                            <td class="border border-slate-300 px-3 py-2 text-slate-800"><?= e($it['ATURAN_PAKAI']) ?></td>
                            <td class="border border-slate-300 px-3 py-2 text-right"><?= rupiah($it['SUBTOTAL']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="bg-slate-50 font-bold text-slate-900">
                        <td colspan="4" class="border border-slate-300 px-3 py-2 text-right">Total Biaya Obat:</td>
                        <td class="border border-slate-300 px-3 py-2 text-right text-teal-800"><?= rupiah($total_cetak) ?></td>
                    </tr>
                </tfoot>
            </table>

            <p class="mt-3 text-[11px] text-slate-500">
                &bull; Harap gunakan obat sesuai aturan pakai yang tertera. Simpan di tempat sejuk dan kering, jauhkan dari jangkauan anak-anak.
            </p>

            <div class="mt-8 grid grid-cols-2 gap-8 text-center text-xs">
                <div>
                    <p class="text-slate-600">Penerima / Pasien,</p>
                    <div class="h-16"></div>
                    <p class="font-bold text-slate-800">( <?= e($resep_cetak['NAMA_PASIEN']) ?> )</p>
                </div>
                <div>
                    <p class="text-slate-600">Banjarmasin, <?= e($resep_cetak['TANGGAL_RESEP']) ?><br>Petugas Instalasi Farmasi,</p>
                    <div class="h-12"></div>
                    <p class="font-bold text-slate-800">( ________________________ )</p>
                </div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// =========================================================================
// PROSES POST (AJAX STATUS OTOMATIS, VALIDASI PEMBAYARAN UMUM, CRUD RESEP)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act          = $_POST['action'] ?? '';
    $redirect_tab = in_array($_POST['redirect_tab'] ?? '', $allowed_tabs, true) ? $_POST['redirect_tab'] : 'resep';
    $in_tx        = false;

    // 0. AJAX OTOMATIS: Ubah Menunggu -> Diproses saat tombol Siapkan / Rincian diklik
    if ($act === 'mulai_proses_resep') {
        header('Content-Type: application/json; charset=utf-8');
        $id_resep = (int) ($_POST['id_resep'] ?? 0);
        if ($id_resep > 0) {
            $info = get_info_resep_pembayaran($conn, $id_resep);
            if ($info && $info['is_umum'] && !$info['is_lunas']) {
                echo json_encode([
                    'ok'          => false,
                    'unpaid_umum' => true,
                    'message'     => "Pembayaran pasien Umum {$info['NAMA_PASIEN']} ({$info['NO_RM']}) belum lunas di sesi Pembayaran / Kasir.",
                ]);
                exit;
            }
            db_exec($conn, "UPDATE RESEP SET STATUS_RESEP = 'Diproses' WHERE ID_RESEP = ? AND STATUS_RESEP = 'Menunggu'", 'i', $id_resep);
        }
        echo json_encode(['ok' => true, 'status' => 'Diproses']);
        exit;
    }

    try {
        // 1. SIMPAN RESEP BARU + RINCIAN OBAT SEKALIGUS (TERKUNCI 1 RESEP / KUNJUNGAN)
        if ($act === 'simpan_resep') {
            $id_kunjungan  = (int) ($_POST['id_kunjungan'] ?? 0);
            $tanggal_resep = trim($_POST['tanggal_resep'] ?? date('Y-m-d'));
            $langsung_sls  = ($_POST['langsung_selesai'] ?? '0') === '1';

            if ($id_kunjungan <= 0 || $tanggal_resep === '') {
                throw new Exception('Kunjungan pasien dan tanggal resep wajib diisi.');
            }

            $obat_ids     = $_POST['id_obat'] ?? [];
            $jumlah_list  = $_POST['jumlah'] ?? [];
            $aturan_list  = $_POST['aturan_pakai'] ?? [];
            $items_bersih = [];
            $count_rows   = max(count($obat_ids), count($jumlah_list), count($aturan_list));

            for ($i = 0; $i < $count_rows; $i++) {
                $oid    = (int) ($obat_ids[$i] ?? 0);
                $jml    = (int) ($jumlah_list[$i] ?? 0);
                $aturan = trim((string) ($aturan_list[$i] ?? ''));

                if ($oid <= 0 && $jml <= 0 && $aturan === '') {
                    continue;
                }
                if ($oid <= 0 || $jml <= 0 || $aturan === '') {
                    throw new Exception('Setiap baris obat wajib memilih obat dari hasil pencarian, jumlah minimal 1, dan aturan pakai.');
                }

                if (isset($items_bersih[$oid])) {
                    $items_bersih[$oid]['jumlah'] += $jml;
                    if (!str_contains($items_bersih[$oid]['aturan'], $aturan)) {
                        $items_bersih[$oid]['aturan'] .= '; ' . $aturan;
                    }
                } else {
                    $items_bersih[$oid] = ['id_obat' => $oid, 'jumlah' => $jml, 'aturan' => $aturan];
                }
            }

            if (empty($items_bersih)) {
                throw new Exception('Minimal satu item obat wajib ditambahkan ke dalam resep.');
            }

            mysqli_begin_transaction($conn);
            $in_tx = true;

            // Kunci baris KUNJUNGAN agar tidak terjadi race condition pembuatan resep ganda
            $stmt_k = mysqli_prepare($conn, 'SELECT ID_KUNJUNGAN, JENIS_PEMBAYARAN, STATUS_KUNJUNGAN, DIAGNOSIS FROM KUNJUNGAN WHERE ID_KUNJUNGAN = ? FOR UPDATE');
            mysqli_stmt_bind_param($stmt_k, 'i', $id_kunjungan);
            mysqli_stmt_execute($stmt_k);
            $kunj_valid = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_k));
            mysqli_stmt_close($stmt_k);

            if (!$kunj_valid) {
                throw new Exception('Data kunjungan pasien tidak ditemukan.');
            }

            // Pastikan dokter sudah menyelesaikan pemeriksaan & mengisi diagnosis
            if (strcasecmp(trim((string) ($kunj_valid['STATUS_KUNJUNGAN'] ?? '')), 'Selesai') !== 0 || trim((string) ($kunj_valid['DIAGNOSIS'] ?? '')) === '') {
                throw new Exception('Pasien belum selesai diperiksa oleh dokter. Lengkapi diagnosis pada menu Kunjungan terlebih dahulu sebelum membuat resep.');
            }

            // PENGAMAN ANTI-RESEP GANDA: 1 Kunjungan hanya boleh memiliki 1 Header Resep
            $cek_duplikat = mysqli_prepare($conn, 'SELECT ID_RESEP, STATUS_RESEP FROM RESEP WHERE ID_KUNJUNGAN = ? ORDER BY ID_RESEP DESC LIMIT 1 FOR UPDATE');
            mysqli_stmt_bind_param($cek_duplikat, 'i', $id_kunjungan);
            mysqli_stmt_execute($cek_duplikat);
            $resep_ada = mysqli_fetch_assoc(mysqli_stmt_get_result($cek_duplikat));
            mysqli_stmt_close($cek_duplikat);

            if ($resep_ada) {
                throw new Exception("Kunjungan ini sudah memiliki Resep #R{$resep_ada['ID_RESEP']} ({$resep_ada['STATUS_RESEP']}). Gunakan menu Kunjungan untuk mengedit resep selama statusnya masih Menunggu.");
            }

            $map_bayar_awal = get_map_pembayaran_kunjungan($conn, [$id_kunjungan]);
            $cek_bayar_awal = evaluasi_status_bayar((string) ($kunj_valid['JENIS_PEMBAYARAN'] ?? 'Umum'), $map_bayar_awal[$id_kunjungan] ?? false);

            // Cegah pembuatan resep baru jika pasien Umum sudah melunasi pembayaran kunjungan
            if ($cek_bayar_awal['is_umum'] && $cek_bayar_awal['is_lunas']) {
                throw new Exception('Pembayaran kunjungan pasien Umum ini sudah berstatus Lunas di Kasir sehingga tidak dapat dibuatkan resep baru.');
            }

            $ditahan_kasir = ($langsung_sls && $cek_bayar_awal['is_umum'] && !$cek_bayar_awal['is_lunas']);
            if ($ditahan_kasir) {
                $langsung_sls = false;
            }
            $status_resep = $langsung_sls ? 'Selesai' : 'Menunggu';

            validasi_dan_kunci_stok_obat($conn, $items_bersih);

            db_exec($conn, 'INSERT INTO RESEP (ID_KUNJUNGAN, TANGGAL_RESEP, STATUS_RESEP) VALUES (?, ?, ?)', 'iss', $id_kunjungan, $tanggal_resep, $status_resep);
            $id_resep_baru = (int) mysqli_insert_id($conn);

            $stmt_det = mysqli_prepare($conn, 'INSERT INTO RESEP_DETAIL (ID_RESEP, ID_OBAT, JUMLAH, ATURAN_PAKAI) VALUES (?, ?, ?, ?)');
            foreach ($items_bersih as $item) {
                mysqli_stmt_bind_param($stmt_det, 'iiis', $id_resep_baru, $item['id_obat'], $item['jumlah'], $item['aturan']);
                mysqli_stmt_execute($stmt_det);
            }
            mysqli_stmt_close($stmt_det);

            if (has_column($conn, 'KUNJUNGAN', 'ID_RESEP')) {
                db_exec($conn, 'UPDATE KUNJUNGAN SET ID_RESEP = ? WHERE ID_KUNJUNGAN = ?', 'ii', $id_resep_baru, $id_kunjungan);
            }

            mysqli_commit($conn);
            $in_tx = false;

            $_SESSION['flash_success'] = match (true) {
                $ditahan_kasir => "Resep #R{$id_resep_baru} disimpan dengan status Menunggu. Pasien Umum harus melunasi tagihan di sesi Pembayaran terlebih dahulu sebelum resep diselesaikan.",
                $langsung_sls  => "Resep #R{$id_resep_baru} berhasil disimpan dengan status Selesai dan siap dicetak.",
                default        => "Resep #R{$id_resep_baru} berhasil disimpan (status: Menunggu penyiapan obat).",
            };
            redirect('obat.php?tab=resep');
        }

        // 2. SELESAIKAN RESEP (VALIDASI LUNAS PASIEN UMUM)
        if ($act === 'selesaikan_resep') {
            $id_resep = (int) ($_POST['id_resep'] ?? 0);
            $info     = $id_resep > 0 ? get_info_resep_pembayaran($conn, $id_resep) : null;
            if (!$info) {
                throw new Exception('Data resep tidak ditemukan.');
            }
            if ($info['is_umum'] && !$info['is_lunas']) {
                throw new Exception("Pembayaran pasien Umum {$info['NAMA_PASIEN']} ({$info['NO_RM']}) belum lunas di sesi Pembayaran / Kasir.");
            }

            db_exec($conn, "UPDATE RESEP SET STATUS_RESEP = 'Selesai' WHERE ID_RESEP = ?", 'i', $id_resep);
            $_SESSION['flash_success'] = "Resep #R{$id_resep} telah ditandai Selesai. Tombol Print resep sudah tersedia di kolom Aksi.";
            redirect('obat.php?tab=resep');
        }

        // 3. TAMBAH ITEM OBAT SUSULAN KE RESEP (DALAM 1 ID_RESEP YANG SAMA)
        if ($act === 'tambah_detail_resep') {
            $id_resep     = (int) ($_POST['id_resep'] ?? 0);
            $id_obat      = (int) ($_POST['id_obat'] ?? 0);
            $jumlah       = (int) ($_POST['jumlah'] ?? 0);
            $aturan_pakai = trim($_POST['aturan_pakai'] ?? '');

            if ($id_resep <= 0 || $id_obat <= 0 || $jumlah <= 0 || $aturan_pakai === '') {
                throw new Exception('Pilih obat dari hasil pencarian, jumlah minimal 1, dan aturan pakai dengan lengkap.');
            }

            $info = get_info_resep_pembayaran($conn, $id_resep);
            if (!$info) {
                throw new Exception('Data resep tidak ditemukan.');
            }
            if ($info['STATUS_RESEP'] === 'Selesai') {
                throw new Exception("Resep #R{$id_resep} sudah berstatus Selesai dan terkunci.");
            }
            if ($info['is_umum'] && !$info['is_lunas']) {
                throw new Exception("Pembayaran pasien Umum {$info['NAMA_PASIEN']} ({$info['NO_RM']}) belum lunas di sesi Pembayaran / Kasir.");
            }

            mysqli_begin_transaction($conn);
            $in_tx = true;
            validasi_dan_kunci_stok_obat($conn, [['id_obat' => $id_obat, 'jumlah' => $jumlah]]);
            db_exec($conn, 'INSERT INTO RESEP_DETAIL (ID_RESEP, ID_OBAT, JUMLAH, ATURAN_PAKAI) VALUES (?, ?, ?, ?)', 'iiis', $id_resep, $id_obat, $jumlah, $aturan_pakai);
            mysqli_commit($conn);
            $in_tx = false;

            $_SESSION['flash_success'] = "Item obat berhasil ditambahkan ke Resep #R{$id_resep}.";
            redirect("obat.php?tab=resep&open_resep={$id_resep}");
        }

        // 4. HAPUS SATU ITEM DARI RESEP_DETAIL
        if ($act === 'hapus_detail_resep') {
            $id_detail = (int) ($_POST['id_resep_detail'] ?? 0);
            $id_resep  = (int) ($_POST['id_resep'] ?? 0);
            if ($id_detail <= 0 || $id_resep <= 0) {
                throw new Exception('Item detail resep tidak valid.');
            }

            $info = get_info_resep_pembayaran($conn, $id_resep);
            if ($info && $info['STATUS_RESEP'] === 'Selesai') {
                throw new Exception("Resep #R{$id_resep} sudah berstatus Selesai dan tidak dapat diubah.");
            }

            mysqli_begin_transaction($conn);
            $in_tx = true;
            db_exec($conn, 'DELETE FROM RESEP_DETAIL WHERE ID_RESEP_DETAIL = ? AND ID_RESEP = ?', 'ii', $id_detail, $id_resep);
            mysqli_commit($conn);
            $in_tx = false;

            $_SESSION['flash_success'] = 'Item obat dihapus dari resep dan stok dikembalikan otomatis.';
            redirect("obat.php?tab=resep&open_resep={$id_resep}");
        }

        // 5. HAPUS RESEP BESERTA DETAILNYA
        if ($act === 'hapus_resep') {
            $id_resep = (int) ($_POST['id_resep'] ?? 0);
            if ($id_resep <= 0) {
                throw new Exception('ID resep tidak valid.');
            }

            mysqli_begin_transaction($conn);
            $in_tx = true;
            if (has_column($conn, 'KUNJUNGAN', 'ID_RESEP')) {
                db_exec($conn, 'UPDATE KUNJUNGAN SET ID_RESEP = NULL WHERE ID_RESEP = ?', 'i', $id_resep);
            }
            db_exec($conn, 'DELETE FROM RESEP_DETAIL WHERE ID_RESEP = ?', 'i', $id_resep);
            db_exec($conn, 'DELETE FROM RESEP WHERE ID_RESEP = ?', 'i', $id_resep);
            mysqli_commit($conn);
            $in_tx = false;

            $_SESSION['flash_success'] = "Resep #R{$id_resep} berhasil dihapus dan stok obat dikembalikan otomatis.";
            redirect('obat.php?tab=resep');
        }

        // 6. CRUD MASTER DATA OBAT (KHUSUS ADMINISTRATOR)
        if ($act === 'simpan_obat') {
            require_master_access($kelola_master, 'mengelola data master obat');
            $id_obat     = (int) ($_POST['id_obat'] ?? 0);
            $id_golongan = (int) ($_POST['id_golongan'] ?? 0);
            $nama_obat   = trim($_POST['nama_obat'] ?? '');
            $satuan      = trim($_POST['satuan'] ?? '');
            $stok        = (int) ($_POST['stok'] ?? 0);
            $harga       = (float) ($_POST['harga'] ?? 0);

            if ($id_golongan <= 0 || $nama_obat === '' || $satuan === '' || $stok < 0 || $harga < 0) {
                throw new Exception('Semua kolom data obat wajib diisi dengan nilai yang valid.');
            }

            if ($id_obat === 0) {
                db_exec($conn, 'INSERT INTO OBAT (ID_GOLONGAN, NAMA_OBAT, SATUAN, STOK, HARGA) VALUES (?, ?, ?, ?, ?)', 'issid', $id_golongan, $nama_obat, $satuan, $stok, $harga);
                $_SESSION['flash_success'] = "Data obat {$nama_obat} berhasil ditambahkan.";
            } else {
                db_exec($conn, 'UPDATE OBAT SET ID_GOLONGAN = ?, NAMA_OBAT = ?, SATUAN = ?, STOK = ?, HARGA = ? WHERE ID_OBAT = ?', 'issidi', $id_golongan, $nama_obat, $satuan, $stok, $harga, $id_obat);
                $_SESSION['flash_success'] = "Data obat {$nama_obat} berhasil diperbarui.";
            }
            redirect('obat.php?tab=obat');
        }

        if ($act === 'hapus_obat') {
            require_master_access($kelola_master, 'menghapus data obat');
            db_exec($conn, 'DELETE FROM OBAT WHERE ID_OBAT = ?', 'i', (int) ($_POST['id_obat'] ?? 0));
            $_SESSION['flash_success'] = 'Data obat berhasil dihapus.';
            redirect('obat.php?tab=obat');
        }

        // 7. CRUD MASTER GOLONGAN OBAT (KHUSUS ADMINISTRATOR)
        if ($act === 'simpan_golongan') {
            require_master_access($kelola_master, 'mengelola golongan obat');
            $id_golongan   = (int) ($_POST['id_golongan'] ?? 0);
            $nama_golongan = trim($_POST['nama_golongan'] ?? '');

            if ($nama_golongan === '') {
                throw new Exception('Nama golongan obat wajib diisi.');
            }

            if ($id_golongan === 0) {
                db_exec($conn, 'INSERT INTO GOLONGAN_OBAT (NAMA_GOLONGAN) VALUES (?)', 's', $nama_golongan);
                $_SESSION['flash_success'] = "Golongan obat {$nama_golongan} berhasil ditambahkan.";
            } else {
                db_exec($conn, 'UPDATE GOLONGAN_OBAT SET NAMA_GOLONGAN = ? WHERE ID_GOLONGAN = ?', 'si', $nama_golongan, $id_golongan);
                $_SESSION['flash_success'] = "Golongan obat {$nama_golongan} berhasil diperbarui.";
            }
            redirect('obat.php?tab=golongan');
        }

        if ($act === 'hapus_golongan') {
            require_master_access($kelola_master, 'menghapus golongan obat');
            db_exec($conn, 'DELETE FROM GOLONGAN_OBAT WHERE ID_GOLONGAN = ?', 'i', (int) ($_POST['id_golongan'] ?? 0));
            $_SESSION['flash_success'] = 'Golongan obat berhasil dihapus.';
            redirect('obat.php?tab=golongan');
        }
    } catch (Throwable $e) {
        if ($in_tx || mysqli_errno($conn)) {
            @mysqli_rollback($conn);
        }
        $msg = $e->getMessage();
        if (str_contains(strtolower($msg), 'foreign key')) {
            $msg = 'Data tidak dapat dihapus karena masih terhubung dengan transaksi resep atau obat.';
        }
        $_SESSION['flash_error'] = $msg;
        redirect("obat.php?tab={$redirect_tab}");
    }
}

// =========================================================================
// AMBIL DATA UNTUK TAMPILAN (READ)
// =========================================================================
$preselect_kunjungan = (int) ($_GET['id_kunjungan'] ?? 0);
$auto_open_resep     = (int) ($_GET['open_resep'] ?? 0);

$golongan_list = db_all(
    $conn,
    'SELECT g.ID_GOLONGAN, g.NAMA_GOLONGAN, COUNT(o.ID_OBAT) AS JUMLAH_JENIS_OBAT
     FROM GOLONGAN_OBAT g
     LEFT JOIN OBAT o ON g.ID_GOLONGAN = o.ID_GOLONGAN
     GROUP BY g.ID_GOLONGAN, g.NAMA_GOLONGAN
     ORDER BY g.NAMA_GOLONGAN ASC'
);

$obat_list = db_all(
    $conn,
    'SELECT o.*, g.NAMA_GOLONGAN
     FROM OBAT o
     JOIN GOLONGAN_OBAT g ON o.ID_GOLONGAN = g.ID_GOLONGAN
     ORDER BY o.NAMA_OBAT ASC'
);

$kunjungan_cari_list = db_all(
    $conn,
    'SELECT k.ID_KUNJUNGAN, k.NO_RM, k.TANGGAL_KUNJUNGAN, k.KELUHAN, k.DIAGNOSIS,
            k.JENIS_PEMBAYARAN, k.STATUS_KUNJUNGAN,
            ps.NAMA_PASIEN, ps.NIK AS NIK_PASIEN,
            d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN,
            (SELECT r.ID_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS EXISTING_RESEP_ID,
            (SELECT r.STATUS_RESEP FROM RESEP r WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN ORDER BY r.ID_RESEP DESC LIMIT 1) AS EXISTING_RESEP_STATUS
     FROM KUNJUNGAN k
     JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
     JOIN DOKTER d ON k.ID_DOKTER = d.ID_DOKTER
     JOIN POLI pl ON d.ID_POLI = pl.ID_POLI
     LEFT JOIN ANTRIAN a ON k.ID_ANTRIAN = a.ID_ANTRIAN
     ORDER BY (k.TANGGAL_KUNJUNGAN = CURDATE()) DESC,
              (EXISTING_RESEP_ID IS NULL) DESC,
              FIELD(k.STATUS_KUNJUNGAN, "Selesai", "Dalam Proses", "Menunggu"),
              k.TANGGAL_KUNJUNGAN DESC,
              k.ID_KUNJUNGAN DESC'
);

$resep_list = db_all(
    $conn,
    'SELECT r.ID_RESEP, r.ID_KUNJUNGAN, r.TANGGAL_RESEP, r.STATUS_RESEP,
            k.NO_RM, k.TANGGAL_KUNJUNGAN, k.KELUHAN, k.DIAGNOSIS, k.JENIS_PEMBAYARAN,
            ps.NAMA_PASIEN, ps.NIK AS NIK_PASIEN,
            d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN,
            COUNT(rd.ID_RESEP_DETAIL) AS JUMLAH_ITEM,
            COALESCE(SUM(rd.JUMLAH), 0) AS TOTAL_QTY,
            COALESCE(SUM(rd.JUMLAH * o.HARGA), 0) AS TOTAL_BIAYA_OBAT
     FROM RESEP r
     JOIN KUNJUNGAN k ON r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
     JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
     JOIN DOKTER d ON k.ID_DOKTER = d.ID_DOKTER
     JOIN POLI pl ON d.ID_POLI = pl.ID_POLI
     LEFT JOIN ANTRIAN a ON k.ID_ANTRIAN = a.ID_ANTRIAN
     LEFT JOIN RESEP_DETAIL rd ON r.ID_RESEP = rd.ID_RESEP
     LEFT JOIN OBAT o ON rd.ID_OBAT = o.ID_OBAT
     GROUP BY r.ID_RESEP, r.ID_KUNJUNGAN, r.TANGGAL_RESEP, r.STATUS_RESEP,
              k.NO_RM, k.TANGGAL_KUNJUNGAN, k.KELUHAN, k.DIAGNOSIS, k.JENIS_PEMBAYARAN,
              ps.NAMA_PASIEN, ps.NIK, d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN
     ORDER BY r.TANGGAL_RESEP DESC, r.ID_RESEP DESC'
);

// Gabungkan status pembayaran dalam O(1) dari 1 query batch
$map_pembayaran = get_map_pembayaran_kunjungan($conn, array_column($resep_list, 'ID_KUNJUNGAN'));
$stat_resep     = ['Menunggu' => 0, 'Diproses' => 0, 'Selesai' => 0];

foreach ($resep_list as &$r_item) {
    $kid        = (int) $r_item['ID_KUNJUNGAN'];
    $bayar_info = evaluasi_status_bayar((string) ($r_item['JENIS_PEMBAYARAN'] ?? 'Umum'), $map_pembayaran[$kid] ?? false);

    $r_item['IS_UMUM']            = $bayar_info['is_umum'];
    $r_item['IS_LUNAS']           = $bayar_info['is_lunas'];
    $r_item['STATUS_BAYAR_LABEL'] = $bayar_info['status_label'];

    if (isset($stat_resep[$r_item['STATUS_RESEP']])) {
        $stat_resep[$r_item['STATUS_RESEP']]++;
    }
}
unset($r_item);

$detail_rows = db_all(
    $conn,
    'SELECT rd.ID_RESEP_DETAIL, rd.ID_RESEP, rd.ID_OBAT, rd.JUMLAH, rd.ATURAN_PAKAI,
            o.NAMA_OBAT, o.SATUAN, o.HARGA, o.STOK,
            (rd.JUMLAH * o.HARGA) AS SUBTOTAL
     FROM RESEP_DETAIL rd
     JOIN OBAT o ON rd.ID_OBAT = o.ID_OBAT
     ORDER BY rd.ID_RESEP_DETAIL ASC'
);
$detail_by_resep = [];
foreach ($detail_rows as $dr) {
    $detail_by_resep[(int) $dr['ID_RESEP']][] = $dr;
}

$stok_menipis_count = count(array_filter($obat_list, fn($o) => (int) $o['STOK'] <= 10));

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="min-w-0 flex-1 p-5 md:p-8">
    <!-- HEADER HALAMAN -->
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Instalasi Farmasi &bull; <span class="font-medium text-teal-700"><?= e($label_role) ?></span></p>
            <h1 class="text-2xl font-bold text-slate-900">Peresepan &amp; Pengelolaan Obat</h1>
        </div>

        <div class="flex flex-wrap gap-2">
            <a href="kunjungan.php"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                &larr; Daftar Poli &amp; Pemeriksaan
            </a>
            <?php if ($active_tab === 'resep'): ?>
                <button type="button" onclick="bukaModalBuatResep()"
                    class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">
                    + Buat Resep Baru
                </button>
            <?php elseif ($active_tab === 'obat' && $kelola_master): ?>
                <button type="button" onclick="bukaModalObat()"
                    class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">
                    + Tambah Obat
                </button>
            <?php elseif ($active_tab === 'golongan' && $kelola_master): ?>
                <button type="button" onclick="bukaModalGolongan()"
                    class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">
                    + Tambah Golongan
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash_success): ?>
        <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= e($flash_success) ?></div>
    <?php endif; ?>
    <?php if ($flash_error): ?>
        <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($flash_error) ?></div>
    <?php endif; ?>

    <!-- RINGKASAN STATUS -->
    <section class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Resep Menunggu</p>
            <p id="stat_resep_menunggu" class="mt-2 text-2xl font-bold text-slate-800"><?= $stat_resep['Menunggu'] ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-amber-600">Sedang Disiapkan</p>
            <p id="stat_resep_diproses" class="mt-2 text-2xl font-bold text-amber-600"><?= $stat_resep['Diproses'] ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-emerald-700">Resep Selesai</p>
            <p id="stat_resep_selesai" class="mt-2 text-2xl font-bold text-emerald-700"><?= $stat_resep['Selesai'] ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider <?= $stok_menipis_count > 0 ? 'text-rose-600' : 'text-teal-700' ?>">
                Stok Obat Menipis (&le; 10)
            </p>
            <p class="mt-2 text-2xl font-bold <?= $stok_menipis_count > 0 ? 'text-rose-600' : 'text-teal-700' ?>">
                <?= $stok_menipis_count ?> <span class="text-xs font-normal text-slate-500">dari <?= count($obat_list) ?> item</span>
            </p>
        </div>
    </section>

    <!-- NAVIGASI TAB -->
    <div class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-3">
        <a href="obat.php?tab=resep"
            class="rounded-lg px-4 py-2 text-sm font-semibold transition <?= $active_tab === 'resep' ? 'bg-teal-700 text-white shadow-sm' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50' ?>">
            Resep Pasien (<?= count($resep_list) ?>)
        </a>
        <a href="obat.php?tab=obat"
            class="rounded-lg px-4 py-2 text-sm font-semibold transition <?= $active_tab === 'obat' ? 'bg-teal-700 text-white shadow-sm' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50' ?>">
            Data Obat &amp; Stok (<?= count($obat_list) ?>)
        </a>
        <a href="obat.php?tab=golongan"
            class="rounded-lg px-4 py-2 text-sm font-semibold transition <?= $active_tab === 'golongan' ? 'bg-teal-700 text-white shadow-sm' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50' ?>">
            Golongan Obat (<?= count($golongan_list) ?>)
        </a>
    </div>

    <?php if ($active_tab === 'resep'): ?>
        <!-- =============================================================== -->
        <!-- TAB 1: DAFTAR RESEP PASIEN                                      -->
        <!-- =============================================================== -->
        <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
                <div>
                    <h2 class="text-lg font-semibold text-slate-800">Daftar Resep Pasien</h2>
                    <p class="text-xs text-slate-500">Pasien <b>Umum</b> wajib melunasi pembayaran di kasir sebelum obat disiapkan; tombol <b>Print</b> muncul setelah resep <b>Selesai</b>.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input type="text" id="cariTabelResep" onkeyup="filterTabelResep()" placeholder="Cari No. RM, pasien, poli, obat..."
                        class="w-60 rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                    <select id="filterStatusResep" onchange="filterTabelResep()"
                        class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                        <option value="">Semua Status</option>
                        <option value="Menunggu">Menunggu</option>
                        <option value="Diproses">Diproses</option>
                        <option value="Selesai">Selesai</option>
                    </select>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                        <tr>
                            <th class="px-6 py-3">Kode &amp; Tanggal</th>
                            <th class="px-6 py-3">Pasien &amp; Pembayaran</th>
                            <th class="px-6 py-3">Poli, Dokter &amp; Diagnosis</th>
                            <th class="px-6 py-3">Rincian Obat</th>
                            <th class="px-6 py-3">Status Resep</th>
                            <th class="px-6 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        <?php if (empty($resep_list)): ?>
                            <tr><td colspan="6" class="px-6 py-8 text-center text-slate-500">Belum ada data resep obat.</td></tr>
                        <?php else: ?>
                            <?php foreach ($resep_list as $r): ?>
                                <?php
                                $id_r        = (int) $r['ID_RESEP'];
                                $belum_lunas = ($r['IS_UMUM'] && !$r['IS_LUNAS']);
                                $badge_resep = match ($r['STATUS_RESEP']) {
                                    'Selesai'  => 'border-emerald-200 bg-emerald-50 text-emerald-700',
                                    'Diproses' => 'border-amber-200 bg-amber-50 text-amber-700',
                                    default    => 'border-slate-200 bg-slate-100 text-slate-700',
                                };
                                $badge_bayar = $belum_lunas
                                    ? 'border-rose-200 bg-rose-50 text-rose-700'
                                    : ($r['IS_UMUM']
                                        ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                                        : 'border-sky-200 bg-sky-50 text-sky-700');
                                ?>
                                <tr id="row-resep-<?= $id_r ?>" class="baris-resep hover:bg-slate-50" data-status="<?= e($r['STATUS_RESEP']) ?>">
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <div class="flex items-center gap-1.5">
                                            <span class="rounded bg-teal-50 px-2 py-0.5 font-mono text-xs font-bold text-teal-700">#R<?= $id_r ?></span>
                                            <?php if (!empty($r['NOMOR_ANTRIAN'])): ?>
                                                <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-slate-600"><?= e($r['NOMOR_ANTRIAN']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="mt-1 text-xs text-slate-600"><?= e($r['TANGGAL_RESEP']) ?></div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="font-medium text-slate-900"><?= e($r['NAMA_PASIEN']) ?></div>
                                        <div class="mt-0.5 flex flex-wrap items-center gap-1.5 font-mono text-xs text-slate-500">
                                            <span><?= e($r['NO_RM']) ?></span>
                                            <span>&bull;</span>
                                            <span class="font-sans font-semibold text-slate-700"><?= e($r['JENIS_PEMBAYARAN']) ?></span>
                                            <span class="rounded-full border px-2 py-0.5 font-sans text-[10px] font-semibold <?= $badge_bayar ?>">
                                                <?= e($r['STATUS_BAYAR_LABEL']) ?>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="max-w-xs px-6 py-4">
                                        <div class="font-semibold text-teal-700"><?= e($r['NAMA_POLI']) ?> <span class="font-normal text-slate-500">(<?= e($r['NAMA_DOKTER']) ?>)</span></div>
                                        <p class="mt-0.5 truncate text-xs text-slate-600" title="<?= e($r['DIAGNOSIS'] ?: '-') ?>">
                                            <b>Diagnosis:</b> <?= e($r['DIAGNOSIS'] ?: '-') ?>
                                        </p>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <div class="font-semibold text-slate-900"><?= (int) $r['JUMLAH_ITEM'] ?> Jenis <span class="font-normal text-slate-500">(<?= (int) $r['TOTAL_QTY'] ?> unit)</span></div>
                                        <div class="text-xs font-medium text-teal-700"><?= rupiah($r['TOTAL_BIAYA_OBAT']) ?></div>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <span id="badge-resep-<?= $id_r ?>" class="rounded-full border px-2.5 py-0.5 text-xs font-medium <?= $badge_resep ?>">
                                            <?= e($r['STATUS_RESEP']) ?>
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-center">
                                        <div class="inline-flex items-center gap-1.5">
                                            <button type="button" onclick="bukaDetailResep(<?= $id_r ?>)"
                                                class="inline-flex items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-xs font-semibold text-teal-700 hover:bg-teal-100">
                                                <?= $r['STATUS_RESEP'] === 'Selesai' ? 'Rincian' : 'Siapkan / Rincian' ?>
                                            </button>

                                            <?php if ($r['STATUS_RESEP'] === 'Selesai'): ?>
                                                <button type="button" onclick="cetakResepLangsung(<?= $id_r ?>)" title="Cetak Resep di Halaman Ini"
                                                    class="inline-flex items-center gap-1 rounded-lg border border-blue-300 bg-blue-50 px-2.5 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-100">
                                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                                                    Print
                                                </button>
                                            <?php else: ?>
                                                <form method="POST" class="inline" onsubmit="return cekBisaSelesaiResep(event, <?= $id_r ?>)">
                                                    <input type="hidden" name="action" value="selesaikan_resep">
                                                    <input type="hidden" name="id_resep" value="<?= $id_r ?>">
                                                    <button type="submit" title="Tandai Resep Selesai &amp; Diserahkan"
                                                        class="inline-flex items-center gap-1 rounded-lg bg-emerald-700 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-emerald-800">
                                                        Selesai
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <form method="POST" class="inline" onsubmit="return confirm('Hapus resep #R<?= $id_r ?> ini? Stok obat akan dikembalikan otomatis.');">
                                                <input type="hidden" name="action" value="hapus_resep">
                                                <input type="hidden" name="id_resep" value="<?= $id_r ?>">
                                                <button type="submit" title="Hapus Resep &amp; Kembalikan Stok"
                                                    class="rounded-lg border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100">
                                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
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

    <?php elseif ($active_tab === 'obat'): ?>
        <!-- =============================================================== -->
        <!-- TAB 2: DATA MASTER OBAT & STOK                                  -->
        <!-- =============================================================== -->
        <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
                <div>
                    <h2 class="text-lg font-semibold text-slate-800">Daftar Obat &amp; Persediaan</h2>
                    <p class="text-xs text-slate-500">Stok berkurang otomatis saat resep dibuat dan kembali otomatis jika resep dibatalkan.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input type="text" id="cariTabelObat" onkeyup="filterTabelObat()" placeholder="Cari nama obat..."
                        class="w-56 rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                    <select id="filterGolonganObat" onchange="filterTabelObat()"
                        class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                        <option value="">Semua Golongan</option>
                        <?php foreach ($golongan_list as $g): ?>
                            <option value="<?= e($g['NAMA_GOLONGAN']) ?>"><?= e($g['NAMA_GOLONGAN']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                        <tr>
                            <th class="px-6 py-3">Kode</th>
                            <th class="px-6 py-3">Nama Obat</th>
                            <th class="px-6 py-3">Golongan</th>
                            <th class="px-6 py-3">Satuan</th>
                            <th class="px-6 py-3">Stok Tersedia</th>
                            <th class="px-6 py-3">Harga Satuan</th>
                            <?php if ($kelola_master): ?>
                                <th class="px-6 py-3 text-center">Aksi</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        <?php if (empty($obat_list)): ?>
                            <tr><td colspan="<?= $kelola_master ? 7 : 6 ?>" class="px-6 py-8 text-center text-slate-500">Belum ada data obat.</td></tr>
                        <?php else: ?>
                            <?php foreach ($obat_list as $o): ?>
                                <?php
                                $stok_num   = (int) $o['STOK'];
                                $stok_badge = $stok_num === 0
                                    ? 'border-rose-200 bg-rose-50 text-rose-700'
                                    : ($stok_num <= 10 ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700');
                                ?>
                                <tr class="baris-obat hover:bg-slate-50" data-golongan="<?= e($o['NAMA_GOLONGAN']) ?>">
                                    <td class="whitespace-nowrap px-6 py-4 font-mono text-xs font-bold text-slate-600">OBT-<?= str_pad((string) $o['ID_OBAT'], 3, '0', STR_PAD_LEFT) ?></td>
                                    <td class="px-6 py-4 font-semibold text-slate-900"><?= e($o['NAMA_OBAT']) ?></td>
                                    <td class="px-6 py-4"><span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700"><?= e($o['NAMA_GOLONGAN']) ?></span></td>
                                    <td class="px-6 py-4 text-slate-600"><?= e($o['SATUAN']) ?></td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold <?= $stok_badge ?>">
                                            <?= $stok_num ?> <?= e($o['SATUAN']) ?>
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 font-medium text-slate-800"><?= rupiah($o['HARGA']) ?></td>
                                    <?php if ($kelola_master): ?>
                                        <td class="whitespace-nowrap px-6 py-4 text-center">
                                            <div class="inline-flex items-center gap-1.5">
                                                <button type="button" onclick='bukaModalObat(<?= e(json_encode($o)) ?>)'
                                                    class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100">
                                                    Edit
                                                </button>
                                                <form method="POST" class="inline" onsubmit="return confirm('Hapus obat <?= e($o['NAMA_OBAT']) ?>?');">
                                                    <input type="hidden" name="action" value="hapus_obat">
                                                    <input type="hidden" name="redirect_tab" value="obat">
                                                    <input type="hidden" name="id_obat" value="<?= (int) $o['ID_OBAT'] ?>">
                                                    <button type="submit"
                                                        class="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                                                        Hapus
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

    <?php elseif ($active_tab === 'golongan'): ?>
        <!-- =============================================================== -->
        <!-- TAB 3: DATA MASTER GOLONGAN OBAT                                -->
        <!-- =============================================================== -->
        <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-200 px-6 py-4">
                <h2 class="text-lg font-semibold text-slate-800">Daftar Golongan Obat</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                        <tr>
                            <th class="px-6 py-3 w-28">Kode</th>
                            <th class="px-6 py-3">Nama Golongan Obat</th>
                            <th class="px-6 py-3">Jumlah Jenis Obat</th>
                            <?php if ($kelola_master): ?>
                                <th class="px-6 py-3 text-center w-44">Aksi</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        <?php if (empty($golongan_list)): ?>
                            <tr><td colspan="<?= $kelola_master ? 4 : 3 ?>" class="px-6 py-8 text-center text-slate-500">Belum ada golongan obat.</td></tr>
                        <?php else: ?>
                            <?php foreach ($golongan_list as $g): ?>
                                <tr class="hover:bg-slate-50">
                                    <td class="px-6 py-4 font-mono text-xs font-bold text-slate-600">GOL-<?= str_pad((string) $g['ID_GOLONGAN'], 2, '0', STR_PAD_LEFT) ?></td>
                                    <td class="px-6 py-4 font-semibold text-slate-900"><?= e($g['NAMA_GOLONGAN']) ?></td>
                                    <td class="px-6 py-4 text-slate-600"><?= (int) $g['JUMLAH_JENIS_OBAT'] ?> jenis obat</td>
                                    <?php if ($kelola_master): ?>
                                        <td class="px-6 py-4 text-center">
                                            <div class="inline-flex items-center gap-1.5">
                                                <button type="button" onclick='bukaModalGolongan(<?= e(json_encode($g)) ?>)'
                                                    class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100">
                                                    Edit
                                                </button>
                                                <form method="POST" class="inline" onsubmit="return confirm('Hapus golongan <?= e($g['NAMA_GOLONGAN']) ?>?');">
                                                    <input type="hidden" name="action" value="hapus_golongan">
                                                    <input type="hidden" name="redirect_tab" value="golongan">
                                                    <input type="hidden" name="id_golongan" value="<?= (int) $g['ID_GOLONGAN'] ?>">
                                                    <button type="submit"
                                                        class="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100">
                                                        Hapus
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>

<!-- IFRAME TERSEMBUNYI UNTUK PRINT LANGSUNG DI TAB YANG SAMA -->
<iframe id="frameCetakResep" class="hidden" aria-hidden="true"></iframe>

<!-- ========================================================================= -->
<!-- MODAL POP-UP: PERINGATAN PEMBAYARAN PASIEN UMUM BELUM LUNAS               -->
<!-- ========================================================================= -->
<div id="modalBelumLunas" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/55 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
        <div class="flex items-start gap-3.5">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-600">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
                </svg>
            </div>
            <div class="min-w-0 flex-1">
                <h3 class="text-base font-bold text-slate-900">Pembayaran Pasien Belum Lunas</h3>
                <p class="mt-1 text-xs leading-relaxed text-slate-600">
                    Pasien terdaftar sebagai kategori <b>Pasien Umum</b> dan belum menyelesaikan pembayaran di sesi <b>Pembayaran / Kasir</b>. Instalasi Farmasi harus menunggu pembayaran dilunasi terlebih dahulu sebelum menyiapkan atau menyelesaikan resep ini.
                </p>
            </div>
        </div>

        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50/70 p-3.5 text-xs space-y-1.5">
            <div class="flex justify-between gap-2">
                <span class="text-slate-500">Kode Resep</span>
                <span id="bl_kode_resep" class="font-mono font-bold text-slate-900">#R-</span>
            </div>
            <div class="flex justify-between gap-2">
                <span class="text-slate-500">Nama Pasien</span>
                <span id="bl_nama_pasien" class="font-semibold text-slate-900">-</span>
            </div>
            <div class="flex justify-between gap-2">
                <span class="text-slate-500">No. Rekam Medis</span>
                <span id="bl_no_rm" class="font-mono font-semibold text-slate-800">-</span>
            </div>
            <div class="flex justify-between gap-2">
                <span class="text-slate-500">Status Kasir</span>
                <span class="rounded-full border border-rose-200 bg-rose-100 px-2 py-0.5 text-[11px] font-bold text-rose-700">
                    Belum Lunas
                </span>
            </div>
        </div>

        <div class="mt-5 flex flex-wrap justify-end gap-2">
            <button type="button" onclick="toggleModal('modalBelumLunas', 0)"
                class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                Mengerti &amp; Tutup
            </button>
            <a href="pembayaran.php"
                class="inline-flex items-center gap-1 rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800">
                Ke Sesi Pembayaran &rarr;
            </a>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 1: BUAT RESEP BARU (PENCARIAN PASIEN + PENGAMAN ANTI-RESEP GANDA)   -->
<!-- ========================================================================= -->
<div id="modalBuatResep" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <h3 class="text-lg font-bold text-slate-900">Buat Resep Obat Pasien</h3>
                <p class="text-xs text-teal-700">Cari kunjungan pasien yang sudah selesai diperiksa (1 kunjungan = 1 resep), lalu pilih obat &amp; aturan pakai.</p>
            </div>
            <button type="button" onclick="toggleModal('modalBuatResep', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <form method="POST" id="formBuatResep" onsubmit="return validasiFormResep(event)" class="space-y-4 text-sm">
            <input type="hidden" name="action" value="simpan_resep">
            <input type="hidden" name="id_kunjungan" id="r_id_kunjungan" value="">
            <input type="hidden" name="langsung_selesai" id="r_langsung_selesai" value="0">

            <div class="grid gap-3 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <label for="r_cari_kunjungan" class="mb-1 block text-xs font-semibold text-slate-700">
                        Cari Kunjungan Pasien (No. RM / NIK / Nama) <span class="text-rose-500">*</span>
                    </label>
                    <div class="flex gap-2">
                        <input type="text" id="r_cari_kunjungan" autocomplete="off"
                            onkeydown="if(event.key === 'Enter'){ event.preventDefault(); cariKunjunganResep(); }"
                            placeholder="Ketik No. RM (RM001), NIK, atau Nama lalu Enter..."
                            class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <button type="button" onclick="cariKunjunganResep()"
                            class="shrink-0 rounded-lg bg-slate-800 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-900">
                            Cari
                        </button>
                    </div>
                    <p class="mt-1 text-[11px] text-slate-400">Tekan <b>Enter</b> untuk menarik kunjungan pasien yang dituju secara otomatis.</p>
                </div>

                <div>
                    <label for="r_tanggal" class="mb-1 block text-xs font-semibold text-slate-700">
                        Tanggal Resep <span class="text-rose-500">*</span>
                    </label>
                    <input type="date" name="tanggal_resep" id="r_tanggal" value="<?= date('Y-m-d') ?>" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                </div>
            </div>

            <div id="pesanCariKunjungan" class="hidden rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700"></div>
            <div id="hasilCariKunjungan" class="hidden max-h-48 overflow-y-auto divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white shadow-sm"></div>

            <!-- KARTU KUNJUNGAN PASIEN TERPILIH -->
            <div id="kartuKunjunganTerpilih" class="hidden rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 text-xs">
                <div class="flex items-start justify-between gap-2">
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
                    <button type="button" onclick="resetPilihanKunjungan()"
                        class="shrink-0 rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-700 hover:bg-slate-100">
                        Ganti Pasien
                    </button>
                </div>
                <div id="rk_warning_existing" class="mt-2.5 hidden rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-medium text-amber-900"></div>
            </div>

            <!-- DAFTAR OBAT YANG DIRESEPKAN -->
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
                    <span class="text-slate-500">Status awal resep otomatis <b>Menunggu</b> (atau langsung <b>Selesai</b>).</span>
                    <div class="text-right">
                        <span class="text-slate-600">Estimasi Total Biaya Obat: </span>
                        <span id="estimasiTotalObat" class="text-sm font-bold text-teal-700">Rp 0</span>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap justify-end gap-2 pt-2">
                <button type="button" onclick="toggleModal('modalBuatResep', 0)"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                    Batal
                </button>
                <button type="submit" id="btnSimpanResepMenunggu" onclick="document.getElementById('r_langsung_selesai').value='0';"
                    class="rounded-lg border border-teal-700 bg-white px-4 py-2 text-xs font-semibold text-teal-700 hover:bg-teal-50 disabled:cursor-not-allowed disabled:opacity-50">
                    Simpan Resep (Menunggu)
                </button>
                <button type="submit" id="btnSimpanResepSelesai" onclick="document.getElementById('r_langsung_selesai').value='1';"
                    class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-50">
                    Simpan &amp; Selesai &rarr;
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 2: DETAIL & PENYIAPAN RESEP (STATUS OTOMATIS: DIPROSES -> SELESAI)  -->
<!-- ========================================================================= -->
<div id="modalDetailResep" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <div>
                <div class="flex items-center gap-2">
                    <h3 id="det_judul" class="text-lg font-bold text-slate-900">Rincian Resep</h3>
                    <span id="det_badge_status" class="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700">
                        Diproses
                    </span>
                </div>
                <p id="det_sub" class="mt-0.5 text-xs text-slate-500">-</p>
            </div>
            <button type="button" onclick="toggleModal('modalDetailResep', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>

        <div class="mb-4 rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs space-y-1">
            <div class="flex flex-wrap justify-between gap-2">
                <span id="det_pasien" class="font-bold text-slate-900">-</span>
                <span id="det_poli" class="rounded-full bg-teal-100 px-2.5 py-0.5 font-semibold text-teal-800">-</span>
            </div>
            <p class="text-slate-600"><b>Diagnosis:</b> <span id="det_diagnosis" class="text-slate-900">-</span></p>
        </div>

        <div class="overflow-x-auto rounded-xl border border-slate-200">
            <table class="w-full text-left text-xs">
                <thead class="border-b border-slate-200 bg-slate-100 uppercase text-slate-600">
                    <tr>
                        <th class="px-3.5 py-2.5">Nama Obat</th>
                        <th class="px-3.5 py-2.5 text-center">Jumlah</th>
                        <th class="px-3.5 py-2.5">Aturan Pakai</th>
                        <th class="px-3.5 py-2.5 text-right">Subtotal</th>
                        <th id="det_col_aksi" class="px-3.5 py-2.5 text-center">Hapus</th>
                    </tr>
                </thead>
                <tbody id="det_tbody" class="divide-y divide-slate-200"></tbody>
                <tfoot class="border-t border-slate-200 bg-slate-50 font-bold text-slate-900">
                    <tr>
                        <td colspan="3" class="px-3.5 py-2.5 text-right">Total Biaya Obat:</td>
                        <td id="det_total_biaya" class="px-3.5 py-2.5 text-right text-teal-700">Rp 0</td>
                        <td id="det_foot_aksi"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <!-- FORM TAMBAH ITEM OBAT SUSULAN (DIISI OLEH KOMPONEN PICKER TUNGGAL JS) -->
        <form method="POST" id="formTambahItemSusulan" onsubmit="return validasiFormSusulan(event)" class="mt-4 hidden rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs">
            <input type="hidden" name="action" value="tambah_detail_resep">
            <input type="hidden" name="id_resep" id="susulan_id_resep" value="0">
            <p class="mb-2 font-bold text-slate-700">+ Tambah Obat ke Resep Ini</p>
            <div id="pesanValidasiSusulan" class="mb-2 hidden rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[11px] text-rose-700"></div>
            <div id="slotPickerObatSusulan"></div>
        </form>

        <div class="mt-4 flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-3">
            <button type="button" onclick="toggleModal('modalDetailResep', 0)"
                class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                Tutup
            </button>
            <button type="button" id="btnPrintDariModal" onclick="cetakResepDariModal()"
                class="hidden inline-flex items-center gap-1.5 rounded-lg border border-blue-300 bg-blue-50 px-4 py-2 text-xs font-semibold text-blue-700 hover:bg-blue-100">
                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                Print Resep
            </button>
            <form method="POST" id="formSelesaikanDariModal" class="inline" onsubmit="return cekBisaSelesaiDariModal(event)">
                <input type="hidden" name="action" value="selesaikan_resep">
                <input type="hidden" name="id_resep" id="modal_selesai_id_resep" value="0">
                <button type="submit"
                    class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-800">
                    Selesai &amp; Serahkan Obat &rarr;
                </button>
            </form>
        </div>
    </div>
</div>

<?php if ($kelola_master): ?>
<!-- ========================================================================= -->
<!-- MODAL 3: FORM TAMBAH / EDIT MASTER OBAT (ADMINISTRATOR)                   -->
<!-- ========================================================================= -->
<div id="modalObat" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <h3 id="titleModalObat" class="text-lg font-bold text-slate-900">Tambah Data Obat</h3>
            <button type="button" onclick="toggleModal('modalObat', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_obat">
            <input type="hidden" name="redirect_tab" value="obat">
            <input type="hidden" name="id_obat" id="o_id" value="0">

            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Golongan Obat <span class="text-rose-500">*</span></label>
                <select name="id_golongan" id="o_golongan" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                    <option value="">-- Pilih Golongan --</option>
                    <?php foreach ($golongan_list as $g): ?>
                        <option value="<?= (int) $g['ID_GOLONGAN'] ?>"><?= e($g['NAMA_GOLONGAN']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Nama Obat <span class="text-rose-500">*</span></label>
                <input type="text" name="nama_obat" id="o_nama" required placeholder="Contoh: Paracetamol 500 mg"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Satuan <span class="text-rose-500">*</span></label>
                    <select name="satuan" id="o_satuan" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <?php foreach ($opsi_satuan as $s): ?>
                            <option value="<?= e($s) ?>"><?= e($s) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Stok <span class="text-rose-500">*</span></label>
                    <input type="number" name="stok" id="o_stok" min="0" value="0" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Harga (Rp) <span class="text-rose-500">*</span></label>
                    <input type="number" name="harga" id="o_harga" min="0" step="100" value="0" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="toggleModal('modalObat', 0)" class="rounded-lg border border-slate-300 px-4 py-2 font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white hover:bg-teal-800">Simpan Obat</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 4: FORM TAMBAH / EDIT GOLONGAN OBAT (ADMINISTRATOR)                 -->
<!-- ========================================================================= -->
<div id="modalGolongan" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <h3 id="titleModalGolongan" class="text-lg font-bold text-slate-900">Tambah Golongan Obat</h3>
            <button type="button" onclick="toggleModal('modalGolongan', 0)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_golongan">
            <input type="hidden" name="redirect_tab" value="golongan">
            <input type="hidden" name="id_golongan" id="g_id" value="0">

            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Nama Golongan Obat <span class="text-rose-500">*</span></label>
                <input type="text" name="nama_golongan" id="g_nama" required placeholder="Contoh: Analgesik / Antibiotik"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
            </div>
            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="toggleModal('modalGolongan', 0)" class="rounded-lg border border-slate-300 px-4 py-2 font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white hover:bg-teal-800">Simpan Golongan</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const dataKunjunganCari = <?= json_encode($kunjungan_cari_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const dataObat          = <?= json_encode($obat_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const dataResep         = <?= json_encode($resep_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const detailByResep     = <?= json_encode($detail_by_resep, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

let kunjunganTerpilihAktif = null;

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
// CETAK RESEP LANGSUNG DI TAB YANG SAMA (VIA HIDDEN IFRAME)
// =========================================================================
function cetakResepLangsung(idResep) {
    const frame = document.getElementById('frameCetakResep');
    if (!frame) return;

    frame.onload = () => {
        try {
            frame.contentWindow.focus();
            frame.contentWindow.print();
        } catch (err) {
            window.print();
        }
    };
    frame.src = `obat.php?print_resep=${encodeURIComponent(idResep)}&_t=${Date.now()}`;
}

function cetakResepDariModal() {
    const idResep = Number(document.getElementById('modal_selesai_id_resep')?.value || 0);
    if (idResep > 0) cetakResepLangsung(idResep);
}

// =========================================================================
// VALIDASI & POP-UP PEMBAYARAN PASIEN UMUM BELUM LUNAS
// =========================================================================
const isUmumBelumLunas = (r) => Boolean(r && r.IS_UMUM && !r.IS_LUNAS);

function tampilkanNotifBelumLunas(r) {
    document.getElementById('bl_kode_resep').textContent  = `#R${r.ID_RESEP}`;
    document.getElementById('bl_nama_pasien').textContent = r.NAMA_PASIEN || '-';
    document.getElementById('bl_no_rm').textContent       = r.NO_RM || '-';
    toggleModal('modalBelumLunas', 1);
}

function cekBisaSelesaiResep(e, idResep) {
    const r = dataResep.find(item => Number(item.ID_RESEP) === Number(idResep));
    if (isUmumBelumLunas(r)) {
        e.preventDefault();
        tampilkanNotifBelumLunas(r);
        return false;
    }
    return true;
}

const cekBisaSelesaiDariModal = (e) => cekBisaSelesaiResep(e, Number(document.getElementById('modal_selesai_id_resep')?.value || 0));

// =========================================================================
// PENCARIAN KUNJUNGAN PASIEN (NO. RM / NIK / NAMA) + PENGAMAN ANTI-GANDA
// =========================================================================
function setTombolSimpanResepAktif(aktif) {
    const b1 = document.getElementById('btnSimpanResepMenunggu');
    const b2 = document.getElementById('btnSimpanResepSelesai');
    if (b1) b1.disabled = !aktif;
    if (b2) b2.disabled = !aktif;
}

function bukaResepExistingDariModalBuat(idResep) {
    toggleModal('modalBuatResep', 0);
    bukaDetailResep(idResep);
}

function cariKunjunganResep() {
    const inputEl = document.getElementById('r_cari_kunjungan');
    const pesanEl = document.getElementById('pesanCariKunjungan');
    const hasilEl = document.getElementById('hasilCariKunjungan');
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

    const matches = dataKunjunganCari.filter(k =>
        String(k.NO_RM).toUpperCase().includes(kataUpper) ||
        String(k.NIK_PASIEN || '').includes(kata) ||
        String(k.NAMA_PASIEN).toLowerCase().includes(kataLower) ||
        String(k.NOMOR_ANTRIAN || '').toUpperCase() === kataUpper ||
        String(k.ID_KUNJUNGAN) === kata
    );

    if (matches.length === 0) {
        pesanEl.innerHTML = `Data kunjungan untuk <b>"${escapeHtml(kata)}"</b> tidak ditemukan. Pastikan pasien sudah didaftarkan di <a href="kunjungan.php" class="font-bold underline">Pendaftaran Poli</a>.`;
        pesanEl.classList.remove('hidden');
        return;
    }

    if (matches.length === 1) {
        pilihKunjunganResep(matches[0]);
        return;
    }

    hasilEl.innerHTML = matches.slice(0, 12).map(k => {
        const hasResep     = Boolean(k.EXISTING_RESEP_ID);
        const belumPeriksa = (String(k.STATUS_KUNJUNGAN || '') !== 'Selesai' || !String(k.DIAGNOSIS || '').trim());

        let badgeText = 'Siap Diresepkan';
        let badgeCls  = 'border-emerald-200 bg-emerald-50 text-emerald-700';
        if (hasResep) {
            badgeText = `Sudah ada #R${escapeHtml(k.EXISTING_RESEP_ID)} (${escapeHtml(k.EXISTING_RESEP_STATUS)})`;
            badgeCls  = 'border-amber-200 bg-amber-50 text-amber-700';
        } else if (belumPeriksa) {
            badgeText = 'Belum Diperiksa';
            badgeCls  = 'border-rose-200 bg-rose-50 text-rose-700';
        }

        return `
            <button type="button" onclick='pilihKunjunganResep(${JSON.stringify(k).replace(/'/g, "&#39;")})'
                class="flex w-full items-center justify-between gap-3 px-3.5 py-2.5 text-left hover:bg-teal-50">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-semibold text-slate-900">${escapeHtml(k.NAMA_PASIEN)}</span>
                        <span class="rounded bg-teal-50 px-1.5 py-0.5 font-mono text-[11px] font-bold text-teal-700">${escapeHtml(k.NO_RM)}</span>
                        ${k.NOMOR_ANTRIAN ? `<span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-600">${escapeHtml(k.NOMOR_ANTRIAN)}</span>` : ''}
                    </div>
                    <p class="mt-0.5 truncate text-[11px] text-slate-500">
                        ${escapeHtml(k.TANGGAL_KUNJUNGAN)} &bull; ${escapeHtml(k.NAMA_POLI)} (${escapeHtml(k.NAMA_DOKTER)}) &bull; Diagnosis: <b>${escapeHtml(k.DIAGNOSIS || 'Belum diisi')}</b>
                    </p>
                </div>
                <span class="shrink-0 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${badgeCls}">
                    ${badgeText}
                </span>
            </button>
        `;
    }).join('');
    hasilEl.classList.remove('hidden');
}

function pilihKunjunganResep(k) {
    kunjunganTerpilihAktif = k;
    document.getElementById('r_id_kunjungan').value   = k.ID_KUNJUNGAN;
    document.getElementById('r_cari_kunjungan').value = `${k.NO_RM} - ${k.NAMA_PASIEN}`;
    document.getElementById('hasilCariKunjungan').classList.add('hidden');
    document.getElementById('pesanCariKunjungan').classList.add('hidden');

    document.getElementById('rk_nama').textContent      = k.NAMA_PASIEN;
    document.getElementById('rk_rm').textContent        = k.NO_RM;
    document.getElementById('rk_id_badge').textContent  = `Kunjungan #${k.ID_KUNJUNGAN}${k.NOMOR_ANTRIAN ? ' • Antrean ' + k.NOMOR_ANTRIAN : ''}`;
    document.getElementById('rk_nik').textContent       = k.NIK_PASIEN || '-';
    document.getElementById('rk_poli').textContent      = `${k.NAMA_POLI} (${k.NAMA_DOKTER})`;
    document.getElementById('rk_tanggal').textContent   = k.TANGGAL_KUNJUNGAN;
    document.getElementById('rk_bayar').textContent     = k.JENIS_PEMBAYARAN;
    document.getElementById('rk_keluhan').textContent   = k.KELUHAN || '-';
    document.getElementById('rk_diagnosis').textContent = k.DIAGNOSIS || 'Belum tercatat';

    const warnEl       = document.getElementById('rk_warning_existing');
    const hasResep     = Boolean(k.EXISTING_RESEP_ID);
    const belumPeriksa = (String(k.STATUS_KUNJUNGAN || '') !== 'Selesai' || !String(k.DIAGNOSIS || '').trim());

    if (hasResep) {
        const idExisting = Number(k.EXISTING_RESEP_ID);
        warnEl.innerHTML = `
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span>Kunjungan ini sudah memiliki Resep <b>#R${idExisting}</b> (${escapeHtml(k.EXISTING_RESEP_STATUS)}). Sistem hanya mengizinkan <b>1 resep per kunjungan</b>.</span>
                <div class="flex items-center gap-1.5">
                    <button type="button" onclick="bukaResepExistingDariModalBuat(${idExisting})"
                        class="rounded-md bg-amber-700 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-amber-800">
                        Buka Resep #R${idExisting}
                    </button>
                    <a href="kunjungan.php" class="rounded-md border border-amber-400 bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-900 hover:bg-amber-100">
                        Ke Menu Kunjungan
                    </a>
                </div>
            </div>
        `;
        warnEl.classList.remove('hidden');
        setTombolSimpanResepAktif(false);
    } else if (belumPeriksa) {
        warnEl.innerHTML = `
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span>Pasien ini belum selesai diperiksa oleh dokter (diagnosis belum diisi). Selesaikan pemeriksaan di menu <b>Kunjungan</b> terlebih dahulu.</span>
                <a href="kunjungan.php" class="rounded-md bg-rose-700 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-rose-800">
                    Ke Menu Kunjungan &rarr;
                </a>
            </div>
        `;
        warnEl.classList.remove('hidden');
        setTombolSimpanResepAktif(false);
    } else {
        warnEl.classList.add('hidden');
        setTombolSimpanResepAktif(true);
    }

    document.getElementById('kartuKunjunganTerpilih').classList.remove('hidden');
}

function resetPilihanKunjungan() {
    kunjunganTerpilihAktif = null;
    document.getElementById('r_id_kunjungan').value   = '';
    document.getElementById('r_cari_kunjungan').value = '';
    document.getElementById('kartuKunjunganTerpilih').classList.add('hidden');
    document.getElementById('hasilCariKunjungan').classList.add('hidden');
    document.getElementById('pesanCariKunjungan').classList.add('hidden');
    setTombolSimpanResepAktif(true);
    document.getElementById('r_cari_kunjungan').focus();
}

// =========================================================================
// KOMPONEN PENCARIAN NAMA OBAT & SATUAN OTOMATIS (TUNGGAL UNTUK SEMUA FORM)
// =========================================================================
const ADDON_DEFAULT_CLS = 'addon-satuan-obat flex shrink-0 items-center border-l border-slate-200 bg-slate-100 px-2.5 text-[11px] font-semibold text-slate-600';
const ADDON_ACTIVE_CLS  = 'addon-satuan-obat flex shrink-0 items-center border-l border-teal-200 bg-teal-50 px-2.5 text-[11px] font-bold text-teal-800';
const INPUT_ACTIVE_CLS  = ['border-emerald-500', 'bg-emerald-50/40', 'font-semibold', 'text-slate-900'];

function buatMarkupPickerObat({ isArray = true } = {}) {
    const suffix   = isArray ? '[]' : '';
    const onInput  = isArray ? 'oninput="hitungEstimasiResep()"' : '';
    const aksiBtns = isArray
        ? `<button type="button" onclick="hapusBarisObat(this)" title="Hapus baris"
               class="rounded-lg border border-rose-200 bg-rose-50 px-2 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-100">&times;</button>`
        : `<button type="submit" title="Tambahkan ke resep"
               class="w-full rounded-lg bg-slate-800 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-slate-900">+</button>`;

    return `
        <div class="${isArray ? 'baris-item-obat rounded-lg border border-slate-200 bg-white p-2.5' : ''} obat-picker-row grid gap-2 sm:grid-cols-12 items-center">
            <div class="sm:col-span-5 relative obat-search-wrap">
                <input type="hidden" name="id_obat${suffix}" class="val-id-obat" value="">
                <div class="relative flex items-center">
                    <input type="text" autocomplete="off" placeholder="Ketik nama obat..."
                        onfocus="bukaHasilCariObat(this)"
                        oninput="filterHasilCariObat(this)"
                        onkeydown="handleKeyCariObat(event, this)"
                        class="inp-cari-obat w-full rounded-lg border border-slate-300 bg-white py-1.5 pl-2.5 pr-7 text-xs outline-none focus:border-teal-600">
                    <button type="button" onclick="resetPilihanObatBaris(this)" title="Hapus pilihan obat"
                        class="btn-clear-obat hidden absolute right-2 text-xs font-bold text-slate-400 hover:text-rose-600">&times;</button>
                </div>
                <div class="hasil-cari-obat hidden absolute left-0 right-0 z-30 mt-1 max-h-48 overflow-y-auto divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white shadow-lg"></div>
            </div>
            <div class="sm:col-span-3">
                <div class="flex items-stretch overflow-hidden rounded-lg border border-slate-300 bg-white focus-within:border-teal-600">
                    <input type="number" name="jumlah${suffix}" min="1" value="1" ${onInput} required placeholder="Jml"
                        class="inp-jumlah w-full min-w-0 border-0 bg-transparent px-2.5 py-1.5 text-xs font-semibold text-slate-800 outline-none">
                    <span class="${ADDON_DEFAULT_CLS}">Pcs</span>
                </div>
            </div>
            <div class="sm:col-span-3">
                <input type="text" name="aturan_pakai${suffix}" required placeholder="Aturan pakai (misal: 3x1 sesudah makan)"
                    class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs outline-none focus:border-teal-600">
            </div>
            <div class="sm:col-span-1 text-right">${aksiBtns}</div>
        </div>
    `;
}

function tutupSemuaDropdownObat(kecualiEl = null) {
    document.querySelectorAll('.hasil-cari-obat').forEach(el => {
        if (el !== kecualiEl) el.classList.add('hidden');
    });
}

document.addEventListener('click', (e) => {
    if (!e.target.closest('.obat-search-wrap')) tutupSemuaDropdownObat();
});

function renderDropdownObat(wrapEl, keyword = '') {
    const hasilEl = wrapEl.querySelector('.hasil-cari-obat');
    const kata    = keyword.trim().toLowerCase();

    const filtered = dataObat.filter(o => {
        if (!kata) return true;
        const kode = 'obt-' + String(o.ID_OBAT).padStart(3, '0');
        return (
            String(o.NAMA_OBAT).toLowerCase().includes(kata) ||
            String(o.NAMA_GOLONGAN || '').toLowerCase().includes(kata) ||
            kode.includes(kata)
        );
    });

    if (filtered.length === 0) {
        hasilEl.innerHTML = `<div class="px-3 py-2.5 text-xs text-slate-500">Obat <b>"${escapeHtml(keyword)}"</b> tidak ditemukan.</div>`;
    } else {
        hasilEl.innerHTML = filtered.slice(0, 20).map(o => {
            const stok    = Number(o.STOK || 0);
            const habis   = stok <= 0;
            const stokCls = habis
                ? 'border-rose-200 bg-rose-50 text-rose-700'
                : (stok <= 10 ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700');

            return `
                <button type="button" ${habis ? 'disabled' : ''}
                    onmousedown="event.preventDefault(); pilihObatDariDropdown(this, ${Number(o.ID_OBAT)})"
                    class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-xs ${habis ? 'cursor-not-allowed bg-slate-50 opacity-60' : 'hover:bg-teal-50'}">
                    <div class="min-w-0">
                        <p class="truncate font-semibold text-slate-900">${escapeHtml(o.NAMA_OBAT)}</p>
                        <p class="text-[11px] text-slate-500">${escapeHtml(o.NAMA_GOLONGAN || '-')} &bull; ${formatRupiah(o.HARGA)} / ${escapeHtml(o.SATUAN)}</p>
                    </div>
                    <span class="shrink-0 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${stokCls}">
                        ${habis ? 'Stok Habis' : `Stok: ${stok} ${escapeHtml(o.SATUAN)}`}
                    </span>
                </button>
            `;
        }).join('');
    }

    tutupSemuaDropdownObat(hasilEl);
    hasilEl.classList.remove('hidden');
}

function bukaHasilCariObat(inputEl) {
    const wrapEl     = inputEl.closest('.obat-search-wrap');
    const idTerpilih = wrapEl.querySelector('.val-id-obat').value;
    renderDropdownObat(wrapEl, idTerpilih ? '' : inputEl.value);
}

function setStateRowObat(rowEl, obat = null) {
    const wrapEl   = rowEl.querySelector('.obat-search-wrap');
    const hiddenId = wrapEl.querySelector('.val-id-obat');
    const inputEl  = wrapEl.querySelector('.inp-cari-obat');
    const clearBtn = wrapEl.querySelector('.btn-clear-obat');
    const addonEl  = rowEl.querySelector('.addon-satuan-obat');

    if (obat) {
        hiddenId.value = obat.ID_OBAT;
        inputEl.value  = obat.NAMA_OBAT;
        inputEl.classList.add(...INPUT_ACTIVE_CLS);
        clearBtn?.classList.remove('hidden');
        if (addonEl) {
            addonEl.textContent = obat.SATUAN || 'Pcs';
            addonEl.className   = ADDON_ACTIVE_CLS;
        }
    } else {
        hiddenId.value = '';
        inputEl.classList.remove(...INPUT_ACTIVE_CLS);
        clearBtn?.classList.add('hidden');
        if (addonEl) {
            addonEl.textContent = 'Pcs';
            addonEl.className   = ADDON_DEFAULT_CLS;
        }
    }
    hitungEstimasiResep();
}

function filterHasilCariObat(inputEl) {
    const wrapEl   = inputEl.closest('.obat-search-wrap');
    const hiddenId = wrapEl.querySelector('.val-id-obat');

    if (hiddenId.value) {
        const obatLama = dataObat.find(x => Number(x.ID_OBAT) === Number(hiddenId.value));
        if (!obatLama || inputEl.value.trim().toLowerCase() !== String(obatLama.NAMA_OBAT).toLowerCase()) {
            setStateRowObat(inputEl.closest('.obat-picker-row'), null);
        }
    }
    renderDropdownObat(wrapEl, inputEl.value);
}

function handleKeyCariObat(e, inputEl) {
    if (e.key === 'Escape') {
        tutupSemuaDropdownObat();
        return;
    }
    if (e.key === 'Enter') {
        e.preventDefault();
        const wrapEl  = inputEl.closest('.obat-search-wrap');
        const kata    = inputEl.value.trim().toLowerCase();
        const matches = dataObat.filter(o =>
            Number(o.STOK || 0) > 0 && (
                String(o.NAMA_OBAT).toLowerCase().includes(kata) ||
                ('obt-' + String(o.ID_OBAT).padStart(3, '0')).includes(kata)
            )
        );
        const exact = matches.find(o => String(o.NAMA_OBAT).toLowerCase() === kata);
        if (exact) {
            pilihObatPadaRow(wrapEl.closest('.obat-picker-row'), exact);
        } else if (matches.length === 1) {
            pilihObatPadaRow(wrapEl.closest('.obat-picker-row'), matches[0]);
        } else {
            renderDropdownObat(wrapEl, inputEl.value);
        }
    }
}

function pilihObatDariDropdown(btnEl, idObat) {
    const rowEl = btnEl.closest('.obat-picker-row');
    const obat  = dataObat.find(o => Number(o.ID_OBAT) === Number(idObat));
    if (rowEl && obat) pilihObatPadaRow(rowEl, obat);
}

function pilihObatPadaRow(rowEl, obat) {
    setStateRowObat(rowEl, obat);
    rowEl.querySelector('.hasil-cari-obat')?.classList.add('hidden');

    const jmlEl = rowEl.querySelector('.inp-jumlah');
    if (jmlEl) {
        jmlEl.max = Number(obat.STOK || 1);
        if (!jmlEl.value || Number(jmlEl.value) < 1) jmlEl.value = 1;
        jmlEl.focus();
        jmlEl.select();
    }

    document.getElementById('pesanValidasiObat')?.classList.add('hidden');
    document.getElementById('pesanValidasiSusulan')?.classList.add('hidden');
}

function resetPilihanObatBaris(btnEl) {
    const rowEl   = btnEl.closest('.obat-picker-row');
    const inputEl = rowEl.querySelector('.inp-cari-obat');
    inputEl.value = '';
    setStateRowObat(rowEl, null);
    inputEl.focus();
    renderDropdownObat(rowEl.querySelector('.obat-search-wrap'), '');
}

function tambahBarisObat() {
    const container = document.getElementById('containerBarisObat');
    container.insertAdjacentHTML('beforeend', buatMarkupPickerObat({ isArray: true }));
    hitungEstimasiResep();
}

function hapusBarisObat(btn) {
    const container = document.getElementById('containerBarisObat');
    if (container.children.length > 1) {
        btn.closest('.baris-item-obat').remove();
        hitungEstimasiResep();
    }
}

function hitungEstimasiResep() {
    let total = 0;
    document.querySelectorAll('.baris-item-obat').forEach(row => {
        const idObat = Number(row.querySelector('.val-id-obat')?.value || 0);
        const jml    = Number(row.querySelector('.inp-jumlah')?.value || 0);
        if (idObat > 0 && jml > 0) {
            const obat = dataObat.find(o => Number(o.ID_OBAT) === idObat);
            if (obat) total += Number(obat.HARGA || 0) * jml;
        }
    });
    const elTotal = document.getElementById('estimasiTotalObat');
    if (elTotal) elTotal.textContent = formatRupiah(total);
}

function validasiPickerDalamContainer(containerEl, pesanEl, teksPesan) {
    for (const row of containerEl.querySelectorAll('.obat-picker-row')) {
        if (!row.querySelector('.val-id-obat')?.value) {
            pesanEl.textContent = teksPesan;
            pesanEl.classList.remove('hidden');
            const inp = row.querySelector('.inp-cari-obat');
            inp?.focus();
            if (inp) bukaHasilCariObat(inp);
            return false;
        }
    }
    return true;
}

function validasiFormResep(e) {
    if (!document.getElementById('r_id_kunjungan').value) {
        e.preventDefault();
        const pesanEl = document.getElementById('pesanCariKunjungan');
        pesanEl.textContent = 'Kunjungan pasien belum dipilih. Cari No. RM, NIK, atau Nama pasien lalu tekan Enter.';
        pesanEl.classList.remove('hidden');
        document.getElementById('r_cari_kunjungan').focus();
        return false;
    }

    if (kunjunganTerpilihAktif) {
        if (kunjunganTerpilihAktif.EXISTING_RESEP_ID) {
            e.preventDefault();
            return false;
        }
        if (String(kunjunganTerpilihAktif.STATUS_KUNJUNGAN || '') !== 'Selesai' || !String(kunjunganTerpilihAktif.DIAGNOSIS || '').trim()) {
            e.preventDefault();
            return false;
        }
    }

    const ok = validasiPickerDalamContainer(
        document.getElementById('containerBarisObat'),
        document.getElementById('pesanValidasiObat'),
        'Silakan ketik dan pilih nama obat dari daftar pencarian terlebih dahulu.'
    );
    if (!ok) e.preventDefault();
    return ok;
}

function validasiFormSusulan(e) {
    const ok = validasiPickerDalamContainer(
        document.getElementById('formTambahItemSusulan'),
        document.getElementById('pesanValidasiSusulan'),
        'Silakan ketik dan pilih nama obat dari daftar pencarian terlebih dahulu.'
    );
    if (!ok) e.preventDefault();
    return ok;
}

function bukaModalBuatResep(idKunjunganPreselect = 0) {
    document.getElementById('r_tanggal').value          = new Date().toISOString().slice(0, 10);
    document.getElementById('r_langsung_selesai').value = '0';
    document.getElementById('pesanValidasiObat').classList.add('hidden');
    document.getElementById('containerBarisObat').innerHTML = '';
    tambahBarisObat();

    toggleModal('modalBuatResep', 1);

    if (idKunjunganPreselect > 0) {
        const target = dataKunjunganCari.find(item => Number(item.ID_KUNJUNGAN) === Number(idKunjunganPreselect));
        if (target) {
            pilihKunjunganResep(target);
            return;
        }
    }
    resetPilihanKunjungan();
}

// =========================================================================
// DETAIL & PENYIAPAN RESEP (CEK LUNAS UMUM + OTOMATIS: MENUNGGU -> DIPROSES)
// =========================================================================
function perbaruiStatistikResep() {
    const countBy = (st) => dataResep.filter(x => x.STATUS_RESEP === st).length;
    document.getElementById('stat_resep_menunggu').textContent = countBy('Menunggu');
    document.getElementById('stat_resep_diproses').textContent = countBy('Diproses');
    document.getElementById('stat_resep_selesai').textContent  = countBy('Selesai');
}

function bukaDetailResep(idResep) {
    const r = dataResep.find(item => Number(item.ID_RESEP) === Number(idResep));
    if (!r) return;

    if (r.STATUS_RESEP !== 'Selesai' && isUmumBelumLunas(r)) {
        tampilkanNotifBelumLunas(r);
        return;
    }

    if (r.STATUS_RESEP === 'Menunggu') {
        r.STATUS_RESEP = 'Diproses';

        const rowEl   = document.getElementById(`row-resep-${idResep}`);
        const badgeEl = document.getElementById(`badge-resep-${idResep}`);
        if (rowEl) rowEl.dataset.status = 'Diproses';
        if (badgeEl) {
            badgeEl.textContent = 'Diproses';
            badgeEl.className   = 'rounded-full border px-2.5 py-0.5 text-xs font-medium border-amber-200 bg-amber-50 text-amber-700';
        }
        perbaruiStatistikResep();

        fetch('obat.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'mulai_proses_resep', id_resep: String(idResep) }).toString()
        }).catch(() => {});
    }

    const isDone   = r.STATUS_RESEP === 'Selesai';
    const badgeDet = document.getElementById('det_badge_status');
    badgeDet.textContent = r.STATUS_RESEP;
    badgeDet.className   = isDone
        ? 'rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700'
        : 'rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700';

    document.getElementById('det_judul').textContent     = `Rincian Resep #R${idResep}`;
    document.getElementById('det_sub').textContent       = `Tanggal Resep: ${r.TANGGAL_RESEP} • Jenis Pasien: ${r.JENIS_PEMBAYARAN} (${r.STATUS_BAYAR_LABEL})`;
    document.getElementById('det_pasien').textContent    = `${r.NO_RM} - ${r.NAMA_PASIEN}`;
    document.getElementById('det_poli').textContent      = `${r.NAMA_POLI} • ${r.NAMA_DOKTER}`;
    document.getElementById('det_diagnosis').textContent = r.DIAGNOSIS || '-';

    document.getElementById('susulan_id_resep').value       = idResep;
    document.getElementById('modal_selesai_id_resep').value = idResep;

    const formSusulan = document.getElementById('formTambahItemSusulan');
    formSusulan.classList.toggle('hidden', isDone);
    document.getElementById('pesanValidasiSusulan').classList.add('hidden');
    if (!isDone) {
        document.getElementById('slotPickerObatSusulan').innerHTML = buatMarkupPickerObat({ isArray: false });
    }

    document.getElementById('btnPrintDariModal').classList.toggle('hidden', !isDone);
    document.getElementById('formSelesaikanDariModal').classList.toggle('hidden', isDone);
    document.getElementById('det_col_aksi').classList.toggle('hidden', isDone);
    document.getElementById('det_foot_aksi').classList.toggle('hidden', isDone);

    const items = detailByResep[idResep] || [];
    let total   = 0;
    document.getElementById('det_tbody').innerHTML = items.length ? items.map(it => {
        total += Number(it.SUBTOTAL || 0);
        return `
            <tr>
                <td class="px-3.5 py-2.5 font-semibold text-slate-900">${escapeHtml(it.NAMA_OBAT)}</td>
                <td class="px-3.5 py-2.5 text-center">${escapeHtml(it.JUMLAH)} ${escapeHtml(it.SATUAN)}</td>
                <td class="px-3.5 py-2.5 text-slate-700">${escapeHtml(it.ATURAN_PAKAI)}</td>
                <td class="px-3.5 py-2.5 text-right font-medium text-slate-800">${formatRupiah(it.SUBTOTAL)}</td>
                <td class="px-3.5 py-2.5 text-center ${isDone ? 'hidden' : ''}">
                    <form method="POST" class="inline" onsubmit="return confirm('Hapus obat ini dari resep? Stok akan kembali otomatis.');">
                        <input type="hidden" name="action" value="hapus_detail_resep">
                        <input type="hidden" name="id_resep" value="${idResep}">
                        <input type="hidden" name="id_resep_detail" value="${it.ID_RESEP_DETAIL}">
                        <button type="submit" class="rounded border border-rose-200 bg-rose-50 px-2 py-0.5 text-[11px] font-bold text-rose-700 hover:bg-rose-100">&times;</button>
                    </form>
                </td>
            </tr>
        `;
    }).join('') : '<tr><td colspan="5" class="px-3.5 py-4 text-center text-slate-500">Belum ada item obat pada resep ini.</td></tr>';

    document.getElementById('det_total_biaya').textContent = formatRupiah(total);
    toggleModal('modalDetailResep', 1);
}

// =========================================================================
// FILTER TABEL & MODAL MASTER DATA
// =========================================================================
function filterTabelResep() {
    const kata   = document.getElementById('cariTabelResep').value.toLowerCase();
    const status = document.getElementById('filterStatusResep').value;
    document.querySelectorAll('.baris-resep').forEach(tr => {
        const okKata   = tr.textContent.toLowerCase().includes(kata);
        const okStatus = !status || tr.dataset.status === status;
        tr.style.display = (okKata && okStatus) ? '' : 'none';
    });
}

function filterTabelObat() {
    const kata = document.getElementById('cariTabelObat').value.toLowerCase();
    const gol  = document.getElementById('filterGolonganObat').value;
    document.querySelectorAll('.baris-obat').forEach(tr => {
        const okKata = tr.textContent.toLowerCase().includes(kata);
        const okGol  = !gol || tr.dataset.golongan === gol;
        tr.style.display = (okKata && okGol) ? '' : 'none';
    });
}

function bukaModalObat(o = null) {
    document.getElementById('titleModalObat').textContent = o ? 'Edit Data Obat' : 'Tambah Data Obat';
    document.getElementById('o_id').value       = o ? o.ID_OBAT : 0;
    document.getElementById('o_golongan').value = o ? o.ID_GOLONGAN : '';
    document.getElementById('o_nama').value     = o ? o.NAMA_OBAT : '';
    document.getElementById('o_satuan').value   = o ? o.SATUAN : 'Tablet';
    document.getElementById('o_stok').value     = o ? o.STOK : 0;
    document.getElementById('o_harga').value    = o ? o.HARGA : 0;
    toggleModal('modalObat', 1);
}

function bukaModalGolongan(g = null) {
    document.getElementById('titleModalGolongan').textContent = g ? 'Edit Golongan Obat' : 'Tambah Golongan Obat';
    document.getElementById('g_id').value   = g ? g.ID_GOLONGAN : 0;
    document.getElementById('g_nama').value = g ? g.NAMA_GOLONGAN : '';
    toggleModal('modalGolongan', 1);
}

<?php if ($active_tab === 'resep' && $preselect_kunjungan > 0): ?>
bukaModalBuatResep(<?= $preselect_kunjungan ?>);
<?php elseif ($active_tab === 'resep' && $auto_open_resep > 0): ?>
bukaDetailResep(<?= $auto_open_resep ?>);
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>