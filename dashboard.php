<?php
session_start();
require_once __DIR__ . '/includes/auth.php';
require_role(['pendaftaran', 'dokter', 'kasir']);
require_once __DIR__ . '/config/database.php';

date_default_timezone_set('Asia/Makassar');

function dashboard_count(mysqli $conn, string $sql): int {
    $result = mysqli_query($conn, $sql);
    if (!$result) return 0;
    $row = mysqli_fetch_assoc($result);
    return (int) ($row['total'] ?? 0);
}

function dashboard_rows(mysqli $conn, string $sql): array {
    $result = mysqli_query($conn, $sql);
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

$today = date('Y-m-d');
$counts = [
    'pasien' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM PASIEN'),
    'dokter' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM DOKTER'),
    'poli' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM POLI'),
    'obat' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM OBAT'),
    'antrian' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM ANTRIAN'),
    'kunjungan' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM KUNJUNGAN'),
    'pembayaran' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM PEMBAYARAN'),
    'akun' => dashboard_count($conn, 'SELECT COUNT(*) AS total FROM AKUN'),
];

$todayStats = [
    'antrian' => dashboard_count($conn, "SELECT COUNT(*) AS total FROM ANTRIAN WHERE TANGGAL_ANTRIAN = '{$today}'"),
    'menunggu' => dashboard_count($conn, "SELECT COUNT(*) AS total FROM ANTRIAN WHERE TANGGAL_ANTRIAN = '{$today}' AND STATUS_ANTRIAN = 'Menunggu'"),
    'dipanggil' => dashboard_count($conn, "SELECT COUNT(*) AS total FROM ANTRIAN WHERE TANGGAL_ANTRIAN = '{$today}' AND STATUS_ANTRIAN = 'Dipanggil'"),
    'hadir' => dashboard_count($conn, "SELECT COUNT(*) AS total FROM ANTRIAN WHERE TANGGAL_ANTRIAN = '{$today}' AND STATUS_ANTRIAN = 'Hadir'"),
    'terlewat' => dashboard_count($conn, "SELECT COUNT(*) AS total FROM ANTRIAN WHERE TANGGAL_ANTRIAN = '{$today}' AND STATUS_ANTRIAN = 'Terlewat'"),
    'kunjungan' => dashboard_count($conn, "SELECT COUNT(*) AS total FROM KUNJUNGAN WHERE TANGGAL_KUNJUNGAN = '{$today}'"),
    'pembayaran' => dashboard_count($conn, "SELECT COUNT(*) AS total FROM PEMBAYARAN WHERE TANGGAL_BAYAR = '{$today}'"),
];

$paymentSummary = dashboard_rows($conn, "
    SELECT STATUS_BAYAR, COUNT(*) AS JUMLAH, COALESCE(SUM(TOTAL_BIAYA), 0) AS TOTAL
    FROM PEMBAYARAN GROUP BY STATUS_BAYAR ORDER BY JUMLAH DESC
");

$recentVisits = dashboard_rows($conn, "
    SELECT k.ID_KUNJUNGAN, k.TANGGAL_KUNJUNGAN, k.STATUS_KUNJUNGAN,
           k.JENIS_PEMBAYARAN, p.NAMA_PASIEN, p.NO_RM,
           d.NAMA_DOKTER, po.NAMA_POLI
    FROM KUNJUNGAN k
    JOIN PASIEN p ON p.NO_RM = k.NO_RM
    JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
    JOIN POLI po ON po.ID_POLI = d.ID_POLI
    ORDER BY k.ID_KUNJUNGAN DESC LIMIT 8
");

$lowStock = dashboard_rows($conn, "
    SELECT o.NAMA_OBAT, o.STOK, o.SATUAN, g.NAMA_GOLONGAN
    FROM OBAT o JOIN GOLONGAN_OBAT g ON g.ID_GOLONGAN = o.ID_GOLONGAN
    WHERE o.STOK <= 10 ORDER BY o.STOK ASC, o.NAMA_OBAT ASC LIMIT 8
");

$revenueTodayResult = mysqli_query($conn, "
    SELECT COALESCE(SUM(TOTAL_BIAYA), 0) AS total
    FROM PEMBAYARAN WHERE TANGGAL_BAYAR = '{$today}' AND STATUS_BAYAR = 'Lunas'
");
$revenueToday = $revenueTodayResult ? (float) (mysqli_fetch_assoc($revenueTodayResult)['total'] ?? 0) : 0;

$page_title = 'Dashboard';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>
<main class="flex-1 p-5 md:p-8">
    <div class="mb-8 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Ringkasan operasional klinik</p>
            <h1 class="text-2xl font-bold text-slate-800">Dashboard</h1>
            <p class="mt-1 text-sm text-slate-500"><?= e(date('l, d F Y')) ?> · <?= e(date('H:i')) ?> WITA</p>
        </div>
        <div class="text-sm text-slate-600">Halo, <strong><?= e($_SESSION['nama_lengkap'] ?? 'Pengguna') ?></strong></div>
    </div>

    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <?php
        $cards = [
            ['Total Pasien', $counts['pasien'], 'Data rekam medis'],
            ['Total Dokter', $counts['dokter'], 'Tenaga medis'],
            ['Total Poli', $counts['poli'], 'Layanan klinik'],
            ['Jenis Obat', $counts['obat'], 'Data persediaan'],
            ['Total Antrian', $counts['antrian'], 'Seluruh tanggal'],
            ['Total Kunjungan', $counts['kunjungan'], 'Riwayat pemeriksaan'],
            ['Total Pembayaran', $counts['pembayaran'], 'Transaksi tercatat'],
            ['Akun Pengguna', $counts['akun'], 'Akun sistem'],
        ];
        foreach ($cards as [$label, $value, $hint]):
        ?>
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-sm text-slate-500"><?= e($label) ?></p>
                <p class="mt-2 text-3xl font-bold text-slate-800"><?= number_format($value) ?></p>
                <p class="mt-1 text-xs text-slate-400"><?= e($hint) ?></p>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="mt-8">
        <div class="mb-4 flex items-center justify-between">
            <div><h2 class="text-lg font-semibold text-slate-800">Aktivitas Hari Ini</h2><p class="text-sm text-slate-500">Ringkasan antrean, kunjungan, dan pembayaran tanggal <?= e($today) ?>.</p></div>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <?php foreach ([
                ['Antrean Hari Ini', $todayStats['antrian']],
                ['Menunggu', $todayStats['menunggu']],
                ['Sedang Dipanggil', $todayStats['dipanggil']],
                ['Pasien Hadir', $todayStats['hadir']],
                ['Antrean Terlewat', $todayStats['terlewat']],
                ['Kunjungan Hari Ini', $todayStats['kunjungan']],
                ['Transaksi Hari Ini', $todayStats['pembayaran']],
            ] as [$label, $value]): ?>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <p class="text-sm text-slate-500"><?= e($label) ?></p>
                    <p class="mt-2 text-2xl font-bold text-slate-800"><?= number_format($value) ?></p>
                </div>
            <?php endforeach; ?>
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 shadow-sm">
                <p class="text-sm text-emerald-700">Pendapatan Lunas Hari Ini</p>
                <p class="mt-2 text-2xl font-bold text-emerald-800">Rp <?= number_format($revenueToday, 0, ',', '.') ?></p>
            </div>
        </div>
    </section>

    <section class="mt-8 grid gap-6 xl:grid-cols-2">
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-100 p-5"><h2 class="font-semibold text-slate-800">Kunjungan Terbaru</h2><p class="text-sm text-slate-500">Delapan kunjungan terakhir yang tercatat.</p></div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3">Pasien</th><th class="px-4 py-3">Dokter / Poli</th><th class="px-4 py-3">Tanggal</th><th class="px-4 py-3">Status</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                    <?php if (!$recentVisits): ?><tr><td colspan="4" class="px-4 py-6 text-center text-slate-500">Belum ada data kunjungan.</td></tr><?php endif; ?>
                    <?php foreach ($recentVisits as $visit): ?>
                        <tr>
                            <td class="px-4 py-3"><p class="font-medium text-slate-800"><?= e($visit['NAMA_PASIEN']) ?></p><p class="text-xs text-slate-500"><?= e($visit['NO_RM']) ?></p></td>
                            <td class="px-4 py-3"><p><?= e($visit['NAMA_DOKTER']) ?></p><p class="text-xs text-slate-500"><?= e($visit['NAMA_POLI']) ?></p></td>
                            <td class="px-4 py-3 whitespace-nowrap"><?= e($visit['TANGGAL_KUNJUNGAN']) ?></td>
                            <td class="px-4 py-3"><?= e($visit['STATUS_KUNJUNGAN']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-100 p-5"><h2 class="font-semibold text-slate-800">Ringkasan Pembayaran</h2><p class="text-sm text-slate-500">Jumlah dan nominal berdasarkan status transaksi.</p></div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3">Status</th><th class="px-4 py-3">Jumlah</th><th class="px-4 py-3">Total Nominal</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                    <?php if (!$paymentSummary): ?><tr><td colspan="3" class="px-4 py-6 text-center text-slate-500">Belum ada transaksi.</td></tr><?php endif; ?>
                    <?php foreach ($paymentSummary as $payment): ?>
                        <tr><td class="px-4 py-3 font-medium"><?= e($payment['STATUS_BAYAR']) ?></td><td class="px-4 py-3"><?= number_format((int) $payment['JUMLAH']) ?></td><td class="px-4 py-3">Rp <?= number_format((float) $payment['TOTAL'], 0, ',', '.') ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="mt-6 overflow-hidden rounded-xl border border-amber-200 bg-white shadow-sm">
        <div class="border-b border-amber-100 bg-amber-50 p-5"><h2 class="font-semibold text-amber-900">Perhatian Stok Obat</h2><p class="text-sm text-amber-700">Obat dengan stok 10 atau kurang perlu diperiksa.</p></div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3">Nama Obat</th><th class="px-4 py-3">Golongan</th><th class="px-4 py-3">Stok</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                <?php if (!$lowStock): ?><tr><td colspan="3" class="px-4 py-6 text-center text-slate-500">Tidak ada obat dengan stok kritis.</td></tr><?php endif; ?>
                <?php foreach ($lowStock as $medicine): ?>
                    <tr><td class="px-4 py-3 font-medium"><?= e($medicine['NAMA_OBAT']) ?></td><td class="px-4 py-3"><?= e($medicine['NAMA_GOLONGAN']) ?></td><td class="px-4 py-3"><span class="font-semibold text-amber-700"><?= (int) $medicine['STOK'] ?> <?= e($medicine['SATUAN']) ?></span></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
