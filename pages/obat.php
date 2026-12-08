<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title    = 'Obat dan Resep';
$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

function db_exec($conn, $sql, $types = '', ...$params) {
    $stmt = mysqli_prepare($conn, $sql);
    if ($types) mysqli_stmt_bind_param($stmt, $types, ...$params);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

// =========================================================================
// PROSES CRUD (POST)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    $tab = 'obat';

    try {
        if ($act === 'simpan_obat') {
            $id = (int)$_POST['id_obat']; $gol = (int)$_POST['id_golongan'];
            $nama = trim($_POST['nama_obat']); $sat = $_POST['satuan'];
            $stok = (int)$_POST['stok']; $hrg = (float)$_POST['harga'];

            if ($gol <= 0 || !$nama || $stok < 0 || $hrg < 0) throw new Exception('Data obat tidak valid.');
            $id === 0
                ? db_exec($conn, 'INSERT INTO OBAT (ID_GOLONGAN, NAMA_OBAT, SATUAN, STOK, HARGA) VALUES (?,?,?,?,?)', 'issid', $gol, $nama, $sat, $stok, $hrg)
                : db_exec($conn, 'UPDATE OBAT SET ID_GOLONGAN=?, NAMA_OBAT=?, SATUAN=?, STOK=?, HARGA=? WHERE ID_OBAT=?', 'issidi', $gol, $nama, $sat, $stok, $hrg, $id);
            $_SESSION['flash_success'] = 'Data obat berhasil disimpan.';
        }

        if ($act === 'hapus_obat') {
            db_exec($conn, 'DELETE FROM OBAT WHERE ID_OBAT=?', 'i', (int)$_POST['id_obat']);
            $_SESSION['flash_success'] = 'Data obat dihapus.';
        }

        if ($act === 'simpan_resep') {
            $tab = 'resep';
            $id = (int)$_POST['id_resep'];
            $kunj = !empty($_POST['id_kunjungan']) ? (int)$_POST['id_kunjungan'] : null;
            $tgl = $_POST['tanggal_resep']; $st = $_POST['status_resep'];

            $id === 0
                ? db_exec($conn, 'INSERT INTO RESEP (ID_KUNJUNGAN, TANGGAL_RESEP, STATUS_RESEP) VALUES (?,?,?)', 'iss', $kunj, $tgl, $st)
                : db_exec($conn, 'UPDATE RESEP SET ID_KUNJUNGAN=?, TANGGAL_RESEP=?, STATUS_RESEP=? WHERE ID_RESEP=?', 'issi', $kunj, $tgl, $st, $id);
            $_SESSION['flash_success'] = 'Data resep berhasil disimpan.';
        }

        if ($act === 'hapus_resep') {
            $tab = 'resep'; $id = (int)$_POST['id_resep'];
            mysqli_begin_transaction($conn);
            db_exec($conn, 'DELETE FROM RESEP_DETAIL WHERE ID_RESEP=?', 'i', $id);
            db_exec($conn, 'DELETE FROM RESEP WHERE ID_RESEP=?', 'i', $id);
            mysqli_commit($conn);
            $_SESSION['flash_success'] = 'Resep beserta rinciannya dihapus.';
        }

        if ($act === 'tambah_detail') {
            $id_r = (int)$_POST['id_resep']; $id_o = (int)$_POST['id_obat'];
            $jml = (int)$_POST['jumlah']; $atr = trim($_POST['aturan_pakai']);
            if ($id_o <= 0 || $jml <= 0 || !$atr) throw new Exception('Lengkapi item obat, jumlah, dan aturan pakai.');
            db_exec($conn, 'INSERT INTO RESEP_DETAIL (ID_RESEP, ID_OBAT, JUMLAH, ATURAN_PAKAI) VALUES (?,?,?,?)', 'iiis', $id_r, $id_o, $jml, $atr);
            $_SESSION['flash_success'] = 'Item obat ditambahkan ke resep.';
            redirect("pages/obat.php?tab=resep&detail=$id_r");
        }

        if ($act === 'hapus_detail') {
            $id_r = (int)$_POST['id_resep'];
            db_exec($conn, 'DELETE FROM RESEP_DETAIL WHERE ID_RESEP_DETAIL=?', 'i', (int)$_POST['id_resep_detail']);
            $_SESSION['flash_success'] = 'Item obat dihapus dari resep.';
            redirect("pages/obat.php?tab=resep&detail=$id_r");
        }
    } catch (Throwable $e) {
        if (mysqli_errno($conn)) @mysqli_rollback($conn);
        $_SESSION['flash_error'] = str_contains($e->getMessage(), 'foreign key')
            ? 'Data tidak bisa dihapus karena masih terhubung dengan transaksi lain.'
            : $e->getMessage();
    }
    redirect("pages/obat.php?tab=$tab");
}

