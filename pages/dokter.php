<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title = 'Dokter dan Jadwal Praktik';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';

$sql_dokter = 'SELECT d.*, p.NAMA_POLI
               FROM DOKTER d
                JOIN POLI p ON d.ID_POLI = p.ID_POLI
                ORDER BY d.NAMA_DOKTER ASC';
$result_dokter = mysqli_query($conn, $sql_dokter);

$sql_jadwal = "SELECT j.*, d.NAMA_DOKTER, p.NAMA_POLI
               FROM JADWAL_PRAKTIK j
                JOIN DOKTER d ON j.ID_DOKTER = d.ID_DOKTER
                JOIN POLI p ON d.ID_POLI = p.ID_POLI
               ORDER BY FIELD(j.HARI, 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'), j.JAM_MULAI ASC";
$result_jadwal = mysqli_query($conn, $sql_jadwal);
?>
<main class="flex-1 p-5 md:p-8">
    <div class="mb-6">
        <p class="text-sm text-slate-500">Modul pengembangan</p>
        <h1 class="text-2xl font-bold">Dokter dan Jadwal Praktik</h1>
    </div>
    <div class="mb-8 rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-200 p-5">
            <h2 class="text-lg font-semibold text-slate-800">Daftar Dokter</h2>
            <a href="dokter_tambah.php" class="rounded bg-blue-500 px-4 py-2 text-white hover:bg-blue-600">Tambah Dokter</a>
        </div>
        <div class="overflow-x-auto p-5">
            <table class="w-full table-auto border-collapse border border-slate-300">
                <thead>
                    <tr class="bg-slate-100 text-left">
                        <th class="border border-slate-300 px-4 py-2">ID Dokter</th>
                        <th class="border border-slate-300 px-4 py-2">Nama Dokter</th>
                        <th class="border border-slate-300 px-4 py-2">Spesialis</th>
                        <th class="border border-slate-300 px-4 py-2">Poli</th>
                        <th class="border border-slate-300 px-4 py-2">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($dokter = mysqli_fetch_assoc($result_dokter)) : ?>
                        <tr>
                            <td class="border border-slate-300 px-4 py-2"><?= htmlspecialchars($dokter['ID_DOKTER']) ?></td>
                            <td class="border border-slate-300 px-4 py-2"><?= htmlspecialchars($dokter['NAMA_DOKTER']) ?></td>
                            <td class="border border-slate-300 px-4 py-2"><?= htmlspecialchars($dokter['SPESIALIS']) ?></td>
                            <td class="border border-slate-300 px-4 py-2"><?= htmlspecialchars($dokter['NAMA_POLI']) ?></td>
                            <td class="border border-slate-300 px-4 py-2">
                                <a href="dokter_edit.php?id=<?= urlencode($dokter['ID_DOKTER']) ?>" class="text-blue-500 hover:underline">Edit</a> |
                                <a href="dokter_hapus.php?id=<?= urlencode($dokter['ID_DOKTER']) ?>" class="text-red-500 hover
    <div class="rounded-xl border border-dashed border-slate-300 bg-white p-8">
        <p class="font-semibold text-slate-800">Halaman awal Dokter dan Jadwal Praktik</p>
        <p class="mt-2 text-sm leading-6 text-slate-500">
            Modul ini menjadi tanggung jawab Rama. Silakan kembangkan fitur di branch
            masing-masing dan pertahankan struktur layout serta koneksi database yang sudah tersedia.
        </p>
    </div>
</main>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
