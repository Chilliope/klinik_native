
<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title = 'Pembayaran';
$_SESSION['csrf_pembayaran'] ??= bin2hex(random_bytes(32));

$pesan = '';
$jenis_pesan = '';

function rupiah($angka) {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

// PROSES PEMBAYARAN
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_pembayaran'])) {
    $id = (int)($_POST['id_kunjungan'] ?? 0);
    $metode = $_POST['metode_bayar'] ?? '';
    $csrf = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_pembayaran'], $csrf)) {
        $pesan = 'Permintaan tidak valid.';
        $jenis_pesan = 'error';
    } elseif ($id <= 0 || !in_array($metode, ['Tunai', 'Transfer', 'BPJS'], true)) {
        $pesan = 'Data pembayaran tidak valid.';
        $jenis_pesan = 'error';
    } else {
        mysqli_begin_transaction($conn);

        try {
            $sql = "SELECT k.JENIS_PEMBAYARAN, d.BIAYA_JASA,
                    COALESCE((
                        SELECT SUM(rd.JUMLAH * o.HARGA)
                        FROM RESEP r
                        JOIN RESEP_DETAIL rd ON rd.ID_RESEP = r.ID_RESEP
                        JOIN OBAT o ON o.ID_OBAT = rd.ID_OBAT
                        WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                    ), 0) AS BIAYA_OBAT
                    FROM KUNJUNGAN k
                    JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
                    WHERE k.ID_KUNJUNGAN = ?
                    FOR UPDATE";

            $stmt = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            $kunjungan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);

            if (!$kunjungan) {
                throw new Exception('Kunjungan tidak ditemukan.');
            }

            $cek = mysqli_prepare($conn,
                "SELECT ID_PEMBAYARAN FROM PEMBAYARAN WHERE ID_KUNJUNGAN = ?");
            mysqli_stmt_bind_param($cek, 'i', $id);
            mysqli_stmt_execute($cek);
            $sudah_bayar = mysqli_num_rows(mysqli_stmt_get_result($cek)) > 0;
            mysqli_stmt_close($cek);

            if ($sudah_bayar) {
                throw new Exception('Kunjungan sudah memiliki pembayaran.');
            }

            $bpjs = strtoupper($kunjungan['JENIS_PEMBAYARAN']) === 'BPJS';
            $periksa = $bpjs ? 0 : (float)$kunjungan['BIAYA_JASA'];
            $obat = $bpjs ? 0 : (float)$kunjungan['BIAYA_OBAT'];
            $total = $periksa + $obat;
            $metode = $bpjs ? 'BPJS' : $metode;
            $akun = (int)$_SESSION['id_akun'];

            $sql = "INSERT INTO PEMBAYARAN
                    (ID_AKUN, ID_KUNJUNGAN, TANGGAL_BAYAR,
                     BIAYA_PERIKSA, BIAYA_OBAT, TOTAL_BIAYA,
                     METODE_BAYAR, STATUS_BAYAR)
                    VALUES (?, ?, CURDATE(), ?, ?, ?, ?, 'Lunas')";

            $stmt = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param(
                $stmt, 'iiddds',
                $akun, $id, $periksa, $obat, $total, $metode
            );
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            mysqli_commit($conn);
            $pesan = 'Pembayaran berhasil disimpan.';
            $jenis_pesan = 'success';

        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $pesan = $e->getMessage();
            $jenis_pesan = 'error';
        }
    }
}

// RINGKASAN BULAN INI
$ringkasan = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT COUNT(*) AS TOTAL_TRANSAKSI,
           COALESCE(SUM(TOTAL_BIAYA), 0) AS TOTAL_PENDAPATAN,
           SUM(STATUS_BAYAR = 'Lunas') AS TRANSAKSI_LUNAS
    FROM PEMBAYARAN
    WHERE TANGGAL_BAYAR >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
      AND TANGGAL_BAYAR < DATE_FORMAT(CURDATE() + INTERVAL 1 MONTH, '%Y-%m-01')
"));

