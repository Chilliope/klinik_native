<?php
$role = function_exists('current_user_role') ? current_user_role() : null;
$is_admin = $role === 'administrator';

$menu_items = [
    ['label' => 'Data Pasien', 'url' => 'pages/pasien.php', 'roles' => ['pendaftaran']],
    ['label' => 'Pendaftaran Pasien', 'url' => 'pages/pendaftaran-pasien.php', 'roles' => ['pendaftaran']],
    ['label' => 'Antrian', 'url' => 'pages/antrian.php', 'roles' => ['pendaftaran']],
    ['label' => 'Kunjungan', 'url' => 'pages/kunjungan.php', 'roles' => ['pendaftaran', 'dokter']],
    ['label' => 'Obat & Resep', 'url' => 'pages/obat.php', 'roles' => ['dokter']],
    ['label' => 'Pembayaran', 'url' => 'pages/pembayaran.php', 'roles' => ['kasir']],
    ['label' => 'Laporan', 'url' => 'pages/laporan.php', 'roles' => ['kasir']],
    ['label' => 'Akun', 'url' => 'pages/akun.php', 'roles' => ['administrator']],
];

$visible_menu_items = [];
foreach ($menu_items as $item) {
    if ($is_admin || in_array($role, $item['roles'], true)) {
        $visible_menu_items[] = $item;
    }
}
?>
<aside class="no-print fixed left-0 top-0 z-50 h-screen w-64 overflow-y-auto bg-slate-900 text-white">
    <div class="border-b border-slate-700 px-6 py-5">
        <p class="text-lg font-bold">Klinik Sehat Sentosa</p>
        <p class="mt-1 text-xs text-slate-400">Sistem Informasi Rawat Jalan</p>
        <p class="mt-3 text-xs font-medium text-teal-300">
            <?= e($_SESSION['nama_lengkap'] ?? 'Pengguna') ?>
            <span class="block mt-1 text-slate-400"><?= e(ucfirst($role ?? 'Role tidak dikenali')) ?></span>
        </p>
    </div>

    <nav class="space-y-1 p-4 text-sm">
        <a href="<?= BASE_URL ?>dashboard.php"
           class="block rounded-lg px-4 py-3 hover:bg-slate-800">
            Dashboard
        </a>

        <?php if ($visible_menu_items): ?>
            <div class="px-4 pb-1 pt-4 text-xs font-semibold uppercase tracking-wider text-slate-500">
                <?= $is_admin ? 'Seluruh Modul' : 'Menu' ?>
            </div>
            <?php foreach ($visible_menu_items as $item): ?>
                <a href="<?= BASE_URL . e($item['url']) ?>"
                   class="block rounded-lg px-4 py-3 hover:bg-slate-800">
                    <?= e($item['label']) ?>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>

        <a href="<?= BASE_URL ?>logout.php"
           class="mt-6 block rounded-lg px-4 py-3 text-rose-300 hover:bg-slate-800">
            Keluar
        </a>
    </nav>
</aside>

<div class="no-print h-screen w-64 shrink-0 bg-slate-900"></div>