// =========================================================================
// AMBIL DATA (READ)
// =========================================================================
$active_tab     = ($_GET['tab'] ?? 'obat') === 'resep' ? 'resep' : 'obat';
$open_detail_id = (int)($_GET['detail'] ?? 0);

$golongan_list  = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM GOLONGAN_OBAT ORDER BY NAMA_GOLONGAN'), MYSQLI_ASSOC);
$obat_list      = mysqli_fetch_all(mysqli_query($conn, 'SELECT o.*, g.NAMA_GOLONGAN FROM OBAT o JOIN GOLONGAN_OBAT g ON o.ID_GOLONGAN = g.ID_GOLONGAN ORDER BY o.NAMA_OBAT'), MYSQLI_ASSOC);
$kunjungan_list = mysqli_fetch_all(mysqli_query($conn, 'SELECT k.ID_KUNJUNGAN, k.TANGGAL_KUNJUNGAN, p.NAMA_PASIEN, d.NAMA_DOKTER FROM KUNJUNGAN k JOIN PASIEN p ON k.NO_RM=p.NO_RM JOIN DOKTER d ON k.ID_DOKTER=d.ID_DOKTER ORDER BY k.TANGGAL_KUNJUNGAN DESC'), MYSQLI_ASSOC);

$resep_list = mysqli_fetch_all(
    mysqli_query(
        $conn,
        'SELECT r.*, k.NO_RM, k.DIAGNOSIS, p.NAMA_PASIEN, p.JENIS_KELAMIN AS JK_PASIEN, p.TANGGAL_LAHIR, p.ALAMAT,
                d.NAMA_DOKTER, d.SIP, pl.NAMA_POLI,
                (SELECT COUNT(*) FROM RESEP_DETAIL rd WHERE rd.ID_RESEP=r.ID_RESEP) AS JML,
                (SELECT COALESCE(SUM(rd.JUMLAH*o.HARGA),0) FROM RESEP_DETAIL rd JOIN OBAT o ON rd.ID_OBAT=o.ID_OBAT WHERE rd.ID_RESEP=r.ID_RESEP) AS TOTAL
         FROM RESEP r
         LEFT JOIN KUNJUNGAN k ON r.ID_KUNJUNGAN=k.ID_KUNJUNGAN
         LEFT JOIN PASIEN p ON k.NO_RM=p.NO_RM
         LEFT JOIN DOKTER d ON k.ID_DOKTER=d.ID_DOKTER
         LEFT JOIN POLI pl ON d.ID_POLI=pl.ID_POLI
         ORDER BY r.TANGGAL_RESEP DESC, r.ID_RESEP DESC'
    ),
    MYSQLI_ASSOC
);

$detail_map = [];
$q_det = mysqli_query($conn, 'SELECT rd.*, o.NAMA_OBAT, o.SATUAN, o.HARGA FROM RESEP_DETAIL rd JOIN OBAT o ON rd.ID_OBAT=o.ID_OBAT ORDER BY rd.ID_RESEP_DETAIL ASC');
while ($r = mysqli_fetch_assoc($q_det)) $detail_map[(int)$r['ID_RESEP']][] = $r;

$stats = [
    ['Total Item Obat', count($obat_list), 'text-slate-900'],
    ['Stok Menipis (&le;100)', count(array_filter($obat_list, fn($o) => $o['STOK'] <= 100)), 'text-amber-600'],
    ['Total Resep', count($resep_list), 'text-slate-900'],
    ['Resep Diproses', count(array_filter($resep_list, fn($r) => $r['STATUS_RESEP'] === 'Diproses')), 'text-teal-700'],
];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<!-- CSS KHUSUS CETAK A4 TANPA PINDAH HALAMAN -->
<style>
@media print {
    @page {
        size: A4 portrait;
        margin: 10mm 15mm;
    }
    html, body {
        width: 210mm !important;
        height: 265mm !important;
        overflow: hidden !important;
        margin: 0 !important;
        padding: 0 !important;
        background: #ffffff !important;
    }
    body * {
        visibility: hidden !important;
    }
    #areaCetakA4, #areaCetakA4 * {
        visibility: visible !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    #areaCetakA4 {
        position: absolute !important;
        top: 0 !important;
        left: 0 !important;
        width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
        border: none !important;
        box-shadow: none !important;
        background: #ffffff !important;
    }
    .no-print {
        display: none !important;
    }
}
</style>

