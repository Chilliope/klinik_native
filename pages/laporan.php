<?php
session_start();
require_once '../includes/auth.php';
require_login();

$conn = $conn ?? $koneksi;
if (!$conn) die('Koneksi database tidak ditemukan.');

$page_title = 'Laporan';

function formatRupiah($angka) {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

/* FILTER TANGGAL */
$tanggal_awal = $_GET['tanggal_awal'] ?? date('Y-m-01');
$tanggal_akhir = $_GET['tanggal_akhir'] ?? date('Y-m-d');

$awal = DateTime::createFromFormat('Y-m-d', $tanggal_awal);
$akhir = DateTime::createFromFormat('Y-m-d', $tanggal_akhir);

if (!$awal || !$akhir || $awal->format('Y-m-d') !== $tanggal_awal ||
    $akhir->format('Y-m-d') !== $tanggal_akhir || $tanggal_awal > $tanggal_akhir) {
    $tanggal_awal = date('Y-m-01');
    $tanggal_akhir = date('Y-m-d');
}

/* RINGKASAN */
$stmt = $conn->prepare("
    SELECT
        (SELECT COUNT(*) FROM KUNJUNGAN
         WHERE TANGGAL_KUNJUNGAN BETWEEN ? AND ?) AS kunjungan,
        (SELECT COUNT(*) FROM PEMBAYARAN
         WHERE TANGGAL_BAYAR BETWEEN ? AND ?) AS transaksi,
        (SELECT COALESCE(SUM(TOTAL_BIAYA),0) FROM PEMBAYARAN
         WHERE TANGGAL_BAYAR BETWEEN ? AND ?
         AND STATUS_BAYAR='Lunas') AS pendapatan
");
$stmt->bind_param(
    'ssssss',
    $tanggal_awal, $tanggal_akhir,
    $tanggal_awal, $tanggal_akhir,
    $tanggal_awal, $tanggal_akhir
);
$stmt->execute();
$ringkasan = $stmt->get_result()->fetch_assoc();
$stmt->close();

/* DATA KUNJUNGAN */
$stmt = $conn->prepare("
    SELECT k.ID_KUNJUNGAN, k.TANGGAL_KUNJUNGAN, k.NO_RM,
           p.NAMA_PASIEN, d.NAMA_DOKTER, po.NAMA_POLI,
           k.DIAGNOSIS, k.JENIS_PEMBAYARAN, k.STATUS_KUNJUNGAN
    FROM KUNJUNGAN k
    JOIN PASIEN p ON p.NO_RM=k.NO_RM
    JOIN DOKTER d ON d.ID_DOKTER=k.ID_DOKTER
    LEFT JOIN POLI po ON po.ID_POLI=d.ID_POLI
    WHERE k.TANGGAL_KUNJUNGAN BETWEEN ? AND ?
    ORDER BY k.TANGGAL_KUNJUNGAN DESC
");
$stmt->bind_param('ss', $tanggal_awal, $tanggal_akhir);
$stmt->execute();
$data_kunjungan = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* DATA PEMBAYARAN */
$stmt = $conn->prepare("
    SELECT b.ID_PEMBAYARAN, b.TANGGAL_BAYAR, b.METODE_BAYAR,
           b.BIAYA_PERIKSA, b.BIAYA_OBAT, b.TOTAL_BIAYA,
           b.STATUS_BAYAR, k.NO_RM, p.NAMA_PASIEN
    FROM PEMBAYARAN b
    JOIN KUNJUNGAN k ON k.ID_KUNJUNGAN=b.ID_KUNJUNGAN
    JOIN PASIEN p ON p.NO_RM=k.NO_RM
    WHERE b.TANGGAL_BAYAR BETWEEN ? AND ?
    ORDER BY b.TANGGAL_BAYAR DESC
");
$stmt->bind_param('ss', $tanggal_awal, $tanggal_akhir);
$stmt->execute();
$data_pembayaran = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* EXPORT EXCEL */
if (isset($_GET['export'])) {
    $nama_file = 'Laporan_Klinik_' . $tanggal_awal . '_' . $tanggal_akhir . '.xls';

    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nama_file . '"');
    header('Cache-Control: max-age=0');

    echo "\xEF\xBB\xBF";
    ?>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            table { border-collapse: collapse; width: 100%; }
            th, td { border: 1px solid black; padding: 6px; }
            th { background: #ddd; font-weight: bold; }
            h2 { text-align: center; }
        </style>
    </head>
    <body>
        <h2>KLINIK SEHAT SENTOSA</h2>
        <h3>LAPORAN PELAYANAN KLINIK</h3>
        <p>Periode: <?= e($tanggal_awal) ?> sampai <?= e($tanggal_akhir) ?></p>

        <table>
            <tr><th colspan="2">RINGKASAN LAPORAN</th></tr>
            <tr><td>Total Kunjungan</td><td><?= $ringkasan['kunjungan'] ?></td></tr>
            <tr><td>Total Transaksi</td><td><?= $ringkasan['transaksi'] ?></td></tr>
            <tr><td>Pendapatan Lunas</td><td><?= $ringkasan['pendapatan'] ?></td></tr>
        </table>

        <br>
        <table>
            <tr><th colspan="9">LAPORAN KUNJUNGAN PASIEN</th></tr>
            <tr>
                <th>No.</th><th>Tanggal</th><th>No. RM</th>
                <th>Nama Pasien</th><th>Dokter</th><th>Poli</th>
                <th>Diagnosis</th><th>Jenis Bayar</th><th>Status</th>
            </tr>
            <?php foreach ($data_kunjungan as $i => $r): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= e($r['TANGGAL_KUNJUNGAN']) ?></td>
                <td><?= e($r['NO_RM']) ?></td>
                <td><?= e($r['NAMA_PASIEN']) ?></td>
                <td><?= e($r['NAMA_DOKTER']) ?></td>
                <td><?= e($r['NAMA_POLI'] ?? '-') ?></td>
                <td><?= e($r['DIAGNOSIS'] ?: '-') ?></td>
                <td><?= e($r['JENIS_PEMBAYARAN']) ?></td>
                <td><?= e($r['STATUS_KUNJUNGAN']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>

        <br>
        <table>
            <tr><th colspan="9">LAPORAN PEMBAYARAN</th></tr>
            <tr>
                <th>No.</th><th>Tanggal</th><th>Nama Pasien</th>
                <th>No. RM</th><th>Metode</th><th>Biaya Periksa</th>
                <th>Biaya Obat</th><th>Total</th><th>Status</th>
            </tr>
            <?php foreach ($data_pembayaran as $i => $r): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= e($r['TANGGAL_BAYAR']) ?></td>
                <td><?= e($r['NAMA_PASIEN']) ?></td>
                <td><?= e($r['NO_RM']) ?></td>
                <td><?= e($r['METODE_BAYAR']) ?></td>
                <td><?= $r['BIAYA_PERIKSA'] ?></td>
                <td><?= $r['BIAYA_OBAT'] ?></td>
                <td><?= $r['TOTAL_BIAYA'] ?></td>
                <td><?= e($r['STATUS_BAYAR']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </body>
    </html>
    <?php
    exit;
}

require_once '../includes/header.php';
require_once '../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8 px-4 pb-10">

    <!-- JUDUL -->
    <div class="mb-6">
        <p class="text-sm text-slate-500">Klinik Sehat Sentosa</p>
        <h1 class="text-2xl font-bold text-slate-800">Laporan</h1>
        <p class="text-sm text-slate-500 mt-1">Ringkasan aktivitas pelayanan klinik.</p>
    </div>

    <!-- FILTER -->
    <div class="bg-white border rounded-xl p-5 mb-6">
        <form method="GET" class="flex flex-wrap items-end gap-4">
            <div>
                <label class="block text-sm font-medium mb-2">Tanggal Awal</label>
                <input type="date" name="tanggal_awal" value="<?= e($tanggal_awal) ?>"
                    class="border rounded-lg px-3 py-2" required>
            </div>

            <div>
                <label class="block text-sm font-medium mb-2">Tanggal Akhir</label>
                <input type="date" name="tanggal_akhir" value="<?= e($tanggal_akhir) ?>"
                    class="border rounded-lg px-3 py-2" required>
            </div>

            <button class="bg-slate-800 text-white px-5 py-2 rounded-lg">Tampilkan</button>
            <a href="laporan.php" class="border px-5 py-2 rounded-lg">Reset</a>
        </form>
    </div>

    <!-- RINGKASAN -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-5 mb-8">
        <?php foreach ([
            ['Total Kunjungan', number_format($ringkasan['kunjungan'])],
            ['Total Transaksi', number_format($ringkasan['transaksi'])],
            ['Pendapatan Lunas', formatRupiah($ringkasan['pendapatan'])]
        ] as [$judul, $nilai]): ?>
            <div class="bg-white border rounded-xl p-5">
                <p class="text-sm text-slate-500"><?= $judul ?></p>
                <h2 class="text-2xl font-bold mt-2"><?= $nilai ?></h2>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- LAPORAN KUNJUNGAN -->
    <div class="bg-white border rounded-xl mb-8 overflow-hidden">
        <div class="p-5 border-b">
            <h2 class="font-bold text-lg">Laporan Kunjungan Pasien</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50">
                    <tr>
                        <?php foreach (['No.','Tanggal','No. RM','Nama Pasien','Dokter','Poli','Diagnosis','Jenis Bayar','Status'] as $h): ?>
                            <th class="px-4 py-3"><?= $h ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php if ($data_kunjungan): ?>
                        <?php foreach ($data_kunjungan as $i => $r): ?>
                            <tr>
                                <td class="px-4 py-3"><?= $i + 1 ?></td>
                                <td class="px-4 py-3"><?= e($r['TANGGAL_KUNJUNGAN']) ?></td>
                                <td class="px-4 py-3"><?= e($r['NO_RM']) ?></td>
                                <td class="px-4 py-3"><?= e($r['NAMA_PASIEN']) ?></td>
                                <td class="px-4 py-3"><?= e($r['NAMA_DOKTER']) ?></td>
                                <td class="px-4 py-3"><?= e($r['NAMA_POLI'] ?? '-') ?></td>
                                <td class="px-4 py-3"><?= e($r['DIAGNOSIS'] ?: '-') ?></td>
                                <td class="px-4 py-3"><?= e($r['JENIS_PEMBAYARAN']) ?></td>
                                <td class="px-4 py-3"><?= e($r['STATUS_KUNJUNGAN']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="9" class="text-center py-8 text-slate-500">Tidak ada data kunjungan.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- LAPORAN PEMBAYARAN -->
    <div class="bg-white border rounded-xl overflow-hidden">
        <div class="p-5 border-b">
            <h2 class="font-bold text-lg">Laporan Pembayaran</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50">
                    <tr>
                        <?php foreach (['No.','Tanggal','Nama Pasien','No. RM','Metode','Biaya Periksa','Biaya Obat','Total','Status'] as $h): ?>
                            <th class="px-4 py-3"><?= $h ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php if ($data_pembayaran): ?>
                        <?php foreach ($data_pembayaran as $i => $r): ?>
                            <tr>
                                <td class="px-4 py-3"><?= $i + 1 ?></td>
                                <td class="px-4 py-3"><?= e($r['TANGGAL_BAYAR']) ?></td>
                                <td class="px-4 py-3"><?= e($r['NAMA_PASIEN']) ?></td>
                                <td class="px-4 py-3"><?= e($r['NO_RM']) ?></td>
                                <td class="px-4 py-3"><?= e($r['METODE_BAYAR']) ?></td>
                                <td class="px-4 py-3"><?= formatRupiah($r['BIAYA_PERIKSA']) ?></td>
                                <td class="px-4 py-3"><?= formatRupiah($r['BIAYA_OBAT']) ?></td>
                                <td class="px-4 py-3 font-semibold"><?= formatRupiah($r['TOTAL_BIAYA']) ?></td>
                                <td class="px-4 py-3"><?= e($r['STATUS_BAYAR']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="9" class="text-center py-8 text-slate-500">Tidak ada data pembayaran.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- EXPORT EXCEL -->
    <div class="flex justify-end mt-6">
        <a href="?tanggal_awal=<?= e($tanggal_awal) ?>&tanggal_akhir=<?= e($tanggal_akhir) ?>&export=excel"
            class="bg-green-700 hover:bg-green-800 text-white px-5 py-3 rounded-lg">
            <i class="fas fa-file-excel mr-2"></i> Export Excel
        </a>
    </div>

</main>

<?php require_once '../includes/footer.php'; ?>
