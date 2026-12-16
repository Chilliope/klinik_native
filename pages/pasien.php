<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/auth.php';
require_role(["pendaftaran"]);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

date_default_timezone_set('Asia/Makassar');

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('redirect')) {
    function redirect(string $url): void
    {
        header("Location: {$url}");
        exit;
    }
}

function flashPasien(string $type, string $message): void
{
    $_SESSION['flash_pasien'] = [
        'type'    => $type,
        'message' => $message,
    ];
}

function tanggalIndo(string $dateStr): string
{
    $ts = strtotime(trim($dateStr));
    if (!$ts) {
        return '-';
    }
    $bulan = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
    ];
    return date('j', $ts) . ' ' . ($bulan[(int) date('n', $ts)] ?? date('m', $ts)) . ' ' . date('Y', $ts);
}

function hitungUsia(string $tglLahir): string
{
    try {
        $lahir   = new DateTime($tglLahir);
        $hariIni = new DateTime('today');
        if ($lahir > $hariIni) {
            return '-';
        }
        $diff = $lahir->diff($hariIni);
        return $diff->y > 0
            ? $diff->y . ' Tahun' . ($diff->m > 0 ? ' ' . $diff->m . ' Bulan' : '')
            : $diff->m . ' Bulan ' . $diff->d . ' Hari';
    } catch (Throwable $e) {
        return '-';
    }
}

function getNamaPetugasAktif(): string
{
    $kandidat = [
        $_SESSION['nama_lengkap'] ?? null,
        $_SESSION['nama_petugas'] ?? null,
        $_SESSION['nama_user'] ?? null,
        $_SESSION['nama'] ?? null,
        $_SESSION['full_name'] ?? null,
        $_SESSION['name'] ?? null,
        $_SESSION['user']['nama_lengkap'] ?? null,
        $_SESSION['user']['nama'] ?? null,
        $_SESSION['user']['username'] ?? null,
        $_SESSION['username'] ?? null,
    ];
    foreach ($kandidat as $val) {
        if (is_string($val) && trim($val) !== '') {
            return trim($val);
        }
    }
    return 'Petugas Data Pasien';
}

/**
 * Mengambil riwayat kunjungan pasien menggunakan Stored Procedure `sp_riwayat_kunjungan_pasien`
 * (dengan fallback query terstruktur apabila SP belum dibuat pada server).
 */
function getRiwayatKunjunganByNoRm($conn, string $noRm): array
{
    $rows = [];
    $stmt = @mysqli_prepare($conn, 'CALL sp_riwayat_kunjungan_pasien(?)');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 's', $noRm);
        if (@mysqli_stmt_execute($stmt)) {
            $res = mysqli_stmt_get_result($stmt);
            if ($res) {
                $rows = mysqli_fetch_all($res, MYSQLI_ASSOC);
                mysqli_free_result($res);
            }
            while (mysqli_more_results($conn) && mysqli_next_result($conn)) {
                if ($extra = mysqli_store_result($conn)) {
                    mysqli_free_result($extra);
                }
            }
            mysqli_stmt_close($stmt);
            return $rows;
        }
        mysqli_stmt_close($stmt);
    }

    $stmtFallback = mysqli_prepare($conn, '
        SELECT p.NO_RM, p.NAMA_PASIEN, k.TANGGAL_KUNJUNGAN, k.KELUHAN, k.DIAGNOSIS, k.STATUS_KUNJUNGAN
        FROM PASIEN p
        JOIN KUNJUNGAN k ON p.NO_RM = k.NO_RM
        WHERE p.NO_RM = ?
        ORDER BY k.TANGGAL_KUNJUNGAN DESC
    ');
    if ($stmtFallback) {
        mysqli_stmt_bind_param($stmtFallback, 's', $noRm);
        mysqli_stmt_execute($stmtFallback);
        $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmtFallback), MYSQLI_ASSOC);
        mysqli_stmt_close($stmtFallback);
    }
    return $rows;
}

/**
 * Generator SVG Barcode 1D Code-128B dinamis berdasarkan Nomor Rekam Medis (NO_RM).
 */
function renderBarcodeCode128Svg(string $text): string
{
    static $patterns = [
        '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
        '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
        '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
        '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
        '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
        '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
        '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
        '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
        '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
        '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
        '114131','311141','411131','211412','211214','211232','2331112'
    ];

    $clean = preg_replace('/[^\x20-\x7E]/', '', trim($text)) ?: 'RM000';
    $codes = [104];
    $sum   = 104;

    for ($i = 0, $len = strlen($clean); $i < $len; $i++) {
        $val     = ord($clean[$i]) - 32;
        $codes[] = $val;
        $sum    += $val * ($i + 1);
    }
    $codes[] = $sum % 103;
    $codes[] = 106;

    $x     = 4.0;
    $rects = [];
    foreach ($codes as $idx) {
        $pat = $patterns[$idx] ?? '212222';
        for ($j = 0, $pLen = strlen($pat); $j < $pLen; $j++) {
            $w = (int) $pat[$j] * 1.45;
            if ($j % 2 === 0) {
                $rects[] = sprintf('<rect x="%.2f" y="2" width="%.2f" height="34" fill="#0f172a"/>', $x, $w);
            }
            $x += $w;
        }
    }

    return sprintf(
        '<svg width="132" height="38" viewBox="0 0 %.2f 38" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Barcode %s">%s</svg>',
        $x + 4,
        e($clean),
        implode('', $rects)
    );
}

/**
 * Validasi dan normalisasi input pasien untuk aksi tambah maupun edit.
 */
