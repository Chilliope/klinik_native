<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title = 'Data Pasien';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>
<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8">
    <div class="mb-6">
        <p class="text-sm text-slate-500">Modul pengembangan</p>
        <h1 class="text-2xl font-bold">Pendaftaran Pasien</h1>
    </div>
    <div class="rounded-xl border border-dashed border-slate-300 bg-white p-8">
        <p class="font-semibold text-slate-800">Halaman awal Pendaftaran Pasien</p>
        <p class="mt-2 text-sm leading-6 text-slate-500">
            Modul ini menjadi tanggung jawab Fadil. Silakan kembangkan fitur di branch
            masing-masing dan pertahankan struktur layout serta koneksi database yang sudah tersedia.
        </p>
    </div>
</main>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
