<?php
session_start();
require_once __DIR__ . '/../includes/auth.php';
require_login();

$page_title = 'Pembayaran';
$_SESSION['csrf_pembayaran'] ??= bin2hex(random_bytes(32));

function rp($n) {
    return 'Rp ' . number_format((float)$n, 0, ',', '.');
}

$pesan = '';
$tipe = '';

/* SIMPAN PEMBAYARAN */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_pembayaran'])) {
    $id = (int)($_POST['id_kunjungan'] ?? 0);
    $token = $_POST['csrf_token'] ?? '';
    $metode = $_POST['metode_bayar'] ?? '';

    if (!$id || !hash_equals($_SESSION['csrf_pembayaran'], $token)) {
        $pesan = 'Data pembayaran tidak valid.';
        $tipe = 'error';
    } else {
        mysqli_begin_transaction($conn);

        try {
            $sql = "SELECT k.JENIS_PEMBAYARAN,d.BIAYA_JASA,
                COALESCE((SELECT SUM(rd.JUMLAH*o.HARGA)
                FROM RESEP r JOIN RESEP_DETAIL rd ON rd.ID_RESEP=r.ID_RESEP
                JOIN OBAT o ON o.ID_OBAT=rd.ID_OBAT
                WHERE r.ID_KUNJUNGAN=k.ID_KUNJUNGAN),0) AS OBAT
                FROM KUNJUNGAN k JOIN DOKTER d ON d.ID_DOKTER=k.ID_DOKTER
                WHERE k.ID_KUNJUNGAN=? FOR UPDATE";

            $s = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param($s, 'i', $id);
            mysqli_stmt_execute($s);
            $k = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
            mysqli_stmt_close($s);

            if (!$k) throw new Exception('Kunjungan tidak ditemukan.');

            $bpjs = strtoupper($k['JENIS_PEMBAYARAN']) === 'BPJS';
            if (!$bpjs && !in_array($metode, ['Tunai','Transfer'], true))
                throw new Exception('Metode pembayaran tidak valid.');

            $s = mysqli_prepare($conn, "SELECT 1 FROM PEMBAYARAN WHERE ID_KUNJUNGAN=?");
            mysqli_stmt_bind_param($s, 'i', $id);
            mysqli_stmt_execute($s);
            $sudah = mysqli_num_rows(mysqli_stmt_get_result($s)) > 0;
            mysqli_stmt_close($s);

            if ($sudah) throw new Exception('Kunjungan sudah dibayar.');

            $periksa = $bpjs ? 0 : (float)$k['BIAYA_JASA'];
            $obat = $bpjs ? 0 : (float)$k['OBAT'];
            $total = $periksa + $obat;
            $metode = $bpjs ? 'BPJS' : $metode;
            $akun = (int)$_SESSION['id_akun'];

            $s = mysqli_prepare($conn, "INSERT INTO PEMBAYARAN
                (ID_AKUN,ID_KUNJUNGAN,TANGGAL_BAYAR,BIAYA_PERIKSA,
                BIAYA_OBAT,TOTAL_BIAYA,METODE_BAYAR,STATUS_BAYAR)
                VALUES(?,?,CURDATE(),?,?,?,?,'Lunas')");
            mysqli_stmt_bind_param($s, 'iiddds', $akun,$id,$periksa,$obat,$total,$metode);
            mysqli_stmt_execute($s);
            mysqli_stmt_close($s);

            mysqli_commit($conn);
            $pesan = 'Pembayaran berhasil disimpan.';
            $tipe = 'success';

        } catch (Throwable $e) {
            mysqli_rollback($conn);
            error_log($e->getMessage());
            $pesan = $e instanceof mysqli_sql_exception
                ? 'Pembayaran gagal diproses.' : $e->getMessage();
            $tipe = 'error';
        }
    }
}

/* RINGKASAN BULANAN */
$ringkasan = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT COUNT(*) AS transaksi,
    COALESCE(SUM(TOTAL_BIAYA),0) AS pendapatan,
    COALESCE(SUM(STATUS_BAYAR='Lunas'),0) AS lunas
    FROM PEMBAYARAN
    WHERE TANGGAL_BAYAR>=DATE_FORMAT(CURDATE(),'%Y-%m-01')
    AND TANGGAL_BAYAR<DATE_FORMAT(CURDATE()+INTERVAL 1 MONTH,'%Y-%m-01')
"));

