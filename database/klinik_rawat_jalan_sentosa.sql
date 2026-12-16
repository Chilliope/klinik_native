-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Dec 16, 2026 at 09:41 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET FOREIGN_KEY_CHECKS=0;
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `klinik_rawat_jalan_sentosa`
--
CREATE DATABASE IF NOT EXISTS `klinik_rawat_jalan_sentosa` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `klinik_rawat_jalan_sentosa`;

DELIMITER $$
--
-- Procedures
--
DROP PROCEDURE IF EXISTS `sp_cek_status_pembayaran`$$
CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_cek_status_pembayaran` (IN `p_id_pembayaran` INT)   BEGIN
    DECLARE v_status VARCHAR(20)
        CHARACTER SET utf8mb4
        COLLATE utf8mb4_unicode_ci;

    SELECT STATUS_BAYAR
    INTO v_status
    FROM pembayaran
    WHERE ID_PEMBAYARAN = p_id_pembayaran;

    IF v_status = 'Lunas' THEN

        SELECT
            p_id_pembayaran AS ID_PEMBAYARAN,
            v_status AS STATUS_BAYAR,
            'Pembayaran telah diselesaikan'
            AS KETERANGAN;

    ELSE

        SELECT
            p_id_pembayaran AS ID_PEMBAYARAN,
            v_status AS STATUS_BAYAR,
            'Pembayaran belum diselesaikan'
            AS KETERANGAN;

    END IF;
END$$

DROP PROCEDURE IF EXISTS `sp_hitung_kunjungan_pasien`$$
CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_hitung_kunjungan_pasien` (IN `p_no_rm` VARCHAR(15), OUT `p_total_kunjungan` INT)   BEGIN
    SELECT COUNT(*)
    INTO p_total_kunjungan
    FROM kunjungan
    WHERE NO_RM =
        p_no_rm COLLATE utf8mb4_unicode_ci;
END$$

DROP PROCEDURE IF EXISTS `sp_riwayat_kunjungan_pasien`$$
CREATE DEFINER=`root`@`localhost` PROCEDURE `sp_riwayat_kunjungan_pasien` (IN `p_no_rm` VARCHAR(15))   BEGIN
    SELECT
        p.NO_RM,
        p.NAMA_PASIEN,
        k.TANGGAL_KUNJUNGAN,
        k.KELUHAN,
        k.DIAGNOSIS,
        k.STATUS_KUNJUNGAN
    FROM pasien p
    INNER JOIN kunjungan k
        ON p.NO_RM = k.NO_RM
    WHERE p.NO_RM =
        p_no_rm COLLATE utf8mb4_unicode_ci
    ORDER BY k.TANGGAL_KUNJUNGAN;
END$$

--
-- Functions
--
DROP FUNCTION IF EXISTS `fn_keterangan_kunjungan`$$
CREATE DEFINER=`root`@`localhost` FUNCTION `fn_keterangan_kunjungan` (`p_status` VARCHAR(20)) RETURNS VARCHAR(50) CHARSET utf8mb4 COLLATE utf8mb4_general_ci DETERMINISTIC BEGIN
    DECLARE v_keterangan VARCHAR(50);

    IF p_status COLLATE utf8mb4_unicode_ci = 'Selesai' THEN

        SET v_keterangan = 'Pelayanan telah selesai';

    ELSEIF p_status COLLATE utf8mb4_unicode_ci = 'Dalam Proses' THEN

        SET v_keterangan = 'Pelayanan sedang berlangsung';

    ELSEIF p_status COLLATE utf8mb4_unicode_ci = 'Menunggu' THEN

        SET v_keterangan = 'Menunggu pelayanan';

    ELSE

        SET v_keterangan = 'Status tidak diketahui';

    END IF;

    RETURN v_keterangan;
END$$

DROP FUNCTION IF EXISTS `fn_total_obat_resep`$$
CREATE DEFINER=`root`@`localhost` FUNCTION `fn_total_obat_resep` (`p_id_resep` INT) RETURNS INT(11) READS SQL DATA BEGIN
    DECLARE v_total INT;

    SELECT COALESCE(SUM(JUMLAH), 0)
    INTO v_total
    FROM resep_detail
    WHERE ID_RESEP = p_id_resep;

    RETURN v_total;
END$$

DROP FUNCTION IF EXISTS `fn_total_pembayaran`$$
CREATE DEFINER=`root`@`localhost` FUNCTION `fn_total_pembayaran` (`p_id_kunjungan` INT) RETURNS DECIMAL(12,2) READS SQL DATA BEGIN
    DECLARE v_total DECIMAL(12,2);

    SELECT COALESCE(MAX(TOTAL_BIAYA), 0)
    INTO v_total
    FROM pembayaran
    WHERE ID_KUNJUNGAN = p_id_kunjungan;

    RETURN v_total;
END$$

DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `akun`
--

