<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/auth.php';
require_role(['kasir']);

date_default_timezone_set('Asia/Makassar');

$conn = $conn ?? ($koneksi ?? null);
if (!$conn) {
    die('Koneksi database tidak ditemukan.');
}

if (!function_exists('e')) {
    function e($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

function formatRupiah($angka): string {
    return 'Rp ' . number_format((float) $angka, 0, ',', '.');
}

/**
 * Sinkronisasi otomatis kunjungan BPJS ke tabel pembayaran (Rp 0, Lunas)
 * agar data laporan keuangan dan transaksi selalu real-time (Umum + BPJS).
 */
function sinkron_bpjs_otomatis($conn): void {
    try {
        $akun = (int) (
            $_SESSION['id_akun']
            ?? $_SESSION['ID_AKUN']
            ?? $_SESSION['user']['id_akun']
            ?? $_SESSION['user']['ID_AKUN']
            ?? $_SESSION['id_user']
            ?? 0
        );
        if ($akun <= 0) {
            $res_ak = @mysqli_query($conn, 'SELECT ID_AKUN FROM akun ORDER BY ID_AKUN ASC LIMIT 1');
            if ($res_ak && ($row_ak = mysqli_fetch_assoc($res_ak))) {
                $akun = (int) $row_ak['ID_AKUN'];
            }
        }

        @mysqli_query($conn, "
            UPDATE pembayaran pb
            JOIN kunjungan k ON k.ID_KUNJUNGAN = pb.ID_KUNJUNGAN
            SET pb.BIAYA_PERIKSA = 0,
                pb.BIAYA_OBAT = 0,
                pb.TOTAL_BIAYA = 0,
                pb.METODE_BAYAR = 'BPJS',
                pb.STATUS_BAYAR = 'Lunas'
            WHERE UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, ''))) = 'BPJS'
              AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
              AND COALESCE(pb.STATUS_BAYAR, '') <> 'Lunas'
        ");

        $stmt = mysqli_prepare($conn, "
            INSERT INTO pembayaran
            (ID_AKUN, ID_KUNJUNGAN, TANGGAL_BAYAR, BIAYA_PERIKSA,
             BIAYA_OBAT, TOTAL_BIAYA, METODE_BAYAR, STATUS_BAYAR)
            SELECT NULLIF(?, 0),
                   k.ID_KUNJUNGAN,
                   COALESCE(DATE(k.TANGGAL_KUNJUNGAN), CURDATE()),
                   0, 0, 0, 'BPJS', 'Lunas'
            FROM kunjungan k
            WHERE UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, ''))) = 'BPJS'
              AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
              AND NOT EXISTS (
                  SELECT 1 FROM pembayaran pb WHERE pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN
              )
        ");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $akun);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    } catch (Throwable $e) {
        error_log('Sinkron BPJS di laporan: ' . $e->getMessage());
    }
}

sinkron_bpjs_otomatis($conn);

$page_title = 'Laporan';
$petugas    = $_SESSION['nama_akun'] ?? $_SESSION['nama'] ?? 'Petugas Administrasi';

// =========================================================================
// VALIDASI FILTER TANGGAL & KATEGORI pasien
// =========================================================================
$tanggal_awal  = trim((string) ($_GET['tanggal_awal'] ?? date('Y-m-01')));
$tanggal_akhir = trim((string) ($_GET['tanggal_akhir'] ?? date('Y-m-d')));
$jenis_bayar   = trim((string) ($_GET['jenis_bayar'] ?? 'Semua'));

if (!in_array($jenis_bayar, ['Semua', 'Umum', 'BPJS'], true)) {
    $jenis_bayar = 'Semua';
}

$awal  = DateTime::createFromFormat('Y-m-d', $tanggal_awal);
$akhir = DateTime::createFromFormat('Y-m-d', $tanggal_akhir);

if (
    !$awal || !$akhir ||
    $awal->format('Y-m-d') !== $tanggal_awal ||
    $akhir->format('Y-m-d') !== $tanggal_akhir ||
    $tanggal_awal > $tanggal_akhir
) {
    $tanggal_awal  = date('Y-m-01');
    $tanggal_akhir = date('Y-m-d');
}

$filter_jenis_sql = '';
if ($jenis_bayar === 'Umum') {
    $filter_jenis_sql = " AND UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) <> 'BPJS'";
} elseif ($jenis_bayar === 'BPJS') {
    $filter_jenis_sql = " AND UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) = 'BPJS'";
}

