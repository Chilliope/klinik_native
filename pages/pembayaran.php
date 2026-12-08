<?php
session_start();

require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title = 'Pembayaran';

if (empty($_SESSION['csrf_pembayaran'])) {
    $_SESSION['csrf_pembayaran'] = bin2hex(random_bytes(32));
}

$pesan = '';
$jenis_pesan = '';

/*
|--------------------------------------------------------------------------
| PROSES PENYIMPANAN PEMBAYARAN
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_pembayaran'])) {

    $csrf = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_pembayaran'], $csrf)) {
        $pesan = 'Permintaan tidak valid. Silakan muat ulang halaman.';
        $jenis_pesan = 'error';
    } else {
        $id_kunjungan = (int) ($_POST['id_kunjungan'] ?? 0);
        $metode = trim($_POST['metode_bayar'] ?? '');

        $metode_valid = ['Tunai', 'Transfer', 'BPJS'];

        if ($id_kunjungan <= 0 || !in_array($metode, $metode_valid, true)) {
            $pesan = 'Data pembayaran tidak valid.';
            $jenis_pesan = 'error';
        } else {

            $sql = "
                SELECT
                    k.ID_KUNJUNGAN,
                    k.JENIS_PEMBAYARAN,
                    d.BIAYA_JASA,
                    COALESCE((
                        SELECT SUM(rd.JUMLAH * o.HARGA)
                        FROM RESEP r
                        INNER JOIN RESEP_DETAIL rd
                            ON rd.ID_RESEP = r.ID_RESEP
                        INNER JOIN OBAT o
                            ON o.ID_OBAT = rd.ID_OBAT
                        WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                    ), 0) AS BIAYA_OBAT
                FROM KUNJUNGAN k
                INNER JOIN DOKTER d
                    ON d.ID_DOKTER = k.ID_DOKTER
                WHERE k.ID_KUNJUNGAN = ?
                AND NOT EXISTS (
                    SELECT 1
                    FROM PEMBAYARAN p
                    WHERE p.ID_KUNJUNGAN = k.ID_KUNJUNGAN
                )
                LIMIT 1
            ";

            $stmt = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param($stmt, 'i', $id_kunjungan);
            mysqli_stmt_execute($stmt);

            $result = mysqli_stmt_get_result($stmt);
            $kunjungan = mysqli_fetch_assoc($result);

            mysqli_stmt_close($stmt);

            if (!$kunjungan) {
                $pesan = 'Kunjungan tidak ditemukan atau sudah memiliki pembayaran.';
                $jenis_pesan = 'error';
            } else {

                $biaya_periksa = (float) $kunjungan['BIAYA_JASA'];
                $biaya_obat = (float) $kunjungan['BIAYA_OBAT'];

                // Kunjungan BPJS tidak dibebankan sebagai pembayaran pasien.
                if (strtoupper($kunjungan['JENIS_PEMBAYARAN']) === 'BPJS') {
                    $biaya_periksa = 0;
                    $biaya_obat = 0;
                    $metode = 'BPJS';
                }

                $total_biaya = $biaya_periksa + $biaya_obat;
                $id_akun = (int) $_SESSION['id_akun'];

                $sql_insert = "
                    INSERT INTO PEMBAYARAN (
                        ID_AKUN,
                        ID_KUNJUNGAN,
                        TANGGAL_BAYAR,
                        BIAYA_PERIKSA,
                        BIAYA_OBAT,
                        TOTAL_BIAYA,
                        METODE_BAYAR,
                        STATUS_BAYAR
                    ) VALUES (?, ?, CURDATE(), ?, ?, ?, ?, 'Lunas')
                ";

                $stmt = mysqli_prepare($conn, $sql_insert);

                mysqli_stmt_bind_param(
                    $stmt,
                    'iiddds',
                    $id_akun,
                    $id_kunjungan,
                    $biaya_periksa,
                    $biaya_obat,
                    $total_biaya,
                    $metode
                );

                if (mysqli_stmt_execute($stmt)) {
                    $pesan = 'Pembayaran berhasil disimpan.';
                    $jenis_pesan = 'success';
                } else {
                    $pesan = 'Pembayaran gagal disimpan: ' . mysqli_stmt_error($stmt);
                    $jenis_pesan = 'error';
                }

                mysqli_stmt_close($stmt);
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| RINGKASAN PEMBAYARAN
|--------------------------------------------------------------------------
*/
$ringkasan = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT
        COUNT(*) AS TOTAL_TRANSAKSI,
        COALESCE(SUM(TOTAL_BIAYA), 0) AS TOTAL_PENDAPATAN,
        COALESCE(SUM(CASE
            WHEN STATUS_BAYAR = 'Lunas' THEN 1
            ELSE 0
        END), 0) AS TRANSAKSI_LUNAS
    FROM PEMBAYARAN
    WHERE MONTH(TANGGAL_BAYAR) = MONTH(CURDATE())
      AND YEAR(TANGGAL_BAYAR) = YEAR(CURDATE())
