<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_role(['dokter']);

$page_title = 'Dokter dan Jadwal Praktik';
$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$daftar_hari = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];

// =========================================================================
// PROSES CRUD (POST)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';

    // SIMPAN DOKTER (TAMBAH / EDIT)
    if ($act === 'simpan_dokter') {
        $id      = (int) ($_POST['id_dokter'] ?? 0);
        $poli    = (int) ($_POST['id_poli'] ?? 0);
        $sip     = trim($_POST['sip'] ?? '');
        $nama    = trim($_POST['nama_dokter'] ?? '');
        $jk      = $_POST['jenis_kelamin'] ?? '';
        $spes    = trim($_POST['spesialisasi'] ?? '');
        $telp    = trim($_POST['no_telepon'] ?? '');
        $biaya   = (float) ($_POST['biaya_jasa'] ?? 0);

        if ($poli <= 0 || !$sip || !$nama || !in_array($jk, ['L', 'P']) || !$spes || !$telp) {
            $_SESSION['flash_error'] = 'Semua kolom dokter wajib diisi dengan benar.';
        } else {
            $cek = mysqli_prepare($conn, 'SELECT ID_DOKTER FROM DOKTER WHERE SIP = ? AND ID_DOKTER != ? LIMIT 1');
            mysqli_stmt_bind_param($cek, 'si', $sip, $id);
            mysqli_stmt_execute($cek);
            mysqli_stmt_store_result($cek);

            if (mysqli_stmt_num_rows($cek) > 0) {
                $_SESSION['flash_error'] = 'Nomor SIP sudah digunakan dokter lain.';
            } elseif ($id === 0) {
                $stmt = mysqli_prepare($conn, 'INSERT INTO DOKTER (ID_POLI, SIP, NAMA_DOKTER, JENIS_KELAMIN, SPESIALISASI, NO_TELEPON, BIAYA_JASA) VALUES (?, ?, ?, ?, ?, ?, ?)');
                mysqli_stmt_bind_param($stmt, 'isssssd', $poli, $sip, $nama, $jk, $spes, $telp, $biaya);
                $_SESSION['flash_success'] = mysqli_stmt_execute($stmt) ? 'Dokter berhasil ditambahkan.' : 'Gagal menambah dokter.';
                mysqli_stmt_close($stmt);
            } else {
                $stmt = mysqli_prepare($conn, 'UPDATE DOKTER SET ID_POLI=?, SIP=?, NAMA_DOKTER=?, JENIS_KELAMIN=?, SPESIALISASI=?, NO_TELEPON=?, BIAYA_JASA=? WHERE ID_DOKTER=?');
                mysqli_stmt_bind_param($stmt, 'isssssdi', $poli, $sip, $nama, $jk, $spes, $telp, $biaya, $id);
                $_SESSION['flash_success'] = mysqli_stmt_execute($stmt) ? 'Data dokter diperbarui.' : 'Gagal memperbarui dokter.';
                mysqli_stmt_close($stmt);
            }
            mysqli_stmt_close($cek);
        }
        redirect('pages/dokter.php');
    }

    // HAPUS DOKTER
    if ($act === 'hapus_dokter') {
        $id = (int) ($_POST['id_dokter'] ?? 0);
        try {
            $stmt = mysqli_prepare($conn, 'DELETE FROM DOKTER WHERE ID_DOKTER = ?');
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $_SESSION['flash_success'] = 'Data dokter dihapus.';
        } catch (mysqli_sql_exception $e) {
            $_SESSION['flash_error'] = 'Dokter tidak bisa dihapus karena masih punya jadwal atau kunjungan.';
        }
        redirect('pages/dokter.php');
    }

    // SIMPAN JADWAL (TAMBAH / EDIT)
    if ($act === 'simpan_jadwal') {
        $id      = (int) ($_POST['id_jadwal'] ?? 0);
        $dokter  = (int) ($_POST['id_dokter'] ?? 0);
        $hari    = trim($_POST['hari'] ?? '');
        $mulai   = trim($_POST['jam_mulai'] ?? '');
        $selesai = trim($_POST['jam_selesai'] ?? '');

        if ($dokter <= 0 || !in_array($hari, $daftar_hari) || !$mulai || !$selesai) {
            $_SESSION['flash_error'] = 'Semua kolom jadwal wajib diisi.';
        } elseif ($selesai <= $mulai) {
            $_SESSION['flash_error'] = 'Jam selesai harus lebih akhir dari jam mulai.';
        } else {
            $cek = mysqli_prepare($conn, 'SELECT ID_JADWAL FROM JADWAL_PRAKTIK WHERE ID_DOKTER = ? AND HARI = ? AND ID_JADWAL != ? AND (? < JAM_SELESAI AND ? > JAM_MULAI) LIMIT 1');
            mysqli_stmt_bind_param($cek, 'isiss', $dokter, $hari, $id, $mulai, $selesai);
            mysqli_stmt_execute($cek);
            mysqli_stmt_store_result($cek);

            if (mysqli_stmt_num_rows($cek) > 0) {
                $_SESSION['flash_error'] = "Jadwal bentrok dengan sesi dokter di hari $hari.";
            } elseif ($id === 0) {
                $stmt = mysqli_prepare($conn, 'INSERT INTO JADWAL_PRAKTIK (ID_DOKTER, HARI, JAM_MULAI, JAM_SELESAI) VALUES (?, ?, ?, ?)');
                mysqli_stmt_bind_param($stmt, 'isss', $dokter, $hari, $mulai, $selesai);
                $_SESSION['flash_success'] = mysqli_stmt_execute($stmt) ? 'Jadwal berhasil ditambahkan.' : 'Gagal menambah jadwal.';
                mysqli_stmt_close($stmt);
            } else {
                $stmt = mysqli_prepare($conn, 'UPDATE JADWAL_PRAKTIK SET ID_DOKTER=?, HARI=?, JAM_MULAI=?, JAM_SELESAI=? WHERE ID_JADWAL=?');
                mysqli_stmt_bind_param($stmt, 'isssi', $dokter, $hari, $mulai, $selesai, $id);
                $_SESSION['flash_success'] = mysqli_stmt_execute($stmt) ? 'Jadwal berhasil diperbarui.' : 'Gagal memperbarui jadwal.';
                mysqli_stmt_close($stmt);
            }
            mysqli_stmt_close($cek);
        }
        redirect('pages/dokter.php');
    }

    // HAPUS JADWAL
    if ($act === 'hapus_jadwal') {
        $id = (int) ($_POST['id_jadwal'] ?? 0);
        $stmt = mysqli_prepare($conn, 'DELETE FROM JADWAL_PRAKTIK WHERE ID_JADWAL = ?');
        mysqli_stmt_bind_param($stmt, 'i', $id);
        $_SESSION['flash_success'] = mysqli_stmt_execute($stmt) ? 'Jadwal dihapus.' : 'Gagal menghapus jadwal.';
        mysqli_stmt_close($stmt);
        redirect('pages/dokter.php');
    }
}