// =========================================================================
// 1. RINGKASAN EKSEKUTIF (kunjungan, TAGIHAN TERTUNDA, TRANSAKSI & PENDAPATAN)
// =========================================================================
$sql_ringkasan_kunjungan = "
    SELECT
        COUNT(*) AS total_kunjungan,
        COALESCE(SUM(UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) <> 'BPJS'), 0) AS kunjungan_umum,
        COALESCE(SUM(UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) = 'BPJS'), 0) AS kunjungan_bpjs,
        COALESCE(SUM(UPPER(TRIM(COALESCE(k.STATUS_KUNJUNGAN, ''))) = 'SELESAI'), 0) AS kunjungan_selesai,
        COALESCE(SUM(
            UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) <> 'BPJS'
            AND NOT EXISTS (
                SELECT 1 FROM pembayaran pb
                WHERE pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN AND pb.STATUS_BAYAR = 'Lunas'
            )
        ), 0) AS menunggu_bayar
    FROM kunjungan k
    WHERE DATE(k.TANGGAL_KUNJUNGAN) BETWEEN ? AND ?
      AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
      {$filter_jenis_sql}
";
$stmt = $conn->prepare($sql_ringkasan_kunjungan);
$stmt->bind_param('ss', $tanggal_awal, $tanggal_akhir);
$stmt->execute();
$stat_kunjungan = $stmt->get_result()->fetch_assoc();
$stmt->close();

$sql_ringkasan_bayar = "
    SELECT
        COUNT(*) AS transaksi_lunas,
        COALESCE(SUM(UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) <> 'BPJS'), 0) AS transaksi_umum,
        COALESCE(SUM(UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) = 'BPJS'), 0) AS transaksi_bpjs,
        COALESCE(SUM(b.BIAYA_PERIKSA), 0) AS pendapatan_periksa,
        COALESCE(SUM(b.BIAYA_OBAT), 0) AS pendapatan_obat,
        COALESCE(SUM(b.TOTAL_BIAYA), 0) AS pendapatan_total
    FROM pembayaran b
    JOIN kunjungan k ON k.ID_KUNJUNGAN = b.ID_KUNJUNGAN
    WHERE DATE(b.TANGGAL_BAYAR) BETWEEN ? AND ?
      AND b.STATUS_BAYAR = 'Lunas'
      AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
      {$filter_jenis_sql}
";
$stmt = $conn->prepare($sql_ringkasan_bayar);
$stmt->bind_param('ss', $tanggal_awal, $tanggal_akhir);
$stmt->execute();
$stat_bayar = $stmt->get_result()->fetch_assoc();
$stmt->close();

// =========================================================================
// 2. DATA kunjungan pasien (TERINTEGRASI STATUS resep & STATUS pembayaran)
// =========================================================================
$sql_kunjungan = "
    SELECT k.ID_KUNJUNGAN, k.TANGGAL_KUNJUNGAN, k.NO_RM,
           p.NAMA_PASIEN, d.NAMA_DOKTER, po.NAMA_POLI,
           a.NOMOR_ANTRIAN, k.DIAGNOSIS, k.JENIS_PEMBAYARAN, k.STATUS_KUNJUNGAN,
           (
               SELECT COUNT(*)
               FROM resep r
               WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                 AND COALESCE(r.STATUS_RESEP, '') <> 'Dibatalkan'
           ) AS JUMLAH_RESEP,
           (
               SELECT pb.STATUS_BAYAR
               FROM pembayaran pb
               WHERE pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN
               ORDER BY (pb.STATUS_BAYAR = 'Lunas') DESC, pb.ID_PEMBAYARAN DESC
               LIMIT 1
           ) AS STATUS_BAYAR
    FROM kunjungan k
    JOIN pasien p ON p.NO_RM = k.NO_RM
    JOIN dokter d ON d.ID_DOKTER = k.ID_DOKTER
    LEFT JOIN poli po ON po.ID_POLI = d.ID_POLI
    LEFT JOIN antrian a ON a.ID_ANTRIAN = k.ID_ANTRIAN
    WHERE DATE(k.TANGGAL_KUNJUNGAN) BETWEEN ? AND ?
      AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
      {$filter_jenis_sql}
    ORDER BY k.TANGGAL_KUNJUNGAN DESC, k.ID_KUNJUNGAN DESC
";
$stmt = $conn->prepare($sql_kunjungan);
$stmt->bind_param('ss', $tanggal_awal, $tanggal_akhir);
$stmt->execute();
$data_kunjungan = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// =========================================================================
// 3. DATA pembayaran LUNAS (UMUM & BPJS OTOMATIS)
// =========================================================================
$sql_pembayaran = "
    SELECT b.ID_PEMBAYARAN, b.TANGGAL_BAYAR, b.METODE_BAYAR,
           b.BIAYA_PERIKSA, b.BIAYA_OBAT, b.TOTAL_BIAYA,
           b.STATUS_BAYAR, k.NO_RM, k.JENIS_PEMBAYARAN,
           p.NAMA_PASIEN, po.NAMA_POLI
    FROM pembayaran b
    JOIN kunjungan k ON k.ID_KUNJUNGAN = b.ID_KUNJUNGAN
    JOIN pasien p ON p.NO_RM = k.NO_RM
    JOIN dokter d ON d.ID_DOKTER = k.ID_DOKTER
    LEFT JOIN poli po ON po.ID_POLI = d.ID_POLI
    WHERE DATE(b.TANGGAL_BAYAR) BETWEEN ? AND ?
      AND b.STATUS_BAYAR = 'Lunas'
      AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
      {$filter_jenis_sql}
    ORDER BY b.TANGGAL_BAYAR DESC, b.ID_PEMBAYARAN DESC