<main class="min-w-0 flex-1 p-5 md:p-8">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Farmasi & Pelayanan</p>
            <h1 class="text-2xl font-bold text-slate-900">Obat dan Resep</h1>
        </div>
        <div class="flex gap-2">
            <button onclick="formObat()" class="rounded-lg border border-teal-700 bg-white px-4 py-2 text-sm font-semibold text-teal-700 hover:bg-teal-50">+ Tambah Obat</button>
            <button onclick="formResep()" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">+ Buat Resep</button>
        </div>
    </div>

    <?php if ($flash_success): ?><div class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= e($flash_success) ?></div><?php endif; ?>
    <?php if ($flash_error): ?><div class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($flash_error) ?></div><?php endif; ?>

    <!-- RINGKASAN KARTU -->
    <section class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <?php foreach ($stats as [$label, $val, $color]): ?>
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-medium uppercase tracking-wider text-slate-500"><?= $label ?></p>
                <p class="mt-2 text-2xl font-bold <?= $color ?>"><?= $val ?></p>
            </div>
        <?php endforeach; ?>
    </section>

    <!-- TAB NAVIGASI -->
    <div class="mb-4 flex border-b border-slate-200">
        <button id="tabBtnObat" onclick="switchTab('obat')" class="-mb-px border-b-2 px-5 py-2.5 text-sm font-semibold">Daftar Obat (<?= count($obat_list) ?>)</button>
        <button id="tabBtnResep" onclick="switchTab('resep')" class="-mb-px border-b-2 px-5 py-2.5 text-sm font-semibold">Resep Pasien (<?= count($resep_list) ?>)</button>
    </div>

    <!-- PANEL OBAT -->
    <section id="panelObat" class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-slate-800">Inventaris Obat</h2>
            <div class="flex gap-2">
                <input id="cariObat" onkeyup="filterRows('baris-obat', this.value, document.getElementById('filterGol').value)" placeholder="Cari nama obat..." class="w-48 rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                <select id="filterGol" onchange="filterRows('baris-obat', document.getElementById('cariObat').value, this.value)" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                    <option value="">Semua Golongan</option>
                    <?php foreach ($golongan_list as $g): ?><option value="<?= e($g['NAMA_GOLONGAN']) ?>"><?= e($g['NAMA_GOLONGAN']) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b bg-slate-50 text-xs uppercase text-slate-600">
                    <tr><th class="px-6 py-3">Nama Obat</th><th class="px-6 py-3">Golongan</th><th class="px-6 py-3">Satuan</th><th class="px-6 py-3 text-right">Stok</th><th class="px-6 py-3 text-right">Harga</th><th class="px-6 py-3 text-center">Aksi</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php foreach ($obat_list as $o): ?>
                        <tr class="baris-obat hover:bg-slate-50" data-filter="<?= e($o['NAMA_GOLONGAN']) ?>">
                            <td class="px-6 py-3.5 font-medium text-slate-900"><?= e($o['NAMA_OBAT']) ?></td>
                            <td class="px-6 py-3.5"><span class="rounded-full bg-teal-50 px-2.5 py-0.5 text-xs font-medium text-teal-700"><?= e($o['NAMA_GOLONGAN']) ?></span></td>
                            <td class="px-6 py-3.5 text-slate-600"><?= e($o['SATUAN']) ?></td>
                            <td class="px-6 py-3.5 text-right font-semibold <?= $o['STOK'] <= 100 ? 'text-amber-600' : 'text-slate-800' ?>"><?= number_format($o['STOK']) ?></td>
                            <td class="px-6 py-3.5 text-right font-medium">Rp <?= number_format($o['HARGA'], 0, ',', '.') ?></td>
                            <td class="whitespace-nowrap px-6 py-3.5 text-center space-x-1">
                                <button onclick='formObat(<?= json_encode($o, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="rounded border border-slate-300 px-2.5 py-1 text-xs hover:bg-slate-100">Edit</button>
                                <form method="POST" class="inline" onsubmit="return confirm('Hapus obat ini?');"><input type="hidden" name="action" value="hapus_obat"><input type="hidden" name="id_obat" value="<?= $o['ID_OBAT'] ?>"><button class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs text-rose-700 hover:bg-rose-100">Hapus</button></form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- PANEL RESEP -->
    <section id="panelResep" class="hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-slate-800">Daftar Resep Pasien</h2>
            <input onkeyup="filterRows('baris-resep', this.value)" placeholder="Cari pasien, No. RM, dokter..." class="w-60 rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b bg-slate-50 text-xs uppercase text-slate-600">
                    <tr><th class="px-6 py-3">Resep & Tanggal</th><th class="px-6 py-3">Pasien & Dokter</th><th class="px-6 py-3 text-center">Item</th><th class="px-6 py-3 text-right">Estimasi</th><th class="px-6 py-3">Status</th><th class="px-6 py-3 text-center">Aksi</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php foreach ($resep_list as $r): ?>
                        <tr class="baris-resep hover:bg-slate-50">
                            <td class="whitespace-nowrap px-6 py-3.5"><div class="font-mono text-xs font-bold text-teal-700">#RSP-<?= str_pad($r['ID_RESEP'], 3, '0', STR_PAD_LEFT) ?></div><div class="text-xs text-slate-500"><?= e($r['TANGGAL_RESEP']) ?></div></td>
                            <td class="px-6 py-3.5"><div class="font-medium text-slate-900"><?= $r['NAMA_PASIEN'] ? e($r['NAMA_PASIEN']).' ('.e($r['NO_RM']).')' : 'Pasien Umum' ?></div><div class="text-xs text-slate-500"><?= e($r['NAMA_DOKTER'] ?? '-') ?></div></td>
                            <td class="px-6 py-3.5 text-center"><span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold"><?= $r['JML'] ?> obat</span></td>
                            <td class="px-6 py-3.5 text-right font-medium">Rp <?= number_format($r['TOTAL'], 0, ',', '.') ?></td>
                            <td class="px-6 py-3.5"><span class="rounded-full border px-2.5 py-0.5 text-xs font-medium <?= $r['STATUS_RESEP'] === 'Selesai' ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700' ?>"><?= e($r['STATUS_RESEP']) ?></span></td>
                            <td class="whitespace-nowrap px-6 py-3.5 text-center space-x-1">
                                <button onclick='cetakResep(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="rounded border border-sky-200 bg-sky-50 px-2.5 py-1 text-xs font-semibold text-sky-700 hover:bg-sky-100">Cetak / PDF</button>
                                <button onclick="bukaDetail(<?= $r['ID_RESEP'] ?>)" class="rounded border border-teal-200 bg-teal-50 px-2.5 py-1 text-xs font-semibold text-teal-700 hover:bg-teal-100">Rincian</button>
                                <button onclick='formResep(<?= json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="rounded border border-slate-300 px-2.5 py-1 text-xs hover:bg-slate-100">Edit</button>
                                <form method="POST" class="inline" onsubmit="return confirm('Hapus resep ini?');"><input type="hidden" name="action" value="hapus_resep"><input type="hidden" name="id_resep" value="<?= $r['ID_RESEP'] ?>"><button class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs text-rose-700 hover:bg-rose-100">Hapus</button></form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- MODAL FORM OBAT -->