// =========================================================================
// AMBIL DATA (READ)
// =========================================================================
$poli_list   = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM POLI ORDER BY NAMA_POLI ASC'), MYSQLI_ASSOC);
$dokter_list = mysqli_fetch_all(mysqli_query($conn, 'SELECT d.*, p.NAMA_POLI FROM DOKTER d JOIN POLI p ON d.ID_POLI = p.ID_POLI ORDER BY d.NAMA_DOKTER ASC'), MYSQLI_ASSOC);
$jadwal_list = mysqli_fetch_all(mysqli_query($conn, "SELECT j.*, d.NAMA_DOKTER, d.SPESIALISASI, p.NAMA_POLI FROM JADWAL_PRAKTIK j JOIN DOKTER d ON j.ID_DOKTER = d.ID_DOKTER JOIN POLI p ON d.ID_POLI = p.ID_POLI ORDER BY FIELD(j.HARI, 'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu','Minggu'), j.JAM_MULAI ASC"), MYSQLI_ASSOC);

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8">
    <div class="mb-6">
        <p class="text-sm text-slate-500">Manajemen Tenaga Medis</p>
        <h1 class="text-2xl font-bold text-slate-900">Dokter dan Jadwal Praktik</h1>
    </div>

    <?php if ($flash_success): ?>
        <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= e($flash_success) ?></div>
    <?php endif; ?>
    <?php if ($flash_error): ?>
        <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= e($flash_error) ?></div>
    <?php endif; ?>

    <!-- TABEL DOKTER -->
    <section class="mb-8 rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-slate-800">Daftar Dokter (<?= count($dokter_list) ?>)</h2>
            <button type="button" onclick="formDokter()" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">+ Tambah Dokter</button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-6 py-3">SIP</th>
                        <th class="px-6 py-3">Nama Dokter</th>
                        <th class="px-6 py-3">Poli & Spesialisasi</th>
                        <th class="px-6 py-3">No. Telepon</th>
                        <th class="px-6 py-3 text-right">Biaya Jasa</th>
                        <th class="px-6 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php foreach ($dokter_list as $d): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-6 py-4 font-mono text-xs"><?= e($d['SIP']) ?></td>
                            <td class="px-6 py-4 font-medium text-slate-900"><?= e($d['NAMA_DOKTER']) ?> (<?= e($d['JENIS_KELAMIN']) ?>)</td>
                            <td class="px-6 py-4"><span class="font-medium text-teal-700"><?= e($d['NAMA_POLI']) ?></span> • <?= e($d['SPESIALISASI']) ?></td>
                            <td class="px-6 py-4"><?= e($d['NO_TELEPON']) ?></td>
                            <td class="px-6 py-4 text-right font-medium">Rp <?= number_format((float) $d['BIAYA_JASA'], 0, ',', '.') ?></td>
                            <td class="px-6 py-4 text-center space-x-1">
                                <button type="button" onclick='formDokter(<?= json_encode($d, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="rounded border border-slate-300 px-2.5 py-1 text-xs hover:bg-slate-100">Edit</button>
                                <form method="POST" class="inline" onsubmit="return confirm('Hapus dokter ini?');">
                                    <input type="hidden" name="action" value="hapus_dokter">
                                    <input type="hidden" name="id_dokter" value="<?= (int) $d['ID_DOKTER'] ?>">
                                    <button type="submit" class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs text-rose-700 hover:bg-rose-100">Hapus</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- TABEL JADWAL PRAKTIK -->
    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-200 px-6 py-4">
            <h2 class="text-lg font-semibold text-slate-800">Jadwal Praktik (<?= count($jadwal_list) ?>)</h2>
            <button type="button" onclick="formJadwal()" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">+ Tambah Jadwal</button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                    <tr>
                        <th class="px-6 py-3">Hari</th>
                        <th class="px-6 py-3">Jam Praktik</th>
                        <th class="px-6 py-3">Dokter</th>
                        <th class="px-6 py-3">Poli</th>
                        <th class="px-6 py-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200">
                    <?php foreach ($jadwal_list as $j): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-6 py-4 font-semibold"><?= e($j['HARI']) ?></td>
                            <td class="px-6 py-4 font-mono text-xs"><?= e(substr($j['JAM_MULAI'], 0, 5)) ?> - <?= e(substr($j['JAM_SELESAI'], 0, 5)) ?> WITA</td>
                            <td class="px-6 py-4 font-medium text-slate-900"><?= e($j['NAMA_DOKTER']) ?></td>
                            <td class="px-6 py-4 text-teal-700"><?= e($j['NAMA_POLI']) ?></td>
                            <td class="px-6 py-4 text-center space-x-1">
                                <button type="button" onclick='formJadwal(<?= json_encode($j, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="rounded border border-slate-300 px-2.5 py-1 text-xs hover:bg-slate-100">Edit</button>
                                <form method="POST" class="inline" onsubmit="return confirm('Hapus jadwal ini?');">
                                    <input type="hidden" name="action" value="hapus_jadwal">
                                    <input type="hidden" name="id_jadwal" value="<?= (int) $j['ID_JADWAL'] ?>">
                                    <button type="submit" class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs text-rose-700 hover:bg-rose-100">Hapus</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<!-- MODAL DOKTER (TAMBAH & EDIT JADI SATU) -->
