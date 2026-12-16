<?php
session_start();
require_once __DIR__ . '/includes/auth.php';
require_role(['pendaftaran', 'dokter', 'kasir']);

$page_title = 'Dashboard';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';

$counts = [
    'pasien' => 0,
    'dokter' => 0,
    'antrian' => 0,
    'kunjungan' => 0
];

$queries = [
    'pasien' => 'SELECT COUNT(*) AS total FROM PASIEN',
    'dokter' => 'SELECT COUNT(*) AS total FROM DOKTER',
    'antrian' => 'SELECT COUNT(*) AS total FROM ANTRIAN',
    'kunjungan' => 'SELECT COUNT(*) AS total FROM KUNJUNGAN'
];

foreach ($queries as $key => $sql) {
    $result = mysqli_query($conn, $sql);
    if ($result) {
        $row = mysqli_fetch_assoc($result);
        $counts[$key] = (int) $row['total'];
    }
}
?>
<main class="flex-1 p-5 md:p-8">
    <div class="mb-8 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Halaman utama</p>
            <h1 class="text-2xl font-bold">Dashboard</h1>
        </div>
        <div class="text-sm text-slate-600">
            Halo, <strong><?= e($_SESSION['nama_lengkap'] ?? 'Pengguna') ?></strong>
        </div>
    </div>

    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <?php
        $cards = [
            ['label' => 'Total Pasien', 'value' => $counts['pasien']],
            ['label' => 'Total Dokter', 'value' => $counts['dokter']],
            ['label' => 'Total Antrian', 'value' => $counts['antrian']],
            ['label' => 'Total Kunjungan', 'value' => $counts['kunjungan']]
        ];
        foreach ($cards as $card):
        ?>
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-sm text-slate-500"><?= e($card['label']) ?></p>
                <p class="mt-3 text-3xl font-bold"><?= number_format($card['value']) ?></p>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="mt-8 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <h2 class="text-lg font-semibold">Selamat datang di Sistem Informasi Klinik</h2>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            Gunakan navigasi untuk mengelola data pasien, antrian, dokter, kunjungan,
            obat, resep, pembayaran, dan laporan. Modul-modul tersebut akan dikembangkan
            secara bertahap oleh tim.
        </p>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
