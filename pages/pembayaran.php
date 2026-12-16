<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/auth.php';
require_role(['kasir']);

date_default_timezone_set('Asia/Makassar');

if (!function_exists('e')) {
    function e($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('redirect')) {
    function redirect(string $url): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header("Location: {$url}");
        exit;
    }
}

function rp($angka): string {
    return 'Rp ' . number_format((float) $angka, 0, ',', '.');
}

function db_all($conn, string $sql): array {
    $res = mysqli_query($conn, $sql);
    return $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
}

/**
 * Sinkronisasi otomatis kunjungan BPJS ke tabel PEMBAYARAN (Rp 0, Lunas)
 * agar pasien BPJS tetap bebas kasir namun real-time tercatat di statistik & riwayat.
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
            $res_ak = @mysqli_query($conn, 'SELECT ID_AKUN FROM AKUN ORDER BY ID_AKUN ASC LIMIT 1');
            if ($res_ak && ($row_ak = mysqli_fetch_assoc($res_ak))) {
                $akun = (int) $row_ak['ID_AKUN'];
            }
        }

        // Pastikan baris PEMBAYARAN lama milik BPJS yang belum Lunas otomatis dilunaskan Rp 0
        @mysqli_query($conn, "
            UPDATE PEMBAYARAN pb
            JOIN KUNJUNGAN k ON k.ID_KUNJUNGAN = pb.ID_KUNJUNGAN
            SET pb.BIAYA_PERIKSA = 0,
                pb.BIAYA_OBAT = 0,
                pb.TOTAL_BIAYA = 0,
                pb.METODE_BAYAR = 'BPJS',
                pb.STATUS_BAYAR = 'Lunas'
            WHERE UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, ''))) = 'BPJS'
              AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
              AND COALESCE(pb.STATUS_BAYAR, '') <> 'Lunas'
        ");

        // Sisipkan otomatis kunjungan BPJS yang belum memiliki catatan di PEMBAYARAN
        $stmt = mysqli_prepare($conn, "
            INSERT INTO PEMBAYARAN
            (ID_AKUN, ID_KUNJUNGAN, TANGGAL_BAYAR, BIAYA_PERIKSA,
             BIAYA_OBAT, TOTAL_BIAYA, METODE_BAYAR, STATUS_BAYAR)
            SELECT NULLIF(?, 0),
                   k.ID_KUNJUNGAN,
                   COALESCE(DATE(k.TANGGAL_KUNJUNGAN), CURDATE()),
                   0, 0, 0, 'BPJS', 'Lunas'
            FROM KUNJUNGAN k
            WHERE UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, ''))) = 'BPJS'
              AND COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'
              AND NOT EXISTS (
                  SELECT 1 FROM PEMBAYARAN pb WHERE pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN
              )
        ");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $akun);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    } catch (Throwable $e) {
        error_log('Sinkron BPJS otomatis: ' . $e->getMessage());
    }
}

$page_title = 'Pembayaran';
$kasir      = $_SESSION['nama_akun'] ?? $_SESSION['nama'] ?? 'Petugas Kasir';

if (empty($_SESSION['csrf_pembayaran'])) {
    $_SESSION['csrf_pembayaran'] = bin2hex(random_bytes(32));
}

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
$last_paid_id  = (int) ($_SESSION['last_paid_id'] ?? 0);
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['last_paid_id']);

// Jalankan sinkronisasi BPJS real-time sebelum memuat data halaman
sinkron_bpjs_otomatis($conn);

// =========================================================================
// LEMBAR CETAK KUITANSI A4 & STRUK 80MM (SERAGAM DENGAN LEMBAR CETAK RESEP)
// =========================================================================
if (isset($_GET['print_bayar'])) {
    $id_print    = (int) $_GET['print_bayar'];
    $jenis_cetak = (($_GET['jenis'] ?? 'a4') === 'struk') ? 'struk' : 'a4';

    $stmt_p = mysqli_prepare(
        $conn,
        'SELECT pb.ID_PEMBAYARAN, pb.ID_KUNJUNGAN, pb.TANGGAL_BAYAR,
                pb.BIAYA_PERIKSA, pb.BIAYA_OBAT, pb.TOTAL_BIAYA,
                pb.METODE_BAYAR, pb.STATUS_BAYAR,
                k.NO_RM, k.TANGGAL_KUNJUNGAN, k.KELUHAN, k.DIAGNOSIS, k.JENIS_PEMBAYARAN,
                ps.NAMA_PASIEN, ps.NIK AS NIK_PASIEN,
                d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN
         FROM PEMBAYARAN pb
         JOIN KUNJUNGAN k ON pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN
         JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
         JOIN DOKTER d ON k.ID_DOKTER = d.ID_DOKTER
         JOIN POLI pl ON d.ID_POLI = pl.ID_POLI
         LEFT JOIN ANTRIAN a ON k.ID_ANTRIAN = a.ID_ANTRIAN
         WHERE pb.ID_PEMBAYARAN = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($stmt_p, 'i', $id_print);
    mysqli_stmt_execute($stmt_p);
    $bayar_cetak = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_p));
    mysqli_stmt_close($stmt_p);

    if (!$bayar_cetak) {
        http_response_code(404);
        exit('Data pembayaran tidak ditemukan.');
    }

    $kid_print = (int) $bayar_cetak['ID_KUNJUNGAN'];
    $stmt_d = mysqli_prepare(
        $conn,
        "SELECT r.ID_RESEP, rd.JUMLAH, rd.ATURAN_PAKAI, o.NAMA_OBAT, o.SATUAN, o.HARGA,
                (rd.JUMLAH * o.HARGA) AS SUBTOTAL
         FROM RESEP r
         JOIN RESEP_DETAIL rd ON r.ID_RESEP = rd.ID_RESEP
         JOIN OBAT o ON rd.ID_OBAT = o.ID_OBAT
         WHERE r.ID_KUNJUNGAN = ?
           AND COALESCE(r.STATUS_RESEP, '') <> 'Dibatalkan'
         ORDER BY r.ID_RESEP ASC, rd.ID_RESEP_DETAIL ASC"
    );
    mysqli_stmt_bind_param($stmt_d, 'i', $kid_print);
    mysqli_stmt_execute($stmt_d);
    $items_obat_cetak = mysqli_fetch_all(mysqli_stmt_get_result($stmt_d), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt_d);

    $is_bpjs_cetak = strtoupper(trim((string) $bayar_cetak['JENIS_PEMBAYARAN'])) === 'BPJS';
    $is_a4         = ($jenis_cetak === 'a4');
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <title>Cetak Pembayaran #P<?= $id_print ?> - Klinik Sehat Sentosa</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <style>
            @page { size: <?= $is_a4 ? 'A4' : '80mm auto' ?>; margin: <?= $is_a4 ? '14mm' : '3mm' ?>; }
            @media print {
                body { background: #fff !important; padding: 0 !important; }
                .sheet-print { box-shadow: none !important; border: none !important; max-width: 100% !important; margin: 0 !important; padding: 0 !important; }
            }
        </style>
    </head>
    <body class="bg-white <?= $is_a4 ? 'p-6' : 'p-2' ?> text-slate-800 antialiased">
        <?php if ($is_a4): ?>
            <div class="sheet-print mx-auto max-w-2xl bg-white">
                <div class="flex items-start justify-between border-b-2 border-slate-800 pb-4">
                    <div>
                        <h1 class="text-xl font-extrabold tracking-tight text-slate-900">KLINIK SEHAT SENTOSA</h1>
                        <p class="text-xs font-medium text-teal-700">Bagian Keuangan &amp; Pelayanan Rawat Jalan</p>
                        <p class="mt-0.5 text-[11px] text-slate-500">Jl. Kesehatan Utama No. 10, Banjarmasin &bull; Telp. (0511) 325-8890</p>
                    </div>
                    <div class="text-right">
                        <span class="inline-block rounded-md border border-slate-800 px-2.5 py-1 font-mono text-sm font-bold text-slate-900">
                            KUITANSI #P<?= $id_print ?>
                        </span>
                        <p class="mt-1 text-[11px] text-slate-500">Tanggal Bayar: <b><?= e($bayar_cetak['TANGGAL_BAYAR']) ?></b></p>
                        <?php if (!empty($bayar_cetak['NOMOR_ANTRIAN'])): ?>
                            <p class="text-[11px] text-slate-500">No. Antrean: <b><?= e($bayar_cetak['NOMOR_ANTRIAN']) ?></b></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="my-5 grid grid-cols-2 gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 text-xs">
                    <div class="space-y-1">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Data Pasien</p>
                        <p class="text-sm font-bold text-slate-900"><?= e($bayar_cetak['NAMA_PASIEN']) ?></p>
                        <p class="text-slate-600">No. RM: <span class="font-mono font-semibold text-slate-800"><?= e($bayar_cetak['NO_RM']) ?></span></p>
                        <p class="text-slate-600">NIK: <span class="font-mono"><?= e($bayar_cetak['NIK_PASIEN'] ?: '-') ?></span></p>
                        <p class="text-slate-600">
                            Kategori: <b><?= e($bayar_cetak['JENIS_PEMBAYARAN']) ?></b>
                            <span class="ml-1 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-800">
                                <?= e(strtoupper((string) $bayar_cetak['STATUS_BAYAR'])) ?>
                            </span>
                        </p>
                    </div>
                    <div class="space-y-1">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Pemeriksaan &amp; Transaksi</p>
                        <p class="font-bold text-teal-800"><?= e($bayar_cetak['NAMA_POLI']) ?></p>
                        <p class="text-slate-700">Dokter: <b><?= e($bayar_cetak['NAMA_DOKTER']) ?></b></p>
                        <p class="text-slate-700">Diagnosis: <b><?= e($bayar_cetak['DIAGNOSIS'] ?: '-') ?></b></p>
                        <p class="text-slate-600">Metode Bayar: <b class="text-emerald-700"><?= e($bayar_cetak['METODE_BAYAR']) ?></b></p>
                    </div>
                </div>

                <div class="mb-2 flex items-center gap-2">
                    <span class="rounded bg-slate-800 px-1.5 py-0.5 font-mono text-[10px] font-bold text-white">Rp</span>
                    <span class="text-xs font-bold uppercase tracking-wider text-slate-600">Rincian Biaya Pemeriksaan &amp; Obat</span>
                </div>

                <table class="w-full border-collapse border border-slate-300 text-xs">
                    <thead>
                        <tr class="bg-slate-100 text-left text-[11px] uppercase text-slate-700">
                            <th class="border border-slate-300 px-3 py-2 text-center w-10">No</th>
                            <th class="border border-slate-300 px-3 py-2">Uraian Layanan / Obat</th>
                            <th class="border border-slate-300 px-3 py-2 text-center">Jumlah</th>
                            <th class="border border-slate-300 px-3 py-2 text-right">Harga Satuan</th>
                            <th class="border border-slate-300 px-3 py-2 text-right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="border border-slate-300 px-3 py-2 text-center">1</td>
                            <td class="border border-slate-300 px-3 py-2 font-semibold text-slate-900">
                                Jasa Pemeriksaan Dokter <span class="font-normal text-slate-500">(<?= e($bayar_cetak['NAMA_POLI']) ?>)</span>
                            </td>
                            <td class="border border-slate-300 px-3 py-2 text-center font-medium">1 Kunjungan</td>
                            <td class="border border-slate-300 px-3 py-2 text-right"><?= rp($bayar_cetak['BIAYA_PERIKSA']) ?></td>
                            <td class="border border-slate-300 px-3 py-2 text-right font-medium"><?= rp($bayar_cetak['BIAYA_PERIKSA']) ?></td>
                        </tr>

                        <?php if (!empty($items_obat_cetak)): ?>
                            <?php foreach ($items_obat_cetak as $idx => $it): ?>
                                <tr>
                                    <td class="border border-slate-300 px-3 py-2 text-center"><?= $idx + 2 ?></td>
                                    <td class="border border-slate-300 px-3 py-2 font-semibold text-slate-900">
                                        <?= e($it['NAMA_OBAT']) ?>
                                        <span class="font-mono text-[11px] font-normal text-slate-500">(Resep #R<?= (int) $it['ID_RESEP'] ?>)</span>
                                    </td>
                                    <td class="border border-slate-300 px-3 py-2 text-center font-medium"><?= (int) $it['JUMLAH'] ?> <?= e($it['SATUAN']) ?></td>
                                    <td class="border border-slate-300 px-3 py-2 text-right"><?= $is_bpjs_cetak ? 'Rp 0' : rp($it['HARGA']) ?></td>
                                    <td class="border border-slate-300 px-3 py-2 text-right font-medium"><?= $is_bpjs_cetak ? 'Rp 0 (BPJS)' : rp($it['SUBTOTAL']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php elseif ((float) $bayar_cetak['BIAYA_OBAT'] > 0): ?>
                            <tr>
                                <td class="border border-slate-300 px-3 py-2 text-center">2</td>
                                <td class="border border-slate-300 px-3 py-2 font-semibold text-slate-900">Biaya Obat &amp; Resep Farmasi</td>
                                <td class="border border-slate-300 px-3 py-2 text-center font-medium">1 Paket</td>
                                <td class="border border-slate-300 px-3 py-2 text-right"><?= rp($bayar_cetak['BIAYA_OBAT']) ?></td>
                                <td class="border border-slate-300 px-3 py-2 text-right font-medium"><?= rp($bayar_cetak['BIAYA_OBAT']) ?></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr class="bg-slate-50 font-bold text-slate-900">
                            <td colspan="4" class="border border-slate-300 px-3 py-2 text-right">Total Pembayaran (<?= e($bayar_cetak['METODE_BAYAR']) ?>):</td>
                            <td class="border border-slate-300 px-3 py-2 text-right text-teal-800"><?= rp($bayar_cetak['TOTAL_BIAYA']) ?></td>
                        </tr>
                    </tfoot>
                </table>

                <p class="mt-3 text-[11px] text-slate-500">
                    &bull; Kuitansi ini merupakan bukti pembayaran resmi yang sah dari Klinik Sehat Sentosa. Simpan sebagai bukti pelayanan dan pengambilan obat.
                </p>

                <div class="mt-8 grid grid-cols-2 gap-8 text-center text-xs">
                    <div>
                        <p class="text-slate-600">Pasien / Keluarga Pasien,</p>
                        <div class="h-16"></div>
                        <p class="font-bold text-slate-800">( <?= e($bayar_cetak['NAMA_PASIEN']) ?> )</p>
                    </div>
                    <div>
                        <p class="text-slate-600">Banjarmasin, <?= e($bayar_cetak['TANGGAL_BAYAR']) ?><br>Petugas Kasir,</p>
                        <div class="h-12"></div>
                        <p class="font-bold text-slate-800">( <?= e($kasir) ?> )</p>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <div class="sheet-print mx-auto w-[74mm] bg-white text-[11px] leading-relaxed text-slate-800">
                <div class="border-b-2 border-slate-800 pb-2 text-center">
                    <h1 class="text-sm font-extrabold tracking-tight text-slate-900">KLINIK SEHAT SENTOSA</h1>
                    <p class="text-[10px] font-semibold text-teal-700">Bagian Keuangan &amp; Rawat Jalan</p>
                    <p class="text-[9px] text-slate-500">Jl. Kesehatan Utama No. 10, Banjarmasin<br>Telp. (0511) 325-8890</p>
                </div>

                <div class="my-2 flex items-center justify-between border-b border-dashed border-slate-400 pb-2">
                    <span class="rounded border border-slate-800 px-1.5 py-0.5 font-mono text-[10px] font-bold text-slate-900">
                        STRUK #P<?= $id_print ?>
                    </span>
                    <span class="font-mono text-[10px] text-slate-600"><?= e($bayar_cetak['TANGGAL_BAYAR']) ?></span>
                </div>

                <div class="space-y-0.5 border-b border-dashed border-slate-400 pb-2 text-[10.5px]">
                    <div class="flex justify-between">
                        <span class="text-slate-500">Pasien:</span>
                        <span class="font-bold text-slate-900"><?= e($bayar_cetak['NAMA_PASIEN']) ?></span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">No. RM / Kat:</span>
                        <span class="font-mono font-semibold"><?= e($bayar_cetak['NO_RM']) ?> (<?= e($bayar_cetak['JENIS_PEMBAYARAN']) ?>)</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Poli / Dokter:</span>
                        <span class="text-right font-medium"><?= e($bayar_cetak['NAMA_POLI']) ?></span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Metode / Status:</span>
                        <span class="font-bold text-emerald-700"><?= e($bayar_cetak['METODE_BAYAR']) ?> &bull; <?= e(strtoupper((string) $bayar_cetak['STATUS_BAYAR'])) ?></span>
                    </div>
                </div>

                <div class="my-2 space-y-1 border-b border-dashed border-slate-400 pb-2 text-[10.5px]">
                    <div class="flex justify-between">
                        <span>Jasa Pemeriksaan Dokter</span>
                        <span class="font-medium"><?= rp($bayar_cetak['BIAYA_PERIKSA']) ?></span>
                    </div>
                    <?php if (!empty($items_obat_cetak)): ?>
                        <?php foreach ($items_obat_cetak as $it): ?>
                            <div class="flex justify-between gap-2">
                                <span class="truncate"><?= e($it['NAMA_OBAT']) ?> (<?= (int) $it['JUMLAH'] ?> <?= e($it['SATUAN']) ?>)</span>
                                <span class="shrink-0 font-medium"><?= $is_bpjs_cetak ? 'Rp 0' : rp($it['SUBTOTAL']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php elseif ((float) $bayar_cetak['BIAYA_OBAT'] > 0): ?>
                        <div class="flex justify-between">
                            <span>Biaya Obat &amp; Resep</span>
                            <span class="font-medium"><?= rp($bayar_cetak['BIAYA_OBAT']) ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="flex items-center justify-between border-b-2 border-slate-800 pb-2 text-xs font-extrabold text-slate-900">
                    <span>TOTAL BAYAR</span>
                    <span class="text-teal-800"><?= rp($bayar_cetak['TOTAL_BIAYA']) ?></span>
                </div>

                <div class="mt-3 text-center text-[10px] text-slate-600">
                    <p>Kasir: <b><?= e($kasir) ?></b></p>
                    <p class="mt-1 text-[9.5px] text-slate-500">Terima kasih atas kunjungan Anda.<br>Semoga lekas sembuh.</p>
                </div>
            </div>
        <?php endif; ?>
    </body>
    </html>
    <?php
    exit;
}

// =========================================================================
// HELPER AMBIL DATA KUNJUNGAN PASIEN UMUM BELUM LUNAS (PRIORITAS FIFO RESEP)
// =========================================================================
function get_kunjungan_belum_lunas($conn, string $keyword = '', int $id_kunjungan = 0): array {
    $where  = [
        "NOT EXISTS (SELECT 1 FROM PEMBAYARAN pb WHERE pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN AND pb.STATUS_BAYAR = 'Lunas')",
        "COALESCE(k.STATUS_KUNJUNGAN, '') <> 'Batal'",
        "UPPER(TRIM(COALESCE(k.JENIS_PEMBAYARAN, 'Umum'))) <> 'BPJS'"
    ];
    $params = [];
    $types  = '';

    if ($id_kunjungan > 0) {
        $where[]  = 'k.ID_KUNJUNGAN = ?';
        $params[] = $id_kunjungan;
        $types   .= 'i';
    } elseif ($keyword !== '') {
        $where[]  = '(p.NO_RM LIKE ? OR p.NAMA_PASIEN LIKE ? OR p.NIK LIKE ?)';
        $like     = "%{$keyword}%";
        array_push($params, $like, $like, $like);
        $types   .= 'sss';
    }

    $sql = "
        SELECT k.ID_KUNJUNGAN, k.TANGGAL_KUNJUNGAN, k.JENIS_PEMBAYARAN,
               k.DIAGNOSIS, k.STATUS_KUNJUNGAN,
               p.NAMA_PASIEN, p.NO_RM, p.NIK AS NIK_PASIEN,
               d.NAMA_DOKTER, COALESCE(d.BIAYA_JASA, 0) AS BIAYA_JASA, pl.NAMA_POLI,
               a.NOMOR_ANTRIAN,
               COALESCE((
                   SELECT SUM(rd.JUMLAH * o.HARGA)
                   FROM RESEP r
                   JOIN RESEP_DETAIL rd ON rd.ID_RESEP = r.ID_RESEP
                   JOIN OBAT o ON o.ID_OBAT = rd.ID_OBAT
                   WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                     AND COALESCE(r.STATUS_RESEP, '') <> 'Dibatalkan'
               ), 0) AS BIAYA_OBAT_RAW,
               (
                   SELECT GROUP_CONCAT(CONCAT('#R', r2.ID_RESEP, ' (', r2.STATUS_RESEP, ')') ORDER BY r2.ID_RESEP ASC SEPARATOR ', ')
                   FROM RESEP r2
                   WHERE r2.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                     AND COALESCE(r2.STATUS_RESEP, '') <> 'Dibatalkan'
               ) AS INFO_RESEP,
               (
                   SELECT COUNT(*)
                   FROM RESEP r3
                   WHERE r3.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                     AND COALESCE(r3.STATUS_RESEP, '') <> 'Dibatalkan'
               ) AS JUMLAH_RESEP,
               (
                   SELECT MIN(r4.ID_RESEP)
                   FROM RESEP r4
                   WHERE r4.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                     AND COALESCE(r4.STATUS_RESEP, '') <> 'Dibatalkan'
               ) AS FIRST_RESEP_ID
        FROM KUNJUNGAN k
        JOIN PASIEN p ON p.NO_RM = k.NO_RM
        JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
        JOIN POLI pl ON pl.ID_POLI = d.ID_POLI
        LEFT JOIN ANTRIAN a ON a.ID_ANTRIAN = k.ID_ANTRIAN
        WHERE " . implode(' AND ', $where) . "
        ORDER BY
            (JUMLAH_RESEP > 0 OR UPPER(TRIM(COALESCE(k.STATUS_KUNJUNGAN, ''))) = 'SELESAI') DESC,
            (FIRST_RESEP_ID IS NULL) ASC,
            FIRST_RESEP_ID ASC,
            k.TANGGAL_KUNJUNGAN ASC,
            k.ID_KUNJUNGAN ASC
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    if (empty($rows)) {
        return [];
    }

    $kids      = implode(',', array_unique(array_map(fn($r) => (int) $r['ID_KUNJUNGAN'], $rows)));
    $item_rows = db_all(
        $conn,
        "SELECT r.ID_KUNJUNGAN, r.ID_RESEP, r.STATUS_RESEP,
                o.NAMA_OBAT, o.SATUAN, o.HARGA, rd.JUMLAH, rd.ATURAN_PAKAI,
                (rd.JUMLAH * o.HARGA) AS SUBTOTAL
         FROM RESEP r
         JOIN RESEP_DETAIL rd ON rd.ID_RESEP = r.ID_RESEP
         JOIN OBAT o ON o.ID_OBAT = rd.ID_OBAT
         WHERE r.ID_KUNJUNGAN IN ({$kids})
           AND COALESCE(r.STATUS_RESEP, '') <> 'Dibatalkan'
         ORDER BY r.ID_RESEP ASC, rd.ID_RESEP_DETAIL ASC"
    );

    $items_by_kunjungan = [];
    foreach ($item_rows as $it) {
        $items_by_kunjungan[(int) $it['ID_KUNJUNGAN']][] = $it;
    }

    $output = [];
    foreach ($rows as $idx => $r) {
        $kid = (int) $r['ID_KUNJUNGAN'];

        $output[] = [
            'urutan'           => $idx + 1,
            'id'               => $kid,
            'tanggal'          => $r['TANGGAL_KUNJUNGAN'],
            'antrian'          => $r['NOMOR_ANTRIAN'] ?? '',
            'status_kunjungan' => $r['STATUS_KUNJUNGAN'] ?? 'Selesai',
            'jenis'            => $r['JENIS_PEMBAYARAN'] ?: 'Umum',
            'nama'             => $r['NAMA_PASIEN'],
            'rm'               => $r['NO_RM'],
            'nik'              => $r['NIK_PASIEN'] ?? '',
            'poli'             => $r['NAMA_POLI'],
            'dokter'           => $r['NAMA_DOKTER'],
            'diagnosis'        => $r['DIAGNOSIS'] ?? '',
            'info_resep'       => $r['INFO_RESEP'] ?? '',
            'jumlah_resep'     => (int) $r['JUMLAH_RESEP'],
            'first_resep_id'   => (int) ($r['FIRST_RESEP_ID'] ?? 0),
            'periksa'          => (float) $r['BIAYA_JASA'],
            'obat'             => (float) $r['BIAYA_OBAT_RAW'],
            'items_obat'       => $items_by_kunjungan[$kid] ?? [],
        ];
    }

    return $output;
}

// =========================================================================
// AJAX: CARI KUNJUNGAN PASIEN UMUM BELUM LUNAS BERDASARKAN NO. RM / NAMA / NIK
// =========================================================================
if (isset($_GET['cari_rm'])) {
    header('Content-Type: application/json; charset=utf-8');
    $kata = trim((string) $_GET['cari_rm']);
    echo json_encode($kata !== '' ? get_kunjungan_belum_lunas($conn, $kata) : []);
    exit;
}

// =========================================================================
// SIMPAN PEMBAYARAN (POST + PRG — KHUSUS PASIEN UMUM)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_pembayaran'])) {
    $transaksi = false;

    try {
        if (!hash_equals($_SESSION['csrf_pembayaran'], $_POST['csrf_token'] ?? '')) {
            throw new Exception('Sesi formulir tidak valid. Silakan muat ulang halaman.');
        }

        $id     = (int) ($_POST['id_kunjungan'] ?? 0);
        $metode = trim((string) ($_POST['metode_bayar'] ?? ''));

        if ($id <= 0 || !in_array($metode, ['Tunai', 'Debit'], true)) {
            throw new Exception('Pilih kunjungan pasien Umum dan metode pembayaran (Tunai / Debit) yang valid.');
        }

        mysqli_begin_transaction($conn);
        $transaksi = true;

        $sql = mysqli_prepare($conn, "
            SELECT k.NO_RM, k.JENIS_PEMBAYARAN, k.STATUS_KUNJUNGAN,
                   p.NAMA_PASIEN, COALESCE(d.BIAYA_JASA, 0) AS BIAYA_JASA,
                   COALESCE((
                       SELECT SUM(rd.JUMLAH * o.HARGA)
                       FROM RESEP r
                       JOIN RESEP_DETAIL rd ON rd.ID_RESEP = r.ID_RESEP
                       JOIN OBAT o ON o.ID_OBAT = rd.ID_OBAT
                       WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                         AND COALESCE(r.STATUS_RESEP, '') <> 'Dibatalkan'
                   ), 0) AS OBAT,
                   (
                       SELECT COUNT(*)
                       FROM RESEP r2
                       WHERE r2.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                         AND COALESCE(r2.STATUS_RESEP, '') <> 'Dibatalkan'
                   ) AS ADA_RESEP
            FROM KUNJUNGAN k
            JOIN PASIEN p ON p.NO_RM = k.NO_RM
            JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
            WHERE k.ID_KUNJUNGAN = ?
            FOR UPDATE
        ");

        mysqli_stmt_bind_param($sql, 'i', $id);
        mysqli_stmt_execute($sql);
        $k = mysqli_fetch_assoc(mysqli_stmt_get_result($sql));
        mysqli_stmt_close($sql);

        if (!$k) {
            throw new Exception('Data kunjungan pasien tidak ditemukan.');
        }

        if (strcasecmp(trim((string) ($k['STATUS_KUNJUNGAN'] ?? '')), 'Batal') === 0) {
            throw new Exception('Kunjungan berstatus Batal tidak dapat diproses pembayarannya.');
        }

        if (strtoupper(trim((string) $k['JENIS_PEMBAYARAN'])) === 'BPJS') {
            throw new Exception('Pasien kategori BPJS ditanggung otomatis (Bebas Kasir) dan tidak perlu diproses melalui kasir.');
        }

        $cek_pb = mysqli_prepare($conn, 'SELECT ID_PEMBAYARAN, STATUS_BAYAR FROM PEMBAYARAN WHERE ID_KUNJUNGAN = ? ORDER BY ID_PEMBAYARAN DESC LIMIT 1 FOR UPDATE');
        mysqli_stmt_bind_param($cek_pb, 'i', $id);
        mysqli_stmt_execute($cek_pb);
        $existing_pb = mysqli_fetch_assoc(mysqli_stmt_get_result($cek_pb));
        mysqli_stmt_close($cek_pb);

        if ($existing_pb && strcasecmp(trim((string) $existing_pb['STATUS_BAYAR']), 'Lunas') === 0) {
            throw new Exception('Tagihan kunjungan ini sudah berstatus Lunas.');
        }

        $periksa = (float) $k['BIAYA_JASA'];
        $obat    = (float) $k['OBAT'];
        $total   = $periksa + $obat;

        $akun = (int) (
            $_SESSION['id_akun']
            ?? $_SESSION['ID_AKUN']
            ?? $_SESSION['user']['id_akun']
            ?? $_SESSION['user']['ID_AKUN']
            ?? $_SESSION['id_user']
            ?? 0
        );
        if ($akun <= 0) {
            $res_ak = @mysqli_query($conn, 'SELECT ID_AKUN FROM AKUN ORDER BY ID_AKUN ASC LIMIT 1');
            if ($res_ak && ($row_ak = mysqli_fetch_assoc($res_ak))) {
                $akun = (int) $row_ak['ID_AKUN'];
            }
        }

        if ($existing_pb) {
            $id_pembayaran_baru = (int) $existing_pb['ID_PEMBAYARAN'];
            $upd = mysqli_prepare($conn, "
                UPDATE PEMBAYARAN
                SET ID_AKUN = COALESCE(NULLIF(?, 0), ID_AKUN),
                    TANGGAL_BAYAR = CURDATE(),
                    BIAYA_PERIKSA = ?,
                    BIAYA_OBAT = ?,
                    TOTAL_BIAYA = ?,
                    METODE_BAYAR = ?,
                    STATUS_BAYAR = 'Lunas'
                WHERE ID_PEMBAYARAN = ?
            ");
            mysqli_stmt_bind_param($upd, 'idddsi', $akun, $periksa, $obat, $total, $metode, $id_pembayaran_baru);
            mysqli_stmt_execute($upd);
            mysqli_stmt_close($upd);
        } else {
            $ins = mysqli_prepare($conn, "
                INSERT INTO PEMBAYARAN
                (ID_AKUN, ID_KUNJUNGAN, TANGGAL_BAYAR, BIAYA_PERIKSA,
                 BIAYA_OBAT, TOTAL_BIAYA, METODE_BAYAR, STATUS_BAYAR)
                VALUES (NULLIF(?, 0), ?, CURDATE(), ?, ?, ?, ?, 'Lunas')
            ");
            mysqli_stmt_bind_param($ins, 'iiddds', $akun, $id, $periksa, $obat, $total, $metode);
            mysqli_stmt_execute($ins);
            $id_pembayaran_baru = (int) mysqli_insert_id($conn);
            mysqli_stmt_close($ins);
        }

        mysqli_commit($conn);
        $transaksi = false;

        $info_farmasi = ((int) $k['ADA_RESEP'] > 0)
            ? ' Instalasi Farmasi kini dapat menyiapkan dan mencetak resep pasien.'
            : '';

        $_SESSION['flash_success'] = "Pembayaran #P{$id_pembayaran_baru} atas nama {$k['NAMA_PASIEN']} ({$k['NO_RM']}) sebesar " . rp($total) . " berhasil disimpan (Lunas).{$info_farmasi}";
        $_SESSION['last_paid_id']  = $id_pembayaran_baru;
        redirect('pembayaran.php');

    } catch (Throwable $e) {
        if ($transaksi) {
            @mysqli_rollback($conn);
        }
        error_log($e->getMessage());
        $_SESSION['flash_error'] = $e instanceof mysqli_sql_exception
            ? 'Pembayaran gagal diproses (Kendala Database: ' . $e->getMessage() . ').'
            : $e->getMessage();
        redirect('pembayaran.php');
    }
}

// =========================================================================
// AMBIL DATA UNTUK TAMPILAN (ANTRIAN TAGIHAN UMUM, RINGKASAN, RIWAYAT)
// =========================================================================
$antrean_tagihan     = get_kunjungan_belum_lunas($conn);
$preselect_kunjungan = (int) ($_GET['id_kunjungan'] ?? 0);
$preselect_rm        = trim((string) ($_GET['no_rm'] ?? ''));

$ringkasan = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT COUNT(*) AS transaksi,
           COALESCE(SUM(TOTAL_BIAYA), 0) AS pendapatan,
           COALESCE(SUM(STATUS_BAYAR = 'Lunas'), 0) AS lunas
    FROM PEMBAYARAN
    WHERE TANGGAL_BAYAR >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
      AND TANGGAL_BAYAR < DATE_FORMAT(CURDATE() + INTERVAL 1 MONTH, '%Y-%m-01')
"));

$tanggal = trim((string) ($_GET['tanggal'] ?? ''));
$cari    = trim((string) ($_GET['keyword'] ?? ''));

$sql_riwayat = "
    SELECT pb.*, p.NAMA_PASIEN, p.NO_RM, k.JENIS_PEMBAYARAN, d.NAMA_DOKTER, pl.NAMA_POLI
    FROM PEMBAYARAN pb
    JOIN KUNJUNGAN k ON k.ID_KUNJUNGAN = pb.ID_KUNJUNGAN
    JOIN PASIEN p ON p.NO_RM = k.NO_RM
    JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
    JOIN POLI pl ON pl.ID_POLI = d.ID_POLI
    WHERE pb.STATUS_BAYAR = 'Lunas'
";

$params = [];
$types  = '';

if ($tanggal !== '') {
    $sql_riwayat .= ' AND DATE(pb.TANGGAL_BAYAR) = ?';
    $params[]     = $tanggal;
    $types       .= 's';
}

if ($cari !== '') {
    $sql_riwayat .= ' AND (p.NAMA_PASIEN LIKE ? OR p.NO_RM LIKE ?)';
    array_push($params, "%{$cari}%", "%{$cari}%");
    $types .= 'ss';
}

$sql_riwayat .= ' ORDER BY pb.TANGGAL_BAYAR DESC, pb.ID_PEMBAYARAN DESC';
$stmt = mysqli_prepare($conn, $sql_riwayat);
if ($params) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
}
mysqli_stmt_execute($stmt);
$riwayat_rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="min-w-0 flex-1 p-5 md:p-8">

    <!-- HEADER -->
    <header class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-6 text-slate-800 shadow-sm">
        <div>
            <p class="text-sm text-slate-500">Keuangan &amp; Kasir Klinik</p>
            <h1 class="text-2xl font-bold text-slate-900">Manajemen Pembayaran</h1>
            <p class="mt-0.5 text-xs text-slate-500">Pelunasan pasien <b>Umum</b> membuka akses penyiapan &amp; cetak resep di Instalasi Farmasi. Pasien <b>BPJS</b> bebas kasir dan otomatis tercatat lunas (Rp 0).</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="obat.php?tab=resep"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                Instalasi Farmasi &rarr;
            </a>
            <button type="button" onclick="document.getElementById('formBayar').scrollIntoView({behavior:'smooth'})"
                class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">
                + Input Pembayaran
            </button>
        </div>
    </header>

    <?php if ($flash_success): ?>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <span><?= e($flash_success) ?></span>
            <?php if ($last_paid_id > 0): ?>
                <div class="flex shrink-0 items-center gap-1.5">
                    <button type="button" onclick="cetakPembayaranLangsung(<?= $last_paid_id ?>, 'a4')"
                        class="inline-flex items-center gap-1 rounded-lg border border-blue-300 bg-blue-50 px-3 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-100">
                        Cetak Kuitansi A4
                    </button>
                    <button type="button" onclick="cetakPembayaranLangsung(<?= $last_paid_id ?>, 'struk')"
                        class="inline-flex items-center gap-1 rounded-lg border border-blue-300 bg-white px-3 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-50">
                        Struk 80mm
                    </button>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($flash_error): ?>
        <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($flash_error) ?></div>
    <?php endif; ?>

    <!-- RINGKASAN (UMUM + BPJS REAL-TIME) -->
    <section class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-amber-600">Menunggu Pembayaran</p>
            <p class="mt-2 text-2xl font-bold text-amber-600"><?= count($antrean_tagihan) ?> <span class="text-xs font-normal text-slate-500">kunjungan Umum</span></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Transaksi Bulan Ini</p>
            <p class="mt-2 text-2xl font-bold text-slate-800"><?= number_format((int) $ringkasan['transaksi']) ?> <span class="text-xs font-normal text-slate-500">Umum &amp; BPJS</span></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-emerald-700">Transaksi Lunas</p>
            <p class="mt-2 text-2xl font-bold text-emerald-700"><?= number_format((int) $ringkasan['lunas']) ?> <span class="text-xs font-normal text-slate-500">Umum &amp; BPJS</span></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-teal-700">Pendapatan Bulan Ini</p>
            <p class="mt-2 text-2xl font-bold text-teal-700"><?= rp($ringkasan['pendapatan']) ?></p>
        </div>
    </section>

    <!-- ANTREAN TAGIHAN BELUM LUNAS (PRIORITAS FIFO DULU-DULUAN) -->
    <section class="mb-7 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <div>
                <h2 class="text-base font-bold text-slate-900">Antrean Tagihan Pasien Umum (Belum Lunas)</h2>
                <p class="text-xs text-slate-500">Urutan prioritas otomatis (<b>FIFO</b>): siapa yang lebih dulu diresepkan dokter langsung masuk ke urutan paling atas.</p>
            </div>
            <input type="text" id="cariAntreanBayar" onkeyup="filterAntreanBayar()" placeholder="Filter No. RM, nama, dokter..."
                class="w-60 rounded-lg border border-slate-300 px-3 py-1.5 text-xs outline-none focus:border-teal-600">
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-5 py-3">Prioritas</th>
                        <th class="px-5 py-3">Tanggal &amp; Antrean</th>
                        <th class="px-5 py-3">Pasien &amp; Kategori</th>
                        <th class="px-5 py-3">Poli &amp; Dokter</th>
                        <th class="px-5 py-3">Status Periksa &amp; Resep</th>
                        <th class="px-5 py-3 text-right">Total Tagihan</th>
                        <th class="px-5 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($antrean_tagihan)): ?>
                        <tr>
                            <td colspan="7" class="px-6 py-7 text-center text-xs text-slate-500">
                                Tidak ada tagihan pasien Umum yang tertunda saat ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($antrean_tagihan as $a): ?>
                            <?php
                            $total_tagihan = $a['periksa'] + $a['obat'];
                            $sudah_selesai = strcasecmp(trim((string) $a['status_kunjungan']), 'Selesai') === 0;
                            $is_utama      = ($a['urutan'] === 1 && ($a['jumlah_resep'] > 0 || $sudah_selesai));
                            ?>
                            <tr class="baris-antrean-bayar <?= $is_utama ? 'bg-teal-50/40 hover:bg-teal-50/70' : 'hover:bg-slate-50' ?>">
                                <td class="whitespace-nowrap px-5 py-3.5">
                                    <?php if ($is_utama): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full border border-teal-300 bg-teal-100 px-2.5 py-0.5 text-[11px] font-bold text-teal-900">
                                            #1 &bull; Berikutnya
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 font-mono text-xs font-semibold text-slate-700">
                                            #<?= (int) $a['urutan'] ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="whitespace-nowrap px-5 py-3.5">
                                    <div class="font-medium text-slate-800"><?= date('d/m/Y', strtotime($a['tanggal'])) ?></div>
                                    <div class="mt-0.5 font-mono text-[11px] text-slate-500">
                                        #K<?= $a['id'] ?><?= $a['antrian'] ? ' &bull; ' . e($a['antrian']) : '' ?>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="font-semibold text-slate-900"><?= e($a['nama']) ?></div>
                                    <div class="mt-0.5 flex items-center gap-1.5 text-xs">
                                        <span class="font-mono text-slate-500"><?= e($a['rm']) ?></span>
                                        <span class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-800">
                                            <?= e($a['jenis']) ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="font-medium text-teal-700"><?= e($a['poli']) ?></div>
                                    <div class="text-xs text-slate-500"><?= e($a['dokter']) ?></div>
                                </td>
                                <td class="px-5 py-3.5 text-xs">
                                    <div class="mb-1">
                                        <?php if ($sudah_selesai): ?>
                                            <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700">
                                                Periksa Selesai
                                            </span>
                                        <?php else: ?>
                                            <span class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700">
                                                <?= e($a['status_kunjungan'] ?: 'Dalam Pemeriksaan') ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($a['jumlah_resep'] > 0): ?>
                                        <span class="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 font-semibold text-teal-800">
                                            <?= e($a['info_resep']) ?>
                                        </span>
                                        <p class="mt-0.5 text-[11px] text-slate-500"><?= count($a['items_obat']) ?> item obat diresepkan</p>
                                    <?php else: ?>
                                        <span class="text-slate-400">Tanpa resep obat</span>
                                    <?php endif; ?>
                                </td>
                                <td class="whitespace-nowrap px-5 py-3.5 text-right">
                                    <div class="font-bold text-slate-900"><?= rp($total_tagihan) ?></div>
                                    <div class="text-[11px] text-slate-500">
                                        Jasa <?= rp($a['periksa']) ?> + Obat <?= rp($a['obat']) ?>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-5 py-3.5 text-center">
                                    <button type="button" onclick="pilihAntreanTagihan(<?= $a['id'] ?>)"
                                        class="rounded-lg bg-teal-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-teal-800">
                                        Proses Bayar
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- FORM PEMBAYARAN -->
    <section id="formBayar" class="mb-7 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3">
            <div>
                <h2 class="text-base font-bold text-slate-900">Input Pembayaran Baru (Pasien Umum)</h2>
                <p class="text-xs text-slate-500">Cari No. RM / Nama / NIK pasien Umum atau pilih langsung dari daftar antrean di atas.</p>
            </div>
            <button type="button" onclick="resetFormPembayaran()"
                class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-50">
                Reset Form
            </button>
        </div>

        <form method="POST" id="formTransaksiBayar" class="space-y-5">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pembayaran']) ?>">
            <input type="hidden" name="simpan_pembayaran" value="1">

            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label for="nomorRM" class="mb-1.5 block text-xs font-semibold text-slate-700">Cari Pasien Umum (No. RM / Nama / NIK)</label>
                    <div class="flex gap-2">
                        <input id="nomorRM" type="text" autocomplete="off"
                            onkeydown="if(event.key === 'Enter'){ event.preventDefault(); cariPasien(); }"
                            placeholder="Ketik No. RM (RM001) atau nama pasien..."
                            class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-teal-600">
                        <button type="button" onclick="cariPasien()"
                            class="shrink-0 rounded-lg bg-slate-800 px-4 py-2.5 text-xs font-semibold text-white hover:bg-slate-900">
                            Cari
                        </button>
                    </div>
                    <p id="infoPasien" class="mt-1.5 text-xs text-slate-500"></p>
                </div>

                <div>
                    <label for="kunjungan" class="mb-1.5 block text-xs font-semibold text-slate-700">Pilih Kunjungan Belum Dibayar <span class="text-rose-500">*</span></label>
                    <select name="id_kunjungan" id="kunjungan" required
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-teal-600">
                        <option value="">-- Pilih atau cari kunjungan pasien --</option>
                    </select>
                </div>
            </div>

            <!-- PERINGATAN JIKA PEMERIKSAAN BELUM SELESAI -->
            <div id="warnBelumSelesai" class="hidden rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800">
                <b>Perhatian:</b> Status kunjungan pasien ini masih dalam pemeriksaan dokter. Pastikan dokter sudah selesai menginput resep sebelum pelunasan agar biaya obat ikut terhitung.
            </div>

            <!-- RINCIAN ITEM OBAT DARI RESEP DOKTER -->
            <div id="boxRincianObat" class="hidden rounded-xl border border-slate-200 bg-slate-50/70 p-4">
                <div class="mb-2.5 flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs font-bold uppercase tracking-wider text-slate-700">Rincian Obat dari Resep Dokter</span>
                    <span id="badgeInfoResepForm" class="rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-800">-</span>
                </div>
                <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                    <table class="w-full text-left text-xs">
                        <thead class="border-b border-slate-200 bg-slate-100 uppercase text-slate-600">
                            <tr>
                                <th class="px-3 py-2">Nama Obat</th>
                                <th class="px-3 py-2 text-center">Jumlah</th>
                                <th class="px-3 py-2 text-right">Harga Satuan</th>
                                <th class="px-3 py-2 text-right">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyRincianObatBayar" class="divide-y divide-slate-100"></tbody>
                    </table>
                </div>
            </div>

            <div class="grid gap-4 md:grid-cols-3">
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <p class="text-xs text-slate-500">Biaya Pemeriksaan Dokter</p>
                    <b id="periksa" class="mt-1.5 block text-lg text-slate-900">Rp 0</b>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <p class="text-xs text-slate-500">Biaya Obat &amp; Resep</p>
                    <b id="obat" class="mt-1.5 block text-lg text-slate-900">Rp 0</b>
                </div>
                <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                    <p class="text-xs font-medium text-emerald-800">Total Pembayaran</p>
                    <b id="total" class="mt-1 block text-2xl text-emerald-800">Rp 0</b>
                    <small id="jenis" class="text-[11px] font-medium text-emerald-700"></small>
                </div>
            </div>

            <div id="infoSinkronFarmasi" class="hidden rounded-xl border border-teal-200 bg-teal-50/70 px-4 py-3 text-xs text-teal-900">
                Setelah pembayaran ini disimpan sebagai <b>Lunas</b>, bagian Instalasi Farmasi otomatis dapat menyiapkan dan mencetak resep pasien di menu <b>Obat &amp; Resep</b>.
            </div>

            <div class="flex flex-wrap items-end gap-4 pt-1">
                <div class="w-full max-w-xs">
                    <label for="metodeSelect" class="mb-1.5 block text-xs font-semibold text-slate-700">Metode Pembayaran <span class="text-rose-500">*</span></label>
                    <input type="hidden" name="metode_bayar" id="metodeHidden" value="Tunai">
                    <select id="metodeSelect" onchange="ubahMetodeBayar(this.value)"
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-teal-600">
                        <option value="Tunai">Tunai</option>
                        <option value="Debit">Debit</option>
                    </select>
                </div>

                <!-- KALKULATOR KEMBALIAN KHUSUS TUNAI -->
                <div id="boxKalkulatorTunai" class="flex flex-wrap items-end gap-3">
                    <div>
                        <label for="uangDiterima" class="mb-1.5 block text-xs font-semibold text-slate-700">Uang Diterima (Opsional)</label>
                        <input type="number" id="uangDiterima" min="0" step="500" oninput="hitungKembalian()"
                            placeholder="Contoh: 100000"
                            class="w-44 rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-teal-600">
                    </div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3.5 py-2">
                        <span class="block text-[10px] font-semibold uppercase tracking-wider text-slate-400">Kembalian</span>
                        <span id="teksKembalian" class="text-sm font-bold text-slate-700">Rp 0</span>
                    </div>
                </div>

                <button type="submit" id="btnSimpanBayar"
                    class="rounded-lg bg-emerald-700 px-6 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-800">
                    Simpan Pembayaran (Lunas)
                </button>
            </div>
        </form>
    </section>

    <!-- FILTER RIWAYAT -->
    <section class="mb-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="mb-3 text-sm font-bold text-slate-800">Filter Riwayat Pembayaran</h2>
        <form method="GET" class="grid gap-3 md:grid-cols-4">
            <input name="keyword" value="<?= e($cari) ?>" placeholder="Cari nama pasien atau No. RM..."
                class="rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600 md:col-span-2">
            <input type="date" name="tanggal" value="<?= e($tanggal) ?>"
                class="rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-600">
            <div class="flex gap-2">
                <button type="submit" class="w-full rounded-lg bg-slate-800 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-900">
                    Filter
                </button>
                <?php if ($cari !== '' || $tanggal !== ''): ?>
                    <a href="pembayaran.php" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <!-- RIWAYAT PEMBAYARAN (UMUM + BPJS OTOMATIS) -->
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-6 py-4">
            <h2 class="text-base font-bold text-slate-900">Riwayat Pembayaran Lunas</h2>
            <p class="text-xs text-slate-500">Mencakup pelunasan pasien <b>Umum</b> serta verifikasi otomatis pasien <b>BPJS (Rp 0)</b>. Kuitansi A4 dan struk 80mm dapat dicetak langsung di halaman ini.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <?php foreach (['ID', 'Tanggal', 'Pasien', 'Biaya Periksa', 'Biaya Obat', 'Total', 'Metode', 'Status', 'Aksi'] as $h): ?>
                            <th class="whitespace-nowrap px-5 py-3.5"><?= $h ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                <?php if (!empty($riwayat_rows)): ?>
                    <?php foreach ($riwayat_rows as $r):
                        $id_pb   = (int) $r['ID_PEMBAYARAN'];
                        $is_bpjs = strtoupper(trim((string) ($r['METODE_BAYAR'] ?? ''))) === 'BPJS';
                    ?>
                    <tr class="hover:bg-slate-50">
                        <td class="whitespace-nowrap px-5 py-4 font-mono text-xs font-bold text-slate-700">#P<?= $id_pb ?></td>
                        <td class="whitespace-nowrap px-5 py-4 text-slate-600"><?= date('d/m/Y', strtotime($r['TANGGAL_BAYAR'])) ?></td>
                        <td class="px-5 py-4">
                            <div class="font-semibold text-slate-900"><?= e($r['NAMA_PASIEN']) ?></div>
                            <div class="font-mono text-xs text-slate-500"><?= e($r['NO_RM']) ?></div>
                        </td>
                        <td class="whitespace-nowrap px-5 py-4 text-slate-700"><?= rp($r['BIAYA_PERIKSA']) ?></td>
                        <td class="whitespace-nowrap px-5 py-4 text-slate-700"><?= rp($r['BIAYA_OBAT']) ?></td>
                        <td class="whitespace-nowrap px-5 py-4 font-bold text-emerald-700"><?= rp($r['TOTAL_BIAYA']) ?></td>
                        <td class="whitespace-nowrap px-5 py-4">
                            <?php if ($is_bpjs): ?>
                                <span class="rounded-full border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-xs font-semibold text-sky-700">
                                    BPJS (Otomatis)
                                </span>
                            <?php else: ?>
                                <span class="text-slate-700"><?= e($r['METODE_BAYAR']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="whitespace-nowrap px-5 py-4">
                            <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700">
                                Lunas
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-5 py-4">
                            <div class="inline-flex items-center gap-1.5">
                                <button type="button" onclick="cetakPembayaranLangsung(<?= $id_pb ?>, 'a4')" title="Cetak Kuitansi Pembayaran A4"
                                    class="inline-flex items-center gap-1 rounded-lg border border-blue-300 bg-blue-50 px-2.5 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-100">
                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                                    Kuitansi A4
                                </button>
                                <button type="button" onclick="cetakPembayaranLangsung(<?= $id_pb ?>, 'struk')" title="Cetak Struk Thermal 80mm"
                                    class="inline-flex items-center gap-1 rounded-lg border border-blue-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-50">
                                    Struk 80mm
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="9" class="p-10 text-center text-slate-400">Belum ada riwayat pembayaran lunas.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- IFRAME TERSEMBUNYI UNTUK PRINT LANGSUNG DI TAB YANG SAMA -->
<iframe id="frameCetakBayar" class="hidden" aria-hidden="true"></iframe>

<script>
const rupiah       = n => 'Rp ' + Number(n || 0).toLocaleString('id-ID');
const antreanAwal  = <?= json_encode($antrean_tagihan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const pilih        = document.getElementById('kunjungan');
const metodeSelect = document.getElementById('metodeSelect');
const metodeHidden = document.getElementById('metodeHidden');
let dataKunjungan  = [...antreanAwal];
let totalTagihanAktif = 0;
let sedangMenyimpan   = false;

const escHtml = v => String(v ?? '').replace(/[&<>"']/g, c => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
}[c]));

function cetakPembayaranLangsung(idPembayaran, jenis = 'a4') {
    const frame = document.getElementById('frameCetakBayar');
    if (!frame) return;

    frame.onload = () => {
        try {
            frame.contentWindow.focus();
            frame.contentWindow.print();
        } catch (err) {
            window.print();
        }
    };
    frame.src = `pembayaran.php?print_bayar=${encodeURIComponent(idPembayaran)}&jenis=${encodeURIComponent(jenis)}&_t=${Date.now()}`;
}

function ubahMetodeBayar(val) {
    metodeHidden.value = val;
    const boxTunai = document.getElementById('boxKalkulatorTunai');
    if (val === 'Tunai') {
        boxTunai.classList.remove('hidden');
        hitungKembalian();
    } else {
        boxTunai.classList.add('hidden');
    }
}

function hitungKembalian() {
    const inputEl = document.getElementById('uangDiterima');
    const teksEl  = document.getElementById('teksKembalian');
    const bayar   = Number(inputEl.value || 0);

    if (!inputEl.value || bayar <= 0) {
        teksEl.textContent = rupiah(0);
        teksEl.className   = 'text-sm font-bold text-slate-700';
        return;
    }

    const selisih = bayar - totalTagihanAktif;
    if (selisih < 0) {
        teksEl.textContent = 'Kurang ' + rupiah(Math.abs(selisih));
        teksEl.className   = 'text-sm font-bold text-rose-600';
    } else {
        teksEl.textContent = rupiah(selisih);
        teksEl.className   = 'text-sm font-bold text-emerald-700';
    }
}

function isiDropdownKunjungan(list, autoSelectId = 0) {
    pilih.innerHTML = '<option value="">-- Pilih kunjungan pasien --</option>';
    list.forEach((d, i) => {
        const opt         = document.createElement('option');
        opt.value         = d.id;
        const resepTag    = d.jumlah_resep > 0 ? ` | ${d.info_resep}` : '';
        opt.textContent   = `#${d.urutan} • ${d.tanggal} • ${d.rm} - ${d.nama} (${d.poli} - ${d.dokter})${resepTag}`;
        opt.dataset.index = i;
        pilih.appendChild(opt);
    });

    if (autoSelectId > 0) {
        pilih.value = String(autoSelectId);
    } else if (list.length === 1) {
        pilih.value = String(list[0].id);
    }
    pilih.dispatchEvent(new Event('change'));
}

if (dataKunjungan.length > 0) {
    isiDropdownKunjungan(dataKunjungan, <?= $preselect_kunjungan ?>);
}

function pilihAntreanTagihan(idKunjungan) {
    dataKunjungan = [...antreanAwal];
    const target  = dataKunjungan.find(x => Number(x.id) === Number(idKunjungan));
    if (!target) return;

    document.getElementById('nomorRM').value         = target.rm;
    document.getElementById('infoPasien').textContent = `Pasien terpilih (Prioritas #${target.urutan}): ${target.nama} (${target.rm}) • ${target.poli}`;
    isiDropdownKunjungan(dataKunjungan, target.id);
    document.getElementById('formBayar').scrollIntoView({ behavior: 'smooth', block: 'start' });
}

async function cariPasien() {
    const rm   = document.getElementById('nomorRM').value.trim();
    const info = document.getElementById('infoPasien');

    if (!rm) {
        dataKunjungan    = [...antreanAwal];
        info.textContent = 'Menampilkan seluruh antrean kunjungan pasien Umum berdasarkan prioritas FIFO.';
        isiDropdownKunjungan(dataKunjungan);
        return;
    }

    info.textContent = 'Mencari data kunjungan belum lunas...';
    pilih.innerHTML  = '<option value="">Memuat data...</option>';

    try {
        const response = await fetch('?cari_rm=' + encodeURIComponent(rm));
        dataKunjungan  = await response.json();

        if (!dataKunjungan.length) {
            pilih.innerHTML  = '<option value="">-- Tidak ada kunjungan Umum belum dibayar --</option>';
            info.textContent = 'Pasien tidak ditemukan, sudah Lunas, atau merupakan pasien BPJS (otomatis Lunas Rp 0).';
            resetBiaya();
            return;
        }

        info.textContent = `Ditemukan ${dataKunjungan.length} kunjungan belum dibayar untuk "${rm}".`;
        isiDropdownKunjungan(dataKunjungan);
    } catch (error) {
        info.textContent = 'Gagal mengambil data kunjungan pasien.';
    }
}

function resetBiaya() {
    totalTagihanAktif = 0;
    ['periksa', 'obat', 'total'].forEach(id => document.getElementById(id).textContent = rupiah(0));
    document.getElementById('jenis').textContent = '';
    document.getElementById('uangDiterima').value = '';
    hitungKembalian();
    document.getElementById('boxRincianObat').classList.add('hidden');
    document.getElementById('infoSinkronFarmasi').classList.add('hidden');
    document.getElementById('warnBelumSelesai').classList.add('hidden');
}

function resetFormPembayaran() {
    document.getElementById('nomorRM').value         = '';
    document.getElementById('infoPasien').textContent = '';
    dataKunjungan = [...antreanAwal];
    isiDropdownKunjungan(dataKunjungan);
    resetBiaya();
}

pilih.addEventListener('change', () => {
    const option = pilih.options[pilih.selectedIndex];
    const d      = option && option.dataset.index !== undefined ? dataKunjungan[option.dataset.index] : null;

    if (!d) {
        resetBiaya();
        metodeSelect.value = 'Tunai';
        ubahMetodeBayar('Tunai');
        return;
    }

    const total = Number(d.periksa) + Number(d.obat);
    totalTagihanAktif = total;

    document.getElementById('periksa').textContent = rupiah(d.periksa);
    document.getElementById('obat').textContent    = rupiah(d.obat);
    document.getElementById('total').textContent   = rupiah(total);
    document.getElementById('jenis').textContent   = 'Kategori Umum • Pembayaran mandiri pasien';

    const belumSelesai = String(d.status_kunjungan || '').toLowerCase() !== 'selesai';
    document.getElementById('warnBelumSelesai').classList.toggle('hidden', !belumSelesai);

    ubahMetodeBayar(metodeSelect.value);

    const boxObat   = document.getElementById('boxRincianObat');
    const tbodyObat = document.getElementById('tbodyRincianObatBayar');
    const badgeRsp  = document.getElementById('badgeInfoResepForm');
    const infoFarm  = document.getElementById('infoSinkronFarmasi');

    if (Array.isArray(d.items_obat) && d.items_obat.length > 0) {
        badgeRsp.textContent = d.info_resep || 'Resep Dokter';
        tbodyObat.innerHTML  = d.items_obat.map(it => `
            <tr>
                <td class="px-3 py-2 font-medium text-slate-900">
                    ${escHtml(it.NAMA_OBAT)}
                    <span class="block text-[11px] font-normal text-slate-500">Aturan: ${escHtml(it.ATURAN_PAKAI)}</span>
                </td>
                <td class="px-3 py-2 text-center">${escHtml(it.JUMLAH)} ${escHtml(it.SATUAN)}</td>
                <td class="px-3 py-2 text-right text-slate-600">${rupiah(it.HARGA)}</td>
                <td class="px-3 py-2 text-right font-semibold text-slate-800">${rupiah(it.SUBTOTAL)}</td>
            </tr>
        `).join('');
        boxObat.classList.remove('hidden');
        infoFarm.classList.remove('hidden');
    } else {
        boxObat.classList.add('hidden');
        infoFarm.classList.add('hidden');
    }
});

document.getElementById('formTransaksiBayar').addEventListener('submit', e => {
    if (sedangMenyimpan) {
        e.preventDefault();
        return;
    }

    if (metodeHidden.value === 'Tunai') {
        const bayar = Number(document.getElementById('uangDiterima').value || 0);
        if (bayar > 0 && bayar < totalTagihanAktif) {
            e.preventDefault();
            alert('Nominal uang diterima lebih kecil dari total tagihan (' + rupiah(totalTagihanAktif) + ').');
            return;
        }
    }

    sedangMenyimpan = true;
    const btn = document.getElementById('btnSimpanBayar');
    btn.disabled = true;
    btn.textContent = 'Menyimpan...';
});

function filterAntreanBayar() {
    const kata = document.getElementById('cariAntreanBayar').value.toLowerCase();
    document.querySelectorAll('.baris-antrean-bayar').forEach(tr => {
        tr.style.display = tr.textContent.toLowerCase().includes(kata) ? '' : 'none';
    });
}

<?php if ($preselect_rm !== '' && $preselect_kunjungan === 0): ?>
document.getElementById('nomorRM').value = <?= json_encode($preselect_rm) ?>;
cariPasien();
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>