"));

/*
|--------------------------------------------------------------------------
| DATA KUNJUNGAN YANG BELUM DIBAYAR
|--------------------------------------------------------------------------
*/
$sql_kunjungan = "
    SELECT
        k.ID_KUNJUNGAN,
        k.TANGGAL_KUNJUNGAN,
        k.JENIS_PEMBAYARAN,
        p.NO_RM,
        p.NAMA_PASIEN,
        d.NAMA_DOKTER,
        d.BIAYA_JASA,
        COALESCE((
            SELECT SUM(rd.JUMLAH * o.HARGA)
            FROM RESEP r
            INNER JOIN RESEP_DETAIL rd
                ON rd.ID_RESEP = r.ID_RESEP
            INNER JOIN OBAT o
                ON o.ID_OBAT = rd.ID_OBAT
            WHERE r.ID_KUNJUNGAN = k.ID_KUNJUNGAN
        ), 0) AS BIAYA_OBAT
    FROM KUNJUNGAN k
    INNER JOIN PASIEN p ON p.NO_RM = k.NO_RM
    INNER JOIN DOKTER d ON d.ID_DOKTER = k.ID_DOKTER
    WHERE NOT EXISTS (
        SELECT 1
        FROM PEMBAYARAN pb
        WHERE pb.ID_KUNJUNGAN = k.ID_KUNJUNGAN
    )
    ORDER BY k.TANGGAL_KUNJUNGAN DESC
";

$data_kunjungan = mysqli_query($conn, $sql_kunjungan);

/*
|--------------------------------------------------------------------------
| FILTER DAN DAFTAR TRANSAKSI
|--------------------------------------------------------------------------
*/
$tanggal_awal = $_GET['tanggal_awal'] ?? '';
$tanggal_akhir = $_GET['tanggal_akhir'] ?? '';
$keyword = trim($_GET['keyword'] ?? '');

$sql_pembayaran = "
    SELECT
        pb.*,
        p.NAMA_PASIEN,
        p.NO_RM,
        k.ID_KUNJUNGAN
    FROM PEMBAYARAN pb
    LEFT JOIN KUNJUNGAN k
        ON k.ID_KUNJUNGAN = pb.ID_KUNJUNGAN
    LEFT JOIN PASIEN p
        ON p.NO_RM = k.NO_RM
    WHERE 1 = 1
";

$params = [];
$types = '';

if ($tanggal_awal !== '') {
    $sql_pembayaran .= " AND pb.TANGGAL_BAYAR >= ?";
    $params[] = $tanggal_awal;
    $types .= 's';
}

if ($tanggal_akhir !== '') {
    $sql_pembayaran .= " AND pb.TANGGAL_BAYAR <= ?";
    $params[] = $tanggal_akhir;
    $types .= 's';
}

if ($keyword !== '') {
    $sql_pembayaran .= " AND (p.NAMA_PASIEN LIKE ? OR p.NO_RM LIKE ?)";
    $params[] = "%$keyword%";
    $params[] = "%$keyword%";
    $types .= 'ss';
}

$sql_pembayaran .= " ORDER BY pb.TANGGAL_BAYAR DESC, pb.ID_PEMBAYARAN DESC";

$stmt = mysqli_prepare($conn, $sql_pembayaran);

if (!empty($params)) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
}