<div id="modalDokter" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b pb-3">
            <h3 id="titleDokter" class="text-lg font-bold">Tambah Dokter</h3>
            <button type="button" onclick="toggleModal('modalDokter', false)" class="text-xl text-slate-400">&times;</button>
        </div>
        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_dokter">
            <input type="hidden" name="id_dokter" id="d_id" value="0">
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="mb-1 block text-xs font-semibold">Nomor SIP</label><input type="text" name="sip" id="d_sip" required class="w-full rounded-lg border px-3 py-2"></div>
                <div><label class="mb-1 block text-xs font-semibold">Poli</label>
                    <select name="id_poli" id="d_poli" required class="w-full rounded-lg border px-3 py-2">
                        <?php foreach ($poli_list as $p): ?><option value="<?= (int) $p['ID_POLI'] ?>"><?= e($p['NAMA_POLI']) ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div><label class="mb-1 block text-xs font-semibold">Nama Lengkap & Gelar</label><input type="text" name="nama_dokter" id="d_nama" required class="w-full rounded-lg border px-3 py-2"></div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="mb-1 block text-xs font-semibold">Jenis Kelamin</label>
                    <select name="jenis_kelamin" id="d_jk" class="w-full rounded-lg border px-3 py-2"><option value="L">Laki-laki (L)</option><option value="P">Perempuan (P)</option></select>
                </div>
                <div><label class="mb-1 block text-xs font-semibold">Spesialisasi</label><input type="text" name="spesialisasi" id="d_spes" required class="w-full rounded-lg border px-3 py-2"></div>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="mb-1 block text-xs font-semibold">No. Telepon</label><input type="text" name="no_telepon" id="d_telp" required class="w-full rounded-lg border px-3 py-2"></div>
                <div><label class="mb-1 block text-xs font-semibold">Biaya Jasa (Rp)</label><input type="number" name="biaya_jasa" id="d_biaya" required min="0" step="1000" class="w-full rounded-lg border px-3 py-2"></div>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="toggleModal('modalDokter', false)" class="rounded-lg border px-4 py-2">Batal</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL JADWAL (TAMBAH & EDIT JADI SATU) -->