// KUNJUNGAN BELUM DIBAYAR
$data_kunjungan = mysqli_query($conn, "
    SELECT k.ID_KUNJUNGAN, k.TANGGAL_KUNJUNGAN,
           k.JENIS_PEMBAYARAN, p.NO_RM, p.NAMA_PASIEN,
           d.NAMA_DOKTER, d.BIAYA_JASA,
           COALESCE((
               SELECT SUM(rd.JUMLAH * o.HARGA)
               FROM RESEP r
               JOIN RESEP_DETAIL rd ON rd.ID_RESEP = r.ID_RESEP
               JOIN OBAT o ON o.ID_OBAT = rd.ID_OBAT
               WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
           ), 0) AS BIAYA_OBAT
    FROM KUNJUNGAN k
    JOIN PASIEN p ON p.NO_RM = k.NO_RM
    JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
    WHERE NOT EXISTS (
        SELECT 1 FROM PEMBAYARAN pb
        WHERE pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN
    )
    ORDER BY k.TANGGAL_KUNJUNGAN DESC
");

// FILTER RIWAYAT
$tanggal_awal = $_GET['tanggal_awal'] ?? '';
$tanggal_akhir = $_GET['tanggal_akhir'] ?? '';
$keyword = trim($_GET['keyword'] ?? '');

$sql = "SELECT pb.*, p.NAMA_PASIEN, p.NO_RM
        FROM PEMBAYARAN pb
        LEFT JOIN KUNJUNGAN k ON k.ID_KUNJUNGAN = pb.ID_KUNJUNGAN
        LEFT JOIN PASIEN p ON p.NO_RM = k.NO_RM
        WHERE 1=1";

$params = [];
$types = '';

if ($tanggal_awal !== '') {
    $sql .= " AND pb.TANGGAL_BAYAR >= ?";
    $params[] = $tanggal_awal;
    $types .= 's';
}

if ($tanggal_akhir !== '') {
    $sql .= " AND pb.TANGGAL_BAYAR <= ?";
    $params[] = $tanggal_akhir;
    $types .= 's';
}

if ($keyword !== '') {
    $sql .= " AND (p.NAMA_PASIEN LIKE ? OR p.NO_RM LIKE ?)";
    $params[] = "%$keyword%";
    $params[] = "%$keyword%";
    $types .= 'ss';
}

$sql .= " ORDER BY pb.TANGGAL_BAYAR DESC, pb.ID_PEMBAYARAN DESC";

$stmt = mysqli_prepare($conn, $sql);
if ($params) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
}
mysqli_stmt_execute($stmt);
$data_pembayaran = mysqli_stmt_get_result($stmt);

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8">

    <!-- HEADER -->
   
<div class="mb-7 flex flex-col justify-between gap-4 rounded-xl bg-black p-6 text-white md:flex-row md:items-center">
    <div>
        <p class="text-sm font-medium text-gray-300">Keuangan Klinik</p>
        <h1 class="mt-1 text-2xl font-bold text-white">
            Manajemen Pembayaran
        </h1>
        <p class="mt-1 text-sm text-gray-300">
            Kelola transaksi pembayaran pasien.
        </p>
    </div>

    <button onclick="document.getElementById('formPembayaran').scrollIntoView({behavior:'smooth'})"
        class="rounded-lg bg-white px-5 py-3 text-sm font-semibold text-black hover:bg-gray-200">
        + Tambah Pembayaran
    </button>