function validasiDataPasien(array $input): ?array
{
    $nik           = trim((string) ($input['nik'] ?? ''));
    $nama          = trim((string) ($input['nama_pasien'] ?? ''));
    $jenisKelamin  = (string) ($input['jenis_kelamin'] ?? '');
    $tanggalLahir  = (string) ($input['tanggal_lahir'] ?? '');
    $golonganDarah = (string) ($input['golongan_darah'] ?? '');
    $alamat        = trim((string) ($input['alamat'] ?? ''));
    $noBPJS        = trim((string) ($input['no_bpjs'] ?? ''));

    $tglValid = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalLahir) && checkdate(
        (int) substr($tanggalLahir, 5, 2),
        (int) substr($tanggalLahir, 8, 2),
        (int) substr($tanggalLahir, 0, 4)
    );

    if (
        !preg_match('/^[0-9]{16}$/', $nik) ||
        $nama === '' ||
        !in_array($jenisKelamin, ['L', 'P'], true) ||
        !$tglValid ||
        !in_array($golonganDarah, ['', 'A', 'B', 'AB', 'O'], true) ||
        ($noBPJS !== '' && !preg_match('/^[0-9]{13}$/', $noBPJS)) ||
        $alamat === ''
    ) {
        return null;
    }

    return [
        'nik'            => $nik,
        'nama_pasien'    => $nama,
        'jenis_kelamin'  => $jenisKelamin,
        'tanggal_lahir'  => $tanggalLahir,
        'golongan_darah' => $golonganDarah === '' ? null : $golonganDarah,
        'alamat'         => $alamat,
        'no_bpjs'        => $noBPJS === '' ? null : $noBPJS,
    ];
}

/**
 * Membuat nomor rekam medis otomatis (RM001, RM002, dst.).
 */
function buatNomorRM($conn): string
{
    $res  = mysqli_query($conn, "SELECT NO_RM FROM PASIEN WHERE NO_RM REGEXP '^RM[0-9]+$' ORDER BY CAST(SUBSTRING(NO_RM, 3) AS UNSIGNED) DESC LIMIT 1");
    $data = $res ? mysqli_fetch_assoc($res) : null;
    $no   = $data ? ((int) substr($data['NO_RM'], 2)) + 1 : 1;

    $stmt = mysqli_prepare($conn, 'SELECT 1 FROM PASIEN WHERE NO_RM = ? LIMIT 1');
    do {
        $noRM = 'RM' . str_pad((string) $no, 3, '0', STR_PAD_LEFT);
        mysqli_stmt_bind_param($stmt, 's', $noRM);
        mysqli_stmt_execute($stmt);
        $ada = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
        if ($ada) {
            $no++;
        }
    } while ($ada);
    mysqli_stmt_close($stmt);

    return $noRM;
}

// =========================================================================
// AJAX ENDPOINT: RIWAYAT KUNJUNGAN PASIEN (STORED PROCEDURE)
// =========================================================================
if (isset($_GET['ajax_riwayat']) && trim((string) $_GET['ajax_riwayat']) !== '') {
    header('Content-Type: application/json; charset=utf-8');
    $noRmReq = trim((string) $_GET['ajax_riwayat']);
    $riwayat = getRiwayatKunjunganByNoRm($conn, $noRmReq);
    echo json_encode(['ok' => true, 'data' => $riwayat]);
    exit;
}