<div id="modalObat" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex justify-between border-b pb-3"><h3 id="titleObat" class="text-lg font-bold">Tambah Obat</h3><button onclick="toggleModal('modalObat',0)" class="text-xl text-slate-400">&times;</button></div>
        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_obat"><input type="hidden" name="id_obat" id="o_id" value="0">
            <div><label class="mb-1 block text-xs font-semibold">Nama Obat</label><input name="nama_obat" id="o_nama" required class="w-full rounded-lg border px-3 py-2"></div>
            <div class="grid grid-cols-2 gap-3">
                <div><label class="mb-1 block text-xs font-semibold">Golongan</label><select name="id_golongan" id="o_gol" class="w-full rounded-lg border px-3 py-2"><?php foreach ($golongan_list as $g): ?><option value="<?= $g['ID_GOLONGAN'] ?>"><?= e($g['NAMA_GOLONGAN']) ?></option><?php endforeach; ?></select></div>
                <div><label class="mb-1 block text-xs font-semibold">Satuan</label><select name="satuan" id="o_sat" class="w-full rounded-lg border px-3 py-2"><?php foreach (['Tablet','Kapsul','Botol','Strip','Tube','Ampul'] as $s): ?><option><?= $s ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div><label class="mb-1 block text-xs font-semibold">Stok</label><input type="number" name="stok" id="o_stok" required min="0" class="w-full rounded-lg border px-3 py-2"></div>
                <div><label class="mb-1 block text-xs font-semibold">Harga (Rp)</label><input type="number" name="harga" id="o_hrg" required min="0" step="100" class="w-full rounded-lg border px-3 py-2"></div>
            </div>
            <div class="flex justify-end gap-2 pt-2"><button type="button" onclick="toggleModal('modalObat',0)" class="rounded-lg border px-4 py-2">Batal</button><button class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">Simpan</button></div>
        </form>
    </div>
