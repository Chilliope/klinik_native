<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title    = 'Kunjungan Pasien';
$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$opsi_bayar  = ['Umum', 'BPJS'];
$opsi_status = ['Menunggu', 'Dalam Proses', 'Selesai'];

// =========================================================================
// PROSES CRUD (POST)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';

    // SIMPAN KUNJUNGAN (TAMBAH / EDIT)
    if ($act === 'simpan_kunjungan') {
        $id        = (int) ($_POST['id_kunjungan'] ?? 0);
        $no_rm     = trim($_POST['no_rm'] ?? '');
        $dokter    = (int) ($_POST['id_dokter'] ?? 0);
        $antrian   = !empty($_POST['id_antrian']) ? (int) $_POST['id_antrian'] : null;
        $tanggal   = trim($_POST['tanggal_kunjungan'] ?? '');
        $keluhan   = trim($_POST['keluhan'] ?? '');
        $diagnosis = trim($_POST['diagnosis'] ?? '');
        $bayar     = $_POST['jenis_pembayaran'] ?? '';
        $status    = $_POST['status_kunjungan'] ?? '';

        if (!$no_rm || $dokter <= 0 || !$tanggal || !$keluhan || !in_array($bayar, $opsi_bayar) || !in_array($status, $opsi_status)) {
            $_SESSION['flash_error'] = 'Pasien, dokter, tanggal, keluhan, jenis pembayaran, dan status wajib diisi.';
        } elseif ($id === 0) {
            $stmt = mysqli_prepare($conn, 'INSERT INTO KUNJUNGAN (NO_RM, ID_DOKTER, ID_ANTRIAN, TANGGAL_KUNJUNGAN, KELUHAN, DIAGNOSIS, JENIS_PEMBAYARAN, STATUS_KUNJUNGAN) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'siisssss', $no_rm, $dokter, $antrian, $tanggal, $keluhan, $diagnosis, $bayar, $status);
            $_SESSION['flash_success'] = mysqli_stmt_execute($stmt) ? 'Data kunjungan berhasil ditambahkan.' : 'Gagal menambah data kunjungan.';
            mysqli_stmt_close($stmt);
        } else {
            $stmt = mysqli_prepare($conn, 'UPDATE KUNJUNGAN SET NO_RM=?, ID_DOKTER=?, ID_ANTRIAN=?, TANGGAL_KUNJUNGAN=?, KELUHAN=?, DIAGNOSIS=?, JENIS_PEMBAYARAN=?, STATUS_KUNJUNGAN=? WHERE ID_KUNJUNGAN=?');
            mysqli_stmt_bind_param($stmt, 'siisssssi', $no_rm, $dokter, $antrian, $tanggal, $keluhan, $diagnosis, $bayar, $status, $id);
            $_SESSION['flash_success'] = mysqli_stmt_execute($stmt) ? 'Data kunjungan berhasil diperbarui.' : 'Gagal memperbarui data kunjungan.';
            mysqli_stmt_close($stmt);
        }
        redirect('pages/kunjungan.php');
    }

    // HAPUS KUNJUNGAN
    if ($act === 'hapus_kunjungan') {
        $id = (int) ($_POST['id_kunjungan'] ?? 0);
        try {
            $stmt = mysqli_prepare($conn, 'DELETE FROM KUNJUNGAN WHERE ID_KUNJUNGAN = ?');
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $_SESSION['flash_success'] = 'Data kunjungan berhasil dihapus.';
        } catch (mysqli_sql_exception $e) {
            $_SESSION['flash_error'] = 'Kunjungan tidak bisa dihapus karena sudah memiliki data resep atau pembayaran.';
        }
        redirect('pages/kunjungan.php');
    }
}