<div id="modalJadwal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/50 p-4">
    <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between border-b pb-3">
            <h3 id="titleJadwal" class="text-lg font-bold">Tambah Jadwal</h3>
            <button type="button" onclick="toggleModal('modalJadwal', false)" class="text-xl text-slate-400">&times;</button>
        </div>
        <form method="POST" class="space-y-3 text-sm">
            <input type="hidden" name="action" value="simpan_jadwal">
            <input type="hidden" name="id_jadwal" id="j_id" value="0">
            <div><label class="mb-1 block text-xs font-semibold">Dokter</label>
                <select name="id_dokter" id="j_dokter" required class="w-full rounded-lg border px-3 py-2">
                    <?php foreach ($dokter_list as $d): ?><option value="<?= (int) $d['ID_DOKTER'] ?>"><?= e($d['NAMA_DOKTER']) ?> (<?= e($d['NAMA_POLI']) ?>)</option><?php endforeach; ?>
                </select>
            </div>
            <div><label class="mb-1 block text-xs font-semibold">Hari</label>
                <select name="hari" id="j_hari" class="w-full rounded-lg border px-3 py-2">
                    <?php foreach ($daftar_hari as $h): ?><option value="<?= $h ?>"><?= $h ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div><label class="mb-1 block text-xs font-semibold">Jam Mulai</label><input type="time" name="jam_mulai" id="j_mulai" required class="w-full rounded-lg border px-3 py-2"></div>
                <div><label class="mb-1 block text-xs font-semibold">Jam Selesai</label><input type="time" name="jam_selesai" id="j_selesai" required class="w-full rounded-lg border px-3 py-2"></div>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="toggleModal('modalJadwal', false)" class="rounded-lg border px-4 py-2">Batal</button>
                <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">Simpan</button>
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
function formDokter(d = null) {
    document.getElementById('titleDokter').textContent = d ? 'Edit Dokter' : 'Tambah Dokter';
    document.getElementById('d_id').value    = d ? d.ID_DOKTER : 0;
    document.getElementById('d_sip').value   = d ? d.SIP : '';
    document.getElementById('d_poli').value  = d ? d.ID_POLI : '';
    document.getElementById('d_nama').value  = d ? d.NAMA_DOKTER : '';
    document.getElementById('d_jk').value    = d ? d.JENIS_KELAMIN : 'L';
    document.getElementById('d_spes').value  = d ? d.SPESIALISASI : '';
    document.getElementById('d_telp').value  = d ? d.NO_TELEPON : '';
    document.getElementById('d_biaya').value = d ? parseFloat(d.BIAYA_JASA) : '';
    toggleModal('modalDokter', true);
}
function formJadwal(j = null) {
    document.getElementById('titleJadwal').textContent = j ? 'Edit Jadwal' : 'Tambah Jadwal';
    document.getElementById('j_id').value      = j ? j.ID_JADWAL : 0;
    document.getElementById('j_dokter').value  = j ? j.ID_DOKTER : '';
    document.getElementById('j_hari').value    = j ? j.HARI : 'Senin';
    document.getElementById('j_mulai').value   = j ? j.JAM_MULAI.substring(0, 5) : '';
    document.getElementById('j_selesai').value = j ? j.JAM_SELESAI.substring(0, 5) : '';
    toggleModal('modalJadwal', true);
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>