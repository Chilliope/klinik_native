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
$result_dokter

?>
<main class="flex-1 p-5 md:p-8">
    <div class="mb-6">
        <p class="text-sm text-slate-500">Modul pengembangan</p>
        <h1 class="text-2xl font-bold">Dokter dan Jadwal Praktik</h1>
    </div>
    <div class="rounded-xl border border-dashed border-slate-300 bg-white p-8">
        <p class="font-semibold text-slate-800">Halaman awal Dokter dan Jadwal Praktik</p>
        <p class="mt-2 text-sm leading-6 text-slate-500">
            Modul ini menjadi tanggung jawab Rama. Silakan kembangkan fitur di branch
            masing-masing dan pertahankan struktur layout serta koneksi database yang sudah tersedia.
        </p>
    </div>
</main>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