mysqli_stmt_execute($stmt);
$data_pembayaran = mysqli_stmt_get_result($stmt);

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="flex-1 min-w-0 p-5 md:p-8">

    <!-- HEADER -->
    <div class="mb-7 flex flex-col justify-between gap-4 md:flex-row md:items-center">
        <div>
            <p class="text-sm font-medium text-blue-600">Keuangan Klinik</p>
            <h1 class="mt-1 text-2xl font-bold text-slate-800">
                Manajemen Pembayaran
            </h1>
            <p class="mt-1 text-sm text-slate-500">
                Kelola transaksi dan pembayaran pasien klinik.
            </p>
        </div>

        <button
            onclick="document.getElementById('formPembayaran').scrollIntoView({behavior:'smooth'})"
            class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">
            + Tambah Pembayaran
        </button>
    </div>

    <!-- NOTIFIKASI -->
    <?php if ($pesan !== ''): ?>
        <div class="mb-6 rounded-xl border p-4 text-sm
            <?= $jenis_pesan === 'success'
                ? 'border-green-200 bg-green-50 text-green-700'
                : 'border-red-200 bg-red-50 text-red-700' ?>">
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <!-- RINGKASAN -->
    <div class="mb-8 grid grid-cols-1 gap-5 md:grid-cols-3">

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Transaksi Bulan Ini</p>
            <h2 class="mt-3 text-3xl font-bold text-slate-800">
                <?= number_format((int) $ringkasan['TOTAL_TRANSAKSI']) ?>
            </h2>
            <p class="mt-2 text-xs text-slate-400">Jumlah transaksi tercatat</p>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Pendapatan Bulan Ini</p>
            <h2 class="mt-3 text-2xl font-bold text-green-600">
                Rp <?= number_format((float) $ringkasan['TOTAL_PENDAPATAN'], 0, ',', '.') ?>
            </h2>
            <p class="mt-2 text-xs text-slate-400">Akumulasi seluruh pembayaran</p>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Transaksi Lunas</p>
            <h2 class="mt-3 text-3xl font-bold text-blue-600">
                <?= number_format((int) $ringkasan['TRANSAKSI_LUNAS']) ?>
            </h2>
            <p class="mt-2 text-xs text-slate-400">Transaksi dengan status lunas</p>
        </div>

    </div>

    <!-- FORM PEMBAYARAN -->
    <section id="formPembayaran" class="mb-8 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">

        <div class="mb-6">
            <h2 class="text-lg font-bold text-slate-800">Input Pembayaran Baru</h2>
            <p class="mt-1 text-sm text-slate-500">
                Pilih kunjungan pasien untuk mencatat pembayaran.
            </p>
        </div>

        <form method="POST" class="grid grid-cols-1 gap-5 md:grid-cols-2">

            <input type="hidden" name="csrf_token"
                value="<?= e($_SESSION['csrf_pembayaran']) ?>">

            <div class="md:col-span-2">
                <label class="mb-2 block text-sm font-semibold text-slate-700">
                    Kunjungan Pasien
                </label>

                <select
                    name="id_kunjungan"
                    id="pilihKunjungan"
                    required
                    class="w-full rounded-lg border border-slate-300 px-4 py-3 text-sm outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100">

                    <option value="">-- Pilih Kunjungan --</option>

                    <?php while ($k = mysqli_fetch_assoc($data_kunjungan)): ?>

                        <?php
                        $total = strtoupper($k['JENIS_PEMBAYARAN']) === 'BPJS'
                            ? 0
                            : (float) $k['BIAYA_JASA'] + (float) $k['BIAYA_OBAT'];
                        ?>

                        <option
                            value="<?= (int) $k['ID_KUNJUNGAN'] ?>"
                            data-total="<?= $total ?>"
                            data-periksa="<?= (float) $k['BIAYA_JASA'] ?>"
                            data-obat="<?= (float) $k['BIAYA_OBAT'] ?>"
                            data-jenis="<?= e($k['JENIS_PEMBAYARAN']) ?>">

                            <?= e($k['NAMA_PASIEN']) ?>
                            (<?= e($k['NO_RM']) ?>)
                            - <?= e($k['NAMA_DOKTER']) ?>
                            - <?= date('d/m/Y', strtotime($k['TANGGAL_KUNJUNGAN'])) ?>

                        </option>

                    <?php endwhile; ?>

                </select>
            </div>

            <div class="rounded-lg bg-slate-50 p-4">
                <p class="text-xs text-slate-500">Biaya Pemeriksaan</p>
                <p id="biayaPeriksa" class="mt-2 text-lg font-bold text-slate-800">
                    Rp 0
                </p>
            </div>

            <div class="rounded-lg bg-slate-50 p-4">
                <p class="text-xs text-slate-500">Biaya Obat</p>
                <p id="biayaObat" class="mt-2 text-lg font-bold text-slate-800">
                    Rp 0
                </p>
            </div>

            <div class="rounded-lg bg-blue-50 p-4 md:col-span-2">
                <p class="text-sm font-medium text-blue-700">Total Pembayaran</p>
                <p id="totalPembayaran" class="mt-2 text-2xl font-bold text-blue-800">
                    Rp 0
                </p>
                <p id="jenisKunjungan" class="mt-1 text-xs text-blue-600"></p>
            </div>

            <div>
                <label class="mb-2 block text-sm font-semibold text-slate-700">
                    Metode Pembayaran
                </label>

                <select
                    name="metode_bayar"
                    id="metodeBayar"
                    required
                    class="w-full rounded-lg border border-slate-300 px-4 py-3 text-sm">

                    <option value="Tunai">Tunai</option>
                    <option value="Transfer">Transfer</option>
                    <option value="BPJS">BPJS</option>

                </select>
            </div>

            <div class="flex items-end">
                <button
                    type="submit"
                    name="simpan_pembayaran"
                    class="w-full rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">
                    Simpan Pembayaran
                </button>
            </div>

        </form>

    </section>

    <!-- FILTER -->
    <section class="mb-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">

        <h2 class="mb-4 font-bold text-slate-800">Filter Transaksi</h2>

        <form method="GET" class="grid grid-cols-1 gap-4 md:grid-cols-4">

            <input
                type="text"
                name="keyword"
                value="<?= e($keyword) ?>"
                placeholder="Nama atau nomor RM"
                class="rounded-lg border border-slate-300 px-4 py-3 text-sm">

            <input
                type="date"
                name="tanggal_awal"
                value="<?= e($tanggal_awal) ?>"
                class="rounded-lg border border-slate-300 px-4 py-3 text-sm">

            <input
                type="date"
                name="tanggal_akhir"
                value="<?= e($tanggal_akhir) ?>"
                class="rounded-lg border border-slate-300 px-4 py-3 text-sm">

            <button
                type="submit"
                class="rounded-lg bg-slate-800 px-4 py-3 text-sm font-semibold text-white hover:bg-slate-700">
                Cari Transaksi
            </button>

        </form>

    </section>

    <!-- TABEL TRANSAKSI -->
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">

        <div class="border-b border-slate-200 p-5">
            <h2 class="font-bold text-slate-800">Riwayat Pembayaran</h2>
            <p class="mt-1 text-sm text-slate-500">
                Daftar seluruh transaksi pembayaran pasien.
            </p>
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

                <tbody class="divide-y divide-slate-100">

                    <?php if (mysqli_num_rows($data_pembayaran) > 0): ?>

                        <?php while ($row = mysqli_fetch_assoc($data_pembayaran)): ?>

                            <tr class="hover:bg-slate-50">

                                <td class="px-5 py-4 font-semibold">
                                    #<?= (int) $row['ID_PEMBAYARAN'] ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4">
                                    <?= date('d/m/Y', strtotime($row['TANGGAL_BAYAR'])) ?>
                                </td>

                                <td class="px-5 py-4">
                                    <p class="font-semibold text-slate-800">
                                        <?= e($row['NAMA_PASIEN'] ?? 'Data tidak tersedia') ?>
                                    </p>
                                    <p class="text-xs text-slate-400">
                                        <?= e($row['NO_RM'] ?? '-') ?>
                                    </p>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4">
                                    Rp <?= number_format((float) $row['BIAYA_PERIKSA'], 0, ',', '.') ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4">
                                    Rp <?= number_format((float) $row['BIAYA_OBAT'], 0, ',', '.') ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-4 font-bold text-slate-800">
                                    Rp <?= number_format((float) $row['TOTAL_BIAYA'], 0, ',', '.') ?>
                                </td>

                                <td class="px-5 py-4">
                                    <?= e($row['METODE_BAYAR']) ?>
                                </td>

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
const pilihKunjungan = document.getElementById('pilihKunjungan');
const metodeBayar = document.getElementById('metodeBayar');

