# Sistem Informasi Klinik Rawat Jalan

Aplikasi web klinik rawat jalan menggunakan **PHP Native (procedural)**, **MySQL**, dan **Tailwind CSS**.

## 1. Aturan teknologi dan struktur

- PHP Native dengan pendekatan procedural.
- Tidak menggunakan OOP, class, object, maupun MVC.
- MySQL sebagai database.
- Tailwind CSS melalui CDN untuk tahap pengembangan awal.
- Query database menggunakan MySQLi.
- Query dengan input pengguna wajib menggunakan prepared statement.
- Password wajib disimpan menggunakan `password_hash()` dan diverifikasi dengan `password_verify()`.

## 2. Persiapan menjalankan proyek

1. Install XAMPP atau Laragon.
2. Jalankan Apache dan MySQL.
3. Buat database bernama `klinik_rawat_jalan`.
4. Import file SQL `database/Klinik_Rawat_Jalan.sql` melalui phpMyAdmin.
5. Salin folder proyek ke direktori web server, misalnya `htdocs`.
6. Periksa konfigurasi pada `config/database.php`.
7. Buka `http://localhost/klinik-rawat-jalan/`.

> Jika nama database, username, atau password MySQL lokal berbeda, ubah nilainya pada `config/database.php`.

## 3. Struktur folder

```text
klinik-rawat-jalan/
├── assets/
├── config/
│   └── database.php
├── database/
│   └── Klinik_Rawat_Jalan.sql
├── includes/
│   ├── auth.php
│   ├── footer.php
│   ├── functions.php
│   ├── header.php
│   └── sidebar.php
├── pages/
│   ├── antrian.php
│   ├── dokter.php
│   ├── kunjungan.php
│   ├── laporan.php
│   ├── obat.php
│   ├── pasien.php
│   └── pembayaran.php
├── dashboard.php
├── index.php
├── logout.php
└── README.md
```

## 4. Pembagian branch dan tanggung jawab

| Branch | Developer | Tanggung jawab |
|---|---|---|
| `main` | Erlang (integrasi) | Source code stabil hasil review |
| `erlang` | Erlang | Fondasi, autentikasi, layout, dashboard, akun/role, integrasi |
| `fadil` | Fadil | Pasien, telepon pasien, poli, antrian |
| `rama` | Rama | Dokter, jadwal, kunjungan, obat, resep |
| `luthfi` | Luthfi | Pembayaran, laporan, log aktivitas |

**Penting:** `main` adalah branch stabil. Developer tidak mengerjakan fitur langsung di `main`. Setiap developer bekerja pada branch miliknya sendiri.

## 5. Cara clone repository (semua developer)

Pastikan Git sudah terinstall. Buka terminal pada folder tempat proyek akan disimpan.

```bash
git clone https://github.com/USERNAME/klinik-rawat-jalan.git
cd klinik-rawat-jalan
```

Ganti `USERNAME` dengan username pemilik repository atau gunakan URL repository yang diberikan Erlang.

Lihat daftar branch:

```bash
git branch -a
```

## 6. Cara mulai bekerja pada branch masing-masing

Fadil:

```bash
git switch fadil
git pull origin fadil
```

Rama:

```bash
git switch rama
git pull origin rama
```

Luthfi:

```bash
git switch luthfi
git pull origin luthfi
```

Erlang:

```bash
git switch erlang
git pull origin erlang
```

Jika branch lokal belum tersedia, gunakan:

```bash
git switch --track origin/nama-branch
```

Ganti `nama-branch` dengan `fadil`, `rama`, `luthfi`, atau `erlang`.

## 7. Prosedur menyimpan pekerjaan (commit dan push)

Setiap selesai mengerjakan fitur:

**1. Pastikan sedang berada di branch sendiri**

```bash
git branch
```

Branch aktif ditandai dengan tanda `*`.

**2. Periksa perubahan**

```bash
git status
```

**3. Masukkan perubahan ke staging**

```bash
git add .
```

**4. Buat commit**

```bash
git commit -m "feat: menambahkan fitur data pasien"
```

Sesuaikan pesan commit dengan pekerjaan yang dilakukan.

**5. Push ke branch sendiri**

```bash
git push origin nama-branch
```

Contoh Fadil:

```bash
git push origin fadil
```

Contoh Rama:

```bash
git push origin rama
```

Contoh Luthfi:

```bash
git push origin luthfi
```

Jangan melakukan push pekerjaan fitur ke branch `main`.

## 8. Jika ada perubahan terbaru dari repository

Sebelum mulai bekerja, ambil perubahan terbaru dari branch sendiri:

```bash
git switch nama-branch
git pull origin nama-branch
```

Jika Erlang telah menggabungkan perubahan fondasi ke `main` dan meminta tim memperbarui branch masing-masing, jalankan:

```bash
git fetch origin
git merge origin/main
```

Selesaikan konflik jika muncul, kemudian commit dan push kembali ke branch sendiri.

## 9. Prosedur penggabungan ke main (khusus Erlang)

Setelah developer selesai mengerjakan fitur:

1. Developer melakukan push ke branch masing-masing.
2. Developer memberi tahu Erlang bahwa fitur siap diperiksa.
3. Erlang membuka Pull Request dari branch developer menuju `main`.
4. Erlang memeriksa perubahan kode dan menjalankan pengujian.
5. Jika sudah sesuai, Erlang melakukan merge.
6. Jika belum sesuai, developer memperbaiki kode di branch miliknya dan melakukan push ulang.

Alur:

```text
fadil  ─────┐
rama   ─────┼──> Pull Request ──> Review Erlang ──> main
luthfi ─────┤
erlang ─────┘
```

## 10. Aturan kerja tim

1. Dilarang mengerjakan fitur langsung di `main`.
2. Setiap developer wajib menggunakan branch masing-masing.
3. Jangan mengubah file milik developer lain tanpa koordinasi.
4. Jangan menghapus atau mengganti struktur database tanpa persetujuan tim.
5. Gunakan prepared statement untuk query yang menerima input pengguna.
6. Gunakan `htmlspecialchars()` ketika menampilkan input pengguna ke HTML.
7. Jangan mengunggah password database, token, atau file konfigurasi rahasia.
8. Sebelum push, periksa `git status` dan pastikan tidak ada file yang tidak seharusnya diunggah.
9. Gunakan pesan commit yang menjelaskan perubahan.
10. Komunikasikan perubahan struktur file atau database kepada seluruh tim.

## 11. Konvensi penamaan commit

Contoh:

```text
feat: menambahkan fitur registrasi pasien
fix: memperbaiki validasi nomor rekam medis
style: memperbaiki tampilan tabel antrian
refactor: merapikan query data dokter
docs: memperbarui panduan instalasi
```

## 12. Catatan pengembangan

Source code awal menyediakan koneksi database, autentikasi dasar, session, layout, sidebar, dashboard, dan halaman awal untuk setiap modul.

Halaman modul yang masih berupa placeholder harus dikembangkan oleh penanggung jawabnya. Sebelum aplikasi digunakan, tim juga harus menyelesaikan data role, pembuatan akun awal, validasi akses per role, validasi bisnis, dan pengujian setiap transaksi.
