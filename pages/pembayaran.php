<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title = 'Pembayaran';
$pesan = '';
$tipe = '';

if (empty($_SESSION['csrf_pembayaran'])) {
    $_SESSION['csrf_pembayaran'] = bin2hex(random_bytes(32));
}

function rp($angka) {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

/* CARI KUNJUNGAN BERDASARKAN RM */
if (isset($_GET['cari_rm'])) {
    header('Content-Type: application/json');
    $rm = trim($_GET['cari_rm']);

    $sql = mysqli_prepare($conn, "
        SELECT k.ID_KUNJUNGAN, k.TANGGAL_KUNJUNGAN, k.JENIS_PEMBAYARAN,
               p.NAMA_PASIEN, p.NO_RM, d.NAMA_DOKTER, d.BIAYA_JASA,
               COALESCE((
                   SELECT SUM(rd.JUMLAH * o.HARGA)
                   FROM RESEP r
                   JOIN RESEP_DETAIL rd ON rd.ID_RESEP=r.ID_RESEP
                   JOIN OBAT o ON o.ID_OBAT=rd.ID_OBAT
                   WHERE r.ID_KUNJUNGAN=k.ID_KUNJUNGAN
               ),0) AS BIAYA_OBAT
        FROM KUNJUNGAN k
        JOIN PASIEN p ON p.NO_RM=k.NO_RM
        JOIN DOKTER d ON d.ID_DOKTER=k.ID_DOKTER
        WHERE p.NO_RM=?
        AND NOT EXISTS (
            SELECT 1 FROM PEMBAYARAN pb
            WHERE pb.ID_KUNJUNGAN=k.ID_KUNJUNGAN
        )
        ORDER BY k.TANGGAL_KUNJUNGAN DESC
    ");

    mysqli_stmt_bind_param($sql, 's', $rm);
    mysqli_stmt_execute($sql);
    $result = mysqli_stmt_get_result($sql);
    $data = [];

    while ($r = mysqli_fetch_assoc($result)) {
        $bpjs = strtoupper($r['JENIS_PEMBAYARAN']) === 'BPJS';

        $data[] = [
            'id' => $r['ID_KUNJUNGAN'],
            'tanggal' => $r['TANGGAL_KUNJUNGAN'],
            'jenis' => $r['JENIS_PEMBAYARAN'],
            'nama' => $r['NAMA_PASIEN'],
            'rm' => $r['NO_RM'],
            'dokter' => $r['NAMA_DOKTER'],
            'periksa' => $bpjs ? 0 : (float)$r['BIAYA_JASA'],
            'obat' => $bpjs ? 0 : (float)$r['BIAYA_OBAT']
        ];
    }

    mysqli_stmt_close($sql);
    echo json_encode($data);
    exit;
}

/* SIMPAN PEMBAYARAN */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_pembayaran'])) {
    $transaksi = false;

    try {
        if (!hash_equals($_SESSION['csrf_pembayaran'], $_POST['csrf_token'] ?? '')) {
            throw new Exception('Permintaan tidak valid. Muat ulang halaman.');
        }

        $id = (int)($_POST['id_kunjungan'] ?? 0);
        $metode = $_POST['metode_bayar'] ?? '';

        if ($id <= 0 || !in_array($metode, ['Tunai', 'Debit', 'BPJS'], true)) {
            throw new Exception('Data pembayaran tidak valid.');
        }

        mysqli_begin_transaction($conn);
        $transaksi = true;

        $sql = mysqli_prepare($conn, "
            SELECT k.JENIS_PEMBAYARAN, d.BIAYA_JASA,
                COALESCE((
                    SELECT SUM(rd.JUMLAH * o.HARGA)
                    FROM RESEP r
                    JOIN RESEP_DETAIL rd ON rd.ID_RESEP=r.ID_RESEP
                    JOIN OBAT o ON o.ID_OBAT=rd.ID_OBAT
                    WHERE r.ID_KUNJUNGAN=k.ID_KUNJUNGAN
                ),0) AS OBAT
            FROM KUNJUNGAN k
            JOIN DOKTER d ON d.ID_DOKTER=k.ID_DOKTER
            WHERE k.ID_KUNJUNGAN=?
            AND NOT EXISTS (
                SELECT 1 FROM PEMBAYARAN pb
                WHERE pb.ID_KUNJUNGAN=k.ID_KUNJUNGAN
            )
            FOR UPDATE
        ");

        mysqli_stmt_bind_param($sql, 'i', $id);
        mysqli_stmt_execute($sql);
        $k = mysqli_fetch_assoc(mysqli_stmt_get_result($sql));
        mysqli_stmt_close($sql);

        if (!$k) throw new Exception('Kunjungan tidak ditemukan atau sudah dibayar.');

        $bpjs = strtoupper($k['JENIS_PEMBAYARAN']) === 'BPJS';

        if ($metode === 'BPJS' && !$bpjs) {
            throw new Exception('Metode BPJS hanya untuk pasien BPJS.');
        }

        $periksa = $bpjs ? 0 : (float)$k['BIAYA_JASA'];
        $obat = $bpjs ? 0 : (float)$k['OBAT'];
        $total = $periksa + $obat;
        $metode = $bpjs ? 'BPJS' : $metode;
        $akun = (int)$_SESSION['id_akun'];

        $sql = mysqli_prepare($conn, "
            INSERT INTO PEMBAYARAN
            (ID_AKUN, ID_KUNJUNGAN, TANGGAL_BAYAR, BIAYA_PERIKSA,
             BIAYA_OBAT, TOTAL_BIAYA, METODE_BAYAR, STATUS_BAYAR)
            VALUES (?, ?, CURDATE(), ?, ?, ?, ?, 'Lunas')
        ");

        mysqli_stmt_bind_param($sql, 'iiddds', $akun, $id, $periksa, $obat, $total, $metode);
        mysqli_stmt_execute($sql);
        mysqli_stmt_close($sql);

        mysqli_commit($conn);
        $transaksi = false;
        $pesan = 'Pembayaran berhasil disimpan.';
        $tipe = 'success';

    } catch (Throwable $e) {
        if ($transaksi) mysqli_rollback($conn);
        error_log($e->getMessage());
        $pesan = $e instanceof mysqli_sql_exception ? 'Pembayaran gagal diproses.' : $e->getMessage();
        $tipe = 'error';
    }
}

/* RINGKASAN BULANAN */
$ringkasan = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT COUNT(*) transaksi, COALESCE(SUM(TOTAL_BIAYA),0) pendapatan,
           COALESCE(SUM(STATUS_BAYAR='Lunas'),0) lunas
    FROM PEMBAYARAN
    WHERE TANGGAL_BAYAR >= DATE_FORMAT(CURDATE(),'%Y-%m-01')
    AND TANGGAL_BAYAR < DATE_FORMAT(CURDATE()+INTERVAL 1 MONTH,'%Y-%m-01')
"));

/* FILTER RIWAYAT */
$tanggal = $_GET['tanggal'] ?? '';
$cari = trim($_GET['keyword'] ?? '');

$sql = "SELECT pb.*,p.NAMA_PASIEN,p.NO_RM,d.NAMA_DOKTER
        FROM PEMBAYARAN pb
        JOIN KUNJUNGAN k ON k.ID_KUNJUNGAN=pb.ID_KUNJUNGAN
        JOIN PASIEN p ON p.NO_RM=k.NO_RM
        JOIN DOKTER d ON d.ID_DOKTER=k.ID_DOKTER
        WHERE pb.STATUS_BAYAR='Lunas'";

$params = [];
$types = '';

if ($tanggal !== '') {
    $sql .= " AND DATE(pb.TANGGAL_BAYAR)=?";
    $params[] = $tanggal;
    $types .= 's';
}

if ($cari !== '') {
    $sql .= " AND (p.NAMA_PASIEN LIKE ? OR p.NO_RM LIKE ?)";
    array_push($params, "%$cari%", "%$cari%");
    $types .= 'ss';
}

$sql .= " ORDER BY pb.TANGGAL_BAYAR DESC,pb.ID_PEMBAYARAN DESC";
$stmt = mysqli_prepare($conn, $sql);
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$riwayat = mysqli_stmt_get_result($stmt);

$kasir = $_SESSION['nama_akun'] ?? $_SESSION['nama'] ?? 'Petugas Kasir';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="flex-1 min-w-0 p-5 md:p-8">

    <!-- HEADER PUTIH -->
    <header class="mb-7 flex flex-wrap justify-between gap-4 rounded-xl border border-slate-200 bg-white p-6 text-slate-800 shadow-sm">
        <div>
            <p class="text-sm text-slate-500">Keuangan Klinik</p>
            <h1 class="text-2xl font-bold">Manajemen Pembayaran</h1>
            <p class="text-sm text-slate-500">Kelola transaksi pembayaran pasien.</p>
        </div>
        <button onclick="document.getElementById('formBayar').scrollIntoView({behavior:'smooth'})"
            class="rounded-lg bg-slate-800 px-5 py-3 text-sm font-semibold text-white hover:bg-slate-700">
            + Tambah Pembayaran
        </button>
    </header>

    <?php if ($pesan): ?>
        <div class="mb-5 rounded-lg p-4 text-sm <?= $tipe === 'success' ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700' ?>">
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <!-- RINGKASAN -->
    <section class="mb-7 grid gap-5 md:grid-cols-3">
        <?php foreach ([
            ['Transaksi Bulan Ini', number_format($ringkasan['transaksi'])],
            ['Pendapatan Bulan Ini', rp($ringkasan['pendapatan'])],
            ['Transaksi Lunas', number_format($ringkasan['lunas'])]
        ] as $card): ?>
            <div class="rounded-xl border bg-white p-5 shadow-sm">
                <p class="text-sm text-slate-500"><?= $card[0] ?></p>
                <h2 class="mt-3 text-2xl font-bold text-emerald-700"><?= $card[1] ?></h2>
            </div>
        <?php endforeach; ?>
    </section>

    <!-- FORM PEMBAYARAN -->
    <section id="formBayar" class="mb-7 rounded-xl border bg-white p-6 shadow-sm">
        <h2 class="mb-5 font-bold">Input Pembayaran Baru</h2>

        <form method="POST" class="space-y-5">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pembayaran']) ?>">

            <div class="max-w-xl">
                <label class="mb-2 block text-sm font-semibold">Nomor Rekam Medis</label>
                <div class="flex gap-2">
                    <input id="nomorRM" type="text" placeholder="Masukkan nomor RM"
                        class="w-full rounded-lg border p-3 text-sm">
                    <button type="button" onclick="cariPasien()"
                        class="rounded-lg bg-emerald-700 px-5 text-sm font-semibold text-white">Cari</button>
                </div>
                <p id="infoPasien" class="mt-2 text-sm text-slate-500"></p>
            </div>

            <div>
                <label class="mb-2 block text-sm font-semibold">Pilih Kunjungan Belum Dibayar</label>
                <select name="id_kunjungan" id="kunjungan" required class="w-full rounded-lg border p-3 text-sm">
                    <option value="">-- Cari pasien terlebih dahulu --</option>
                </select>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <?php foreach (['periksa' => 'Biaya Pemeriksaan', 'obat' => 'Biaya Obat'] as $id => $label): ?>
                    <div class="rounded-lg bg-slate-50 p-4">
                        <p class="text-xs text-slate-500"><?= $label ?></p>
                        <b id="<?= $id ?>" class="mt-2 block text-lg">Rp 0</b>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="rounded-lg bg-emerald-50 p-4">
                <p class="text-xs text-emerald-800">Total Pembayaran</p>
                <b id="total" class="block text-2xl text-emerald-800">Rp 0</b>
                <small id="jenis" class="text-emerald-800"></small>
            </div>

            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full max-w-xs">
                    <label class="mb-2 block text-sm font-semibold">Metode Pembayaran</label>
                    <select name="metode_bayar" id="metode" required class="w-full rounded-lg border p-3 text-sm">
                        <option value="Tunai">Tunai</option>
                        <option value="Debit">Debit</option>
                        <option value="BPJS">BPJS</option>
                    </select>
                </div>
                <button name="simpan_pembayaran" class="rounded-lg bg-emerald-700 px-6 py-3 text-sm font-semibold text-white">
                    Simpan Pembayaran
                </button>
            </div>
            <p class="text-xs text-slate-500">Pembayaran baru dicatat setelah tombol Simpan Pembayaran ditekan.</p>
        </form>
    </section>

    <!-- FILTER RIWAYAT -->
    <section class="mb-5 rounded-xl border bg-white p-5 shadow-sm">
        <h2 class="mb-4 font-bold">Filter Riwayat Pembayaran</h2>
        <form method="GET" class="grid gap-4 md:grid-cols-3">
            <input name="keyword" value="<?= e($cari) ?>" placeholder="Cari nama pasien atau nomor RM"
                class="rounded-lg border p-3 text-sm">
            <input type="date" name="tanggal" value="<?= e($tanggal) ?>" class="rounded-lg border p-3 text-sm">
            <button class="rounded-lg bg-slate-800 p-3 text-sm text-white">Cari Transaksi</button>
        </form>
    </section>

    <!-- RIWAYAT PEMBAYARAN -->
    <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
        <div class="border-b p-5">
            <h2 class="font-bold">Riwayat Pembayaran</h2>
            <p class="text-sm text-slate-500">Hanya menampilkan pembayaran lunas.</p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                    <tr>
                        <?php foreach (['ID','Tanggal','Pasien','Biaya Periksa','Biaya Obat','Total','Metode','Status','Aksi'] as $h): ?>
                            <th class="whitespace-nowrap px-5 py-4"><?= $h ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody class="divide-y">
                <?php if (mysqli_num_rows($riwayat)): ?>
                    <?php while ($r = mysqli_fetch_assoc($riwayat)):
                        $data = [
                            'id'=>$r['ID_PEMBAYARAN'], 'tanggal'=>$r['TANGGAL_BAYAR'],
                            'nama'=>$r['NAMA_PASIEN'], 'rm'=>$r['NO_RM'],
                            'dokter'=>$r['NAMA_DOKTER'], 'periksa'=>$r['BIAYA_PERIKSA'],
                            'obat'=>$r['BIAYA_OBAT'], 'total'=>$r['TOTAL_BIAYA'],
                            'metode'=>$r['METODE_BAYAR'], 'status'=>$r['STATUS_BAYAR']
                        ];
                        $attrs = '';
                        foreach ($data as $key=>$value) $attrs .= ' data-'.$key.'="'.e($value).'"';
                    ?>
                    <tr class="hover:bg-slate-50">
                        <td class="px-5 py-4 font-semibold">#<?= $r['ID_PEMBAYARAN'] ?></td>
                        <td class="whitespace-nowrap px-5 py-4"><?= date('d/m/Y', strtotime($r['TANGGAL_BAYAR'])) ?></td>
                        <td class="px-5 py-4">
                            <b><?= e($r['NAMA_PASIEN']) ?></b>
                            <p class="text-xs text-slate-400"><?= e($r['NO_RM']) ?></p>
                        </td>
                        <td class="px-5 py-4"><?= rp($r['BIAYA_PERIKSA']) ?></td>
                        <td class="px-5 py-4"><?= rp($r['BIAYA_OBAT']) ?></td>
                        <td class="px-5 py-4 font-bold text-emerald-700"><?= rp($r['TOTAL_BIAYA']) ?></td>
                        <td class="px-5 py-4"><?= e($r['METODE_BAYAR']) ?></td>
                        <td class="px-5 py-4">
                            <span class="rounded-full bg-green-100 px-3 py-1 text-xs text-green-700">Lunas</span>
                        </td>
                        <td class="px-5 py-4">
                            <div class="flex flex-col gap-2">
                                <button type="button" <?= $attrs ?> onclick="cetak(this,'a4')"
                                    class="rounded-lg bg-emerald-700 px-3 py-2 text-xs text-white">Cetak A4</button>
                                <button type="button" <?= $attrs ?> onclick="cetak(this,'struk')"
                                    class="rounded-lg bg-slate-800 px-3 py-2 text-xs text-white">Cetak 80mm</button>
                            </div>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="9" class="p-10 text-center text-slate-400">Belum ada riwayat pembayaran lunas.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<script>
const rupiah = n => 'Rp ' + Number(n || 0).toLocaleString('id-ID');
const pilih = document.getElementById('kunjungan');
const metode = document.getElementById('metode');
let dataKunjungan = [];

async function cariPasien() {
    const rm = document.getElementById('nomorRM').value.trim();
    const info = document.getElementById('infoPasien');

    if (!rm) {
        info.textContent = 'Masukkan nomor RM terlebih dahulu.';
        return;
    }

    info.textContent = 'Mencari data pasien...';
    pilih.innerHTML = '<option value="">Memuat data...</option>';

    try {
        const response = await fetch('?cari_rm=' + encodeURIComponent(rm));
        dataKunjungan = await response.json();
        pilih.innerHTML = '<option value="">-- Pilih kunjungan --</option>';

        if (!dataKunjungan.length) {
            info.textContent = 'Pasien tidak ditemukan atau semua kunjungannya sudah dibayar.';
            resetBiaya();
            return;
        }

        info.textContent = `Pasien: ${dataKunjungan[0].nama} | RM: ${dataKunjungan[0].rm}`;

        dataKunjungan.forEach((d, i) => {
            const option = document.createElement('option');
            option.value = d.id;
            option.textContent = `${d.tanggal} - ${d.dokter} - ${d.jenis}`;
            option.dataset.index = i;
            pilih.appendChild(option);
        });
    } catch (error) {
        info.textContent = 'Gagal mengambil data pasien.';
    }
}

function resetBiaya() {
    ['periksa','obat','total'].forEach(id =>
        document.getElementById(id).textContent = rupiah(0)
    );
    document.getElementById('jenis').textContent = '';
}

pilih.addEventListener('change', () => {
    const option = pilih.options[pilih.selectedIndex];
    const d = dataKunjungan[option.dataset.index];

    if (!d) {
        resetBiaya();
        metode.disabled = false;
        return;
    }

    const bpjs = d.jenis.toUpperCase() === 'BPJS';
    const total = Number(d.periksa) + Number(d.obat);

    document.getElementById('periksa').textContent = rupiah(d.periksa);
    document.getElementById('obat').textContent = rupiah(d.obat);
    document.getElementById('total').textContent = rupiah(total);
    document.getElementById('jenis').textContent =
        bpjs ? 'Kunjungan BPJS - Biaya ditanggung BPJS' : 'Pembayaran umum';

    metode.value = bpjs ? 'BPJS' : 'Tunai';
    metode.disabled = bpjs;
});

/* CETAK A4 DAN STRUK 80MM */
const logo = `<svg width="60" height="60" viewBox="0 0 100 100">
<path d="M40 8h20v32h32v20H60v32H40V60H8V40h32z" fill="#047857"/></svg>`;

function cetak(btn, jenis) {
    const d = btn.dataset;
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({
        '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;'
    }[c]));

    const tanggal = new Date(d.tanggal + 'T00:00:00').toLocaleDateString('id-ID', {
        day:'2-digit', month:'long', year:'numeric'
    });

    const kasir = <?= json_encode($kasir, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
    const klinik = 'KLINIK SEHAT SENTOSA';
    const alamat = 'Jl. A. Yani Km. 4,5 Banjarmasin, Kalimantan Selatan';
    const telp = '(0511) 325-8890';
    const w = window.open('', '_blank', 'width=850,height=900');

    if (!w) return alert('Izinkan pop-up untuk mencetak.');

    const a4 = jenis === 'a4';
    const css = `
        *{box-sizing:border-box}
        body{font:13px Arial;color:#222;padding:${a4?'25px':'4mm 3mm'};${a4?'':'width:80mm;margin:auto'}}
        header{text-align:center;border-bottom:2px solid #047857;padding:12px}
        header h1,header h2{margin:5px;color:#047857}
        header p{margin:4px;font-size:11px}
        h2{text-align:center}
        .info{line-height:1.9;padding:12px 0;border-bottom:1px dashed #aaa}
        table{width:100%;border-collapse:collapse;margin-top:15px}
        th,td{text-align:left;padding:10px;border:1px solid #ddd}
        .right{text-align:right}
        .total{font-weight:bold;background:#ecfdf5}
        .footer{text-align:center;margin-top:${a4?'45px':'20px'};line-height:1.8}
        .sign{text-align:center;margin:${a4?'50px 0 0 auto':'30px auto 0'};width:200px}
        .name{border-top:1px solid #222;padding-top:5px;margin-top:55px;font-weight:bold}
        @page{size:${a4?'A4':'80mm auto'};margin:${a4?'12mm':'0'}}
    `;

    const rincian = `
        <table>
            <tr><th>Uraian</th><th class="right">Jumlah</th></tr>
            <tr><td>Biaya Pemeriksaan</td><td class="right">${rupiah(d.periksa)}</td></tr>
            <tr><td>Biaya Obat</td><td class="right">${rupiah(d.obat)}</td></tr>
            <tr class="total"><td>Total Pembayaran</td><td class="right">${rupiah(d.total)}</td></tr>
        </table>`;

    const isi = `
        <header>${logo}<h1>${klinik}</h1>
        <p>Pelayanan Kesehatan Rawat Jalan</p><p>${alamat}</p><p>Telepon: ${telp}</p></header>
        <h2>${a4?'RINCIAN PEMBAYARAN':'STRUK PEMBAYARAN'}</h2>
        <div class="info">
            No. Pembayaran: #${esc(d.id)}<br>
            Tanggal: ${esc(tanggal)}<br>
            Pasien: ${esc(d.nama)}<br>
            No. RM: ${esc(d.rm)}<br>
            Dokter: ${esc(d.dokter)}<br>
            Kasir: ${esc(kasir)}<br>
            Metode: ${esc(d.metode)}<br>
            Status: ${esc(d.status)}
        </div>
        ${rincian}
        <div class="sign">Petugas Kasir,<div class="name">${esc(kasir)}</div></div>
        <div class="footer">Terima kasih telah berkunjung ke ${klinik}.<br>Semoga lekas sembuh.</div>`;

    w.document.write(`<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">
        <title>Pembayaran #${esc(d.id)}</title><style>${css}</style></head>
        <body>${isi}<script>window.onload=()=>window.print();<\/script></body></html>`);
    w.document.close();
}
</script>

<?php
mysqli_stmt_close($stmt);
require_once __DIR__ . '/../includes/footer.php';
?>
