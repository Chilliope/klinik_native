<?php
session_start();
require_once '../includes/auth.php';
require_login();

$conn = $conn ?? $koneksi;

if (!$conn) {
    die("Koneksi database tidak ditemukan.");
}

$page_title = 'Laporan';

// Format angka rupiah
function formatRupiah($angka) {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

// Filter tanggal
$tanggal_awal = $_GET['tanggal_awal'] ?? date('Y-m-01');
$tanggal_akhir = $_GET['tanggal_akhir'] ?? date('Y-m-d');

// Validasi tanggal
$valid_awal = DateTime::createFromFormat('Y-m-d', $tanggal_awal);
$valid_akhir = DateTime::createFromFormat('Y-m-d', $tanggal_akhir);

if (
    !$valid_awal ||
    !$valid_akhir ||
    $valid_awal->format('Y-m-d') !== $tanggal_awal ||
    $valid_akhir->format('Y-m-d') !== $tanggal_akhir ||
    $tanggal_awal > $tanggal_akhir
) {
    $tanggal_awal = date('Y-m-01');
    $tanggal_akhir = date('Y-m-d');
}

// =====================================
// RINGKASAN KUNJUNGAN
// =====================================

$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM KUNJUNGAN
    WHERE TANGGAL_KUNJUNGAN BETWEEN ? AND ?
");

$stmt->bind_param("ss", $tanggal_awal, $tanggal_akhir);
$stmt->execute();

$total_kunjungan = $stmt->get_result()->fetch_assoc()['total'] ?? 0;
$stmt->close();

// =====================================
// RINGKASAN TRANSAKSI
// =====================================

$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM PEMBAYARAN
    WHERE TANGGAL_BAYAR BETWEEN ? AND ?
");

$stmt->bind_param("ss", $tanggal_awal, $tanggal_akhir);
$stmt->execute();

$total_transaksi = $stmt->get_result()->fetch_assoc()['total'] ?? 0;
$stmt->close();

// =====================================
// TOTAL PENDAPATAN LUNAS
// =====================================

$stmt = $conn->prepare("
    SELECT COALESCE(SUM(TOTAL_BIAYA), 0) AS total
    FROM PEMBAYARAN
    WHERE TANGGAL_BAYAR BETWEEN ? AND ?
    AND STATUS_BAYAR = 'Lunas'
");

$stmt->bind_param("ss", $tanggal_awal, $tanggal_akhir);
$stmt->execute();

$total_pendapatan = $stmt->get_result()->fetch_assoc()['total'] ?? 0;
$stmt->close();

// =====================================
// DATA KUNJUNGAN
// =====================================

$stmt = $conn->prepare("
    SELECT
        k.ID_KUNJUNGAN,
        k.TANGGAL_KUNJUNGAN,
        k.NO_RM,
        p.NAMA_PASIEN,
        d.NAMA_DOKTER,
        po.NAMA_POLI,
        k.DIAGNOSIS,
        k.JENIS_PEMBAYARAN,
        k.STATUS_KUNJUNGAN
    FROM KUNJUNGAN k
    JOIN PASIEN p ON p.NO_RM = k.NO_RM
    JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
    LEFT JOIN POLI po ON po.ID_POLI = d.ID_POLI
    WHERE k.TANGGAL_KUNJUNGAN BETWEEN ? AND ?
    ORDER BY k.TANGGAL_KUNJUNGAN DESC
");

$stmt->bind_param("ss", $tanggal_awal, $tanggal_akhir);
$stmt->execute();

$data_kunjungan = $stmt->get_result();

// =====================================
// DATA PEMBAYARAN
// =====================================

$stmt2 = $conn->prepare("
    SELECT
        b.ID_PEMBAYARAN,
        b.TANGGAL_BAYAR,
        b.METODE_BAYAR,
        b.BIAYA_PERIKSA,
        b.BIAYA_OBAT,
        b.TOTAL_BIAYA,
        b.STATUS_BAYAR,
        k.NO_RM,
        p.NAMA_PASIEN
    FROM PEMBAYARAN b
    JOIN KUNJUNGAN k ON k.ID_KUNJUNGAN = b.ID_KUNJUNGAN
    JOIN PASIEN p ON p.NO_RM = k.NO_RM
    WHERE b.TANGGAL_BAYAR BETWEEN ? AND ?
    ORDER BY b.TANGGAL_BAYAR DESC
");

$stmt2->bind_param("ss", $tanggal_awal, $tanggal_akhir);
$stmt2->execute();

$data_pembayaran = $stmt2->get_result();

require_once '../includes/header.php';
require_once '../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8 px-4 pb-10">

    <!-- KOP SURAT KHUSUS CETAK -->
    <div class="kop-surat">

        <div class="kop-identitas">
            <h1>KLINIK SEHAT SENTOSA</h1>

            <p>
                Jl. A. Yani Km. 4,5 Banjarmasin,
                Kalimantan Selatan
            </p>

            <p>
                Telepon: (0511) 325-8890
            </p>
        </div>

        <div class="garis-kop"></div>
        <div class="garis-kop-tipis"></div>

        <div class="judul-laporan">
            <h2>LAPORAN PELAYANAN KLINIK</h2>

            <p>
                Periode:
                <?= e($tanggal_awal) ?>
                sampai
                <?= e($tanggal_akhir) ?>
            </p>
        </div>

    </div>

    <!-- JUDUL HALAMAN -->
    <div class="mb-6 no-print">
        <p class="text-sm text-slate-500">
            Klinik Sehat Sentosa
        </p>

        <h1 class="text-2xl font-bold text-slate-800">
            Laporan
        </h1>

        <p class="text-sm text-slate-500 mt-1">
            Ringkasan aktivitas pelayanan klinik.
        </p>
    </div>

    <!-- FILTER TANGGAL -->
    <div class="bg-white border border-slate-200 rounded-xl p-5 mb-6 no-print">

        <form method="GET" class="flex flex-wrap items-end gap-4">

            <div>
                <label class="block text-sm font-medium mb-2">
                    Tanggal Awal
                </label>

                <input
                    type="date"
                    name="tanggal_awal"
                    value="<?= e($tanggal_awal) ?>"
                    class="border border-slate-300 rounded-lg px-3 py-2"
                    required
                >
            </div>

            <div>
                <label class="block text-sm font-medium mb-2">
                    Tanggal Akhir
                </label>

                <input
                    type="date"
                    name="tanggal_akhir"
                    value="<?= e($tanggal_akhir) ?>"
                    class="border border-slate-300 rounded-lg px-3 py-2"
                    required
                >
            </div>

            <button
                type="submit"
                class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-lg"
            >
                Tampilkan
            </button>

            <a
                href="laporan.php"
                class="border border-slate-300 px-5 py-2 rounded-lg"
            >
                Reset
            </a>

        </form>

    </div>

    <!-- RINGKASAN -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-5 mb-8">

        <div class="bg-white border rounded-xl p-5">
            <p class="text-sm text-slate-500">
                Total Kunjungan
            </p>

            <h2 class="text-3xl font-bold mt-2">
                <?= number_format($total_kunjungan) ?>
            </h2>
        </div>

        <div class="bg-white border rounded-xl p-5">
            <p class="text-sm text-slate-500">
                Total Transaksi
            </p>

            <h2 class="text-3xl font-bold mt-2">
                <?= number_format($total_transaksi) ?>
            </h2>
        </div>

        <div class="bg-white border rounded-xl p-5">
            <p class="text-sm text-slate-500">
                Pendapatan Lunas
            </p>

            <h2 class="text-2xl font-bold text-green-600 mt-2">
                <?= formatRupiah($total_pendapatan) ?>
            </h2>
        </div>

    </div>

    <!-- LAPORAN KUNJUNGAN -->
    <div class="bg-white border rounded-xl mb-8 overflow-hidden">

        <div class="p-5 border-b">
            <h2 class="font-bold text-lg">
                Laporan Kunjungan Pasien
            </h2>
        </div>

        <div class="overflow-x-auto">

            <table class="w-full text-sm text-left">

                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3">No.</th>
                        <th class="px-4 py-3">Tanggal</th>
                        <th class="px-4 py-3">No. RM</th>
                        <th class="px-4 py-3">Nama Pasien</th>
                        <th class="px-4 py-3">Dokter</th>
                        <th class="px-4 py-3">Poli</th>
                        <th class="px-4 py-3">Diagnosis</th>
                        <th class="px-4 py-3">Jenis Bayar</th>
                        <th class="px-4 py-3">Status</th>
                    </tr>
                </thead>

                <tbody class="divide-y">

                    <?php if ($data_kunjungan->num_rows > 0): ?>

                        <?php $no = 1; ?>

                        <?php while ($row = $data_kunjungan->fetch_assoc()): ?>

                            <tr>
                                <td class="px-4 py-3">
                                    <?= $no++ ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['TANGGAL_KUNJUNGAN']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['NO_RM']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['NAMA_PASIEN']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['NAMA_DOKTER']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['NAMA_POLI'] ?? '-') ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['DIAGNOSIS'] ?: '-') ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['JENIS_PEMBAYARAN']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['STATUS_KUNJUNGAN']) ?>
                                </td>
                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="9" class="text-center py-8 text-slate-500">
                                Tidak ada data kunjungan.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- LAPORAN PEMBAYARAN -->
    <div class="bg-white border rounded-xl overflow-hidden">

        <div class="p-5 border-b">
            <h2 class="font-bold text-lg">
                Laporan Pembayaran
            </h2>
        </div>

        <div class="overflow-x-auto">

            <table class="w-full text-sm text-left">

                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3">No.</th>
                        <th class="px-4 py-3">Tanggal</th>
                        <th class="px-4 py-3">Nama Pasien</th>
                        <th class="px-4 py-3">No. RM</th>
                        <th class="px-4 py-3">Metode</th>
                        <th class="px-4 py-3">Biaya Periksa</th>
                        <th class="px-4 py-3">Biaya Obat</th>
                        <th class="px-4 py-3">Total</th>
                        <th class="px-4 py-3">Status</th>
                    </tr>
                </thead>

                <tbody class="divide-y">

                    <?php if ($data_pembayaran->num_rows > 0): ?>

                        <?php $no = 1; ?>

                        <?php while ($row = $data_pembayaran->fetch_assoc()): ?>

                            <tr>
                                <td class="px-4 py-3">
                                    <?= $no++ ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['TANGGAL_BAYAR']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['NAMA_PASIEN']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['NO_RM']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['METODE_BAYAR']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= formatRupiah($row['BIAYA_PERIKSA']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= formatRupiah($row['BIAYA_OBAT']) ?>
                                </td>

                                <td class="px-4 py-3 font-semibold">
                                    <?= formatRupiah($row['TOTAL_BIAYA']) ?>
                                </td>

                                <td class="px-4 py-3">
                                    <?= e($row['STATUS_BAYAR']) ?>
                                </td>
                            </tr>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="9" class="text-center py-8 text-slate-500">
                                Tidak ada data pembayaran.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- TOMBOL CETAK -->
    <div class="flex justify-end mt-6 no-print">

        <button
            onclick="window.print()"
            class="bg-green-600 hover:bg-green-700 text-white px-5 py-3 rounded-lg"
        >
            Cetak Laporan
        </button>

    </div>

</main>

<style>

/* KOP SURAT TIDAK MUNCUL DI HALAMAN BIASA */
.kop-surat {
    display: none;
}

/* PENGATURAN CETAK */
@media print {

    @page {
        size: A4 landscape;
        margin: 12mm;
    }

    html,
    body {
        background: white !important;
        color: black !important;
        width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    /* SEMBUNYIKAN NAVIGASI DAN TOMBOL */
    aside,
    nav,
    header,
    footer,
    form,
    button,
    .sidebar,
    #sidebar,
    .no-print {
        display: none !important;
    }

    /* AREA LAPORAN */
    main {
        display: block !important;
        position: static !important;
        width: 100% !important;
        min-height: auto !important;
        margin: 0 !important;
        padding: 0 !important;
        background: white !important;
    }

    /* KOP SURAT */
    .kop-surat {
        display: block !important;
        width: 100% !important;
        margin-bottom: 20px;
        color: black !important;
    }

    .kop-identitas {
        text-align: center;
    }

    .kop-identitas h1 {
        font-size: 23px;
        font-weight: bold;
        margin: 0 0 5px;
        letter-spacing: 1px;
    }

    .kop-identitas p {
        font-size: 11px;
        margin: 3px 0;
    }

    .garis-kop {
        border-top: 3px solid black;
        margin-top: 12px;
    }

    .garis-kop-tipis {
        border-top: 1px solid black;
        margin-top: 3px;
    }

    .judul-laporan {
        text-align: center;
        margin-top: 15px;
        margin-bottom: 20px;
    }

    .judul-laporan h2 {
        font-size: 16px;
        font-weight: bold;
        margin: 0;
    }

    .judul-laporan p {
        font-size: 10px;
        margin-top: 5px;
    }

    /* TABEL */
    .overflow-x-auto {
        overflow: visible !important;
    }

    table {
        width: 100% !important;
        border-collapse: collapse !important;
        font-size: 9px !important;
        color: black !important;
    }

    th,
    td {
        padding: 6px !important;
        border: 1px solid #777 !important;
        color: black !important;
    }

    thead {
        display: table-header-group;
    }

    tr {
        page-break-inside: avoid;
    }

    /* HILANGKAN BAYANGAN DAN WARNA LATAR */
    .bg-white,
    .bg-slate-50 {
        background: white !important;
    }

    .text-green-600 {
        color: black !important;
    }

}
/* TAMBAHAN: SEMBUNYIKAN SEMUA ELEMEN DENGAN CLASS no-print SAAT DICETAK */
@media print {
    .no-print {
        display: none !important;
    }
}
</style>

<?php
$stmt->close();
$stmt2->close();

require_once '../includes/footer.php';
?>