</div>

<!-- MODAL FORM RESEP -->
<div id="modalResep" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex justify-between border-b pb-3"><h3 id="titleResep" class="text-lg font-bold">Buat Resep</h3><button onclick="toggleModal('modalResep',0)" class="text-xl text-slate-400">&times;</button></div>
        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_resep"><input type="hidden" name="id_resep" id="r_id" value="0">
            <div><label class="mb-1 block text-xs font-semibold">Kunjungan Pasien</label><select name="id_kunjungan" id="r_kunj" class="w-full rounded-lg border px-3 py-2"><option value="">-- Opsional --</option><?php foreach ($kunjungan_list as $k): ?><option value="<?= $k['ID_KUNJUNGAN'] ?>"><?= e($k['TANGGAL_KUNJUNGAN'].' | '.$k['NAMA_PASIEN']) ?></option><?php endforeach; ?></select></div>
            <div class="grid grid-cols-2 gap-3">
                <div><label class="mb-1 block text-xs font-semibold">Tanggal</label><input type="date" name="tanggal_resep" id="r_tgl" required class="w-full rounded-lg border px-3 py-2"></div>
                <div><label class="mb-1 block text-xs font-semibold">Status</label><select name="status_resep" id="r_st" class="w-full rounded-lg border px-3 py-2"><option>Diproses</option><option>Selesai</option></select></div>
            </div>
            <div class="flex justify-end gap-2 pt-2"><button type="button" onclick="toggleModal('modalResep',0)" class="rounded-lg border px-4 py-2">Batal</button><button class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">Simpan</button></div>
        </form>
    </div>
</div>

<!-- MODAL RINCIAN RESEP -->
<div id="modalDetail" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex justify-between border-b pb-3"><h3 id="titleDetail" class="text-lg font-bold">Rincian Resep</h3><button onclick="toggleModal('modalDetail',0)" class="text-xl text-slate-400">&times;</button></div>
        <form method="POST" class="mb-4 grid gap-2 rounded-xl bg-slate-50 p-3 text-sm sm:grid-cols-12">
            <input type="hidden" name="action" value="tambah_detail"><input type="hidden" name="id_resep" id="det_id">
            <select name="id_obat" required class="rounded-lg border bg-white px-2.5 py-2 sm:col-span-5"><option value="">-- Pilih Obat --</option><?php foreach ($obat_list as $o): ?><option value="<?= $o['ID_OBAT'] ?>"><?= e($o['NAMA_OBAT']) ?> (<?= $o['STOK'] ?>)</option><?php endforeach; ?></select>
            <input type="number" name="jumlah" required min="1" placeholder="Jml" class="rounded-lg border bg-white px-2.5 py-2 sm:col-span-2">
            <input name="aturan_pakai" required placeholder="Aturan pakai (3x1)" class="rounded-lg border bg-white px-2.5 py-2 sm:col-span-3">
            <button class="rounded-lg bg-teal-700 px-3 py-2 font-semibold text-white sm:col-span-2">+ Tambah</button>
        </form>
        <table class="w-full text-left text-sm border rounded-lg overflow-hidden">
            <thead class="bg-slate-50 text-xs uppercase text-slate-600 border-b"><tr><th class="px-4 py-2">Obat</th><th class="px-4 py-2 text-center">Jml</th><th class="px-4 py-2">Aturan</th><th class="px-4 py-2 text-right">Subtotal</th><th class="px-4 py-2 text-center">Aksi</th></tr></thead>
            <tbody id="bodyDetail" class="divide-y"></tbody>
        </table>
    </div>
</div>

