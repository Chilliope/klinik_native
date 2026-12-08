<?php
/*
 * Konfigurasi koneksi database.
 * Sesuaikan nilai berikut dengan konfigurasi MySQL lokal.
 */
$host = 'localhost';
$dbname = 'klinik_rawat_jalan';
$username = 'root';
$password = '';

$conn = mysqli_connect($host, $username, $password, $dbname);

if (!$conn) {
    die('Koneksi database gagal: ' . mysqli_connect_error());
}

mysqli_set_charset($conn, 'utf8mb4');