// =========================================================================
// AMBIL DATA (READ) & HITUNG RINGKASAN STATUS
// =========================================================================
$pasien_list  = mysqli_fetch_all(mysqli_query($conn, 'SELECT NO_RM, NAMA_PASIEN, NO_BPJS FROM PASIEN ORDER BY NAMA_PASIEN ASC'), MYSQLI_ASSOC);
$dokter_list  = mysqli_fetch_all(mysqli_query($conn, 'SELECT d.ID_DOKTER, d.NAMA_DOKTER, p.NAMA_POLI FROM DOKTER d JOIN POLI p ON d.ID_POLI = p.ID_POLI ORDER BY d.NAMA_DOKTER ASC'), MYSQLI_ASSOC);
$antrian_list = mysqli_fetch_all(mysqli_query($conn, 'SELECT a.ID_ANTRIAN, a.NOMOR_ANTRIAN, a.TANGGAL_ANTRIAN, a.NO_RM, p.NAMA_PASIEN FROM ANTRIAN a JOIN PASIEN p ON a.NO_RM = p.NO_RM ORDER BY a.TANGGAL_ANTRIAN DESC, a.ID_ANTRIAN DESC'), MYSQLI_ASSOC);

$kunjungan_list = mysqli_fetch_all(
    mysqli_query(
        $conn,
        'SELECT k.*, ps.NAMA_PASIEN, d.NAMA_DOKTER, pl.NAMA_POLI, a.NOMOR_ANTRIAN
         FROM KUNJUNGAN k
         JOIN PASIEN ps ON k.NO_RM = ps.NO_RM
         JOIN DOKTER d ON k.ID_DOKTER = d.ID_DOKTER
         JOIN POLI pl ON d.ID_POLI = pl.ID_POLI
         LEFT JOIN ANTRIAN a ON k.ID_ANTRIAN = a.ID_ANTRIAN
         ORDER BY k.TANGGAL_KUNJUNGAN DESC, k.ID_KUNJUNGAN DESC'
    ),
    MYSQLI_ASSOC
);