";
$stmt = $conn->prepare($sql_pembayaran);
$stmt->bind_param('ss', $tanggal_awal, $tanggal_akhir);
$stmt->execute();
$data_pembayaran = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// =========================================================================
// 4. REKAPITULASI PENGGUNAAN obat & resep AKTIF
// =========================================================================
$sql_obat_rekap = "
    SELECT
        o.ID_OBAT,
        o.NAMA_OBAT,
        o.SATUAN,
        o.HARGA,
        o.STOK AS SISA_STOK,
        COALESCE(SUM(rd.JUMLAH), 0) AS TOTAL_KELUAR,
        COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) <> 'BPJS' THEN rd.JUMLAH ELSE 0 END), 0) AS KELUAR_UMUM,
        COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) = 'BPJS' THEN rd.JUMLAH ELSE 0 END), 0) AS KELUAR_BPJS,
        COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) <> 'BPJS' THEN (rd.JUMLAH * o.HARGA) ELSE 0 END), 0) AS NILAI_OBAT_UMUM
    FROM resep r
    JOIN kunjungan k ON k.ID_KUNJUNGAN = r.ID_KUNJUNGAN
    JOIN resep_detail rd ON rd.ID_RESEP = r.ID_RESEP
    JOIN obat o ON o.ID_OBAT = rd.ID_OBAT
    WHERE DATE(k.TANGGAL_KUNJUNGAN) BETWEEN ? AND ?
      AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
      AND COALESCE(r.STATUS_RESEP, '') <> 'Dibatalkan'
      {$filter_jenis_sql}
    GROUP BY o.ID_OBAT, o.NAMA_OBAT, o.SATUAN, o.HARGA, o.STOK
    ORDER BY TOTAL_KELUAR DESC, o.NAMA_OBAT ASC