DROP TABLE IF EXISTS `akun`;
CREATE TABLE IF NOT EXISTS `akun` (
  `ID_AKUN` int(11) NOT NULL AUTO_INCREMENT,
  `ID_ROLE` int(11) NOT NULL,
  `USERNAME` varchar(50) NOT NULL,
  `PASSWORD` varchar(255) NOT NULL,
  `NAMA_LENGKAP` varchar(100) NOT NULL,
  PRIMARY KEY (`ID_AKUN`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Akun pengguna sistem';

--
-- Truncate table before insert `akun`
--

TRUNCATE TABLE `akun`;
--
-- Dumping data for table `akun`
--

INSERT DELAYED IGNORE INTO `akun` (`ID_AKUN`, `ID_ROLE`, `USERNAME`, `PASSWORD`, `NAMA_LENGKAP`) VALUES
(1, 1, 'admin', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Administrator Klinik'),
(2, 2, 'pendaftaran', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Petugas Pendaftaran'),
(3, 3, 'dokter', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Dokter Klinik'),
(4, 4, 'kasir', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Petugas Kasir'),
(5, 5, 'koordinator', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Koordinator Klinik'),
(6, 6, 'apoteker', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Petugas Apotek'),
(7, 7, 'perawat', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Perawat Klinik'),
(8, 8, 'lab', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Petugas Laboratorium'),
(9, 9, 'manajemen', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Manajemen Klinik'),
(10, 10, 'rekammedis', '$2y$12$eVNFamspLjuYrP6Nt/XYbOdT7kH0cbYryZ.E4aUadpDvAeO9H6inK', 'Petugas Rekam Medis');

-- --------------------------------------------------------

--
-- Table structure for table `antrian`
--

DROP TABLE IF EXISTS `antrian`;
CREATE TABLE IF NOT EXISTS `antrian` (
  `ID_ANTRIAN` int(11) NOT NULL AUTO_INCREMENT,
  `ID_AKUN` int(11) DEFAULT NULL,
  `NO_RM` varchar(15) NOT NULL,
  `ID_POLI` int(11) NOT NULL,
  `NOMOR_ANTRIAN` varchar(10) NOT NULL,
  `TANGGAL_ANTRIAN` date NOT NULL,
  `WAKTU_AMBIL` time NOT NULL,
  `STATUS_ANTRIAN` varchar(20) NOT NULL,
  PRIMARY KEY (`ID_ANTRIAN`)
) ENGINE=InnoDB AUTO_INCREMENT=23 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Antrian pasien per poli';

--
-- Truncate table before insert `antrian`
--

TRUNCATE TABLE `antrian`;
--
-- Dumping data for table `antrian`
--

INSERT DELAYED IGNORE INTO `antrian` (`ID_ANTRIAN`, `ID_AKUN`, `NO_RM`, `ID_POLI`, `NOMOR_ANTRIAN`, `TANGGAL_ANTRIAN`, `WAKTU_AMBIL`, `STATUS_ANTRIAN`) VALUES
(1, 2, 'RM001', 1, 'A001', '2026-12-08', '08:00:00', 'Selesai'),
(2, 2, 'RM002', 2, 'B001', '2026-12-08', '08:15:00', 'Selesai'),
(3, 2, 'RM003', 1, 'A002', '2026-12-08', '08:30:00', 'Dipanggil'),
(4, 2, 'RM004', 3, 'C001', '2026-12-08', '09:00:00', 'Menunggu'),
(5, 2, 'RM005', 1, 'A003', '2026-12-08', '09:15:00', 'Menunggu'),
(6, 2, 'RM006', 4, 'D001', '2026-12-09', '08:00:00', 'Menunggu'),
(7, 2, 'RM007', 5, 'E001', '2026-12-09', '08:10:00', 'Dipanggil'),
(8, 2, 'RM008', 6, 'F001', '2026-12-09', '08:20:00', 'Selesai'),
(9, 2, 'RM009', 7, 'G001', '2026-12-09', '08:30:00', 'Menunggu'),
(10, 2, 'RM010', 8, 'H001', '2026-12-09', '08:40:00', 'Menunggu'),
(11, 5, 'RM001', 9, 'I001', '2026-12-10', '08:00:00', 'Selesai'),
(12, 5, 'RM002', 10, 'J001', '2026-12-10', '08:10:00', 'Menunggu'),
(13, 2, 'RM003', 4, 'D002', '2026-12-10', '08:20:00', 'Selesai'),
(14, 2, 'RM004', 5, 'E002', '2026-12-10', '08:30:00', 'Menunggu'),
(15, 2, 'RM005', 6, 'F002', '2026-12-10', '08:40:00', 'Dipanggil'),
(16, 5, 'RM006', 7, 'G002', '2026-12-11', '08:00:00', 'Selesai'),
(17, 5, 'RM007', 8, 'H002', '2026-12-11', '08:10:00', 'Menunggu'),
(18, 2, 'RM008', 9, 'I002', '2026-12-11', '08:20:00', 'Menunggu'),
(19, 2, 'RM009', 10, 'J002', '2026-12-11', '08:30:00', 'Selesai'),
(20, NULL, 'RM003', 2, 'B001', '2026-12-15', '15:45:14', 'Menunggu'),
(21, NULL, 'RM011', 7, 'G001', '2026-12-16', '11:41:39', 'Hadir'),
(22, NULL, 'RM011', 1, 'A001', '2026-12-16', '12:54:26', 'Hadir');

-- --------------------------------------------------------

--
-- Table structure for table `dokter`
--

DROP TABLE IF EXISTS `dokter`;
CREATE TABLE IF NOT EXISTS `dokter` (
  `ID_DOKTER` int(11) NOT NULL AUTO_INCREMENT,
  `ID_POLI` int(11) NOT NULL,
  `SIP` varchar(30) NOT NULL,
  `NAMA_DOKTER` varchar(100) NOT NULL,
  `JENIS_KELAMIN` char(1) NOT NULL,
  `SPESIALISASI` varchar(100) NOT NULL,
  `NO_TELEPON` varchar(15) NOT NULL,
  `BIAYA_JASA` decimal(12,2) NOT NULL,
  PRIMARY KEY (`ID_DOKTER`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Data dokter, tiap dokter di satu poli';

--
-- Truncate table before insert `dokter`
--

TRUNCATE TABLE `dokter`;
--
-- Dumping data for table `dokter`
--

INSERT DELAYED IGNORE INTO `dokter` (`ID_DOKTER`, `ID_POLI`, `SIP`, `NAMA_DOKTER`, `JENIS_KELAMIN`, `SPESIALISASI`, `NO_TELEPON`, `BIAYA_JASA`) VALUES
(1, 1, 'SIP-001-2026', 'dr. Ahmad Fauzi', 'L', 'Dokter Umum', '081311111111', 75000.00),
(2, 2, 'SIP-002-2026', 'drg. Maya Sari', 'P', 'Dokter Gigi', '081322222222', 100000.00),
(3, 3, 'SIP-003-2026', 'dr. Budi Hartono', 'L', 'Dokter Anak', '081333333333', 90000.00),
(4, 1, 'SIP-004-2026', 'dr. Dewi Anggraini', 'P', 'Dokter Umum', '081344444444', 75000.00),
(5, 4, 'SIP-005-2026', 'dr. Rudi Kurniawan', 'L', 'Penyakit Dalam', '081355555555', 120000.00),
(6, 5, 'SIP-006-2026', 'dr. Lina Marlina', 'P', 'THT', '081366666666', 110000.00),
(7, 6, 'SIP-007-2026', 'dr. Andi Saputra', 'L', 'Kulit dan Kelamin', '081377777777', 115000.00),
(8, 7, 'SIP-008-2026', 'dr. Fitri Handayani', 'P', 'Mata', '081388888888', 110000.00),
(9, 8, 'SIP-009-2026', 'dr. Dimas Prakoso', 'L', 'Saraf', '081399999999', 130000.00),
(10, 9, 'SIP-010-2026', 'dr. Ratna Puspita', 'P', 'Jantung', '081300000010', 140000.00);

-- --------------------------------------------------------

--
-- Table structure for table `golongan_obat`
--

DROP TABLE IF EXISTS `golongan_obat`;
CREATE TABLE IF NOT EXISTS `golongan_obat` (
  `ID_GOLONGAN` int(11) NOT NULL AUTO_INCREMENT,
  `NAMA_GOLONGAN` varchar(50) NOT NULL,
  PRIMARY KEY (`ID_GOLONGAN`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Kategori obat';

--
-- Truncate table before insert `golongan_obat`
--

TRUNCATE TABLE `golongan_obat`;
--
-- Dumping data for table `golongan_obat`
--

INSERT DELAYED IGNORE INTO `golongan_obat` (`ID_GOLONGAN`, `NAMA_GOLONGAN`) VALUES
(1, 'Analgesik'),
(2, 'Antibiotik'),
(3, 'Vitamin'),
(4, 'Antasida'),
(5, 'Antihistamin'),
(6, 'Antiseptik'),
(7, 'Antidiabetik'),
(8, 'Antihipertensi'),
(9, 'Obat Saluran Pernapasan'),
(10, 'Obat Topikal');

-- --------------------------------------------------------

--
-- Table structure for table `jadwal_praktik`
--

DROP TABLE IF EXISTS `jadwal_praktik`;
CREATE TABLE IF NOT EXISTS `jadwal_praktik` (
  `ID_JADWAL` int(11) NOT NULL AUTO_INCREMENT,
  `ID_DOKTER` int(11) NOT NULL,
  `HARI` varchar(15) NOT NULL,
  `JAM_MULAI` time NOT NULL,
  `JAM_SELESAI` time NOT NULL,
  PRIMARY KEY (`ID_JADWAL`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Jadwal praktik dokter';

--
-- Truncate table before insert `jadwal_praktik`
--

TRUNCATE TABLE `jadwal_praktik`;
--
-- Dumping data for table `jadwal_praktik`
--

INSERT DELAYED IGNORE INTO `jadwal_praktik` (`ID_JADWAL`, `ID_DOKTER`, `HARI`, `JAM_MULAI`, `JAM_SELESAI`) VALUES
(1, 1, 'Senin', '08:00:00', '12:00:00'),
(2, 1, 'Rabu', '08:00:00', '12:00:00'),
(3, 2, 'Selasa', '09:00:00', '13:00:00'),
(4, 2, 'Kamis', '09:00:00', '13:00:00'),
(5, 3, 'Senin', '13:00:00', '16:00:00'),
(6, 3, 'Jumat', '08:00:00', '12:00:00'),
(7, 4, 'Selasa', '08:00:00', '12:00:00'),
(8, 4, 'Kamis', '13:00:00', '16:00:00'),
(9, 5, 'Rabu', '08:00:00', '12:00:00'),
(10, 6, 'Jumat', '09:00:00', '13:00:00');

-- --------------------------------------------------------

--
-- Table structure for table `kunjungan`
--

DROP TABLE IF EXISTS `kunjungan`;
CREATE TABLE IF NOT EXISTS `kunjungan` (
  `ID_KUNJUNGAN` int(11) NOT NULL AUTO_INCREMENT,
  `NO_RM` varchar(15) NOT NULL,
  `ID_DOKTER` int(11) NOT NULL,
  `ID_ANTRIAN` int(11) DEFAULT NULL,
  `TANGGAL_KUNJUNGAN` date NOT NULL,
  `KELUHAN` text NOT NULL,
  `DIAGNOSIS` text DEFAULT NULL,
  `JENIS_PEMBAYARAN` varchar(10) NOT NULL,
  `STATUS_KUNJUNGAN` varchar(20) NOT NULL,
  PRIMARY KEY (`ID_KUNJUNGAN`)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Transaksi kunjungan pasien (Umum atau BPJS)';

--
-- Truncate table before insert `kunjungan`
--

TRUNCATE TABLE `kunjungan`;
--
-- Dumping data for table `kunjungan`
--

INSERT DELAYED IGNORE INTO `kunjungan` (`ID_KUNJUNGAN`, `NO_RM`, `ID_DOKTER`, `ID_ANTRIAN`, `TANGGAL_KUNJUNGAN`, `KELUHAN`, `DIAGNOSIS`, `JENIS_PEMBAYARAN`, `STATUS_KUNJUNGAN`) VALUES
(1, 'RM001', 1, 1, '2026-12-08', 'Demam dan sakit kepala sejak kemarin', 'Demam', 'Umum', 'Selesai'),
(2, 'RM002', 2, 2, '2026-12-08', 'Sakit pada gigi geraham', 'Karies gigi', 'BPJS', 'Selesai'),
(3, 'RM003', 4, 3, '2026-12-08', 'Batuk dan pilek selama tiga hari', 'Infeksi saluran pernapasan atas', 'Umum', 'Selesai'),
(4, 'RM004', 3, 4, '2026-12-08', 'Demam dan penurunan nafsu makan', 'Pemeriksaan lanjutan diperlukan', 'BPJS', 'Menunggu'),
(5, 'RM005', 5, 5, '2026-12-09', 'Nyeri perut sejak dua hari', 'Gangguan pencernaan', 'Umum', 'Selesai'),
(6, 'RM006', 6, 6, '2026-12-09', 'Telinga terasa berdengung', 'Gangguan telinga', 'BPJS', 'Selesai'),
(7, 'RM007', 7, 7, '2026-12-09', 'Gatal pada kulit', 'Dermatitis', 'Umum', 'Selesai'),
(8, 'RM008', 8, 8, '2026-12-09', 'Penglihatan terasa kabur', 'Gangguan refraksi', 'Umum', 'Selesai'),
(9, 'RM009', 9, 9, '2026-12-09', 'Sering mengalami sakit kepala', 'Cephalgia', 'BPJS', 'Selesai'),
(10, 'RM010', 10, 10, '2026-12-09', 'Dada terasa tidak nyaman', 'Perlu pemeriksaan lanjutan', 'Umum', 'Dalam Proses'),
(11, 'RM001', 1, 11, '2026-12-10', 'Demam ringan', 'Febris', 'Umum', 'Selesai'),
(12, 'RM002', 2, 12, '2026-12-10', 'Gusi terasa nyeri', 'Gingivitis', 'BPJS', 'Selesai'),
(13, 'RM003', 3, 13, '2026-12-10', 'Batuk pada malam hari', 'Batuk akut', 'Umum', 'Selesai'),
(14, 'RM004', 4, 14, '2026-12-10', 'Nafsu makan menurun', 'Perlu observasi', 'BPJS', 'Menunggu'),
(15, 'RM005', 5, 15, '2026-12-10', 'Perut terasa kembung', 'Dispepsia', 'Umum', 'Selesai'),
(16, 'RM006', 6, 16, '2026-12-11', 'Hidung tersumbat', 'Rhinitis', 'BPJS', 'Selesai'),
(17, 'RM007', 7, 17, '2026-12-11', 'Ruam pada lengan', 'Dermatitis kontak', 'Umum', 'Dalam Proses'),
(18, 'RM008', 8, 18, '2026-12-11', 'Mata terasa perih', 'Iritasi mata', 'Umum', 'Menunggu'),
(19, 'RM009', 9, 19, '2026-12-11', 'Pusing berulang', 'Vertigo', 'BPJS', 'Selesai'),
(20, 'RM010', 10, 20, '2026-12-11', 'Mudah merasa lelah', 'Perlu pemeriksaan lanjutan', 'Umum', 'Menunggu'),
(21, 'RM011', 8, 21, '2026-12-16', 'benjolan di pelepah mata', 'Pasien mengeluhkan adanya benjolan pada kelopak mata. Dilakukan pemeriksaan lebih lanjut untuk mengetahui penyebab benjolan dan menentukan penanganan yang sesuai.', 'Umum', 'Selesai');

-- --------------------------------------------------------

--
-- Table structure for table `log_aktivitas`
--

DROP TABLE IF EXISTS `log_aktivitas`;
CREATE TABLE IF NOT EXISTS `log_aktivitas` (
  `ID_LOG` bigint(20) NOT NULL AUTO_INCREMENT,
  `NAMA_TABEL` varchar(50) NOT NULL,
  `JENIS_AKTIVITAS` varchar(10) NOT NULL,
  `WAKTU` datetime NOT NULL,
  `USER_PELAKU` varchar(100) NOT NULL,
  PRIMARY KEY (`ID_LOG`)
) ENGINE=InnoDB AUTO_INCREMENT=28 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Riwayat INSERT, UPDATE, DELETE';

--
-- Truncate table before insert `log_aktivitas`
--

TRUNCATE TABLE `log_aktivitas`;
--
-- Dumping data for table `log_aktivitas`
--

INSERT DELAYED IGNORE INTO `log_aktivitas` (`ID_LOG`, `NAMA_TABEL`, `JENIS_AKTIVITAS`, `WAKTU`, `USER_PELAKU`) VALUES
(1, 'PASIEN', 'INSERT', '2026-12-08 07:50:00', 'pendaftaran'),
(2, 'ANTRIAN', 'INSERT', '2026-12-08 08:00:00', 'pendaftaran'),
(3, 'KUNJUNGAN', 'INSERT', '2026-12-08 08:30:00', 'dokter'),
(4, 'RESEP', 'INSERT', '2026-12-08 09:00:00', 'dokter'),
(5, 'PEMBAYARAN', 'INSERT', '2026-12-08 09:30:00', 'kasir'),
(6, 'OBAT', 'UPDATE', '2026-12-08 09:35:00', 'kasir'),
(7, 'PASIEN', 'INSERT', '2026-12-09 07:45:00', 'pendaftaran'),
(8, 'ANTRIAN', 'INSERT', '2026-12-09 08:00:00', 'pendaftaran'),
(9, 'KUNJUNGAN', 'INSERT', '2026-12-09 08:30:00', 'dokter'),
(10, 'RESEP', 'INSERT', '2026-12-09 09:00:00', 'dokter'),
(11, 'PEMBAYARAN', 'INSERT', '2026-12-09 09:30:00', 'kasir'),
(12, 'OBAT', 'UPDATE', '2026-12-09 09:35:00', 'apoteker'),
(13, 'PASIEN', 'UPDATE', '2026-12-10 07:50:00', 'pendaftaran'),
(14, 'ANTRIAN', 'UPDATE', '2026-12-10 08:05:00', 'pendaftaran'),
(15, 'KUNJUNGAN', 'INSERT', '2026-12-10 08:40:00', 'dokter'),
(16, 'RESEP', 'INSERT', '2026-12-10 09:10:00', 'dokter'),
(17, 'PEMBAYARAN', 'INSERT', '2026-12-10 09:40:00', 'kasir'),
(18, 'OBAT', 'INSERT', '2026-12-10 10:00:00', 'apoteker'),
(19, 'DOKTER', 'UPDATE', '2026-12-11 07:30:00', 'admin'),
(20, 'JADWAL_PRAKTIK', 'INSERT', '2026-12-11 07:45:00', 'admin'),
(21, 'pasien', 'INSERT', '2026-12-15 21:34:27', 'root@localhost'),
(22, 'pasien', 'UPDATE', '2026-12-15 21:35:01', 'root@localhost'),
(23, 'pasien', 'DELETE', '2026-12-15 21:35:20', 'root@localhost'),
(27, 'pasien', 'INSERT', '2026-12-16 11:41:39', 'root@localhost');

-- --------------------------------------------------------

--
-- Table structure for table `obat`
--

DROP TABLE IF EXISTS `obat`;
CREATE TABLE IF NOT EXISTS `obat` (
  `ID_OBAT` int(11) NOT NULL,
  `ID_GOLONGAN` int(11) NOT NULL,
  `NAMA_OBAT` varchar(100) NOT NULL,
  `SATUAN` varchar(20) NOT NULL,
  `STOK` int(11) NOT NULL,
  `HARGA` decimal(12,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Data obat dan stok';

--
-- Truncate table before insert `obat`
--

TRUNCATE TABLE `obat`;
--
-- Dumping data for table `obat`
--

INSERT DELAYED IGNORE INTO `obat` (`ID_OBAT`, `ID_GOLONGAN`, `NAMA_OBAT`, `SATUAN`, `STOK`, `HARGA`) VALUES
(1, 1, 'Paracetamol 500 mg', 'Tablet', 496, 1000.00),
(2, 1, 'Ibuprofen 400 mg', 'Tablet', 300, 2500.00),
(3, 2, 'Amoxicillin 500 mg', 'Kapsul', 200, 3000.00),
(4, 2, 'Cefadroxil 500 mg', 'Kapsul', 150, 4000.00),
(5, 3, 'Vitamin C 500 mg', 'Tablet', 400, 1500.00),
(6, 3, 'Vitamin B Complex', 'Tablet', 250, 2000.00),
(7, 4, 'Antasida Tablet', 'Tablet', 350, 1200.00),
(8, 4, 'Antasida Suspensi', 'Botol', 100, 12000.00),
(9, 5, 'Cetirizine 10 mg', 'Tablet', 180, 2500.00),
(10, 6, 'Povidone Iodine 10%', 'Botol', 75, 18000.00);

-- --------------------------------------------------------

--
-- Table structure for table `pasien`
--

DROP TABLE IF EXISTS `pasien`;
CREATE TABLE IF NOT EXISTS `pasien` (
  `NO_RM` varchar(15) NOT NULL,
  `NIK` varchar(16) NOT NULL,
  `NAMA_PASIEN` varchar(100) NOT NULL,
  `JENIS_KELAMIN` char(1) NOT NULL,
  `TANGGAL_LAHIR` date NOT NULL,
  `GOLONGAN_DARAH` varchar(3) DEFAULT NULL,
  `ALAMAT` varchar(255) NOT NULL,
  `NO_BPJS` varchar(13) DEFAULT NULL,
  PRIMARY KEY (`NO_RM`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Data pasien dan nomor rekam medis';

--
-- Truncate table before insert `pasien`
--

TRUNCATE TABLE `pasien`;
--
-- Dumping data for table `pasien`
--

INSERT DELAYED IGNORE INTO `pasien` (`NO_RM`, `NIK`, `NAMA_PASIEN`, `JENIS_KELAMIN`, `TANGGAL_LAHIR`, `GOLONGAN_DARAH`, `ALAMAT`, `NO_BPJS`) VALUES
('RM001', '6371010101900001', 'Andi Pratama', 'L', '1990-01-01', 'O', 'Jl. Ahmad Yani No. 10', '0001234567890'),
('RM002', '6371010202950002', 'Siti Rahmawati', 'P', '1995-02-02', 'A', 'Jl. Veteran No. 25', '0001234567891'),
('RM003', '6371010303850003', 'Budi Santoso', 'L', '1985-03-03', 'B', 'Jl. Gatot Subroto No. 15', NULL),
('RM004', '6371010404100004', 'Nadia Putri', 'P', '2010-04-04', 'AB', 'Jl. Sultan Adam No. 8', '0001234567892'),
('RM005', '6371010505750005', 'Rina Amelia', 'P', '1975-05-05', 'O', 'Jl. Pramuka No. 32', NULL),
('RM006', '6371010606800006', 'Dedi Firmansyah', 'L', '1980-06-06', 'A', 'Jl. Belitung No. 12', '0001234567893'),
('RM007', '6371010707880007', 'Maya Lestari', 'P', '1988-07-07', 'B', 'Jl. Kayu Tangi No. 14', '0001234567894'),
('RM008', '6371010809900008', 'Fajar Maulana', 'L', '1990-08-08', 'O', 'Jl. Sutoyo S No. 20', NULL),
('RM009', '6371010910950009', 'Nisa Aulia', 'P', '1995-09-09', 'AB', 'Jl. Cempaka No. 5', '0001234567895'),
('RM010', '6371011012000010', 'Rizky Ramadhan', 'L', '2000-10-10', 'A', 'Jl. Hasan Basri No. 18', NULL),
('RM011', '1195827983567346', 'rahma al zahra', 'P', '2007-05-15', 'AB', 'jalan.satu', NULL);

--
-- Triggers `pasien`
--
DROP TRIGGER IF EXISTS `trg_log_pasien_delete`;
DELIMITER $$
CREATE TRIGGER `trg_log_pasien_delete` AFTER DELETE ON `pasien` FOR EACH ROW BEGIN
    INSERT INTO log_aktivitas (
        NAMA_TABEL,
        JENIS_AKTIVITAS,
        WAKTU,
        USER_PELAKU
    )
    VALUES (
        'pasien',
        'DELETE',
        NOW(),
        USER()
    );
END
$$
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_log_pasien_insert`;
DELIMITER $$
CREATE TRIGGER `trg_log_pasien_insert` AFTER INSERT ON `pasien` FOR EACH ROW BEGIN
    INSERT INTO log_aktivitas (
        NAMA_TABEL,
        JENIS_AKTIVITAS,
        WAKTU,
        USER_PELAKU
    )
    VALUES (
        'pasien',
        'INSERT',
        NOW(),
        USER()
    );
END
$$
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_log_pasien_update`;
DELIMITER $$
CREATE TRIGGER `trg_log_pasien_update` AFTER UPDATE ON `pasien` FOR EACH ROW BEGIN
    INSERT INTO log_aktivitas (
        NAMA_TABEL,
        JENIS_AKTIVITAS,
        WAKTU,
        USER_PELAKU
    )
    VALUES (
        'pasien',
        'UPDATE',
        NOW(),
        USER()
    );
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `pembayaran`
--

DROP TABLE IF EXISTS `pembayaran`;
CREATE TABLE IF NOT EXISTS `pembayaran` (
  `ID_PEMBAYARAN` int(11) NOT NULL,
  `ID_AKUN` int(11) NOT NULL,
  `ID_KUNJUNGAN` int(11) DEFAULT NULL,
  `TANGGAL_BAYAR` date NOT NULL,
  `BIAYA_PERIKSA` decimal(12,2) NOT NULL,
  `BIAYA_OBAT` decimal(12,2) NOT NULL,
  `TOTAL_BIAYA` decimal(12,2) NOT NULL,
  `METODE_BAYAR` varchar(20) NOT NULL,
  `STATUS_BAYAR` varchar(20) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Pembayaran di kasir (Umum atau BPJS)';

--
-- Truncate table before insert `pembayaran`
--

TRUNCATE TABLE `pembayaran`;
--
-- Dumping data for table `pembayaran`
--

INSERT DELAYED IGNORE INTO `pembayaran` (`ID_PEMBAYARAN`, `ID_AKUN`, `ID_KUNJUNGAN`, `TANGGAL_BAYAR`, `BIAYA_PERIKSA`, `BIAYA_OBAT`, `TOTAL_BIAYA`, `METODE_BAYAR`, `STATUS_BAYAR`) VALUES
(1, 4, 1, '2026-12-08', 75000.00, 17500.00, 92500.00, 'Tunai', 'Lunas'),
(2, 4, 2, '2026-12-08', 0.00, 30000.00, 30000.00, 'BPJS', 'Lunas'),
(3, 3, 3, '2026-12-16', 75000.00, 20000.00, 95000.00, 'Tunai', 'Lunas'),
(4, 4, 4, '2026-12-09', 90000.00, 12000.00, 102000.00, 'Tunai', 'Lunas'),
(5, 4, 5, '2026-12-09', 120000.00, 15000.00, 135000.00, 'Tunai', 'Lunas'),
(6, 4, 6, '2026-12-09', 0.00, 18000.00, 18000.00, 'BPJS', 'Lunas'),
(7, 4, 7, '2026-12-09', 115000.00, 25000.00, 140000.00, 'Debit', 'Lunas'),
(8, 4, 8, '2026-12-09', 110000.00, 10000.00, 120000.00, 'Tunai', 'Lunas'),
(9, 4, 9, '2026-12-09', 0.00, 20000.00, 20000.00, 'BPJS', 'Lunas'),
(10, 3, 10, '2026-12-16', 140000.00, 25000.00, 165000.00, 'Tunai', 'Lunas'),
(11, 4, 11, '2026-12-10', 75000.00, 10000.00, 85000.00, 'Tunai', 'Lunas'),
(12, 4, 12, '2026-12-10', 0.00, 25000.00, 25000.00, 'BPJS', 'Lunas'),
(13, 4, 13, '2026-12-10', 90000.00, 12000.00, 102000.00, 'Tunai', 'Lunas'),
(14, 4, 14, '2026-12-10', 0.00, 0.00, 0.00, 'BPJS', 'Lunas'),
(15, 4, 15, '2026-12-10', 120000.00, 18000.00, 138000.00, 'Debit', 'Lunas'),
(16, 4, 16, '2026-12-11', 0.00, 12000.00, 12000.00, 'BPJS', 'Lunas'),
(17, 3, 17, '2026-12-16', 115000.00, 25000.00, 140000.00, 'Tunai', 'Lunas'),
(18, 4, 18, '2026-12-11', 110000.00, 8000.00, 118000.00, 'Debit', 'Lunas'),
(19, 4, 19, '2026-12-11', 0.00, 16000.00, 16000.00, 'BPJS', 'Lunas'),
(20, 3, 20, '2026-12-16', 140000.00, 0.00, 140000.00, 'Tunai', 'Lunas'),
(22, 3, 21, '2026-12-16', 110000.00, 22500.00, 132500.00, 'Tunai', 'Lunas');

--
-- Triggers `pembayaran`
--
DROP TRIGGER IF EXISTS `trg_hitung_total_pembayaran`;
DELIMITER $$
CREATE TRIGGER `trg_hitung_total_pembayaran` BEFORE INSERT ON `pembayaran` FOR EACH ROW BEGIN
    SET NEW.TOTAL_BIAYA =
        NEW.BIAYA_PERIKSA + NEW.BIAYA_OBAT;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `poli`
--

DROP TABLE IF EXISTS `poli`;
CREATE TABLE IF NOT EXISTS `poli` (
  `ID_POLI` int(11) NOT NULL,
  `NAMA_POLI` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Tiga poli klinik';

--
-- Truncate table before insert `poli`
--

TRUNCATE TABLE `poli`;
--
-- Dumping data for table `poli`
--

INSERT DELAYED IGNORE INTO `poli` (`ID_POLI`, `NAMA_POLI`) VALUES
(1, 'Poli Umum'),
(2, 'Poli Gigi'),
(3, 'Poli Anak'),
(4, 'Poli Penyakit Dalam'),
(5, 'Poli THT'),
(6, 'Poli Kulit dan Kelamin'),
(7, 'Poli Mata'),
(8, 'Poli Saraf'),
(9, 'Poli Jantung'),
(10, 'Poli Gizi');

-- --------------------------------------------------------

--
-- Table structure for table `rekap_tahunan`
--

DROP TABLE IF EXISTS `rekap_tahunan`;
CREATE TABLE IF NOT EXISTS `rekap_tahunan` (
  `TAHUN` int(11) NOT NULL,
  `JUMLAH_KUNJUNGAN` int(11) NOT NULL DEFAULT 0,
  `JUMLAH_PEMBAYARAN` int(11) NOT NULL DEFAULT 0,
  `TOTAL_NOMINAL` decimal(15,2) NOT NULL DEFAULT 0.00,
  `TOTAL_LUNAS` decimal(15,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`TAHUN`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Truncate table before insert `rekap_tahunan`
--

TRUNCATE TABLE `rekap_tahunan`;
-- --------------------------------------------------------

--
-- Table structure for table `resep`
--

DROP TABLE IF EXISTS `resep`;
CREATE TABLE IF NOT EXISTS `resep` (
  `ID_RESEP` int(11) NOT NULL,
  `ID_KUNJUNGAN` int(11) DEFAULT NULL,
  `TANGGAL_RESEP` date NOT NULL,
  `STATUS_RESEP` varchar(20) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Resep dari kunjungan';

--
-- Truncate table before insert `resep`
--

TRUNCATE TABLE `resep`;
--
-- Dumping data for table `resep`
--

INSERT DELAYED IGNORE INTO `resep` (`ID_RESEP`, `ID_KUNJUNGAN`, `TANGGAL_RESEP`, `STATUS_RESEP`) VALUES
(1, 1, '2026-12-08', 'Selesai'),
(2, 2, '2026-12-08', 'Selesai'),
(3, 3, '2026-12-08', 'Selesai'),
(4, 4, '2026-12-09', 'Selesai'),
(5, 5, '2026-12-09', 'Selesai'),
(6, 6, '2026-12-09', 'Selesai'),
(7, 7, '2026-12-09', 'Selesai'),
(8, 8, '2026-12-09', 'Selesai'),
(9, 9, '2026-12-09', 'Selesai'),
(10, 10, '2026-12-09', 'Selesai'),
(11, 11, '2026-12-10', 'Selesai'),
(12, 12, '2026-12-10', 'Selesai'),
(13, 13, '2026-12-10', 'Selesai'),
(14, 14, '2026-12-10', 'Selesai'),
(15, 15, '2026-12-10', 'Selesai'),
(16, 16, '2026-12-11', 'Selesai'),
(17, 17, '2026-12-11', 'Selesai'),
(18, 18, '2026-12-11', 'Selesai'),
(19, 19, '2026-12-11', 'Selesai'),
(20, 20, '2026-12-11', 'Selesai');

-- --------------------------------------------------------

--
-- Table structure for table `resep_detail`
--

DROP TABLE IF EXISTS `resep_detail`;
CREATE TABLE IF NOT EXISTS `resep_detail` (
  `ID_RESEP_DETAIL` int(11) NOT NULL,
  `ID_RESEP` int(11) NOT NULL,
  `ID_OBAT` int(11) NOT NULL,
  `JUMLAH` int(11) NOT NULL,
  `ATURAN_PAKAI` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Penghubung M:N resep dan obat';

--
-- Truncate table before insert `resep_detail`
--

TRUNCATE TABLE `resep_detail`;
--
-- Dumping data for table `resep_detail`
--

INSERT DELAYED IGNORE INTO `resep_detail` (`ID_RESEP_DETAIL`, `ID_RESEP`, `ID_OBAT`, `JUMLAH`, `ATURAN_PAKAI`) VALUES
(1, 1, 1, 10, '3 kali sehari 1 tablet'),
(2, 1, 5, 5, '1 kali sehari 1 tablet'),
(3, 2, 3, 10, 'Sesuai instruksi dokter'),
(4, 3, 1, 10, '3 kali sehari 1 tablet'),
(5, 3, 6, 5, '1 kali sehari 1 tablet'),
(6, 4, 2, 10, '2 kali sehari 1 tablet'),
(7, 5, 7, 10, '3 kali sehari 1 tablet'),
(8, 6, 9, 10, '1 kali sehari 1 tablet'),
(9, 7, 10, 1, 'Gunakan sesuai petunjuk'),
(10, 8, 5, 10, '1 kali sehari 1 tablet'),
(11, 9, 1, 10, '3 kali sehari 1 tablet'),
(12, 10, 2, 10, '2 kali sehari 1 tablet'),
(13, 11, 1, 10, '3 kali sehari 1 tablet'),
(14, 12, 3, 10, 'Sesuai instruksi dokter'),
(15, 13, 6, 10, '1 kali sehari 1 tablet'),
(16, 14, 5, 10, '1 kali sehari 1 tablet'),
(17, 15, 7, 10, '3 kali sehari 1 tablet'),
(18, 16, 4, 10, 'Sesuai instruksi dokter'),
(19, 17, 9, 10, '1 kali sehari 1 tablet'),
(20, 18, 10, 1, 'Gunakan sesuai petunjuk'),
(22, 1, 1, 2, '3 kali sehari'),
(25, 1, 1, 2, '2 kali sehari');

--
-- Triggers `resep_detail`
--
DROP TRIGGER IF EXISTS `trg_kembalikan_stok_obat`;
DELIMITER $$
CREATE TRIGGER `trg_kembalikan_stok_obat` AFTER DELETE ON `resep_detail` FOR EACH ROW BEGIN
    UPDATE obat
    SET STOK = STOK + OLD.JUMLAH
    WHERE ID_OBAT = OLD.ID_OBAT;
END
$$
DELIMITER ;
DROP TRIGGER IF EXISTS `trg_kurangi_stok_obat`;
DELIMITER $$
CREATE TRIGGER `trg_kurangi_stok_obat` AFTER INSERT ON `resep_detail` FOR EACH ROW BEGIN
    DECLARE v_stok INT;

    SELECT STOK
    INTO v_stok
    FROM obat
    WHERE ID_OBAT = NEW.ID_OBAT
    FOR UPDATE;

    IF v_stok < NEW.JUMLAH THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Stok obat tidak mencukupi';
    ELSE
        UPDATE obat
        SET STOK = STOK - NEW.JUMLAH
        WHERE ID_OBAT = NEW.ID_OBAT;
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `role`
--

DROP TABLE IF EXISTS `role`;
CREATE TABLE IF NOT EXISTS `role` (
  `ID_ROLE` int(11) NOT NULL,
  `NAMA_ROLE` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Peran pengguna sistem';

--
-- Truncate table before insert `role`
--

TRUNCATE TABLE `role`;
--
-- Dumping data for table `role`
--

INSERT DELAYED IGNORE INTO `role` (`ID_ROLE`, `NAMA_ROLE`) VALUES
(1, 'Administrator'),
(2, 'Pendaftaran'),
(3, 'Dokter'),
(4, 'Kasir');

-- --------------------------------------------------------

--
-- Table structure for table `v_detail_kunjungan_dokter`
--

DROP TABLE IF EXISTS `v_detail_kunjungan_dokter`;
CREATE TABLE IF NOT EXISTS `v_detail_kunjungan_dokter` (
  `NO_RM` varchar(15) DEFAULT NULL,
  `NAMA_PASIEN` varchar(100) DEFAULT NULL,
  `NAMA_DOKTER` varchar(100) DEFAULT NULL,
  `SPESIALISASI` varchar(100) DEFAULT NULL,
  `TANGGAL_KUNJUNGAN` date DEFAULT NULL,
  `DIAGNOSIS` text DEFAULT NULL,
  `STATUS_KUNJUNGAN` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Truncate table before insert `v_detail_kunjungan_dokter`
--

TRUNCATE TABLE `v_detail_kunjungan_dokter`;
-- --------------------------------------------------------

--
-- Table structure for table `v_detail_kunjungan_pembayaran`
--

DROP TABLE IF EXISTS `v_detail_kunjungan_pembayaran`;
CREATE TABLE IF NOT EXISTS `v_detail_kunjungan_pembayaran` (
  `NO_RM` varchar(15) DEFAULT NULL,
  `NAMA_PASIEN` varchar(100) DEFAULT NULL,
  `NAMA_DOKTER` varchar(100) DEFAULT NULL,
  `NAMA_POLI` varchar(50) DEFAULT NULL,
  `TANGGAL_KUNJUNGAN` date DEFAULT NULL,
  `JENIS_PEMBAYARAN` varchar(10) DEFAULT NULL,
  `TOTAL_BIAYA` decimal(12,2) DEFAULT NULL,
  `METODE_BAYAR` varchar(20) DEFAULT NULL,
  `STATUS_BAYAR` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Truncate table before insert `v_detail_kunjungan_pembayaran`
--

TRUNCATE TABLE `v_detail_kunjungan_pembayaran`;
-- --------------------------------------------------------

--
-- Table structure for table `v_detail_kunjungan_poli`
--

DROP TABLE IF EXISTS `v_detail_kunjungan_poli`;
CREATE TABLE IF NOT EXISTS `v_detail_kunjungan_poli` (
  `NO_RM` varchar(15) DEFAULT NULL,
  `NAMA_PASIEN` varchar(100) DEFAULT NULL,
  `NAMA_DOKTER` varchar(100) DEFAULT NULL,
  `SPESIALISASI` varchar(100) DEFAULT NULL,
  `NAMA_POLI` varchar(50) DEFAULT NULL,
  `TANGGAL_KUNJUNGAN` date DEFAULT NULL,
  `DIAGNOSIS` text DEFAULT NULL,
  `STATUS_KUNJUNGAN` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Truncate table before insert `v_detail_kunjungan_poli`
--

TRUNCATE TABLE `v_detail_kunjungan_poli`;SET FOREIGN_KEY_CHECKS=1;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