<!-- MODAL PRATINJAU CETAK RESEP A4 DENGAN KOP SURAT (TANPA PINDAH HALAMAN) -->
<div id="modalCetakResep" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 p-4">
    <div id="modalCetakWrapper" class="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
        <!-- Toolbar Aksi Modal -->
        <div class="no-print mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-3">
            <div>
                <h3 class="text-base font-bold text-slate-900">Pratinjau Dokumen Resep (Format A4)</h3>
                <p class="text-xs text-slate-500">Pilih "Save as PDF" pada tujuan printer untuk menyimpan sebagai PDF.</p>
            </div>
            <div class="flex gap-2">
                <button type="button" onclick="window.print()" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">
                    Print / Simpan PDF
                </button>
                <button type="button" onclick="toggleModal('modalCetakResep', 0)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                    Tutup
                </button>
            </div>
        </div>

        <!-- LEMBAR DOKUMEN RESEP A4 -->
        <div id="areaCetakA4" class="mx-auto border border-slate-300 bg-white p-8 text-slate-900 print:border-0 print:p-0">
            <!-- KOP SURAT KLINIK -->
            <div class="flex items-center justify-between border-b-4 border-double border-slate-800 pb-4">
                <div class="flex items-center gap-4">
                    <div class="flex h-14 w-14 items-center justify-center rounded-xl bg-teal-700 text-2xl font-extrabold text-white">
                        +
                    </div>
                    <div>
                        <h2 class="text-xl font-extrabold tracking-wide text-slate-900 uppercase">Klinik Sehat Sentosa</h2>
                        <p class="text-xs font-medium text-teal-700">Pelayanan Kesehatan Rawat Jalan & Farmasi Terpadu</p>
                        <p class="mt-0.5 text-xs text-slate-600">Jl. A. Yani Km. 4,5 Banjarmasin, Kalimantan Selatan • Telp. (0511) 325-8890</p>
                    </div>
                </div>
                <div class="text-right">
                    <span class="inline-block rounded border border-slate-800 px-3 py-1 text-xs font-bold uppercase tracking-wider">Resep Dokter</span>
                    <p id="cetak_no_resep" class="mt-1 font-mono text-sm font-bold text-slate-800">#RSP-001</p>
                </div>
            </div>

            <!-- IDENTITAS DOKTER & PASIEN -->
            <div class="mt-5 grid grid-cols-2 gap-6 rounded-lg border border-slate-200 bg-slate-50/70 p-4 text-xs">
                <div class="space-y-1.5">
                    <p class="font-bold uppercase tracking-wider text-slate-500">Data Pemeriksa</p>
                    <div class="grid grid-cols-3"><span class="text-slate-500">Dokter</span><span id="cetak_dokter" class="col-span-2 font-semibold">: -</span></div>
                    <div class="grid grid-cols-3"><span class="text-slate-500">No. SIP</span><span id="cetak_sip" class="col-span-2 font-mono">: -</span></div>
                    <div class="grid grid-cols-3"><span class="text-slate-500">Poli</span><span id="cetak_poli" class="col-span-2">: -</span></div>
                    <div class="grid grid-cols-3"><span class="text-slate-500">Tanggal</span><span id="cetak_tanggal" class="col-span-2">: -</span></div>
                </div>
                <div class="space-y-1.5">
                    <p class="font-bold uppercase tracking-wider text-slate-500">Identitas Pasien</p>
                    <div class="grid grid-cols-3"><span class="text-slate-500">No. RM</span><span id="cetak_norm" class="col-span-2 font-mono font-semibold">: -</span></div>
                    <div class="grid grid-cols-3"><span class="text-slate-500">Nama Pasien</span><span id="cetak_pasien" class="col-span-2 font-semibold">: -</span></div>
                    <div class="grid grid-cols-3"><span class="text-slate-500">L/P & Tgl Lahir</span><span id="cetak_lahir" class="col-span-2">: -</span></div>
                    <div class="grid grid-cols-3"><span class="text-slate-500">Alamat</span><span id="cetak_alamat" class="col-span-2">: -</span></div>
                </div>
            </div>

            <!-- RINCIAN OBAT (R/) -->
            <div class="mt-6">
                <div class="mb-2 flex items-center justify-between">
                    <p class="text-sm font-bold italic text-slate-800">R/ Daftar Obat yang Diresepkan:</p>
                    <span id="cetak_status" class="rounded border border-slate-300 px-2 py-0.5 text-[11px] font-semibold uppercase">Status: -</span>
                </div>
                <table class="w-full border-collapse border border-slate-300 text-xs">
                    <thead>
                        <tr class="bg-slate-100 text-left uppercase text-slate-700">
                            <th class="border border-slate-300 px-3 py-2 text-center w-10">No</th>
                            <th class="border border-slate-300 px-3 py-2">Nama Obat</th>
                            <th class="border border-slate-300 px-3 py-2 text-center w-24">Jumlah</th>
                            <th class="border border-slate-300 px-3 py-2">Signa / Aturan Pakai</th>
                            <th class="border border-slate-300 px-3 py-2 text-right w-28">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody id="cetak_tbody"></tbody>
                    <tfoot>
                        <tr class="bg-slate-50 font-bold">
                            <td colspan="4" class="border border-slate-300 px-3 py-2 text-right">Total Estimasi Biaya Obat</td>
                            <td id="cetak_total" class="border border-slate-300 px-3 py-2 text-right">Rp 0</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <!-- CATATAN & TANDA TANGAN DOKTER -->
            <div class="mt-10 grid grid-cols-2 gap-8 text-xs">
                <div class="rounded-lg border border-dashed border-slate-300 p-3 text-slate-600">
                    <p class="font-semibold text-slate-800">Catatan Farmasi:</p>
                    <ul class="mt-1 list-disc pl-4 space-y-0.5">
                        <li>Gunakan obat sesuai aturan pakai yang tertera.</li>
                        <li>Resep ini sah jika disertai tanda tangan dokter pemeriksa.</li>
                    </ul>
                </div>
                <div class="text-center">
                    <p id="cetak_ttd_tgl" class="text-slate-600">Banjarmasin, -</p>
                    <p class="mt-0.5 font-semibold text-slate-800">Dokter Pemeriksa,</p>
                    <div class="h-16"></div>
                    <p id="cetak_ttd_dokter" class="font-bold underline text-slate-900">( .............................. )</p>
                    <p id="cetak_ttd_sip" class="mt-0.5 font-mono text-[11px] text-slate-500">SIP: -</p>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const detailMap = <?= json_encode($detail_map, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const toggleModal = (id, s) => { const el = document.getElementById(id); el.classList.toggle('hidden', !s); el.classList.toggle('flex', !!s); };

function switchTab(t) {
    const isO = t === 'obat';
    document.getElementById('panelObat').classList.toggle('hidden', !isO);
    document.getElementById('panelResep').classList.toggle('hidden', isO);
    document.getElementById('tabBtnObat').className = `-mb-px border-b-2 px-5 py-2.5 text-sm font-semibold ${isO ? 'border-teal-700 text-teal-700' : 'border-transparent text-slate-500'}`;
    document.getElementById('tabBtnResep').className = `-mb-px border-b-2 px-5 py-2.5 text-sm font-semibold ${!isO ? 'border-teal-700 text-teal-700' : 'border-transparent text-slate-500'}`;
}
function formObat(o = null) {
    document.getElementById('titleObat').textContent = o ? 'Edit Obat' : 'Tambah Obat';
    ['o_id','o_nama','o_gol','o_sat','o_stok','o_hrg'].forEach((k, i) => document.getElementById(k).value = o ? [o.ID_OBAT, o.NAMA_OBAT, o.ID_GOLONGAN, o.SATUAN, o.STOK, parseFloat(o.HARGA)][i] : [0,'',1,'Tablet','',''][i]);
    toggleModal('modalObat', 1);
}
function formResep(r = null) {
    document.getElementById('titleResep').textContent = r ? 'Edit Resep #' + r.ID_RESEP : 'Buat Resep';
    document.getElementById('r_id').value   = r ? r.ID_RESEP : 0;
    document.getElementById('r_kunj').value = r?.ID_KUNJUNGAN || '';
    document.getElementById('r_tgl').value  = r ? r.TANGGAL_RESEP : new Date().toISOString().slice(0, 10);
    document.getElementById('r_st').value   = r ? r.STATUS_RESEP : 'Diproses';
    toggleModal('modalResep', 1);
}
function bukaDetail(id) {
    document.getElementById('titleDetail').textContent = 'Rincian Resep #RSP-' + String(id).padStart(3, '0');
    document.getElementById('det_id').value = id;
    const items = detailMap[id] || [];
    document.getElementById('bodyDetail').innerHTML = items.length ? items.map(i => `
        <tr>
            <td class="px-4 py-2.5 font-medium">${i.NAMA_OBAT}</td>
            <td class="px-4 py-2.5 text-center">${i.JUMLAH} ${i.SATUAN}</td>
            <td class="px-4 py-2.5 text-slate-600">${i.ATURAN_PAKAI}</td>
            <td class="px-4 py-2.5 text-right">Rp ${(i.JUMLAH * i.HARGA).toLocaleString('id-ID')}</td>
            <td class="px-4 py-2.5 text-center">
                <form method="POST" class="inline"><input type="hidden" name="action" value="hapus_detail"><input type="hidden" name="id_resep_detail" value="${i.ID_RESEP_DETAIL}"><input type="hidden" name="id_resep" value="${id}"><button class="rounded border border-rose-200 bg-rose-50 px-2 py-0.5 text-xs text-rose-700">Hapus</button></form>
            </td>
        </tr>`).join('') : '<tr><td colspan="5" class="px-4 py-6 text-center text-slate-500">Belum ada item obat.</td></tr>';
    toggleModal('modalDetail', 1);
}
function cetakResep(r) {
    const noRsp = '#RSP-' + String(r.ID_RESEP).padStart(3, '0');
    document.getElementById('cetak_no_resep').textContent   = noRsp;
    document.getElementById('cetak_dokter').textContent     = ': ' + (r.NAMA_DOKTER || '-');
    document.getElementById('cetak_sip').textContent        = ': ' + (r.SIP || '-');
    document.getElementById('cetak_poli').textContent       = ': ' + (r.NAMA_POLI || '-');
    document.getElementById('cetak_tanggal').textContent    = ': ' + (r.TANGGAL_RESEP || '-');
    document.getElementById('cetak_norm').textContent       = ': ' + (r.NO_RM || '-');
    document.getElementById('cetak_pasien').textContent     = ': ' + (r.NAMA_PASIEN || 'Pasien Umum');
    document.getElementById('cetak_lahir').textContent      = ': ' + (r.JK_PASIEN ? `${r.JK_PASIEN} / ${r.TANGGAL_LAHIR}` : '-');
    document.getElementById('cetak_alamat').textContent     = ': ' + (r.ALAMAT || '-');
    document.getElementById('cetak_status').textContent     = 'Status: ' + (r.STATUS_RESEP || '-');
    document.getElementById('cetak_ttd_tgl').textContent    = 'Banjarmasin, ' + (r.TANGGAL_RESEP || '-');
    document.getElementById('cetak_ttd_dokter').textContent = r.NAMA_DOKTER || '( .............................. )';
    document.getElementById('cetak_ttd_sip').textContent    = 'SIP: ' + (r.SIP || '-');

    const items = detailMap[r.ID_RESEP] || [];
    let grandTotal = 0;
    document.getElementById('cetak_tbody').innerHTML = items.length ? items.map((item, idx) => {
        const sub = Number(item.JUMLAH) * Number(item.HARGA);
        grandTotal += sub;
        return `
            <tr>
                <td class="border border-slate-300 px-3 py-2 text-center">${idx + 1}</td>
                <td class="border border-slate-300 px-3 py-2 font-medium">${item.NAMA_OBAT}</td>
                <td class="border border-slate-300 px-3 py-2 text-center">${item.JUMLAH} ${item.SATUAN}</td>
                <td class="border border-slate-300 px-3 py-2">${item.ATURAN_PAKAI}</td>
                <td class="border border-slate-300 px-3 py-2 text-right">Rp ${sub.toLocaleString('id-ID')}</td>
            </tr>`;
    }).join('') : '<tr><td colspan="5" class="border border-slate-300 px-3 py-4 text-center text-slate-500">Belum ada rincian obat pada resep ini.</td></tr>';

    document.getElementById('cetak_total').textContent = 'Rp ' + grandTotal.toLocaleString('id-ID');
    toggleModal('modalCetakResep', 1);
}
function filterRows(cls, q, cat = '') {
    document.querySelectorAll('.' + cls).forEach(tr => {
        const ok = tr.textContent.toLowerCase().includes(q.toLowerCase()) && (!cat || tr.dataset.filter === cat);
        tr.style.display = ok ? '' : 'none';
    });
}
switchTab('<?= $active_tab ?>');
<?php if ($open_detail_id): ?>bukaDetail(<?= $open_detail_id ?>);<?php endif; ?>
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>