<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Makassar');

if (empty($_SESSION['csrf_pendaftaran'])) {
    $_SESSION['csrf_pendaftaran'] = bin2hex(random_bytes(32));
}

function flashPendaftaran($type, $message)
{
    $_SESSION['flash_pendaftaran'] = [
        'type' => $type,
        'message' => $message
    ];
}

function nomorRMBaru($conn)
{
    $result = mysqli_query($conn, "
        SELECT NO_RM FROM pasien
        WHERE NO_RM REGEXP '^RM[0-9]+$'
        ORDER BY CAST(SUBSTRING(NO_RM, 3) AS UNSIGNED) DESC
        LIMIT 1
    ");

    $data = mysqli_fetch_assoc($result);
    $nomor = $data ? (int) substr($data['NO_RM'], 2) + 1 : 1;

    do {
        $noRM = 'RM' . str_pad($nomor, 3, '0', STR_PAD_LEFT);

        $stmt = mysqli_prepare($conn, "SELECT NO_RM FROM pasien WHERE NO_RM = ?");
        mysqli_stmt_bind_param($stmt, "s", $noRM);
        mysqli_stmt_execute($stmt);

        $ada = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
        mysqli_stmt_close($stmt);

        if ($ada) $nomor++;
    } while ($ada);

    return $noRM;
}

// PROSES PENDAFTARAN
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) ||
        !hash_equals($_SESSION['csrf_pendaftaran'], $token)) {
        flashPendaftaran('error', 'Permintaan tidak valid.');
        redirect('pendaftaran-pasien.php');
    }

    $jenis = $_POST['jenis_pasien'] ?? '';
    $idPoli = (int) ($_POST['id_poli'] ?? 0);
    $noRM = trim($_POST['no_rm'] ?? '');

    $lockNama = '';
    $lockDidapat = false;

    mysqli_begin_transaction($conn);

    try {

        // VALIDASI POLI
        $stmt = mysqli_prepare($conn,
            "SELECT ID_POLI, NAMA_POLI FROM poli WHERE ID_POLI = ?"
        );
        mysqli_stmt_bind_param($stmt, "i", $idPoli);
        mysqli_stmt_execute($stmt);
        $poli = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$poli) {
            throw new Exception('Poli tujuan tidak ditemukan.');
        }

        // PASIEN BARU
        if ($jenis === 'baru') {

            $nik = trim($_POST['nik'] ?? '');
            $nama = trim($_POST['nama_pasien'] ?? '');
            $jk = $_POST['jenis_kelamin'] ?? '';
            $tanggal = $_POST['tanggal_lahir'] ?? '';
            $darah = $_POST['golongan_darah'] ?? '';
            $alamat = trim($_POST['alamat'] ?? '');
            $bpjs = trim($_POST['no_bpjs'] ?? '');

            if (
                !preg_match('/^[0-9]{16}$/', $nik) ||
                $nama === '' ||
                !in_array($jk, ['L', 'P'], true) ||
                !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) ||
                !checkdate(
                    (int) substr($tanggal, 5, 2),
                    (int) substr($tanggal, 8, 2),
                    (int) substr($tanggal, 0, 4)
                ) ||
                $tanggal > date('Y-m-d') ||
                !in_array($darah, ['', 'A', 'B', 'AB', 'O'], true) ||
                $alamat === '' ||
                ($bpjs !== '' && !preg_match('/^[0-9]{13}$/', $bpjs))
            ) {
                throw new Exception('Periksa kembali identitas pasien. NIK harus 16 digit dan BPJS harus 13 digit.');
            }

            // KUNCI PEMBUATAN NOMOR RM
            $lockNama = 'klinik_rm_pasien';

            $stmt = mysqli_prepare($conn, "SELECT GET_LOCK(?, 5) AS hasil");
            mysqli_stmt_bind_param($stmt, "s", $lockNama);
            mysqli_stmt_execute($stmt);
            $lock = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);

            if ((int) $lock['hasil'] !== 1) {
                throw new Exception('Pendaftaran lain sedang diproses. Coba kembali.');
            }

            $lockDidapat = true;

            // CEK NIK DAN BPJS
            $stmt = mysqli_prepare($conn, "
                SELECT NO_RM FROM pasien
                WHERE NIK = ? OR (? <> '' AND NO_BPJS = ?)
                LIMIT 1
            ");
            mysqli_stmt_bind_param($stmt, "sss", $nik, $bpjs, $bpjs);
            mysqli_stmt_execute($stmt);
            $duplikat = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);

            if ($duplikat) {
                throw new Exception('NIK atau nomor BPJS sudah terdaftar. Gunakan pilihan pasien lama.');
            }

            $noRM = nomorRMBaru($conn);
            $darah = $darah === '' ? null : $darah;
            $bpjs = $bpjs === '' ? null : $bpjs;

            $stmt = mysqli_prepare($conn, "
                INSERT INTO pasien (
                    NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN,
                    TANGGAL_LAHIR, GOLONGAN_DARAH, ALAMAT, NO_BPJS
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");

            mysqli_stmt_bind_param(
                $stmt, "ssssssss",
                $noRM, $nik, $nama, $jk,
                $tanggal, $darah, $alamat, $bpjs
            );

            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception('Gagal menyimpan data pasien.');
            }

            mysqli_stmt_close($stmt);
        }

        // PASIEN LAMA
        elseif ($jenis === 'lama') {

            if ($noRM === '') {
                throw new Exception('Silakan pilih pasien terlebih dahulu.');
            }

            $stmt = mysqli_prepare($conn, "
                SELECT NO_RM FROM pasien WHERE NO_RM = ?
            ");
            mysqli_stmt_bind_param($stmt, "s", $noRM);
            mysqli_stmt_execute($stmt);
            $pasien = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);

            if (!$pasien) {
                throw new Exception('Data pasien tidak ditemukan.');
            }
        } else {
            throw new Exception('Jenis pendaftaran tidak valid.');
        }

        // KUNCI NOMOR ANTREAN PER POLI DAN TANGGAL
        $tanggalAntrian = date('Y-m-d');
        $lockNama = 'antrian_' . $idPoli . '_' . $tanggalAntrian;

        $stmt = mysqli_prepare($conn, "SELECT GET_LOCK(?, 5) AS hasil");
        mysqli_stmt_bind_param($stmt, "s", $lockNama);
        mysqli_stmt_execute($stmt);
        $lock = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if ((int) $lock['hasil'] !== 1) {
            throw new Exception('Antrean sedang diproses. Silakan coba kembali.');
        }

        $lockDidapat = true;

        // CEK ANTREAN GANDA
        $stmt = mysqli_prepare($conn, "
            SELECT ID_ANTRIAN FROM antrian
            WHERE NO_RM = ? AND ID_POLI = ? AND TANGGAL_ANTRIAN = ?
            LIMIT 1
        ");
        mysqli_stmt_bind_param($stmt, "sis", $noRM, $idPoli, $tanggalAntrian);
        mysqli_stmt_execute($stmt);
        $antreanAda = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if ($antreanAda) {
            throw new Exception('Pasien sudah memiliki antrean di poli ini hari ini.');
        }

        // KODE POLI
        $prefix = [
            1 => 'A',
            2 => 'B',
            3 => 'C'
        ];

        if (!isset($prefix[$idPoli])) {
            throw new Exception('Kode antrean poli belum tersedia.');
        }

        $kode = $prefix[$idPoli];
        $pola = $kode . '%';

        // AMBIL NOMOR TERAKHIR
        $stmt = mysqli_prepare($conn, "
            SELECT NOMOR_ANTRIAN FROM antrian
            WHERE ID_POLI = ?
              AND TANGGAL_ANTRIAN = ?
              AND NOMOR_ANTRIAN LIKE ?
            ORDER BY CAST(SUBSTRING(NOMOR_ANTRIAN, 2) AS UNSIGNED) DESC
            LIMIT 1
        ");

        mysqli_stmt_bind_param($stmt, "iss", $idPoli, $tanggalAntrian, $pola);
        mysqli_stmt_execute($stmt);
        $terakhir = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        $angka = $terakhir
            ? (int) substr($terakhir['NOMOR_ANTRIAN'], 1) + 1
            : 1;

        $nomorAntrian = $kode . str_pad($angka, 3, '0', STR_PAD_LEFT);
        $waktu = date('H:i:s');
        $idAkun = null;

        // SIMPAN ANTREAN
        $stmt = mysqli_prepare($conn, "
            INSERT INTO antrian (
                ID_AKUN, NO_RM, ID_POLI, NOMOR_ANTRIAN,
                TANGGAL_ANTRIAN, WAKTU_AMBIL, STATUS_ANTRIAN
            ) VALUES (?, ?, ?, ?, ?, ?, 'Menunggu')
        ");

        mysqli_stmt_bind_param(
            $stmt, "isisss",
            $idAkun, $noRM, $idPoli,
            $nomorAntrian, $tanggalAntrian, $waktu
        );

        if (!mysqli_stmt_execute($stmt)) {
            throw new Exception('Gagal membuat nomor antrean.');
        }

        $idAntrian = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        // AMBIL NAMA PASIEN
        $stmt = mysqli_prepare($conn,
            "SELECT NAMA_PASIEN FROM pasien WHERE NO_RM = ?"
        );
        mysqli_stmt_bind_param($stmt, "s", $noRM);
        mysqli_stmt_execute($stmt);
        $dataPasien = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        mysqli_commit($conn);

        $_SESSION['bukti_pendaftaran'] = [
            'id' => $idAntrian,
            'nama' => $dataPasien['NAMA_PASIEN'],
            'rm' => $noRM,
            'poli' => $poli['NAMA_POLI'],
            'nomor' => $nomorAntrian,
            'tanggal' => $tanggalAntrian,
            'waktu' => $waktu
        ];

        flashPendaftaran('success', 'Pendaftaran berhasil. Nomor antrean: ' . $nomorAntrian);

    } catch (Throwable $e) {

        mysqli_rollback($conn);
        flashPendaftaran('error', $e->getMessage());

    } finally {

        if ($lockDidapat && $lockNama !== '') {
            $stmt = mysqli_prepare($conn, "SELECT RELEASE_LOCK(?)");
            mysqli_stmt_bind_param($stmt, "s", $lockNama);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    }

    redirect('pendaftaran-pasien.php');
}

// DATA PASIEN
$daftarPasien = mysqli_query($conn, "
    SELECT NO_RM, NIK, NAMA_PASIEN
    FROM pasien ORDER BY NAMA_PASIEN ASC
");

// DATA POLI
$daftarPoli = mysqli_query($conn, "
    SELECT ID_POLI, NAMA_POLI FROM poli ORDER BY ID_POLI ASC
");

$flash = $_SESSION['flash_pendaftaran'] ?? null;
unset($_SESSION['flash_pendaftaran']);

$bukti = $_SESSION['bukti_pendaftaran'] ?? null;
unset($_SESSION['bukti_pendaftaran']);

$page_title = 'Pendaftaran Pasien';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8 p-5 md:p-8">

    <div class="mb-6">
        <p class="text-sm text-slate-500">Manajemen Klinik</p>
        <h1 class="text-2xl font-bold text-slate-800">Pendaftaran Pasien</h1>
        <p class="mt-1 text-sm text-slate-500">
            Daftarkan pasien baru atau pasien lama untuk mendapatkan nomor antrean.
        </p>
    </div>

    <?php if ($flash): ?>
        <div class="mb-5 rounded-lg p-4 text-sm font-medium
            <?= $flash['type'] === 'success'
                ? 'bg-green-100 text-green-700'
                : 'bg-red-100 text-red-700'; ?>">
            <?= e($flash['message']); ?>
        </div>
    <?php endif; ?>

    <?php if ($bukti): ?>

        <div class="mx-auto max-w-xl rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">

            <div class="mb-5 text-center">
                <div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-green-100 text-2xl text-green-600">✓</div>
                <h2 class="text-xl font-bold text-slate-800">Pendaftaran Berhasil</h2>
                <p class="text-sm text-slate-500">Simpan bukti pendaftaran berikut.</p>
            </div>

            <div class="rounded-xl bg-blue-50 p-5 text-center">
                <p class="text-sm font-medium text-blue-700">Nomor Antrean</p>
                <h2 class="my-2 text-5xl font-extrabold tracking-wider text-blue-700">
                    <?= e($bukti['nomor']); ?>
                </h2>
                <p class="text-sm text-blue-700"><?= e($bukti['poli']); ?></p>
            </div>

            <div class="my-5 space-y-3 text-sm">
                <div class="flex justify-between gap-3">
                    <span class="text-slate-500">Nama Pasien</span>
                    <strong><?= e($bukti['nama']); ?></strong>
                </div>
                <div class="flex justify-between gap-3">
                    <span class="text-slate-500">No. Rekam Medis</span>
                    <strong><?= e($bukti['rm']); ?></strong>
                </div>
                <div class="flex justify-between gap-3">
                    <span class="text-slate-500">Tanggal</span>
                    <strong><?= date('d-m-Y', strtotime($bukti['tanggal'])); ?></strong>
                </div>
                <div class="flex justify-between gap-3">
                    <span class="text-slate-500">Waktu</span>
                    <strong><?= date('H:i', strtotime($bukti['waktu'])); ?> WITA</strong>
                </div>
                <div class="flex justify-between gap-3">
                    <span class="text-slate-500">Status</span>
                    <span class="rounded-full bg-yellow-100 px-3 py-1 text-xs font-semibold text-yellow-700">Menunggu</span>
                </div>
            </div>

            <div class="flex flex-col gap-2 border-t pt-5 sm:flex-row">
                <button onclick="window.print()"
                    class="flex-1 rounded-lg bg-blue-600 px-4 py-3 text-sm font-semibold text-white hover:bg-blue-700">
                    Cetak Bukti
                </button>
                <a href="pendaftaran-pasien.php"
                    class="flex-1 rounded-lg border border-slate-300 px-4 py-3 text-center text-sm font-semibold text-slate-700">
                    Pendaftaran Baru
                </a>
            </div>

        </div>

    <?php else: ?>

        <div class="mx-auto max-w-4xl rounded-xl border border-slate-200 bg-white p-6 shadow-sm">

            <form method="POST" id="formPendaftaran">

                <input type="hidden" name="csrf_token"
                    value="<?= e($_SESSION['csrf_pendaftaran']); ?>">

                <div class="mb-6">
                    <h2 class="text-lg font-bold text-slate-800">Informasi Pendaftaran</h2>
                    <p class="text-sm text-slate-500">Pilih jenis pasien terlebih dahulu.</p>
                </div>

                <div class="mb-6 grid gap-4 sm:grid-cols-2">

                    <label class="cursor-pointer rounded-xl border border-slate-200 p-5 hover:border-blue-500">
                        <input type="radio" name="jenis_pasien" value="baru" checked onchange="ubahJenisPasien()">
                        <span class="ml-2 font-semibold text-slate-800">Pasien Baru</span>
                        <p class="mt-2 text-sm text-slate-500">Pasien yang belum memiliki nomor rekam medis.</p>
                    </label>

                    <label class="cursor-pointer rounded-xl border border-slate-200 p-5 hover:border-blue-500">
                        <input type="radio" name="jenis_pasien" value="lama" onchange="ubahJenisPasien()">
                        <span class="ml-2 font-semibold text-slate-800">Pasien Lama</span>
                        <p class="mt-2 text-sm text-slate-500">Pasien yang sudah terdaftar sebelumnya.</p>
                    </label>

                </div>

                <!-- PASIEN BARU -->
                <div id="formPasienBaru">

                    <div class="mb-4 border-b pb-3">
                        <h3 class="font-bold text-slate-800">Identitas Pasien Baru</h3>
                        <p class="text-sm text-slate-500">Nomor rekam medis dibuat otomatis.</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">

                        <div>
                            <label class="mb-1 block text-sm font-medium">NIK</label>
                            <input type="text" name="nik" maxlength="16" pattern="[0-9]{16}" inputmode="numeric" required
                                class="w-full rounded-lg border border-slate-300 px-4 py-3">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium">Nama Pasien</label>
                            <input type="text" name="nama_pasien" maxlength="100" required
                                class="w-full rounded-lg border border-slate-300 px-4 py-3">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium">Jenis Kelamin</label>
                            <select name="jenis_kelamin" required class="w-full rounded-lg border border-slate-300 px-4 py-3">
                                <option value="">Pilih jenis kelamin</option>
                                <option value="L">Laki-laki</option>
                                <option value="P">Perempuan</option>
                            </select>
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium">Tanggal Lahir</label>
                            <input type="date" name="tanggal_lahir" max="<?= date('Y-m-d'); ?>" required
                                class="w-full rounded-lg border border-slate-300 px-4 py-3">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium">Golongan Darah</label>
                            <select name="golongan_darah" class="w-full rounded-lg border border-slate-300 px-4 py-3">
                                <option value="">Belum diketahui</option>
                                <option value="A">A</option>
                                <option value="B">B</option>
                                <option value="AB">AB</option>
                                <option value="O">O</option>
                            </select>
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-medium">Nomor BPJS</label>
                            <input type="text" name="no_bpjs" maxlength="13" pattern="[0-9]{13}" inputmode="numeric"
                                placeholder="Opsional"
                                class="w-full rounded-lg border border-slate-300 px-4 py-3">
                        </div>

                        <div class="sm:col-span-2">
                            <label class="mb-1 block text-sm font-medium">Alamat</label>
                            <textarea name="alamat" rows="3" maxlength="255" required
                                class="w-full rounded-lg border border-slate-300 px-4 py-3"></textarea>
                        </div>

                    </div>
                </div>

                <!-- PASIEN LAMA -->
                <div id="formPasienLama" class="hidden">

                    <div class="mb-4 border-b pb-3">
                        <h3 class="font-bold text-slate-800">Cari Pasien Terdaftar</h3>
                        <p class="text-sm text-slate-500">Cari menggunakan No. RM, NIK, atau nama.</p>
                    </div>

                    <input type="search" id="cariPasien"
                        placeholder="Ketik No. RM, NIK, atau nama pasien..."
                        oninput="filterPasien()"
                        class="mb-3 w-full rounded-lg border border-slate-300 px-4 py-3">

                    <select name="no_rm" id="pilihPasien" disabled
                        class="w-full rounded-lg border border-slate-300 px-4 py-3">
                        <option value="">Pilih pasien</option>

                        <?php while ($p = mysqli_fetch_assoc($daftarPasien)): ?>
                            <option value="<?= e($p['NO_RM']); ?>"
                                data-cari="<?= e(strtolower($p['NO_RM'] . ' ' . $p['NIK'] . ' ' . $p['NAMA_PASIEN'])); ?>">
                                <?= e($p['NO_RM']); ?> - <?= e($p['NAMA_PASIEN']); ?> - <?= e($p['NIK']); ?>
                            </option>
                        <?php endwhile; ?>

                    </select>

                    <p id="infoPasien" class="mt-2 text-xs text-slate-500">
                        Pilih pasien yang sudah terdaftar.
                    </p>

                </div>

                <!-- POLI -->
                <div class="mt-8 border-t pt-6">

                    <h3 class="mb-4 font-bold text-slate-800">Tujuan Pemeriksaan</h3>

                    <label class="mb-1 block text-sm font-medium">Pilih Poli</label>

                    <select name="id_poli" required class="w-full rounded-lg border border-slate-300 px-4 py-3">
                        <option value="">Pilih poli tujuan</option>

                        <?php while ($poli = mysqli_fetch_assoc($daftarPoli)): ?>
                            <option value="<?= (int) $poli['ID_POLI']; ?>">
                                <?= e($poli['NAMA_POLI']); ?>
                            </option>
                        <?php endwhile; ?>

                    </select>

                    <p class="mt-2 text-xs text-slate-500">
                        Nomor antrean dibuat otomatis sesuai poli dan tanggal pendaftaran.
                    </p>

                </div>

                <div class="mt-8 flex flex-col justify-end gap-3 border-t pt-5 sm:flex-row">

                    <button type="reset" onclick="setTimeout(ubahJenisPasien, 0)"
                        class="rounded-lg border border-slate-300 px-5 py-3 text-sm font-semibold text-slate-600">
                        Reset
                    </button>

                    <button type="submit"
                        class="rounded-lg bg-blue-600 px-6 py-3 text-sm font-semibold text-white hover:bg-blue-700">
                        Daftarkan & Buat Antrean
                    </button>

                </div>

            </form>

        </div>

    <?php endif; ?>

</main>

<script>
function ubahJenisPasien() {

    const jenis = document.querySelector(
        'input[name="jenis_pasien"]:checked'
    ).value;

    const baru = document.getElementById('formPasienBaru');
    const lama = document.getElementById('formPasienLama');

    const formBaru = baru.querySelectorAll('input, select, textarea');
    const pilihPasien = document.getElementById('pilihPasien');

    if (jenis === 'baru') {

        baru.classList.remove('hidden');
        lama.classList.add('hidden');

        formBaru.forEach(input => input.disabled = false);

        pilihPasien.disabled = true;
        pilihPasien.required = false;

    } else {

        baru.classList.add('hidden');
        lama.classList.remove('hidden');

        formBaru.forEach(input => input.disabled = true);

        pilihPasien.disabled = false;
        pilihPasien.required = true;
    }
}

function filterPasien() {

    const keyword = document.getElementById('cariPasien').value.toLowerCase();
    const select = document.getElementById('pilihPasien');

    Array.from(select.options).forEach((option, index) => {
        if (index === 0) return;

        option.hidden = !(option.dataset.cari || '').includes(keyword);
    });

    if (select.selectedOptions[0]?.hidden) {
        select.value = '';
    }

    document.getElementById('infoPasien').textContent =
        keyword === ''
            ? 'Pilih pasien yang sudah terdaftar.'
            : 'Pilih pasien yang sesuai dengan hasil pencarian.';
}

document.addEventListener('DOMContentLoaded', function() {

    ubahJenisPasien();

    const form = document.getElementById('formPendaftaran');

    if (form) {
        form.addEventListener('submit', function(event) {

            const jenis = document.querySelector(
                'input[name="jenis_pasien"]:checked'
            ).value;

            if (jenis === 'lama' &&
                !document.getElementById('pilihPasien').value) {

                event.preventDefault();
                alert('Silakan pilih pasien terlebih dahulu.');
            }
        });
    }
});
</script>

<style>
@media print {
    body * {
        visibility: hidden;
    }

    main, main * {
        visibility: visible;
    }

    main {
        position: absolute;
        left: 0;
        top: 0;
        width: 100%;
        margin: 0 !important;
        padding: 20px !important;
    }

    button, a {
        display: none !important;
    }
}
</style>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>