// =========================================================================
// MODE CETAK REKAM MEDIS FISIK & KARTU PASIEN (1 LEMBAR A4 VIA HIDDEN IFRAME)
// =========================================================================
if (isset($_GET['cetak']) && trim((string) $_GET['cetak']) !== '') {
    $cetakRM   = trim((string) $_GET['cetak']);
    $stmtCetak = mysqli_prepare($conn, 'SELECT NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN, TANGGAL_LAHIR, GOLONGAN_DARAH, ALAMAT, NO_BPJS FROM PASIEN WHERE NO_RM = ? LIMIT 1');
    mysqli_stmt_bind_param($stmtCetak, 's', $cetakRM);
    mysqli_stmt_execute($stmtCetak);
    $pasienCetak = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCetak));
    mysqli_stmt_close($stmtCetak);

    if (!$pasienCetak) {
        http_response_code(404);
        exit('Data rekam medis pasien tidak ditemukan.');
    }

    $namaPetugas   = getNamaPetugasAktif();
    $tanggalCetak  = tanggalIndo(date('Y-m-d'));
    $waktuCetak    = date('H:i') . ' WITA';
    $jkTeks        = ($pasienCetak['JENIS_KELAMIN'] === 'L') ? 'Laki-laki' : 'Perempuan';
    $usiaTeks      = hitungUsia((string) $pasienCetak['TANGGAL_LAHIR']);
    $punyaBPJS     = trim((string) ($pasienCetak['NO_BPJS'] ?? '')) !== '';
    $statusJaminan = $punyaBPJS
        ? 'Peserta BPJS Kesehatan (No. Kartu: ' . $pasienCetak['NO_BPJS'] . ')'
        : 'Pasien Umum / Mandiri';
    $barcodeSvg    = renderBarcodeCode128Svg((string) $pasienCetak['NO_RM']);
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Rekam Medis A4 — <?= e($pasienCetak['NO_RM']) ?> (<?= e($pasienCetak['NAMA_PASIEN']) ?>)</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 15mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            padding: 0;
            background: #ffffff;
            color: #0f172a;
            font-family: "Times New Roman", Times, Georgia, serif;
            font-size: 11pt;
            line-height: 1.45;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .sans { font-family: Arial, Helvetica, sans-serif; }
        .mono { font-family: "Courier New", Courier, monospace; }

        .a4-sheet {
            width: 100%;
            height: 273mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
        }
        .kop-surat {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding-bottom: 10px;
            border-bottom: 3px double #0f172a;
        }
        .kop-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .kop-logo {
            width: 52px;
            height: 52px;
            border: 2px solid #0f766e;
            border-radius: 10px;
            background: #f0fdfa;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .kop-title {
            margin: 0;
            font-size: 15pt;
            font-weight: 700;
            letter-spacing: 0.4px;
            color: #0f172a;
            text-transform: uppercase;
        }
        .kop-sub {
            margin: 2px 0 0 0;
            font-size: 9pt;
            color: #334155;
        }
        .kop-meta {
            text-align: right;
            border: 1px solid #94a3b8;
            border-radius: 6px;
            padding: 6px 10px;
            background: #f8fafc;
            min-width: 175px;
        }
        .kop-meta-label {
            font-size: 7.5pt;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #475569;
            margin: 0;
        }
        .kop-meta-rm {
            font-size: 13pt;
            font-weight: 700;
            color: #0f766e;
            margin: 1px 0;
        }
        .kop-meta-tgl {
            font-size: 8pt;
            color: #334155;
            margin: 0;
        }
        .doc-heading {
            text-align: center;
            margin: 14px 0 12px 0;
        }
        .doc-heading h2 {
            margin: 0;
            font-size: 13pt;
            font-weight: 700;
            text-transform: uppercase;
            text-decoration: underline;
            letter-spacing: 0.6px;
        }
        .doc-heading p {
            margin: 3px 0 0 0;
            font-size: 9pt;
            color: #475569;
        }
        .kartu-wrapper {
            border: 1.5px dashed #64748b;
            border-radius: 8px;
            padding: 8px 10px;
            margin-bottom: 14px;
            background: #f8fafc;
        }
        .kartu-cut-hint {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 7.5pt;
            color: #475569;
            margin-bottom: 6px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .kartu-pasien {
            border: 1.5px solid #0f766e;
            border-radius: 8px;
            background: #ffffff;
            overflow: hidden;
        }
        .kartu-header {
            background: #0f766e;
            color: #ffffff;
            padding: 6px 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .kartu-header-title {
            font-size: 9.5pt;
            font-weight: 700;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }
        .kartu-header-badge {
            background: #ffffff;
            color: #0f766e;
            font-size: 8.5pt;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 4px;
        }
        .kartu-body {
            padding: 10px 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }
        .kartu-info {
            flex: 1;
            font-size: 9pt;
        }
        .kartu-info-table {
            width: 100%;
            border-collapse: collapse;
        }
        .kartu-info-table td {
            padding: 2px 4px;
            vertical-align: top;
        }
        .kartu-info-table td.lbl {
            width: 115px;
            color: #475569;
            font-weight: 600;
        }
        .kartu-info-table td.sep {
            width: 10px;
            color: #475569;
        }
        .kartu-barcode-box {
            text-align: center;
            border-left: 1px solid #e2e8f0;
            padding-left: 12px;
            min-width: 150px;
        }
        .kartu-barcode-title {
            font-size: 6.8pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #0f766e;
            margin-bottom: 3px;
        }
        .kartu-barcode-code {
            font-size: 10pt;
            font-weight: 700;
            letter-spacing: 1.5px;
            margin-top: 2px;
            color: #0f172a;
        }
        .kartu-barcode-note {
            font-size: 7pt;
            color: #64748b;
            margin-top: 2px;
        }
        .section-bar {
            background: #f1f5f9;
            border-left: 4px solid #0f766e;
            border-top: 1px solid #cbd5e1;
            border-right: 1px solid #cbd5e1;
            border-bottom: 1px solid #cbd5e1;
            padding: 6px 10px;
            font-size: 9.5pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #0f172a;
        }
        .table-identitas {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
            font-size: 10pt;
        }
        .table-identitas td {
            border: 1px solid #cbd5e1;
            padding: 7px 10px;
            vertical-align: top;
        }
        .table-identitas td.field-label {
            width: 24%;
            background: #f8fafc;
            font-weight: 700;
            color: #334155;
        }
        .table-identitas td.field-val {
            width: 26%;
            color: #0f172a;
        }
        .box-keterangan {
            border: 1px solid #cbd5e1;
            border-top: none;
            padding: 10px 12px;
            font-size: 9.5pt;
            color: #1e293b;
            background: #ffffff;
            margin-bottom: 14px;
        }
        .box-keterangan ul {
            margin: 4px 0 0 18px;
            padding: 0;
        }
        .box-keterangan li {
            margin-bottom: 3px;
        }
        .closing-note {
            font-size: 9.5pt;
            color: #1e293b;
            margin: 4px 0 14px 0;
            text-align: justify;
        }
        .ttd-grid {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 24px;
        }
        .ttd-box {
            width: 46%;
            font-size: 9.5pt;
            text-align: center;
        }
        .ttd-role {
            font-weight: 700;
            margin: 2px 0 0 0;
            color: #0f172a;
        }
        .ttd-space {
            height: 62px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .stempel-verified {
            border: 1.5px solid #0f766e;
            color: #0f766e;
            border-radius: 6px;
            padding: 3px 10px;
            font-size: 7.5pt;
            font-weight: 700;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            opacity: 0.85;
            transform: rotate(-3deg);
        }
        .ttd-name {
            font-weight: 700;
            text-decoration: underline;
            margin: 0;
            color: #0f172a;
        }
        .ttd-sub {
            font-size: 8pt;
            color: #475569;
            margin: 2px 0 0 0;
        }
        .footer-doc {
            margin-top: 14px;
            padding-top: 8px;
            border-top: 1px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            font-size: 7.5pt;
            color: #64748b;
        }
    </style>
</head>
<body>
    <div class="a4-sheet">
        <div>
            <header class="kop-surat">
                <div class="kop-brand">
                    <div class="kop-logo">
                        <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 2v20M2 12h20"/>
                            <rect x="4" y="4" width="16" height="16" rx="3" stroke-width="1.6"/>
                        </svg>
                    </div>
                    <div>
                        <h1 class="kop-title sans">Klinik Pratama Rawat Jalan</h1>
                        <p class="kop-sub sans">Unit Rekam Medis &amp; Pendaftaran Pasien Terpadu</p>
                        <p class="kop-sub sans">Pelayanan Poli Umum, Pemeriksaan Dokter &amp; Instalasi Farmasi</p>
                    </div>
                </div>
                <div class="kop-meta sans">
                    <p class="kop-meta-label">Nomor Rekam Medis</p>
                    <p class="kop-meta-rm mono"><?= e($pasienCetak['NO_RM']) ?></p>
                    <p class="kop-meta-tgl">Cetak: <?= e($tanggalCetak) ?></p>
                </div>
            </header>

            <div class="doc-heading sans">
                <h2>Surat Identitas &amp; Kartu Rekam Medis Pasien</h2>
                <p>Dokumen Resmi Pendaftaran Pasien &amp; Identitas Rekam Medis Rawat Jalan (Format A4)</p>
            </div>

            <div class="kartu-wrapper sans">
                <div class="kartu-cut-hint">
                    <span>&#9986; Potongan Kartu Identitas Berobat Pasien (Simpan / Lampirkan pada Map RM)</span>
                    <span>Status: <strong><?= $punyaBPJS ? 'BPJS' : 'UMUM' ?></strong></span>
                </div>
                <div class="kartu-pasien">
                    <div class="kartu-header">
                        <span class="kartu-header-title">Kartu Berobat &amp; Identitas Pasien</span>
                        <span class="kartu-header-badge mono">NO. RM: <?= e($pasienCetak['NO_RM']) ?></span>
                    </div>
                    <div class="kartu-body">
                        <div class="kartu-info">
                            <table class="kartu-info-table">
                                <tr>
                                    <td class="lbl">Nama Pasien</td>
                                    <td class="sep">:</td>
                                    <td><strong><?= e(strtoupper($pasienCetak['NAMA_PASIEN'])) ?></strong></td>
                                </tr>
                                <tr>
                                    <td class="lbl">NIK</td>
                                    <td class="sep">:</td>
                                    <td class="mono"><?= e($pasienCetak['NIK']) ?></td>
                                </tr>
                                <tr>
                                    <td class="lbl">Tgl. Lahir / JK</td>
                                    <td class="sep">:</td>
                                    <td><?= e(tanggalIndo((string) $pasienCetak['TANGGAL_LAHIR'])) ?> (<?= e($jkTeks) ?>)</td>
                                </tr>
                                <tr>
                                    <td class="lbl">Gol. Darah / BPJS</td>
                                    <td class="sep">:</td>
                                    <td>Gol. <?= e($pasienCetak['GOLONGAN_DARAH'] ?: '-') ?> &bull; <?= e($punyaBPJS ? 'BPJS: ' . $pasienCetak['NO_BPJS'] : 'Pasien Umum') ?></td>
                                </tr>
                                <tr>
                                    <td class="lbl">Alamat</td>
                                    <td class="sep">:</td>
                                    <td><?= e($pasienCetak['ALAMAT']) ?></td>
                                </tr>
                            </table>
                        </div>
                        <div class="kartu-barcode-box">
                            <div class="kartu-barcode-title">Barcode ID Rekam Medis</div>
                            <?= $barcodeSvg ?>
                            <div class="kartu-barcode-code mono"><?= e($pasienCetak['NO_RM']) ?></div>
                            <div class="kartu-barcode-note">Tunjukkan saat pendaftaran</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="section-bar sans">I. Data Induk Identitas Pasien</div>
            <table class="table-identitas">
                <tr>
                    <td class="field-label sans">Nomor Rekam Medis</td>
                    <td class="field-val mono"><strong><?= e($pasienCetak['NO_RM']) ?></strong></td>
                    <td class="field-label sans">Jenis Kelamin</td>
                    <td class="field-val"><?= e($jkTeks) ?></td>
                </tr>
                <tr>
                    <td class="field-label sans">NIK (KTP / KK)</td>
                    <td class="field-val mono"><?= e($pasienCetak['NIK']) ?></td>
                    <td class="field-label sans">Tanggal Lahir</td>
                    <td class="field-val"><?= e(tanggalIndo((string) $pasienCetak['TANGGAL_LAHIR'])) ?></td>
                </tr>
                <tr>
                    <td class="field-label sans">Nama Lengkap Pasien</td>
                    <td class="field-val"><strong><?= e($pasienCetak['NAMA_PASIEN']) ?></strong></td>
                    <td class="field-label sans">Usia Terdaftar</td>
                    <td class="field-val"><?= e($usiaTeks) ?></td>
                </tr>
                <tr>
                    <td class="field-label sans">Golongan Darah</td>
                    <td class="field-val"><?= e($pasienCetak['GOLONGAN_DARAH'] ?: 'Belum Diketahui') ?></td>
                    <td class="field-label sans">Jaminan / No. BPJS</td>
                    <td class="field-val"><?= e($statusJaminan) ?></td>
                </tr>
                <tr>
                    <td class="field-label sans">Alamat Domisili</td>
                    <td colspan="3" class="field-val"><?= e($pasienCetak['ALAMAT']) ?></td>
                </tr>
            </table>

            <div class="section-bar sans">II. Ketentuan Penggunaan Dokumen &amp; Kartu Rekam Medis</div>
            <div class="box-keterangan sans">
                <strong>Catatan Unit Pendaftaran &amp; Rekam Medis:</strong>
                <ul>
                    <li>Nomor Rekam Medis (<strong><?= e($pasienCetak['NO_RM']) ?></strong>) bersifat permanen dan digunakan sebagai identitas tunggal seluruh riwayat pelayanan medis pasien di klinik.</li>
                    <li>Pasien wajib membawa kartu identitas berobat atau menunjukkan Nomor Rekam Medis setiap kali melakukan pendaftaran antrean poliklinik.</li>
                    <li>Seluruh data identitas pasien di atas telah diverifikasi sesuai kartu identitas resmi yang diserahkan pada saat pendaftaran.</li>
                </ul>
            </div>
        </div>

        <div>
            <p class="closing-note">
                Demikian surat identitas dan kartu rekam medis pasien ini diterbitkan secara resmi berdasarkan data pendaftaran pasien klinik untuk dipergunakan sebagaimana mestinya dalam pelayanan kesehatan.
            </p>

            <div class="ttd-grid sans">
                <div class="ttd-box">
                    <p style="margin:0;">Mengetahui / Tanda Tangan,</p>
                    <p class="ttd-role">Pasien / Keluarga Pasien</p>
                    <div class="ttd-space"></div>
                    <p class="ttd-name"><?= e($pasienCetak['NAMA_PASIEN']) ?></p>
                    <p class="ttd-sub">No. RM: <?= e($pasienCetak['NO_RM']) ?></p>
                </div>

                <div class="ttd-box">
                    <p style="margin:0;">Diterbitkan pada: <?= e($tanggalCetak) ?></p>
                    <p class="ttd-role">Petugas Data Pasien</p>
                    <div class="ttd-space">
                        <span class="stempel-verified">Terverifikasi Sistem Klinik</span>
                    </div>
                    <p class="ttd-name"><?= e($namaPetugas) ?></p>
                    <p class="ttd-sub">Unit Pendaftaran &amp; Rekam Medis</p>
                </div>
            </div>

            <footer class="footer-doc sans">
                <span>Dokumen Rekam Medis Fisik (Rahasia Medis) — <?= e($pasienCetak['NO_RM']) ?></span>
                <span>Dicetak pada <?= e($tanggalCetak) ?> pukul <?= e($waktuCetak) ?></span>
            </footer>
        </div>
    </div>
    <script>
        if (window.self === window.top) {
            window.addEventListener('load', () => window.print());
        }
    </script>
</body>
</html>
<?php
    exit;
}

// =========================================================================
// MODE HALAMAN UTAMA DATA PASIEN
// =========================================================================
if (empty($_SESSION['csrf_pasien'])) {
    $_SESSION['csrf_pasien'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $aksi  = $_POST['aksi'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['csrf_pasien'], $token)) {
        flashPasien('error', 'Permintaan tidak valid.');
        redirect('pasien.php');
    }

    if ($aksi === 'tambah' || $aksi === 'edit') {
        $valid = validasiDataPasien($_POST);
        if ($valid === null) {
            flashPasien('error', 'Periksa kembali data pasien. NIK wajib 16 digit dan No. BPJS wajib 13 digit (jika diisi).');
            redirect('pasien.php');
        }

        if ($aksi === 'tambah') {
            $noRM = buatNomorRM($conn);
            $stmt = mysqli_prepare($conn, '
                INSERT INTO PASIEN (NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN, TANGGAL_LAHIR, GOLONGAN_DARAH, ALAMAT, NO_BPJS)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ');
            if ($stmt) {
                mysqli_stmt_bind_param(
                    $stmt,
                    'ssssssss',
                    $noRM,
                    $valid['nik'],
                    $valid['nama_pasien'],
                    $valid['jenis_kelamin'],
                    $valid['tanggal_lahir'],
                    $valid['golongan_darah'],
                    $valid['alamat'],
                    $valid['no_bpjs']
                );
                if (mysqli_stmt_execute($stmt)) {
                    flashPasien('success', "Pasien berhasil ditambahkan dengan No. RM {$noRM}.");
                } else {
                    flashPasien('error', 'Gagal menambahkan pasien. NIK atau nomor BPJS mungkin sudah terdaftar.');
                }
                mysqli_stmt_close($stmt);
            } else {
                flashPasien('error', 'Gagal menyiapkan penyimpanan pasien.');
            }
        } else {
            $noRM = trim((string) ($_POST['no_rm'] ?? ''));
            if ($noRM === '') {
                flashPasien('error', 'Nomor Rekam Medis tidak valid.');
                redirect('pasien.php');
            }
            $stmt = mysqli_prepare($conn, '
                UPDATE PASIEN
                SET NIK = ?, NAMA_PASIEN = ?, JENIS_KELAMIN = ?, TANGGAL_LAHIR = ?, GOLONGAN_DARAH = ?, ALAMAT = ?, NO_BPJS = ?
                WHERE NO_RM = ?
            ');
            if ($stmt) {
                mysqli_stmt_bind_param(
                    $stmt,
                    'ssssssss',
                    $valid['nik'],
                    $valid['nama_pasien'],
                    $valid['jenis_kelamin'],
                    $valid['tanggal_lahir'],
                    $valid['golongan_darah'],
                    $valid['alamat'],
                    $valid['no_bpjs'],
                    $noRM
                );
                if (mysqli_stmt_execute($stmt)) {
                    flashPasien('success', 'Data pasien berhasil diperbarui.');
                } else {
                    flashPasien('error', 'Gagal memperbarui pasien. NIK atau nomor BPJS mungkin sudah digunakan.');
                }
                mysqli_stmt_close($stmt);
            } else {
                flashPasien('error', 'Gagal menyiapkan perubahan pasien.');
            }
        }
        redirect('pasien.php');
    }

    if ($aksi === 'hapus') {
        $noRM = trim((string) ($_POST['no_rm'] ?? ''));
        $stmt = mysqli_prepare($conn, 'DELETE FROM PASIEN WHERE NO_RM = ?');
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 's', $noRM);
            if (mysqli_stmt_execute($stmt)) {
                flashPasien(
                    mysqli_stmt_affected_rows($stmt) > 0 ? 'success' : 'error',
                    mysqli_stmt_affected_rows($stmt) > 0 ? 'Data pasien berhasil dihapus.' : 'Data pasien tidak ditemukan.'
                );
            } else {
                flashPasien('error', 'Pasien tidak dapat dihapus karena masih memiliki data kunjungan atau antrean terkait.');
            }
            mysqli_stmt_close($stmt);
        } else {
            flashPasien('error', 'Gagal menyiapkan penghapusan pasien.');
        }
        redirect('pasien.php');
    }

    flashPasien('error', 'Aksi tidak dikenali.');
    redirect('pasien.php');
}

// Pencarian & daftar pasien
$keyword = trim((string) ($_GET['cari'] ?? ''));
$sql     = 'SELECT NO_RM, NIK, NAMA_PASIEN, JENIS_KELAMIN, TANGGAL_LAHIR, GOLONGAN_DARAH, ALAMAT, NO_BPJS FROM PASIEN';

if ($keyword !== '') {
    $sql .= ' WHERE NO_RM LIKE ? OR NIK LIKE ? OR NAMA_PASIEN LIKE ?';
}
$sql .= ' ORDER BY NO_RM DESC';

$stmtPasien = mysqli_prepare($conn, $sql);
if ($keyword !== '') {
    $cari = "%{$keyword}%";
    mysqli_stmt_bind_param($stmtPasien, 'sss', $cari, $cari, $cari);
}
mysqli_stmt_execute($stmtPasien);
$daftarPasien = mysqli_fetch_all(mysqli_stmt_get_result($stmtPasien), MYSQLI_ASSOC);
mysqli_stmt_close($stmtPasien);

$dataStatistik = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT COUNT(*) AS total, SUM(JENIS_KELAMIN = 'L') AS laki, SUM(JENIS_KELAMIN = 'P') AS perempuan
    FROM PASIEN
"));

$flash = $_SESSION['flash_pasien'] ?? null;
unset($_SESSION['flash_pasien']);

$page_title = 'Data Pasien';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="w-full min-h-screen md:ml-20 md:mr-8 mt-8 p-5 md:p-8">

    <!-- Judul -->
    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="text-sm text-slate-500">Manajemen Klinik</p>
            <h1 class="text-2xl font-bold text-slate-800">Data Pasien</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kelola data pendaftaran, informasi pasien klinik, serta cetak kartu &amp; lembar rekam medis A4.
            </p>
        </div>

        <button type="button" onclick="bukaTambah()"
            class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">
            + Tambah Pasien
        </button>
    </div>

    <!-- Notifikasi -->
    <?php if ($flash): ?>
        <div class="mb-5 rounded-lg p-4 text-sm font-medium <?= $flash['type'] === 'success' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700' ?>">
            <?= e($flash['message']) ?>
        </div>
    <?php endif; ?>

    <!-- Statistik -->
    <div class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Total Pasien</p>
            <h2 class="mt-2 text-3xl font-bold text-slate-800"><?= e($dataStatistik['total'] ?? 0) ?></h2>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Pasien Laki-laki</p>
            <h2 class="mt-2 text-3xl font-bold text-blue-600"><?= e($dataStatistik['laki'] ?? 0) ?></h2>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Pasien Perempuan</p>
            <h2 class="mt-2 text-3xl font-bold text-pink-500"><?= e($dataStatistik['perempuan'] ?? 0) ?></h2>
        </div>
    </div>

    <!-- Tabel Pasien -->
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-3 border-b border-slate-200 p-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-lg font-bold text-slate-800">Daftar Pasien</h2>
                <p class="text-sm text-slate-500">Data seluruh pasien yang terdaftar.</p>
            </div>

            <form method="GET" class="flex gap-2">
                <input type="text" name="cari" value="<?= e($keyword) ?>" placeholder="Cari No. RM, NIK, nama..."
                    class="w-full rounded-lg border border-slate-300 px-4 py-2 text-sm outline-none focus:border-blue-500 sm:w-64">
                <button type="submit" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700">
                    Cari
                </button>
                <?php if ($keyword !== ''): ?>
                    <a href="pasien.php" class="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-600">Reset</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="px-5 py-4">No.</th>
                        <th class="px-5 py-4">No. RM</th>
                        <th class="px-5 py-4">NIK</th>
                        <th class="px-5 py-4">Nama Pasien</th>
                        <th class="px-5 py-4">Jenis Kelamin</th>
                        <th class="px-5 py-4">Tanggal Lahir</th>
                        <th class="px-5 py-4">Golongan Darah</th>
                        <th class="px-5 py-4">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <?php if (!empty($daftarPasien)): ?>
                        <?php foreach ($daftarPasien as $idx => $row): ?>
                            <tr class="hover:bg-slate-50" data-pasien="<?= e(json_encode($row, JSON_UNESCAPED_UNICODE)) ?>">
                                <td class="px-5 py-4 text-slate-500"><?= $idx + 1 ?></td>
                                <td class="px-5 py-4 font-semibold text-slate-800"><?= e($row['NO_RM']) ?></td>
                                <td class="px-5 py-4 text-slate-600"><?= e($row['NIK']) ?></td>
                                <td class="px-5 py-4 font-medium text-slate-800"><?= e($row['NAMA_PASIEN']) ?></td>
                                <td class="px-5 py-4"><?= $row['JENIS_KELAMIN'] === 'L' ? 'Laki-laki' : 'Perempuan' ?></td>
                                <td class="px-5 py-4 text-slate-600"><?= date('d-m-Y', strtotime($row['TANGGAL_LAHIR'])) ?></td>
                                <td class="px-5 py-4 text-slate-600"><?= e($row['GOLONGAN_DARAH'] ?: '-') ?></td>
                                <td class="px-5 py-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <button type="button" onclick="lihatDetail(this)"
                                            class="rounded-lg bg-slate-100 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-200">
                                            Detail
                                        </button>

                                        <button type="button" onclick="cetakRekamMedis('<?= e($row['NO_RM']) ?>', this)"
                                            title="Cetak Kartu &amp; Rekam Medis Fisik (A4)"
                                            class="inline-flex items-center gap-1.5 rounded-lg border border-teal-200 bg-teal-50 px-3 py-2 text-xs font-semibold text-teal-800 hover:bg-teal-100">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24"
                                                fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <polyline points="6 9 6 2 18 2 18 9"/>
                                                <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/>
                                                <rect x="6" y="14" width="12" height="8"/>
                                            </svg>
                                            <span>Cetak RM</span>
                                        </button>

                                        <button type="button" onclick="bukaEdit(this)" title="Edit Pasien" aria-label="Edit Pasien"
                                            class="rounded-lg bg-blue-100 p-2 text-blue-700 hover:bg-blue-200">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24"
                                                fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M12 20h9"/>
                                                <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/>
                                            </svg>
                                        </button>

                                        <button type="button" onclick="bukaHapus(this)" title="Hapus Pasien" aria-label="Hapus Pasien"
                                            class="rounded-lg bg-red-100 p-2 text-red-700 hover:bg-red-200">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24"
                                                fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M3 6h18"/>
                                                <path d="M8 6V4h8v2"/>
                                                <path d="m19 6-1 14H6L5 6"/>
                                                <path d="M10 11v5"/>
                                                <path d="M14 11v5"/>
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" class="px-5 py-10 text-center text-slate-500">
                                Data pasien tidak ditemukan.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</main>

<!-- IFRAME TERSEMBUNYI UNTUK PRINT A4 TANPA MENINGGALKAN HALAMAN SISTEM -->
<iframe id="frameCetakRM" title="Cetak Rekam Medis A4"
    style="position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;"></iframe>

<!-- MODAL FORM PASIEN (TAMBAH & EDIT TERPADU) -->
<div id="modalFormPasien" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
    <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white shadow-xl">
        <div class="flex items-center justify-between border-b p-5">
            <h2 id="form_modal_title" class="text-lg font-bold text-slate-800">Tambah Pasien</h2>
            <button type="button" onclick="tutupModal('modalFormPasien')" class="text-2xl text-slate-400">&times;</button>
        </div>

        <form method="POST" id="formPasien" class="space-y-4 p-5">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pasien']) ?>">
            <input type="hidden" name="aksi" id="form_aksi" value="tambah">

            <div id="form_info_rm" class="rounded-lg bg-blue-50 p-3 text-sm text-blue-700">
                Nomor rekam medis akan dibuat otomatis oleh sistem.
            </div>

            <div id="form_wrap_rm" class="hidden">
                <label class="mb-1 block text-sm font-medium">Nomor Rekam Medis</label>
                <input type="text" id="form_rm" name="no_rm" readonly
                    class="w-full rounded-lg border bg-slate-100 px-4 py-2 font-mono font-semibold text-slate-700">
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">NIK</label>
                <input type="text" id="form_nik" name="nik" maxlength="16" pattern="[0-9]{16}" inputmode="numeric" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2">
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">Nama Pasien</label>
                <input type="text" id="form_nama" name="nama_pasien" maxlength="100" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2">
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">Jenis Kelamin</label>
                    <select id="form_jk" name="jenis_kelamin" required class="w-full rounded-lg border border-slate-300 px-4 py-2">
                        <option value="">Pilih jenis kelamin</option>
                        <option value="L">Laki-laki</option>
                        <option value="P">Perempuan</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Tanggal Lahir</label>
                    <input type="date" id="form_tanggal" name="tanggal_lahir" required
                        class="w-full rounded-lg border border-slate-300 px-4 py-2">
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">Golongan Darah</label>
                    <select id="form_darah" name="golongan_darah" class="w-full rounded-lg border border-slate-300 px-4 py-2">
                        <option value="">Belum diketahui</option>
                        <option value="A">A</option>
                        <option value="B">B</option>
                        <option value="AB">AB</option>
                        <option value="O">O</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Nomor BPJS</label>
                    <input type="text" id="form_bpjs" name="no_bpjs" maxlength="13" pattern="[0-9]{13}" inputmode="numeric"
                        placeholder="Opsional (13 digit)" class="w-full rounded-lg border border-slate-300 px-4 py-2">
                </div>
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium">Alamat</label>
                <textarea id="form_alamat" name="alamat" maxlength="255" rows="3" required
                    class="w-full rounded-lg border border-slate-300 px-4 py-2"></textarea>
            </div>

            <div class="flex justify-end gap-2 border-t pt-4">
                <button type="button" onclick="tutupModal('modalFormPasien')" class="rounded-lg border px-4 py-2 text-sm">Batal</button>
                <button type="submit" id="form_btn_submit"
                    class="rounded-lg bg-blue-600 px-5 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                    Simpan Pasien
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL DETAIL + RIWAYAT KUNJUNGAN (STORED PROCEDURE sp_riwayat_kunjungan_pasien) -->
<div id="modalDetail" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
    <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white shadow-xl">
        <div class="flex items-center justify-between border-b p-5">
            <h2 class="text-lg font-bold text-slate-800">Detail &amp; Riwayat Rekam Medis Pasien</h2>
            <button type="button" onclick="tutupModal('modalDetail')" class="text-2xl text-slate-400">&times;</button>
        </div>

        <div class="space-y-4 p-5">
            <div class="rounded-lg bg-blue-50 p-4">
                <p class="text-xs text-blue-600">Nomor Rekam Medis</p>
                <h3 id="detail_rm" class="mt-1 text-xl font-bold text-blue-800"></h3>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <p class="text-xs text-slate-500">NIK</p>
                    <p id="detail_nik" class="mt-1 break-all font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Nama Pasien</p>
                    <p id="detail_nama" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Jenis Kelamin</p>
                    <p id="detail_jk" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Tanggal Lahir</p>
                    <p id="detail_tanggal" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Golongan Darah</p>
                    <p id="detail_darah" class="mt-1 font-medium"></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Nomor BPJS</p>
                    <p id="detail_bpjs" class="mt-1 font-medium"></p>
                </div>
            </div>

            <div>
                <p class="text-xs text-slate-500">Alamat</p>
                <p id="detail_alamat" class="mt-1 font-medium"></p>
            </div>

            <!-- RIWAYAT KUNJUNGAN PASIEN (CALL sp_riwayat_kunjungan_pasien) -->
            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5">
                <div class="mb-2 flex items-center justify-between">
                    <p class="text-xs font-bold uppercase tracking-wider text-slate-700">Riwayat Kunjungan &amp; Diagnosis</p>
                    <span class="font-mono text-[10px] text-teal-700">sp_riwayat_kunjungan_pasien</span>
                </div>
                <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                    <table class="w-full text-left text-xs">
                        <thead class="border-b border-slate-200 bg-slate-100 text-slate-600">
                            <tr>
                                <th class="px-3 py-2">Tanggal</th>
                                <th class="px-3 py-2">Keluhan</th>
                                <th class="px-3 py-2">Diagnosis</th>
                                <th class="px-3 py-2 text-center">Status</th>
                            </tr>
                        </thead>
                        <tbody id="detail_riwayat_tbody" class="divide-y divide-slate-100">
                            <tr><td colspan="4" class="px-3 py-3 text-center text-slate-400">Memuat riwayat kunjungan...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="flex flex-wrap justify-end gap-2 border-t pt-4">
                <button type="button" id="detail_cetak_btn"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="6 9 6 2 18 2 18 9"/>
                        <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/>
                        <rect x="6" y="14" width="12" height="8"/>
                    </svg>
                    <span>Cetak Rekam Medis (A4)</span>
                </button>
                <button type="button" onclick="tutupModal('modalDetail')"
                    class="rounded-lg bg-slate-800 px-5 py-2 text-sm font-semibold text-white hover:bg-slate-700">
                    Tutup
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL HAPUS -->
<div id="modalHapus" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl">
        <div class="mb-4 flex items-center justify-between">
            <h2 class="text-lg font-bold text-red-600">Hapus Pasien</h2>
            <button type="button" onclick="tutupModal('modalHapus')" class="text-2xl text-slate-400">&times;</button>
        </div>

        <p class="text-sm text-slate-600">Apakah kamu yakin ingin menghapus data pasien:</p>
        <p id="hapus_nama" class="my-3 font-bold text-slate-800"></p>
        <p class="mb-5 text-xs text-red-500">
            Pasien yang masih memiliki data kunjungan atau antrean terkait tidak dapat dihapus.
        </p>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pasien']) ?>">
            <input type="hidden" name="aksi" value="hapus">
            <input type="hidden" id="hapus_rm" name="no_rm">

            <div class="flex justify-end gap-2">
                <button type="button" onclick="tutupModal('modalHapus')" class="rounded-lg border px-4 py-2 text-sm">Batal</button>
                <button type="submit" class="rounded-lg bg-red-600 px-5 py-2 text-sm font-semibold text-white hover:bg-red-700">
                    Ya, Hapus
                </button>
            </div>
        </form>
    </div>
</div>

<script>
const escapeHtml = (str) => String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const bukaModal = (id) => {
    const el = document.getElementById(id);
    if (el) {
        el.classList.remove('hidden');
        el.classList.add('flex');
    }
};

const tutupModal = (id) => {
    const el = document.getElementById(id);
    if (el) {
        el.classList.add('hidden');
        el.classList.remove('flex');
    }
};

const getPasienDariBaris = (btn) => {
    const raw = btn.closest('tr')?.dataset.pasien;
    return raw ? JSON.parse(raw) : null;
};

function cetakRekamMedis(noRm, btn = null) {
    if (!noRm) return;
    const frame   = document.getElementById('frameCetakRM');
    const spanTxt = btn?.querySelector('span');
    const teksAsli = spanTxt ? spanTxt.textContent : '';

    const jalankanPrint = () => {
        if (btn && spanTxt) {
            spanTxt.textContent = teksAsli;
            btn.disabled = false;
        }
        frame.contentWindow?.focus();
        frame.contentWindow?.print();
    };

    if (frame.dataset.loadedRm === noRm) {
        jalankanPrint();
        return;
    }

    if (btn && spanTxt) {
        btn.disabled = true;
        spanTxt.textContent = 'Menyiapkan...';
    }

    frame.onload = () => {
        frame.dataset.loadedRm = noRm;
        jalankanPrint();
    };
    frame.src = 'pasien.php?cetak=' + encodeURIComponent(noRm);
}

function bukaTambah() {
    document.getElementById('formPasien').reset();
    document.getElementById('form_aksi').value = 'tambah';
    document.getElementById('form_rm').value = '';
    document.getElementById('form_modal_title').textContent = 'Tambah Pasien';
    document.getElementById('form_btn_submit').textContent = 'Simpan Pasien';
    document.getElementById('form_info_rm').classList.remove('hidden');
    document.getElementById('form_wrap_rm').classList.add('hidden');
    bukaModal('modalFormPasien');
}

function bukaEdit(btn) {
    const data = getPasienDariBaris(btn);
    if (!data) return;

    document.getElementById('form_aksi').value = 'edit';
    document.getElementById('form_modal_title').textContent = 'Edit Data Pasien';
    document.getElementById('form_btn_submit').textContent = 'Simpan Perubahan';
    document.getElementById('form_info_rm').classList.add('hidden');
    document.getElementById('form_wrap_rm').classList.remove('hidden');

    document.getElementById('form_rm').value      = data.NO_RM || '';
    document.getElementById('form_nik').value     = data.NIK || '';
    document.getElementById('form_nama').value    = data.NAMA_PASIEN || '';
    document.getElementById('form_jk').value      = data.JENIS_KELAMIN || '';
    document.getElementById('form_tanggal').value = data.TANGGAL_LAHIR || '';
    document.getElementById('form_darah').value   = data.GOLONGAN_DARAH || '';
    document.getElementById('form_bpjs').value    = data.NO_BPJS || '';
    document.getElementById('form_alamat').value  = data.ALAMAT || '';

    bukaModal('modalFormPasien');
}

function lihatDetail(btn) {
    const data = getPasienDariBaris(btn);
    if (!data) return;

    document.getElementById('detail_rm').textContent      = data.NO_RM;
    document.getElementById('detail_nik').textContent     = data.NIK;
    document.getElementById('detail_nama').textContent    = data.NAMA_PASIEN;
    document.getElementById('detail_jk').textContent      = data.JENIS_KELAMIN === 'L' ? 'Laki-laki' : 'Perempuan';
    document.getElementById('detail_tanggal').textContent = new Date(data.TANGGAL_LAHIR + 'T00:00:00').toLocaleDateString('id-ID');
    document.getElementById('detail_darah').textContent   = data.GOLONGAN_DARAH || '-';
    document.getElementById('detail_bpjs').textContent    = data.NO_BPJS || '-';
    document.getElementById('detail_alamat').textContent  = data.ALAMAT;

    const btnCetak = document.getElementById('detail_cetak_btn');
    btnCetak.onclick = () => cetakRekamMedis(data.NO_RM, btnCetak);

    const tbodyRiwayat = document.getElementById('detail_riwayat_tbody');
    tbodyRiwayat.innerHTML = '<tr><td colspan="4" class="px-3 py-3 text-center text-slate-400">Memuat riwayat kunjungan...</td></tr>';

    fetch('pasien.php?ajax_riwayat=' + encodeURIComponent(data.NO_RM))
        .then(res => res.json())
        .then(json => {
            const list = Array.isArray(json.data) ? json.data : [];
            if (list.length === 0) {
                tbodyRiwayat.innerHTML = '<tr><td colspan="4" class="px-3 py-3 text-center text-slate-400">Belum ada riwayat kunjungan tercatat.</td></tr>';
                return;
            }
            tbodyRiwayat.innerHTML = list.map(item => `
                <tr>
                    <td class="whitespace-nowrap px-3 py-2 font-mono text-slate-700">${escapeHtml(item.TANGGAL_KUNJUNGAN || '-')}</td>
                    <td class="px-3 py-2 text-slate-600">${escapeHtml(item.KELUHAN || '-')}</td>
                    <td class="px-3 py-2 font-medium text-slate-900">${escapeHtml(item.DIAGNOSIS || 'Belum diisi')}</td>
                    <td class="whitespace-nowrap px-3 py-2 text-center">
                        <span class="rounded-full bg-teal-50 px-2 py-0.5 text-[11px] font-semibold text-teal-800">${escapeHtml(item.STATUS_KUNJUNGAN || '-')}</span>
                    </td>
                </tr>
            `).join('');
        })
        .catch(() => {
            tbodyRiwayat.innerHTML = '<tr><td colspan="4" class="px-3 py-3 text-center text-rose-500">Gagal memuat riwayat kunjungan.</td></tr>';
        });

    bukaModal('modalDetail');
}

function bukaHapus(btn) {
    const data = getPasienDariBaris(btn);
    if (!data) return;

    document.getElementById('hapus_rm').value = data.NO_RM;
    document.getElementById('hapus_nama').textContent = `${data.NAMA_PASIEN} (${data.NO_RM})`;
    bukaModal('modalHapus');
}

document.querySelectorAll('[id^="modal"]').forEach(modal => {
    modal.addEventListener('click', (e) => {
        if (e.target === modal) tutupModal(modal.id);
    });
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        document.querySelectorAll('[id^="modal"]').forEach(modal => tutupModal(modal.id));
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>