";
$stmt = $conn->prepare($sql_obat_rekap);
$stmt->bind_param('ss', $tanggal_awal, $tanggal_akhir);
$stmt->execute();
$data_obat_rekap = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// =========================================================================
// EXPORT EXCEL (.XLS)
// =========================================================================
if (isset($_GET['export'])) {
    $label_kat = strtolower($jenis_bayar);
    $nama_file = "Laporan_Klinik_{$label_kat}_{$tanggal_awal}_sd_{$tanggal_akhir}.xls";

    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nama_file . '"');
    header('Cache-Control: max-age=0');

    echo "\xEF\xBB\xBF";
    ?>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <style>
            body { font-family: Arial, sans-serif; font-size: 11pt; }
            table { border-collapse: collapse; width: 100%; margin-bottom: 18px; }
            th, td { border: 1px solid #334155; padding: 6px 8px; }
            th { background: #e2e8f0; font-weight: bold; text-align: left; }
            .judul-sek { background: #0f766e; color: #ffffff; font-weight: bold; text-align: center; }
            .num { text-align: right; }
            .ctr { text-align: center; }
            .tot { background: #f1f5f9; font-weight: bold; }
        </style>
    </head>
    <body>
        <h2 style="margin-bottom:2px;">KLINIK SEHAT SENTOSA</h2>
        <p style="margin-top:0;color:#475569;">Jl. Kesehatan Utama No. 10, Banjarmasin &bull; Telp. (0511) 325-8890</p>
        <h3 style="margin-bottom:4px;">LAPORAN TERPADU PELAYANAN &amp; KEUANGAN KLINIK</h3>
        <p style="margin-top:0;">
            Periode: <b><?= e($tanggal_awal) ?></b> s.d. <b><?= e($tanggal_akhir) ?></b> |
            Kategori pasien: <b><?= e($jenis_bayar) ?></b> |
            Dicetak oleh: <b><?= e($petugas) ?></b>
        </p>

        <table>
            <tr><th colspan="2" class="judul-sek">I. RINGKASAN PELAYANAN &amp; KEUANGAN</th></tr>
            <tr><td>Total kunjungan Aktif</td><td class="num"><?= (int) $stat_kunjungan['total_kunjungan'] ?> (Umum: <?= (int) $stat_kunjungan['kunjungan_umum'] ?>, BPJS: <?= (int) $stat_kunjungan['kunjungan_bpjs'] ?>)</td></tr>
            <tr><td>kunjungan Selesai Diperiksa</td><td class="num"><?= (int) $stat_kunjungan['kunjungan_selesai'] ?></td></tr>
            <tr><td>Tagihan Umum Menunggu pembayaran</td><td class="num"><?= (int) $stat_kunjungan['menunggu_bayar'] ?></td></tr>
            <tr><td>Total Transaksi Lunas (Umum + BPJS Otomatis)</td><td class="num"><?= (int) $stat_bayar['transaksi_lunas'] ?> (Umum: <?= (int) $stat_bayar['transaksi_umum'] ?>, BPJS: <?= (int) $stat_bayar['transaksi_bpjs'] ?>)</td></tr>
            <tr><td>Total Pendapatan Jasa Pemeriksaan</td><td class="num"><?= (float) $stat_bayar['pendapatan_periksa'] ?></td></tr>
            <tr><td>Total Pendapatan obat &amp; resep</td><td class="num"><?= (float) $stat_bayar['pendapatan_obat'] ?></td></tr>
            <tr class="tot"><td>Total Pendapatan Lunas</td><td class="num"><?= (float) $stat_bayar['pendapatan_total'] ?></td></tr>
        </table>

        <table>
            <tr><th colspan="10" class="judul-sek">II. LAPORAN kunjungan pasien</th></tr>
            <tr>
                <th class="ctr">No.</th>
                <th>Tanggal</th>
                <th>No. RM</th>
                <th>Nama pasien</th>
                <th>poli</th>
                <th>dokter</th>
                <th>Diagnosis</th>
                <th class="ctr">resep Aktif</th>
                <th class="ctr">Kategori</th>
                <th class="ctr">Status Periksa / Bayar</th>
            </tr>
            <?php if ($data_kunjungan): ?>
                <?php foreach ($data_kunjungan as $i => $r):
                    $st_bayar = $r['STATUS_BAYAR'] ?: (strtoupper(trim((string) $r['JENIS_PEMBAYARAN'])) === 'BPJS' ? 'Lunas' : 'Belum Lunas');
                ?>
                <tr>
                    <td class="ctr"><?= $i + 1 ?></td>
                    <td><?= e($r['TANGGAL_KUNJUNGAN']) ?></td>
                    <td><?= e($r['NO_RM']) ?></td>
                    <td><?= e($r['NAMA_PASIEN']) ?></td>
                    <td><?= e($r['NAMA_POLI'] ?? '-') ?></td>
                    <td><?= e($r['NAMA_DOKTER']) ?></td>
                    <td><?= e($r['DIAGNOSIS'] ?: '-') ?></td>
                    <td class="ctr"><?= (int) $r['JUMLAH_RESEP'] ?> resep</td>
                    <td class="ctr"><?= e($r['JENIS_PEMBAYARAN']) ?></td>
                    <td class="ctr"><?= e($r['STATUS_KUNJUNGAN']) ?> / <?= e($st_bayar) ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="10" class="ctr">Tidak ada data kunjungan pada periode ini.</td></tr>
            <?php endif; ?>
        </table>

        <table>
            <tr><th colspan="10" class="judul-sek">III. LAPORAN pembayaran LUNAS (UMUM &amp; BPJS OTOMATIS)</th></tr>
            <tr>
                <th class="ctr">No.</th>
                <th>ID Transaksi</th>
                <th>Tanggal Bayar</th>
                <th>No. RM</th>
                <th>Nama pasien</th>
                <th>poli</th>
                <th class="ctr">Metode Bayar</th>
                <th class="num">Biaya Periksa</th>
                <th class="num">Biaya obat</th>
                <th class="num">Total Bayar</th>
            </tr>
            <?php if ($data_pembayaran): ?>
                <?php foreach ($data_pembayaran as $i => $r): ?>
                <tr>
                    <td class="ctr"><?= $i + 1 ?></td>
                    <td>#P<?= (int) $r['ID_PEMBAYARAN'] ?></td>
                    <td><?= e($r['TANGGAL_BAYAR']) ?></td>
                    <td><?= e($r['NO_RM']) ?></td>
                    <td><?= e($r['NAMA_PASIEN']) ?></td>
                    <td><?= e($r['NAMA_POLI'] ?? '-') ?></td>
                    <td class="ctr"><?= e($r['METODE_BAYAR']) ?></td>
                    <td class="num"><?= (float) $r['BIAYA_PERIKSA'] ?></td>
                    <td class="num"><?= (float) $r['BIAYA_OBAT'] ?></td>
                    <td class="num"><?= (float) $r['TOTAL_BIAYA'] ?></td>
                </tr>
                <?php endforeach; ?>
                <tr class="tot">
                    <td colspan="7" class="num">TOTAL KESELURUHAN:</td>
                    <td class="num"><?= (float) $stat_bayar['pendapatan_periksa'] ?></td>
                    <td class="num"><?= (float) $stat_bayar['pendapatan_obat'] ?></td>
                    <td class="num"><?= (float) $stat_bayar['pendapatan_total'] ?></td>
                </tr>
            <?php else: ?>
                <tr><td colspan="10" class="ctr">Tidak ada data pembayaran lunas pada periode ini.</td></tr>
            <?php endif; ?>
        </table>

        <table>
            <tr><th colspan="8" class="judul-sek">IV. REKAPITULASI PENGGUNAAN obat &amp; resep</th></tr>
            <tr>
                <th class="ctr">No.</th>
                <th>Nama obat</th>
                <th class="ctr">Satuan</th>
                <th class="num">Harga Satuan</th>
                <th class="ctr">Keluar (Umum)</th>
                <th class="ctr">Keluar (BPJS)</th>
                <th class="ctr">Total Keluar</th>
                <th class="ctr">Sisa Stok</th>
            </tr>
            <?php if ($data_obat_rekap): ?>
                <?php foreach ($data_obat_rekap as $i => $ob): ?>
                <tr>
                    <td class="ctr"><?= $i + 1 ?></td>
                    <td><?= e($ob['NAMA_OBAT']) ?></td>
                    <td class="ctr"><?= e($ob['SATUAN']) ?></td>
                    <td class="num"><?= (float) $ob['HARGA'] ?></td>
                    <td class="ctr"><?= (int) $ob['KELUAR_UMUM'] ?></td>
                    <td class="ctr"><?= (int) $ob['KELUAR_BPJS'] ?></td>
                    <td class="ctr"><?= (int) $ob['TOTAL_KELUAR'] ?></td>
                    <td class="ctr"><?= (int) $ob['SISA_STOK'] ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="8" class="ctr">Tidak ada penggunaan obat pada periode ini.</td></tr>
            <?php endif; ?>
        </table>
    </body>
    </html>
    <?php
    exit;
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<style>
    @media print {
        body { background: #ffffff !important; }
        aside, nav, .no-print { display: none !important; }
        main { margin: 0 !important; padding: 0 !important; width: 100% !important; max-width: 100% !important; }
        .print-only { display: block !important; }
        .card-print { box-shadow: none !important; border-color: #cbd5e1 !important; break-inside: avoid; }
    }
</style>

<main class="min-w-0 flex-1 p-5 md:p-8">

    <!-- KOP DOKUMEN KHUSUS MODE CETAK (A4) -->
    <div class="print-only mb-6 hidden border-b-2 border-slate-800 pb-4">
        <div class="flex items-start justify-between">
            <div>
                <h1 class="text-xl font-extrabold text-slate-900">KLINIK SEHAT SENTOSA</h1>
                <p class="text-xs font-medium text-teal-700">Laporan Terpadu Pelayanan Rawat Jalan, Keuangan &amp; Farmasi</p>
                <p class="text-[11px] text-slate-500">Jl. Kesehatan Utama No. 10, Banjarmasin &bull; Telp. (0511) 325-8890</p>
            </div>
            <div class="text-right text-xs text-slate-600">
                <p>Periode: <b><?= date('d/m/Y', strtotime($tanggal_awal)) ?></b> s.d. <b><?= date('d/m/Y', strtotime($tanggal_akhir)) ?></b></p>
                <p>Kategori: <b><?= e($jenis_bayar) ?></b></p>
                <p>Dicetak: <?= date('d/m/Y H:i') ?> WITA</p>
            </div>
        </div>
    </div>

    <!-- HEADER HALAMAN -->
    <header class="no-print mb-6 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-6 text-slate-800 shadow-sm">
        <div>
            <p class="text-sm text-slate-500">Evaluasi Pelayanan &amp; Keuangan Klinik</p>
            <h1 class="text-2xl font-bold text-slate-900">Laporan Terpadu Klinik</h1>
            <p class="mt-0.5 text-xs text-slate-500">Mencakup rekapitulasi kunjungan rawat jalan, pelunasan kasir pasien <b>Umum</b>, verifikasi otomatis <b>BPJS (Rp 0)</b>, dan penggunaan obat farmasi.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" onclick="window.print()"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                <svg class="h-4 w-4 text-slate-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                Cetak Laporan
            </button>
            <a href="?tanggal_awal=<?= e($tanggal_awal) ?>&tanggal_akhir=<?= e($tanggal_akhir) ?>&jenis_bayar=<?= e($jenis_bayar) ?>&export=excel"
                class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-800">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                Export Excel (.xls)
            </a>
        </div>
    </header>

    <!-- FILTER PERIODE & KATEGORI -->
    <section class="no-print mb-6 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-bold text-slate-800">Filter Periode &amp; Kategori pasien</h2>
            <div class="flex flex-wrap gap-1.5 text-xs">
                <a href="?tanggal_awal=<?= date('Y-m-d') ?>&tanggal_akhir=<?= date('Y-m-d') ?>&jenis_bayar=<?= e($jenis_bayar) ?>"
                    class="rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1 font-medium text-slate-600 hover:bg-slate-100">
                    Hari Ini
                </a>
                <a href="?tanggal_awal=<?= date('Y-m-01') ?>&tanggal_akhir=<?= date('Y-m-d') ?>&jenis_bayar=<?= e($jenis_bayar) ?>"
                    class="rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1 font-medium text-slate-600 hover:bg-slate-100">
                    Bulan Ini
                </a>
            </div>
        </div>

        <form method="GET" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <div>
                <label for="tanggal_awal" class="mb-1.5 block text-xs font-semibold text-slate-700">Tanggal Awal</label>
                <input type="date" id="tanggal_awal" name="tanggal_awal" value="<?= e($tanggal_awal) ?>" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
            </div>

            <div>
                <label for="tanggal_akhir" class="mb-1.5 block text-xs font-semibold text-slate-700">Tanggal Akhir</label>
                <input type="date" id="tanggal_akhir" name="tanggal_akhir" value="<?= e($tanggal_akhir) ?>" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
            </div>

            <div>
                <label for="jenis_bayar" class="mb-1.5 block text-xs font-semibold text-slate-700">Kategori pasien</label>
                <select id="jenis_bayar" name="jenis_bayar"
                    class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none focus:border-teal-600">
                    <option value="Semua" <?= $jenis_bayar === 'Semua' ? 'selected' : '' ?>>Semua Kategori (Umum &amp; BPJS)</option>
                    <option value="Umum" <?= $jenis_bayar === 'Umum' ? 'selected' : '' ?>>pasien Umum</option>
                    <option value="BPJS" <?= $jenis_bayar === 'BPJS' ? 'selected' : '' ?>>pasien BPJS</option>
                </select>
            </div>

            <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-2">
                <button type="submit"
                    class="w-full rounded-lg bg-slate-800 px-5 py-2 text-sm font-semibold text-white hover:bg-slate-900">
                    Tampilkan Laporan
                </button>
                <a href="laporan.php"
                    class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50">
                    Reset
                </a>
            </div>
        </form>
    </section>

    <!-- KARTU RINGKASAN STATISTIK -->
    <section class="mb-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="card-print rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Total kunjungan</p>
            <p class="mt-2 text-2xl font-bold text-slate-900"><?= number_format((int) $stat_kunjungan['total_kunjungan']) ?></p>
            <p class="mt-1 text-[11px] text-slate-500">
                Umum: <b><?= (int) $stat_kunjungan['kunjungan_umum'] ?></b> &bull;
                BPJS: <b><?= (int) $stat_kunjungan['kunjungan_bpjs'] ?></b> &bull;
                Selesai: <b><?= (int) $stat_kunjungan['kunjungan_selesai'] ?></b>
            </p>
        </div>

        <div class="card-print rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-emerald-700">Transaksi Lunas</p>
            <p class="mt-2 text-2xl font-bold text-emerald-700"><?= number_format((int) $stat_bayar['transaksi_lunas']) ?></p>
            <p class="mt-1 text-[11px] text-slate-500">
                Umum: <b><?= (int) $stat_bayar['transaksi_umum'] ?></b> &bull;
                BPJS (Rp 0): <b><?= (int) $stat_bayar['transaksi_bpjs'] ?></b>
            </p>
        </div>

        <div class="card-print rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-amber-600">Menunggu Kasir (Umum)</p>
            <p class="mt-2 text-2xl font-bold text-amber-600"><?= number_format((int) $stat_kunjungan['menunggu_bayar']) ?></p>
            <p class="mt-1 text-[11px] text-slate-500">kunjungan Umum belum dilunasi pada periode ini</p>
        </div>

        <div class="card-print rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-teal-700">Pendapatan Lunas</p>
            <p class="mt-2 text-2xl font-bold text-teal-700"><?= formatRupiah($stat_bayar['pendapatan_total']) ?></p>
            <p class="mt-1 text-[11px] text-slate-500">
                Periksa <?= formatRupiah($stat_bayar['pendapatan_periksa']) ?> + obat <?= formatRupiah($stat_bayar['pendapatan_obat']) ?>
            </p>
        </div>
    </section>

    <!-- 1. LAPORAN kunjungan pasien -->
    <section class="card-print mb-7 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-6 py-4">
            <div>
                <h2 class="text-base font-bold text-slate-900">1. Laporan kunjungan pasien</h2>
                <p class="text-xs text-slate-500">Status terintegrasi mulai dari pemeriksaan poli, resep dokter, hingga pelunasan pembayaran.</p>
            </div>
            <span class="rounded-full border border-slate-200 bg-slate-50 px-3 py-1 text-xs font-semibold text-slate-600">
                <?= count($data_kunjungan) ?> kunjungan
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-4 py-3.5 text-center w-12">No.</th>
                        <th class="px-4 py-3.5">Tanggal &amp; Antrean</th>
                        <th class="px-4 py-3.5">pasien</th>
                        <th class="px-4 py-3.5">poli &amp; dokter</th>
                        <th class="px-4 py-3.5">Diagnosis</th>
                        <th class="px-4 py-3.5 text-center">resep</th>
                        <th class="px-4 py-3.5 text-center">Kategori</th>
                        <th class="px-4 py-3.5 text-center">Status Periksa</th>
                        <th class="px-4 py-3.5 text-center">Status Bayar</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if ($data_kunjungan): ?>
                        <?php foreach ($data_kunjungan as $i => $r):
                            $is_bpjs     = strtoupper(trim((string) $r['JENIS_PEMBAYARAN'])) === 'BPJS';
                            $st_periksa  = $r['STATUS_KUNJUNGAN'] ?: 'Menunggu';
                            $is_selesai  = strcasecmp(trim((string) $st_periksa), 'Selesai') === 0;
                            $st_bayar    = $r['STATUS_BAYAR'] ?: ($is_bpjs ? 'Lunas' : 'Belum Lunas');
                            $is_lunas    = strcasecmp(trim((string) $st_bayar), 'Lunas') === 0;
                        ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-4 py-3.5 text-center text-slate-500"><?= $i + 1 ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5">
                                <div class="font-medium text-slate-800"><?= date('d/m/Y', strtotime($r['TANGGAL_KUNJUNGAN'])) ?></div>
                                <div class="font-mono text-[11px] text-slate-500">
                                    #K<?= (int) $r['ID_KUNJUNGAN'] ?><?= !empty($r['NOMOR_ANTRIAN']) ? ' &bull; ' . e($r['NOMOR_ANTRIAN']) : '' ?>
                                </div>
                            </td>
                            <td class="px-4 py-3.5">
                                <div class="font-semibold text-slate-900"><?= e($r['NAMA_PASIEN']) ?></div>
                                <div class="font-mono text-xs text-slate-500"><?= e($r['NO_RM']) ?></div>
                            </td>
                            <td class="px-4 py-3.5">
                                <div class="font-medium text-teal-700"><?= e($r['NAMA_POLI'] ?? '-') ?></div>
                                <div class="text-xs text-slate-500"><?= e($r['NAMA_DOKTER']) ?></div>
                            </td>
                            <td class="px-4 py-3.5 text-slate-700"><?= e($r['DIAGNOSIS'] ?: '-') ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-center text-xs">
                                <?php if ((int) $r['JUMLAH_RESEP'] > 0): ?>
                                    <span class="rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 font-semibold text-teal-800">
                                        <?= (int) $r['JUMLAH_RESEP'] ?> resep
                                    </span>
                                <?php else: ?>
                                    <span class="text-slate-400">-</span>
                                <?php endif; ?>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-center">
                                <?php if ($is_bpjs): ?>
                                    <span class="rounded-full border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-xs font-semibold text-sky-700">BPJS</span>
                                <?php else: ?>
                                    <span class="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-800">Umum</span>
                                <?php endif; ?>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-center">
                                <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold <?= $is_selesai ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700' ?>">
                                    <?= e($st_periksa) ?>
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-center">
                                <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold <?= $is_lunas ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-rose-200 bg-rose-50 text-rose-700' ?>">
                                    <?= e($st_bayar) ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="9" class="py-8 text-center text-slate-400">Tidak ada data kunjungan pada periode yang dipilih.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 2. LAPORAN pembayaran LUNAS -->
    <section class="card-print mb-7 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-6 py-4">
            <div>
                <h2 class="text-base font-bold text-slate-900">2. Laporan pembayaran Lunas</h2>
                <p class="text-xs text-slate-500">Rekap seluruh transaksi yang telah lunas, meliputi pembayaran mandiri pasien <b>Umum</b> dan tanggungan <b>BPJS (Rp 0)</b>.</p>
            </div>
            <span class="rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700">
                <?= count($data_pembayaran) ?> Transaksi Lunas
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-4 py-3.5 text-center w-12">No.</th>
                        <th class="px-4 py-3.5">ID</th>
                        <th class="px-4 py-3.5">Tanggal Bayar</th>
                        <th class="px-4 py-3.5">pasien</th>
                        <th class="px-4 py-3.5">poli</th>
                        <th class="px-4 py-3.5">Metode</th>
                        <th class="px-4 py-3.5 text-right">Biaya Periksa</th>
                        <th class="px-4 py-3.5 text-right">Biaya obat</th>
                        <th class="px-4 py-3.5 text-right">Total Bayar</th>
                        <th class="px-4 py-3.5 text-center">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if ($data_pembayaran): ?>
                        <?php foreach ($data_pembayaran as $i => $r):
                            $is_bpjs = strtoupper(trim((string) ($r['METODE_BAYAR'] ?? ''))) === 'BPJS';
                        ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-4 py-3.5 text-center text-slate-500"><?= $i + 1 ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5 font-mono text-xs font-bold text-slate-700">#P<?= (int) $r['ID_PEMBAYARAN'] ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-slate-600"><?= date('d/m/Y', strtotime($r['TANGGAL_BAYAR'])) ?></td>
                            <td class="px-4 py-3.5">
                                <div class="font-semibold text-slate-900"><?= e($r['NAMA_PASIEN']) ?></div>
                                <div class="font-mono text-xs text-slate-500"><?= e($r['NO_RM']) ?></div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-slate-600"><?= e($r['NAMA_POLI'] ?? '-') ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5">
                                <?php if ($is_bpjs): ?>
                                    <span class="rounded-full border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-xs font-semibold text-sky-700">BPJS (Otomatis)</span>
                                <?php else: ?>
                                    <span class="text-slate-700"><?= e($r['METODE_BAYAR']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-right text-slate-700"><?= formatRupiah($r['BIAYA_PERIKSA']) ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-right text-slate-700"><?= formatRupiah($r['BIAYA_OBAT']) ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-right font-bold text-emerald-700"><?= formatRupiah($r['TOTAL_BIAYA']) ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-center">
                                <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700">
                                    <?= e($r['STATUS_BAYAR']) ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="10" class="py-8 text-center text-slate-400">Tidak ada data pembayaran lunas pada periode yang dipilih.</td></tr>
                    <?php endif; ?>
                </tbody>
                <?php if ($data_pembayaran): ?>
                <tfoot class="border-t-2 border-slate-300 bg-slate-50 font-bold text-slate-900">
                    <tr>
                        <td colspan="6" class="px-4 py-3.5 text-right">TOTAL PENDAPATAN LUNAS:</td>
                        <td class="whitespace-nowrap px-4 py-3.5 text-right"><?= formatRupiah($stat_bayar['pendapatan_periksa']) ?></td>
                        <td class="whitespace-nowrap px-4 py-3.5 text-right"><?= formatRupiah($stat_bayar['pendapatan_obat']) ?></td>
                        <td class="whitespace-nowrap px-4 py-3.5 text-right text-teal-800"><?= formatRupiah($stat_bayar['pendapatan_total']) ?></td>
                        <td></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>

    <!-- 3. REKAPITULASI PENGGUNAAN obat & resep FARMASI -->
    <section class="card-print overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-6 py-4">
            <div>
                <h2 class="text-base font-bold text-slate-900">3. Rekapitulasi Penggunaan obat &amp; resep Farmasi</h2>
                <p class="text-xs text-slate-500">Akumulasi kuantitas obat keluar berdasarkan resep aktif (tidak termasuk kunjungan batal maupun resep dibatalkan).</p>
            </div>
            <span class="rounded-full border border-teal-200 bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-800">
                <?= count($data_obat_rekap) ?> Jenis obat
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-4 py-3.5 text-center w-12">No.</th>
                        <th class="px-4 py-3.5">Nama obat</th>
                        <th class="px-4 py-3.5 text-center">Satuan</th>
                        <th class="px-4 py-3.5 text-right">Harga Satuan</th>
                        <th class="px-4 py-3.5 text-center">Keluar (Umum)</th>
                        <th class="px-4 py-3.5 text-center">Keluar (BPJS)</th>
                        <th class="px-4 py-3.5 text-center">Total Keluar</th>
                        <th class="px-4 py-3.5 text-center">Sisa Stok</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if ($data_obat_rekap): ?>
                        <?php foreach ($data_obat_rekap as $i => $ob):
                            $stok_menipis = ((int) $ob['SISA_STOK'] <= 10);
                        ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-4 py-3.5 text-center text-slate-500"><?= $i + 1 ?></td>
                            <td class="px-4 py-3.5 font-semibold text-slate-900"><?= e($ob['NAMA_OBAT']) ?></td>
                            <td class="px-4 py-3.5 text-center text-slate-600"><?= e($ob['SATUAN']) ?></td>
                            <td class="whitespace-nowrap px-4 py-3.5 text-right text-slate-700"><?= formatRupiah($ob['HARGA']) ?></td>
                            <td class="px-4 py-3.5 text-center text-slate-700"><?= number_format((int) $ob['KELUAR_UMUM']) ?></td>
                            <td class="px-4 py-3.5 text-center text-sky-700 font-medium"><?= number_format((int) $ob['KELUAR_BPJS']) ?></td>
                            <td class="px-4 py-3.5 text-center font-bold text-slate-900"><?= number_format((int) $ob['TOTAL_KELUAR']) ?></td>
                            <td class="px-4 py-3.5 text-center">
                                <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold <?= $stok_menipis ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-slate-200 bg-slate-100 text-slate-700' ?>">
                                    <?= number_format((int) $ob['SISA_STOK']) ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="8" class="py-8 text-center text-slate-400">Tidak ada pemakaian obat resep pada periode yang dipilih.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- KOLOM TANDA TANGAN KHUSUS MODE CETAK -->
    <div class="print-only mt-10 hidden grid-cols-2 gap-8 text-center text-xs text-slate-700">
        <div>
            <p>Mengetahui,<br>Pimpinan Klinik Sehat Sentosa</p>
            <div class="h-16"></div>
            <p class="font-bold text-slate-900">( ........................................ )</p>
        </div>
        <div>
            <p>Banjarmasin, <?= date('d/m/Y') ?><br>Petugas Administrasi &amp; Keuangan,</p>
            <div class="h-16"></div>
            <p class="font-bold text-slate-900">( <?= e($petugas) ?> )</p>
        </div>
    </div>

</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>