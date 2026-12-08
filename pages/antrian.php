<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

require_once __DIR__ . '/../config/database.php';

// Mengambil tanggal hari ini
$tanggalHariIni = date('Y-m-d');

// Menghitung jumlah seluruh antrian hari ini
$queryTotal = mysqli_query($conn, "
    SELECT COUNT(*) AS total
    FROM antrian
    WHERE TANGGAL_ANTRIAN = '$tanggalHariIni'
");
$totalAntrian = mysqli_fetch_assoc($queryTotal)['total'] ?? 0;

// Menghitung antrian yang masih menunggu
$queryMenunggu = mysqli_query($conn, "
    SELECT COUNT(*) AS total
    FROM antrian
    WHERE TANGGAL_ANTRIAN = '$tanggalHariIni'
    AND STATUS_ANTRIAN = 'Menunggu'
");
$totalMenunggu = mysqli_fetch_assoc($queryMenunggu)['total'] ?? 0;

// Menghitung antrian yang sedang dipanggil
$queryDipanggil = mysqli_query($conn, "
    SELECT COUNT(*) AS total
    FROM antrian
    WHERE TANGGAL_ANTRIAN = '$tanggalHariIni'
    AND STATUS_ANTRIAN = 'Dipanggil'
");
$totalDipanggil = mysqli_fetch_assoc($queryDipanggil)['total'] ?? 0;

// Mengambil daftar antrian hari ini
$queryAntrian = mysqli_query($conn, "
    SELECT
        a.ID_ANTRIAN,
        a.NOMOR_ANTRIAN,
        a.TANGGAL_ANTRIAN,
        a.WAKTU_AMBIL,
        a.STATUS_ANTRIAN,
        p.NAMA_PASIEN,
        po.NAMA_POLI
    FROM antrian a
    JOIN pasien p ON a.NO_RM = p.NO_RM
    JOIN poli po ON a.ID_POLI = po.ID_POLI
    WHERE a.TANGGAL_ANTRIAN = '$tanggalHariIni'
    ORDER BY a.WAKTU_AMBIL ASC
");

$page_title = 'Manajemen Antrian';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8">
    <div class="mb-6">
        <p class="text-sm text-slate-500">Modul pengembangan</p>
        <h1 class="text-2xl font-bold">Manajemen Antrian</h1>
    </div>
    <!-- Statistik Antrian -->
<div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 mb-6">

    <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
        <p class="text-sm text-slate-500">Total Antrian Hari Ini</p>
        <h2 class="mt-2 text-3xl font-bold text-slate-800">
            <?= e($totalAntrian); ?>
        </h2>
        <p class="mt-2 text-xs text-slate-400">Seluruh pasien terdaftar</p>
    </div>

    <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
        <p class="text-sm text-slate-500">Antrian Menunggu</p>
        <h2 class="mt-2 text-3xl font-bold text-amber-500">
            <?= e($totalMenunggu); ?>
        </h2>
        <p class="mt-2 text-xs text-slate-400">Pasien belum dipanggil</p>
    </div>

    <div class="rounded-xl bg-white border border-slate-200 p-5 shadow-sm">
        <p class="text-sm text-slate-500">Antrian Dipanggil</p>
        <h2 class="mt-2 text-3xl font-bold text-blue-600">
            <?= e($totalDipanggil); ?>
        </h2>
        <p class="mt-2 text-xs text-slate-400">Pasien sedang dipanggil</p>
    </div>

</div>

<!-- Tabel Daftar Antrian -->
<div class="rounded-xl border border-slate-200 bg-white shadow-sm">

    <div class="flex flex-col gap-2 border-b border-slate-200 p-5 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h2 class="text-lg font-bold text-slate-800">Daftar Antrian Pasien</h2>
            <p class="text-sm text-slate-500">
                Tanggal <?= date('d-m-Y'); ?>
            </p>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-slate-600">
                <tr>
                    <th class="px-5 py-4">No.</th>
                    <th class="px-5 py-4">Nomor Antrian</th>
                    <th class="px-5 py-4">Nama Pasien</th>
                    <th class="px-5 py-4">Poli</th>
                    <th class="px-5 py-4">Waktu Ambil</th>
                    <th class="px-5 py-4">Status</th>
                </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">

                <?php if ($queryAntrian && mysqli_num_rows($queryAntrian) > 0): ?>

                    <?php $no = 1; ?>
                    <?php while ($row = mysqli_fetch_assoc($queryAntrian)): ?>

                        <tr class="hover:bg-slate-50">
                            <td class="px-5 py-4 text-slate-500">
                                <?= $no++; ?>
                            </td>

                            <td class="px-5 py-4 font-semibold text-slate-800">
                                <?= e($row['NOMOR_ANTRIAN']); ?>
                            </td>

                            <td class="px-5 py-4 text-slate-700">
                                <?= e($row['NAMA_PASIEN']); ?>
                            </td>

                            <td class="px-5 py-4 text-slate-700">
                                <?= e($row['NAMA_POLI']); ?>
                            </td>

                            <td class="px-5 py-4 text-slate-600">
                                <?= e($row['WAKTU_AMBIL']); ?>
                            </td>

                            <td class="px-5 py-4">
                                <?php
                                $status = $row['STATUS_ANTRIAN'];

                                $warnaStatus = [
                                    'Menunggu' => 'bg-amber-100 text-amber-700',
                                    'Dipanggil' => 'bg-blue-100 text-blue-700',
                                    'Selesai' => 'bg-green-100 text-green-700'
                                ];

                                $warna = $warnaStatus[$status] ?? 'bg-slate-100 text-slate-600';
                                ?>

                                <span class="rounded-full px-3 py-1 text-xs font-semibold <?= $warna; ?>">
                                    <?= e($status); ?>
                                </span>
                            </td>
                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="6" class="px-5 py-8 text-center text-slate-500">
                            Belum ada data antrian hari ini.
                        </td>
                    </tr>

                <?php endif; ?>

            </tbody>
        </table>
    </div>
</div>