/* KUNJUNGAN BELUM DIBAYAR */
$kunjungan = mysqli_query($conn, "
    SELECT k.ID_KUNJUNGAN,k.TANGGAL_KUNJUNGAN,k.JENIS_PEMBAYARAN,
    p.NO_RM,p.NAMA_PASIEN,d.NAMA_DOKTER,d.BIAYA_JASA,
    COALESCE((SELECT SUM(rd.JUMLAH*o.HARGA)
    FROM RESEP r JOIN RESEP_DETAIL rd ON rd.ID_RESEP=r.ID_RESEP
    JOIN OBAT o ON o.ID_OBAT=rd.ID_OBAT
    WHERE r.ID_KUNJUNGAN=k.ID_KUNJUNGAN),0) AS OBAT
    FROM KUNJUNGAN k JOIN PASIEN p ON p.NO_RM=k.NO_RM
    JOIN DOKTER d ON d.ID_DOKTER=k.ID_DOKTER
    WHERE NOT EXISTS(SELECT 1 FROM PEMBAYARAN pb
    WHERE pb.ID_KUNJUNGAN=k.ID_KUNJUNGAN)
    ORDER BY k.TANGGAL_KUNJUNGAN DESC
");

/* FILTER RIWAYAT */
$awal = $_GET['tanggal_awal'] ?? '';
$akhir = $_GET['tanggal_akhir'] ?? '';
$cari = trim($_GET['keyword'] ?? '');

$sql = "SELECT pb.*,p.NAMA_PASIEN,p.NO_RM,d.NAMA_DOKTER
    FROM PEMBAYARAN pb
    LEFT JOIN KUNJUNGAN k ON k.ID_KUNJUNGAN=pb.ID_KUNJUNGAN
    LEFT JOIN PASIEN p ON p.NO_RM=k.NO_RM
    LEFT JOIN DOKTER d ON d.ID_DOKTER=k.ID_DOKTER WHERE 1=1";

$params = [];
$types = '';

if ($awal) {
    $sql .= " AND pb.TANGGAL_BAYAR>=?";
    $params[] = $awal; $types .= 's';
}
if ($akhir) {
    $sql .= " AND pb.TANGGAL_BAYAR<DATE_ADD(?,INTERVAL 1 DAY)";
    $params[] = $akhir; $types .= 's';
}
if ($cari) {
    $sql .= " AND (p.NAMA_PASIEN LIKE ? OR p.NO_RM LIKE ?)";
    array_push($params,"%$cari%","%$cari%");
    $types .= 'ss';
}

$sql .= " ORDER BY pb.TANGGAL_BAYAR DESC,pb.ID_PEMBAYARAN DESC";
$stmt = mysqli_prepare($conn,$sql);
if ($params) mysqli_stmt_bind_param($stmt,$types,...$params);
mysqli_stmt_execute($stmt);
$riwayat = mysqli_stmt_get_result($stmt);

$kasir = $_SESSION['nama_akun'] ?? $_SESSION['nama'] ?? 'Petugas Kasir';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="flex-1 min-w-0 p-5 md:p-8">

    <header class="mb-7 flex flex-wrap justify-between gap-4 rounded-xl bg-gradient-to-r from-emerald-900 to-teal-700 p-6 text-white">
        <div>
            <p class="text-sm text-emerald-100">Keuangan Klinik</p>
            <h1 class="text-2xl font-bold">Manajemen Pembayaran</h1>
            <p class="text-sm text-emerald-100">Kelola transaksi pasien.</p>
        </div>
        <button onclick="document.getElementById('formBayar').scrollIntoView({behavior:'smooth'})"
            class="rounded-lg bg-white px-5 py-3 text-sm font-semibold text-emerald-800">
            + Tambah Pembayaran
        </button>
    </header>

    <?php if ($pesan): ?>
        <div class="mb-5 rounded-lg p-4 text-sm <?= $tipe==='success'?'bg-green-50 text-green-700':'bg-red-50 text-red-700' ?>">
            <?= e($pesan) ?>
        </div>
    <?php endif; ?>

    <!-- RINGKASAN -->
    <section class="mb-7 grid gap-5 md:grid-cols-3">
        <?php foreach ([
            ['Transaksi Bulan Ini',$ringkasan['transaksi']],
            ['Pendapatan Bulan Ini',rp($ringkasan['pendapatan'])],
            ['Transaksi Lunas',$ringkasan['lunas']]
        ] as $card): ?>
            <div class="rounded-xl border bg-white p-5 shadow-sm">
                <p class="text-sm text-slate-500"><?= $card[0] ?></p>
                <h2 class="mt-3 text-2xl font-bold text-emerald-700"><?= $card[1] ?></h2>
            </div>
        <?php endforeach; ?>
    </section>

    <!-- FORM -->
    <section id="formBayar" class="mb-7 rounded-xl border bg-white p-6 shadow-sm">
        <h2 class="mb-5 font-bold">Input Pembayaran Baru</h2>
        <form method="POST" class="space-y-5">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_pembayaran']) ?>">

            <div class="max-w-2xl">
                <label class="mb-2 block text-sm font-semibold">Kunjungan Pasien</label>
                <select name="id_kunjungan" id="kunjungan" required class="w-full rounded-lg border p-3 text-sm">
                    <option value="">-- Pilih Kunjungan --</option>
                    <?php while ($k=mysqli_fetch_assoc($kunjungan)):
                        $bpjs=strtoupper($k['JENIS_PEMBAYARAN'])==='BPJS'; ?>
                        <option value="<?= $k['ID_KUNJUNGAN'] ?>"
                            data-periksa="<?= $bpjs?0:$k['BIAYA_JASA'] ?>"
                            data-obat="<?= $bpjs?0:$k['OBAT'] ?>"
                            data-jenis="<?= e($k['JENIS_PEMBAYARAN']) ?>">
                            <?= e($k['NAMA_PASIEN']) ?> (<?= e($k['NO_RM']) ?>) -
                            <?= e($k['NAMA_DOKTER']) ?> -
                            <?= date('d/m/Y',strtotime($k['TANGGAL_KUNJUNGAN'])) ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <div class="rounded-lg bg-slate-50 p-4">
                    <p class="text-xs text-slate-500">Biaya Pemeriksaan</p>
                    <b id="periksa" class="mt-2 block text-lg">Rp 0</b>
                </div>
                <div class="rounded-lg bg-slate-50 p-4">
                    <p class="text-xs text-slate-500">Biaya Obat</p>
                    <b id="obat" class="mt-2 block text-lg">Rp 0</b>
                </div>
            </div>

            <div class="inline-block w-fit rounded-lg bg-emerald-50 px-4 py-2">
                 <p class="text-xs text-emerald-800">Total Pembayaran</p>
                 <b id="total" class="block text-xl text-emerald-800">Rp 0</b>
                  <small id="jenis" class="text-emerald-800"></small>
            </div>

            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full max-w-xs">
                    <label class="mb-2 block text-sm font-semibold">Metode Pembayaran</label>
                    <select name="metode_bayar" id="metode" required class="w-full rounded-lg border p-3 text-sm">
                        <option value="Tunai">Tunai</option>
                        <option value="Transfer">Transfer</option>
                        <option value="BPJS">BPJS</option>
                    </select>
                </div>
                <button name="simpan_pembayaran" class="rounded-lg bg-emerald-700 px-6 py-3 text-sm font-semibold text-white">
                    Simpan Pembayaran
                </button>
            </div>
        </form>
    </section>

    <!-- FILTER -->
    <section class="mb-5 rounded-xl border bg-white p-5 shadow-sm">
        <h2 class="mb-4 font-bold">Filter Transaksi</h2>
        <form method="GET" class="grid gap-4 md:grid-cols-4">
            <input name="keyword" value="<?= e($cari) ?>" placeholder="Nama atau nomor RM" class="rounded-lg border p-3 text-sm">
            <input type="date" name="tanggal_awal" value="<?= e($awal) ?>" class="rounded-lg border p-3 text-sm">
            <input type="date" name="tanggal_akhir" value="<?= e($akhir) ?>" class="rounded-lg border p-3 text-sm">
            <button class="rounded-lg bg-slate-800 p-3 text-sm text-white">Cari Transaksi</button>
        </form>
    </section>

    <!-- RIWAYAT -->
    <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
        <div class="border-b p-5">
            <h2 class="font-bold">Riwayat Pembayaran</h2>
            <p class="text-sm text-slate-500">Daftar transaksi pasien.</p>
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
                        <?php while ($r=mysqli_fetch_assoc($riwayat)):
                            $data=[
                                'id'=>$r['ID_PEMBAYARAN'],'tanggal'=>$r['TANGGAL_BAYAR'],
                                'nama'=>$r['NAMA_PASIEN']??'-','rm'=>$r['NO_RM']??'-',
                                'dokter'=>$r['NAMA_DOKTER']??'-','periksa'=>$r['BIAYA_PERIKSA'],
                                'obat'=>$r['BIAYA_OBAT'],'total'=>$r['TOTAL_BIAYA'],
                                'metode'=>$r['METODE_BAYAR'],'status'=>$r['STATUS_BAYAR']
                            ];
                            $attrs='';
                            foreach ($data as $key=>$value) $attrs.=' data-'.$key.'="'.e($value).'"';
                        ?>
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-4 font-semibold">#<?= $r['ID_PEMBAYARAN'] ?></td>
                                <td class="whitespace-nowrap px-5 py-4"><?= date('d/m/Y',strtotime($r['TANGGAL_BAYAR'])) ?></td>
                                <td class="px-5 py-4">
                                    <b><?= e($r['NAMA_PASIEN']??'-') ?></b>
                                    <p class="text-xs text-slate-400"><?= e($r['NO_RM']??'-') ?></p>
                                </td>
                                <td class="px-5 py-4"><?= rp($r['BIAYA_PERIKSA']) ?></td>
                                <td class="px-5 py-4"><?= rp($r['BIAYA_OBAT']) ?></td>
                                <td class="px-5 py-4 font-bold text-emerald-700"><?= rp($r['TOTAL_BIAYA']) ?></td>
                                <td class="px-5 py-4"><?= e($r['METODE_BAYAR']) ?></td>
                                <td class="px-5 py-4"><?= e($r['STATUS_BAYAR']) ?></td>
                                <td class="px-5 py-4">
                                    <div class="flex flex-col gap-2">
                                        <button type="button" <?= $attrs ?> onclick="cetak(this,'a4')"
                                            class="whitespace-nowrap rounded-lg bg-emerald-700 px-3 py-2 text-xs text-white">Cetak A4</button>
                                        <button type="button" <?= $attrs ?> onclick="cetak(this,'struk')"
                                            class="whitespace-nowrap rounded-lg bg-slate-800 px-3 py-2 text-xs text-white">Cetak Struk</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="9" class="p-10 text-center text-slate-400">Belum ada transaksi.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<script>
const pilih=document.getElementById('kunjungan');
const metode=document.getElementById('metode');
const rupiah=n=>'Rp '+Number(n||0).toLocaleString('id-ID');

pilih.addEventListener('change',()=>{
    const d=pilih.options[pilih.selectedIndex];
    const p=Number(d.dataset.periksa||0),o=Number(d.dataset.obat||0);
    const bpjs=d.dataset.jenis?.toUpperCase()==='BPJS';

    document.getElementById('periksa').textContent=rupiah(p);
    document.getElementById('obat').textContent=rupiah(o);
    document.getElementById('total').textContent=rupiah(p+o);
    document.getElementById('jenis').textContent=bpjs?'Kunjungan BPJS':'Pembayaran umum';
    metode.value=bpjs?'BPJS':'Tunai';
    metode.disabled=bpjs;
});

const logo=`<svg width="65" height="65" viewBox="0 0 100 100">
<path d="M40 8h20v32h32v20H60v32H40V60H8V40h32z" fill="#000000"/>
<path d="M10 75c20 20 55 20 80-8-7 26-32 39-56 28C22 90 14 84 10 75z" fill="#000000"/>
</svg>`;

function cetak(btn,jenis){
    const d=btn.dataset;
    const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
    }[c]));
    const tanggal=new Date(d.tanggal+'T00:00:00').toLocaleDateString('id-ID',{
        day:'2-digit',month:'long',year:'numeric'
    });
    const kasir=<?= json_encode($kasir,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
    const klinik='KLINIK SEHAT SENTOSA';
    const alamat='Jl. A. Yani Km. 4,5 Banjarmasin, Kalimantan Selatan';
    const telp='(0511) 325-8890';
    const w=window.open('','_blank','width=850,height=900');
    if(!w)return alert('Izinkan pop-up untuk mencetak.');

    const a4=jenis==='a4';
    const css=a4?`
        *{box-sizing:border-box}body{font:13px Arial;color:#1f2937;padding:25px}
        .wrap{max-width:800px;margin:auto}
        header{display:flex;align-items:center;gap:18px;border-bottom:5px solid #000000;padding:15px 0}
        header h1{color:#065f46;margin:0;font-size:24px}
        header p{margin:5px 0;font-size:12px}
        h2{text-align:center;color:#065f46;margin:25px}
        .grid{display:grid;grid-template-columns:1fr 1fr;gap:15px}
        .panel{border:1px solid #cbd5e1;border-radius:10px;overflow:hidden;margin-bottom:18px}
        .label{background:#d1fae5;color:#065f46;padding:12px;font-weight:bold}
        .info{padding:15px;line-height:2}
        table{width:100%;border-collapse:collapse}th,td{padding:13px;border:1px solid #ddd}
        th{background:#047857;color:white}.right{text-align:right}
        .grand{background:#047857;color:white;padding:18px;display:flex;justify-content:space-between;font-weight:bold}
        .footer{display:flex;justify-content:space-between;margin-top:45px;line-height:1.7}
        .sign{text-align:center;width:220px}.space{height:65px}
        .sign b{display:block;border-top:1px solid;padding-top:7px}
        .thanks{text-align:center;background:#ecfdf5;color:#065f46;padding:15px;margin-top:30px}
        @page{size:A4;margin:12mm}
    `:`
        *{box-sizing:border-box}body{font:11px Arial;width:80mm;margin:auto;padding:4mm 3mm}
        header{text-align:center;border-bottom:1px dashed;padding-bottom:10px}
        header h2{font-size:15px;margin:5px}header p{font-size:10px;margin:3px}
        .title{text-align:center;font-weight:bold;margin:13px}
        .info{line-height:1.8;border-bottom:1px dashed;padding-bottom:10px}
        .item{display:flex;justify-content:space-between;gap:5px;margin:9px 0}
        .total{font-weight:bold;font-size:14px;border-block:1px dashed;padding:10px 0}
        .footer{text-align:center;line-height:1.7;margin-top:18px}
        @page{size:80mm auto;margin:0}
    `;

    const identitas=`
        <div class="grid">
            <div class="panel"><div class="label">IDENTITAS PASIEN</div>
                <div class="info">Nama: ${esc(d.nama)}<br>No. RM: ${esc(d.rm)}<br>Dokter: ${esc(d.dokter)}</div>
            </div>
            <div class="panel"><div class="label">INFORMASI PEMBAYARAN</div>
                <div class="info">No. Pembayaran: #${esc(d.id)}<br>Tanggal: ${esc(tanggal)}<br>Metode: ${esc(d.metode)}<br>Status: ${esc(d.status)}</div>
            </div>
        </div>`;
    const rincian=`
        <div class="panel"><div class="label">RINCIAN BIAYA</div>
            <table>
                <tr><th>Uraian</th><th class="right">Jumlah</th></tr>
                <tr><td>Biaya Pemeriksaan</td><td class="right">${rupiah(d.periksa)}</td></tr>
                <tr><td>Biaya Obat</td><td class="right">${rupiah(d.obat)}</td></tr>
                <tr><td><b>Total Pembayaran</b></td><td class="right"><b>${rupiah(d.total)}</b></td></tr>
            </table>
        </div>`;

    const isi=a4?`
        <div class="wrap">
            <header>${logo}<div><h1>${klinik}</h1><p>Pelayanan Kesehatan Rawat Jalan</p>
                <p>${alamat}</p><p>Telepon: ${telp}</p></div></header>
            <h2>RINCIAN PEMBAYARAN</h2>${identitas}${rincian}
            <div class="grand"><span>TOTAL PEMBAYARAN</span><span>${rupiah(d.total)}</span></div>
            <div class="footer"><div>Simpan bukti pembayaran ini sebagai arsip.</div>
                <div class="sign">Banjarmasin, ${esc(tanggal)}<br>Petugas Kasir,
                    <div class="space"></div><b>${esc(kasir)}</b></div></div>
            <div class="thanks">Terima kasih telah berkunjung ke ${klinik}.<br>Semoga lekas sembuh.</div>
        </div>`:`
        <header>${logo}<h2>${klinik}</h2><p>${alamat}</p><p>Telp. ${telp}</p></header>
        <div class="title">STRUK PEMBAYARAN</div>
        <div class="info">No. Transaksi: #${esc(d.id)}<br>Tanggal: ${esc(tanggal)}
            <br>Kasir: ${esc(kasir)}<br>Pasien: ${esc(d.nama)}<br>No. RM: ${esc(d.rm)}
            <br>Dokter: ${esc(d.dokter)}</div>
        <div class="item"><span>Biaya Pemeriksaan</span><span>${rupiah(d.periksa)}</span></div>
        <div class="item"><span>Biaya Obat</span><span>${rupiah(d.obat)}</span></div>
        <div class="item total"><span>TOTAL</span><span>${rupiah(d.total)}</span></div>
        <div class="item"><span>Metode</span><span>${esc(d.metode)}</span></div>
        <div class="item"><span>Status</span><span>${esc(d.status)}</span></div>
        <div class="footer">Terima kasih atas kunjungan Anda.<br>Semoga lekas sembuh.</div>`;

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