function formatRupiah(angka) {
    return 'Rp ' + Number(angka).toLocaleString('id-ID');
}

pilihKunjungan.addEventListener('change', function () {
    const option = this.options[this.selectedIndex];

    const periksa = Number(option.dataset.periksa || 0);
    const obat = Number(option.dataset.obat || 0);
    const total = Number(option.dataset.total || 0);
    const jenis = option.dataset.jenis || '';

    document.getElementById('biayaPeriksa').textContent =
        formatRupiah(jenis.toUpperCase() === 'BPJS' ? 0 : periksa);

    document.getElementById('biayaObat').textContent =
        formatRupiah(jenis.toUpperCase() === 'BPJS' ? 0 : obat);

    document.getElementById('totalPembayaran').textContent =
        formatRupiah(total);

    document.getElementById('jenisKunjungan').textContent =
        jenis.toUpperCase() === 'BPJS'
            ? 'Kunjungan BPJS - tidak dibebankan kepada pasien pada sistem ini.'
            : 'Jenis pembayaran umum.';

    if (jenis.toUpperCase() === 'BPJS') {
        metodeBayar.value = 'BPJS';
        metodeBayar.disabled = true;
    } else {
        metodeBayar.disabled = false;
        if (metodeBayar.value === 'BPJS') {
            metodeBayar.value = 'Tunai';
        }
    }
});
</script>

<?php
mysqli_stmt_close($stmt);
require_once __DIR__ . '/../includes/footer.php';
?>