$stat = ['Menunggu' => 0, 'Dalam Proses' => 0, 'Selesai' => 0];
foreach ($kunjungan_list as $row) {
    if (isset($stat[$row['STATUS_KUNJUNGAN']])) {
        $stat[$row['STATUS_KUNJUNGAN']]++;
    }
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8">
    <!-- HEADER HALAMAN -->
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500">Pelayanan Medis</p>
            <h1 class="text-2xl font-bold text-slate-900">Kunjungan Pasien</h1>
        </div>
        <button type="button" onclick="formKunjungan()"
            class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800">
            + Tambah Kunjungan
        </button>
    </div>

    <!-- FLASH NOTIFIKASI -->
    <?php if ($flash_success): ?>
        <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= e($flash_success) ?></div>
    <?php endif; ?>
    <?php if ($flash_error): ?>
        <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($flash_error) ?></div>
    <?php endif; ?>

    <!-- RINGKASAN STATUS KUNJUNGAN -->
    <section class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Total Kunjungan</p>
            <p class="mt-2 text-2xl font-bold text-slate-900"><?= count($kunjungan_list) ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Menunggu</p>
            <p class="mt-2 text-2xl font-bold text-slate-700"><?= $stat['Menunggu'] ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-amber-600">Dalam Proses</p>
            <p class="mt-2 text-2xl font-bold text-amber-600"><?= $stat['Dalam Proses'] ?></p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-medium uppercase tracking-wider text-emerald-700">Selesai</p>
            <p class="mt-2 text-2xl font-bold text-emerald-700"><?= $stat['Selesai'] ?></p>
        </div>
    </section>

    <!-- TABEL DATA KUNJUNGAN -->
    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-slate-800">Daftar Kunjungan</h2>
            <div class="flex flex-wrap items-center gap-2">
                <input type="text" id="cariKunjungan" onkeyup="filterTabel()" placeholder="Cari pasien, No. RM, dokter..."
                    class="w-56 rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                <select id="filterStatus" onchange="filterTabel()"
                    class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm outline-none focus:border-teal-600">
                    <option value="">Semua Status</option>
                    <?php foreach ($opsi_status as $st): ?>
                        <option value="<?= e($st) ?>"><?= e($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm" id="tabelKunjungan">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-6 py-3">Tanggal & Antrian</th>
                        <th class="px-6 py-3">Pasien</th>
                        <th class="px-6 py-3">Dokter & Poli</th>
                        <th class="px-6 py-3">Keluhan & Diagnosis</th>
                        <th class="px-6 py-3">Pembayaran</th>
                        <th class="px-6 py-3">Status</th>
                        <th class="px-6 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php if (empty($kunjungan_list)): ?>
                        <tr>
                            <td colspan="7" class="px-6 py-8 text-center text-slate-500">Belum ada data kunjungan pasien.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($kunjungan_list as $k): ?>
                            <?php
                            $badge_status = match ($k['STATUS_KUNJUNGAN']) {
                                'Selesai'      => 'border-emerald-200 bg-emerald-50 text-emerald-700',
                                'Dalam Proses' => 'border-amber-200 bg-amber-50 text-amber-700',
                                default        => 'border-slate-200 bg-slate-100 text-slate-700',
                            };
                            $badge_bayar = $k['JENIS_PEMBAYARAN'] === 'BPJS'
                                ? 'bg-sky-50 text-sky-700 border-sky-200'
                                : 'bg-teal-50 text-teal-700 border-teal-200';
                            ?>
                            <tr class="baris-kunjungan hover:bg-slate-50" data-status="<?= e($k['STATUS_KUNJUNGAN']) ?>">
                                <td class="whitespace-nowrap px-6 py-4">
                                    <div class="font-medium text-slate-800"><?= e($k['TANGGAL_KUNJUNGAN']) ?></div>
                                    <div class="font-mono text-xs text-slate-500">
                                        <?= $k['NOMOR_ANTRIAN'] ? 'No. ' . e($k['NOMOR_ANTRIAN']) : 'Non-Antrian' ?>
                                    </div>
                                </td>
                                <td class="px-6 py-4">
                                    <div class="font-medium text-slate-900"><?= e($k['NAMA_PASIEN']) ?></div>
                                    <div class="font-mono text-xs text-slate-500"><?= e($k['NO_RM']) ?></div>
                                </td>
                                <td class="px-6 py-4">
                                    <div class="font-medium text-slate-800"><?= e($k['NAMA_DOKTER']) ?></div>
                                    <div class="text-xs font-medium text-teal-700"><?= e($k['NAMA_POLI']) ?></div>
                                </td>
                                <td class="max-w-xs px-6 py-4">
                                    <p class="text-slate-800"><span class="font-semibold">Keluhan:</span> <?= e($k['KELUHAN']) ?></p>
                                    <p class="mt-1 text-xs text-slate-500">
                                        <span class="font-semibold">Diagnosis:</span>
                                        <?= $k['DIAGNOSIS'] ? e($k['DIAGNOSIS']) : '<span class="italic text-slate-400">Belum diisi</span>' ?>
                                    </p>
                                </td>
                                <td class="whitespace-nowrap px-6 py-4">
                                    <span class="rounded-full border px-2.5 py-0.5 text-xs font-medium <?= $badge_bayar ?>">
                                        <?= e($k['JENIS_PEMBAYARAN']) ?>
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-6 py-4">
                                    <span class="rounded-full border px-2.5 py-0.5 text-xs font-medium <?= $badge_status ?>">
                                        <?= e($k['STATUS_KUNJUNGAN']) ?>
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-6 py-4 text-center space-x-1">
                                    <button type="button"
                                        onclick='formKunjungan(<?= json_encode($k, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                                        class="rounded border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100">
                                        Edit
                                    </button>
                                    <form method="POST" class="inline" onsubmit="return confirm('Hapus data kunjungan ini?');">
                                        <input type="hidden" name="action" value="hapus_kunjungan">
                                        <input type="hidden" name="id_kunjungan" value="<?= (int) $k['ID_KUNJUNGAN'] ?>">
                                        <button type="submit"
                                            class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100">
                                            Hapus
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- MODAL DINAMIS KUNJUNGAN (TAMBAH & EDIT) -->
<div id="modalKunjungan" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b border-slate-200 pb-3">
            <h3 id="titleKunjungan" class="text-lg font-bold text-slate-900">Tambah Kunjungan</h3>
            <button type="button" onclick="toggleModal('modalKunjungan', false)" class="text-xl text-slate-400 hover:text-slate-600">&times;</button>
        </div>
        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_kunjungan">
            <input type="hidden" name="id_kunjungan" id="k_id" value="0">

            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Pasien (No. RM)</label>
                    <select name="no_rm" id="k_rm" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <option value="">-- Pilih Pasien --</option>
                        <?php foreach ($pasien_list as $p): ?>
                            <option value="<?= e($p['NO_RM']) ?>"><?= e($p['NO_RM']) ?> - <?= e($p['NAMA_PASIEN']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Nomor Antrian (Opsional)</label>
                    <select name="id_antrian" id="k_antrian" class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <option value="">-- Tanpa Antrian --</option>
                        <?php foreach ($antrian_list as $a): ?>
                            <option value="<?= (int) $a['ID_ANTRIAN'] ?>">
                                <?= e($a['NOMOR_ANTRIAN']) ?> - <?= e($a['NAMA_PASIEN']) ?> (<?= e($a['TANGGAL_ANTRIAN']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Dokter Pemeriksa</label>
                    <select name="id_dokter" id="k_dokter" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <option value="">-- Pilih Dokter --</option>
                        <?php foreach ($dokter_list as $d): ?>
                            <option value="<?= (int) $d['ID_DOKTER'] ?>"><?= e($d['NAMA_DOKTER']) ?> (<?= e($d['NAMA_POLI']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Tanggal Kunjungan</label>
                    <input type="date" name="tanggal_kunjungan" id="k_tanggal" required
                        class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Keluhan Utama</label>
                <textarea name="keluhan" id="k_keluhan" rows="2" required placeholder="Tuliskan keluhan pasien..."
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600"></textarea>
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold text-slate-700">Diagnosis Dokter (Opsional saat daftar)</label>
                <textarea name="diagnosis" id="k_diagnosis" rows="2" placeholder="Diisi hasil pemeriksaan dokter..."
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600"></textarea>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Jenis Pembayaran</label>
                    <select name="jenis_pembayaran" id="k_bayar" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <?php foreach ($opsi_bayar as $b): ?>
                            <option value="<?= e($b) ?>"><?= e($b) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-semibold text-slate-700">Status Kunjungan</label>
                    <select name="status_kunjungan" id="k_status" required class="w-full rounded-lg border border-slate-300 px-3 py-2 outline-none focus:border-teal-600">
                        <?php foreach ($opsi_status as $st): ?>
                            <option value="<?= e($st) ?>"><?= e($st) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="flex justify-end gap-2 pt-3">
                <button type="button" onclick="toggleModal('modalKunjungan', false)"
                    class="rounded-lg border border-slate-300 px-4 py-2 font-medium text-slate-700 hover:bg-slate-50">Batal</button>
                <button type="submit"
                    class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white hover:bg-teal-800">Simpan</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleModal(id, show) {
    const el = document.getElementById(id);
    el.classList.toggle('hidden', !show);
    el.classList.toggle('flex', show);
}

function formKunjungan(k = null) {
    document.getElementById('titleKunjungan').textContent = k ? 'Edit Kunjungan Pasien' : 'Tambah Kunjungan Pasien';
    document.getElementById('k_id').value        = k ? k.ID_KUNJUNGAN : 0;
    document.getElementById('k_rm').value        = k ? k.NO_RM : '';
    document.getElementById('k_antrian').value   = (k && k.ID_ANTRIAN) ? k.ID_ANTRIAN : '';
    document.getElementById('k_dokter').value    = k ? k.ID_DOKTER : '';
    document.getElementById('k_tanggal').value   = k ? k.TANGGAL_KUNJUNGAN : new Date().toISOString().slice(0, 10);
    document.getElementById('k_keluhan').value   = k ? k.KELUHAN : '';
    document.getElementById('k_diagnosis').value = (k && k.DIAGNOSIS) ? k.DIAGNOSIS : '';
    document.getElementById('k_bayar').value     = k ? k.JENIS_PEMBAYARAN : 'Umum';
    document.getElementById('k_status').value    = k ? k.STATUS_KUNJUNGAN : 'Menunggu';
    toggleModal('modalKunjungan', true);
}

function filterTabel() {
    const kata   = document.getElementById('cariKunjungan').value.toLowerCase();
    const status = document.getElementById('filterStatus').value;
    document.querySelectorAll('.baris-kunjungan').forEach(tr => {
        const cocokKata   = tr.textContent.toLowerCase().includes(kata);
        const cocokStatus = !status || tr.dataset.status === status;
        tr.style.display  = (cocokKata && cocokStatus) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>