</div>


    <!-- NOTIFIKASI -->
    <?php if ($pesan): ?>
        <div class="mb-6 rounded-xl border p-4 text-sm
            <?= $jenis_pesan === 'success'
                ? 'border-green-200 bg-green-50 text-green-700'
                : 'border-red-200 bg-red-50 text-red-700' ?>">
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <!-- RINGKASAN -->
    <div class="mb-8 grid grid-cols-1 gap-5 md:grid-cols-3">
        <div class="rounded-xl border bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Transaksi Bulan Ini</p>
            <h2 class="mt-3 text-3xl font-bold">
                <?= number_format($ringkasan['TOTAL_TRANSAKSI']) ?>
            </h2>
        </div>

        <div class="rounded-xl border bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Pendapatan Bulan Ini</p>
            <h2 class="mt-3 text-2xl font-bold text-green-600">
                <?= rupiah($ringkasan['TOTAL_PENDAPATAN']) ?>
            </h2>
        </div>

        <div class="rounded-xl border bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Transaksi Lunas</p>
            <h2 class="mt-3 text-3xl font-bold text-blue-600">
                <?= number_format($ringkasan['TRANSAKSI_LUNAS'] ?? 0) ?>
            </h2>
        </div>
    </div>

    <!-- FORM PEMBAYARAN -->
    <section id="formPembayaran" class="mb-8 rounded-xl border bg-white p-6 shadow-sm">
        <h2 class="mb-5 text-lg font-bold">Input Pembayaran Baru</h2>

        <form method="POST" class="space-y-5">
            <input type="hidden" name="csrf_token"
                value="<?= e($_SESSION['csrf_pembayaran']) ?>">

            <!-- PILIH KUNJUNGAN -->
            <div class="max-w-2xl">
                <label class="mb-2 block text-sm font-semibold">Kunjungan Pasien</label>
                <select name="id_kunjungan" id="pilihKunjungan" required
                    class="w-full rounded-lg border px-4 py-3 text-sm">
                    <option value="">-- Pilih Kunjungan --</option>

                    <?php while ($k = mysqli_fetch_assoc($data_kunjungan)): ?>
                        <?php $bpjs = strtoupper($k['JENIS_PEMBAYARAN']) === 'BPJS'; ?>
                        <option value="<?= (int)$k['ID_KUNJUNGAN'] ?>"
                            data-periksa="<?= $bpjs ? 0 : (float)$k['BIAYA_JASA'] ?>"
                            data-obat="<?= $bpjs ? 0 : (float)$k['BIAYA_OBAT'] ?>"
                            data-jenis="<?= e($k['JENIS_PEMBAYARAN']) ?>">
                            <?= e($k['NAMA_PASIEN']) ?> (<?= e($k['NO_RM']) ?>)
                            - <?= e($k['NAMA_DOKTER']) ?>
                            - <?= date('d/m/Y', strtotime($k['TANGGAL_KUNJUNGAN'])) ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>

            <!-- RINCIAN BIAYA -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="rounded-lg bg-slate-50 p-4">
                    <p class="text-xs text-slate-500">Biaya Pemeriksaan</p>
                    <p id="biayaPeriksa" class="mt-2 text-lg font-bold">Rp 0</p>
                </div>

                <div class="rounded-lg bg-slate-50 p-4">
                    <p class="text-xs text-slate-500">Biaya Obat</p>
                    <p id="biayaObat" class="mt-2 text-lg font-bold">Rp 0</p>
                </div>
            </div>

            <div class="rounded-lg bg-blue-50 p-4">
                <p class="text-sm text-blue-700">Total Pembayaran</p>
                <p id="totalPembayaran" class="mt-2 text-2xl font-bold text-blue-800">Rp 0</p>
                <p id="jenisKunjungan" class="mt-1 text-xs text-blue-600"></p>
            </div>

            <!-- METODE DAN TOMBOL -->
            <div class="flex flex-col items-start gap-4 sm:flex-row sm:items-end">
                <div class="w-full max-w-xs">
                    <label class="mb-2 block text-sm font-semibold">Metode Pembayaran</label>
                    <select name="metode_bayar" id="metodeBayar" required
                        class="w-full rounded-lg border px-4 py-3 text-sm">
                        <option value="Tunai">Tunai</option>
                        <option value="Transfer">Transfer</option>
                        <option value="BPJS">BPJS</option>
                    </select>
                </div>

                <button type="submit" name="simpan_pembayaran"
                    class="w-full rounded-lg bg-blue-600 px-6 py-3 text-sm font-semibold text-white hover:bg-blue-700 sm:w-auto">
                    Simpan
                </button>
            </div>
        </form>
    </section>

    <!-- FILTER TRANSAKSI -->
    <section class="mb-5 rounded-xl border bg-white p-5 shadow-sm">
        <h2 class="mb-4 font-bold">Filter Transaksi</h2>

        <form method="GET" class="grid grid-cols-1 gap-4 md:grid-cols-4">
            <input type="text" name="keyword" value="<?= e($keyword) ?>"
                placeholder="Nama atau nomor RM"
                class="rounded-lg border px-4 py-3 text-sm">

            <input type="date" name="tanggal_awal" value="<?= e($tanggal_awal) ?>"
                class="rounded-lg border px-4 py-3 text-sm">

            <input type="date" name="tanggal_akhir" value="<?= e($tanggal_akhir) ?>"
                class="rounded-lg border px-4 py-3 text-sm">

            <button class="rounded-lg bg-slate-800 px-4 py-3 text-sm font-semibold text-white hover:bg-slate-700">
                Cari Transaksi
            </button>
        </form>
    </section>

    <!-- RIWAYAT PEMBAYARAN -->
    <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
        <div class="border-b p-5">
            <h2 class="font-bold">Riwayat Pembayaran</h2>
            <p class="mt-1 text-sm text-slate-500">Daftar transaksi pembayaran pasien.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr>
                        <th class="px-5 py-4">ID</th>
                        <th class="px-5 py-4">Tanggal</th>
                        <th class="px-5 py-4">Pasien</th>
                        <th class="px-5 py-4">Biaya Periksa</th>
                        <th class="px-5 py-4">Biaya Obat</th>
                        <th class="px-5 py-4">Total</th>
                        <th class="px-5 py-4">Metode</th>
                        <th class="px-5 py-4">Status</th>
                    </tr>
                </thead>

                <tbody class="divide-y">
                    <?php if (mysqli_num_rows($data_pembayaran) > 0): ?>
                        <?php while ($row = mysqli_fetch_assoc($data_pembayaran)): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-4 font-semibold">
                                    #<?= (int)$row['ID_PEMBAYARAN'] ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4">
                                    <?= date('d/m/Y', strtotime($row['TANGGAL_BAYAR'])) ?>
                                </td>

                                <td class="px-5 py-4">
                                    <p class="font-semibold">
                                        <?= e($row['NAMA_PASIEN'] ?? 'Data tidak tersedia') ?>
                                    </p>
                                    <p class="text-xs text-slate-400">
                                        <?= e($row['NO_RM'] ?? '-') ?>
                                    </p>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4">
                                    <?= rupiah($row['BIAYA_PERIKSA']) ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4">
                                    <?= rupiah($row['BIAYA_OBAT']) ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4 font-bold">
                                    <?= rupiah($row['TOTAL_BIAYA']) ?>
                                </td>

                                <td class="px-5 py-4"><?= e($row['METODE_BAYAR']) ?></td>

                                <td class="px-5 py-4">
                                    <span class="rounded-full bg-green-100 px-3 py-1 text-xs font-semibold text-green-700">
                                        <?= e($row['STATUS_BAYAR']) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" class="px-5 py-12 text-center text-slate-400">
                                Belum ada transaksi pembayaran.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<script>
const pilih = document.getElementById('pilihKunjungan');
const metode = document.getElementById('metodeBayar');

function formatRupiah(angka) {
    return 'Rp ' + Number(angka).toLocaleString('id-ID');
}

pilih.addEventListener('change', function () {
    const data = this.options[this.selectedIndex];
    const periksa = Number(data.dataset.periksa || 0);
    const obat = Number(data.dataset.obat || 0);
    const bpjs = data.dataset.jenis?.toUpperCase() === 'BPJS';

    document.getElementById('biayaPeriksa').textContent = formatRupiah(periksa);
    document.getElementById('biayaObat').textContent = formatRupiah(obat);
    document.getElementById('totalPembayaran').textContent = formatRupiah(periksa + obat);
    document.getElementById('jenisKunjungan').textContent =
        bpjs ? 'Kunjungan BPJS.' : 'Jenis pembayaran umum.';

    metode.value = bpjs ? 'BPJS' : 'Tunai';
    metode.disabled = bpjs;
});
</script>

<?php
mysqli_stmt_close($stmt);
require_once __DIR__ . '/../includes/footer.php';
?>
