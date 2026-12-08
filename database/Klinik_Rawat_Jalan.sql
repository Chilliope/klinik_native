/*==============================================================*/
/* DBMS name:      MySQL 5.0                                    */
/* Created on:     08/12/2026 11.58.44                          */
/*==============================================================*/


SET FOREIGN_KEY_CHECKS=0;

drop table if exists AKUN;

drop table if exists ANTRIAN;

drop table if exists DOKTER;

drop table if exists GOLONGAN_OBAT;

drop table if exists JADWAL_PRAKTIK;

drop table if exists KUNJUNGAN;

drop table if exists LOG_AKTIVITAS;

drop table if exists OBAT;

drop table if exists PASIEN;

drop table if exists PEMBAYARAN;

drop table if exists POLI;

drop table if exists RESEP;

drop table if exists RESEP_DETAIL;

drop table if exists ROLE;

drop table if exists TELEPON_PASIEN;

/*==============================================================*/
/* Table: AKUN                                                  */
/*==============================================================*/
create table AKUN
(
   ID_AKUN              int not null auto_increment,
   ID_ROLE              int not null,
   USERNAME             varchar(50) not null,
   PASSWORD             varchar(255) not null,
   NAMA_LENGKAP         varchar(100) not null,
   primary key (ID_AKUN),
   unique key AK_AK_USERNAME (USERNAME)
) engine=InnoDB default charset=utf8mb4;

alter table AKUN comment 'Akun pengguna sistem';

/*==============================================================*/
/* Table: ANTRIAN                                               */
/*==============================================================*/
create table ANTRIAN
(
   ID_ANTRIAN           int not null auto_increment,
   ID_AKUN              int,
   NO_RM                varchar(15) not null,
   ID_POLI              int not null,
   NOMOR_ANTRIAN        varchar(10) not null,
   TANGGAL_ANTRIAN      date not null,
   WAKTU_AMBIL          time not null,
   STATUS_ANTRIAN       varchar(20) not null,
   primary key (ID_ANTRIAN)
) engine=InnoDB default charset=utf8mb4;

alter table ANTRIAN comment 'Antrian pasien per poli';

/*==============================================================*/
/* Table: DOKTER                                                */
/*==============================================================*/
create table DOKTER
(
   ID_DOKTER            int not null auto_increment,
   ID_POLI              int not null,
   SIP                  varchar(30) not null,
   NAMA_DOKTER          varchar(100) not null,
   JENIS_KELAMIN        char(1) not null,
   SPESIALISASI         varchar(100) not null,
   NO_TELEPON           varchar(15) not null,
   BIAYA_JASA           decimal(12,2) not null,
   primary key (ID_DOKTER),
   unique key AK_AK_SIP (SIP)
) engine=InnoDB default charset=utf8mb4;

alter table DOKTER comment 'Data dokter, tiap dokter di satu poli';

/*==============================================================*/
/* Table: GOLONGAN_OBAT                                         */
/*==============================================================*/
create table GOLONGAN_OBAT
(
   ID_GOLONGAN          int not null auto_increment,
   NAMA_GOLONGAN        varchar(50) not null,
   primary key (ID_GOLONGAN)
) engine=InnoDB default charset=utf8mb4;

alter table GOLONGAN_OBAT comment 'Kategori obat';

/*==============================================================*/
/* Table: JADWAL_PRAKTIK                                        */
/*==============================================================*/
create table JADWAL_PRAKTIK
(
   ID_JADWAL            int not null auto_increment,
   ID_DOKTER            int not null,
   HARI                 varchar(15) not null,
   JAM_MULAI            time not null,
   JAM_SELESAI          time not null,
   primary key (ID_JADWAL)
) engine=InnoDB default charset=utf8mb4;

alter table JADWAL_PRAKTIK comment 'Jadwal praktik dokter';

/*==============================================================*/
/* Table: KUNJUNGAN                                             */
/*==============================================================*/
create table KUNJUNGAN
(
   ID_KUNJUNGAN         int not null auto_increment,
   NO_RM                varchar(15) not null,
   ID_DOKTER            int not null,
   ID_ANTRIAN           int,
   TANGGAL_KUNJUNGAN    date not null,
   KELUHAN              text not null,
   DIAGNOSIS            text,
   JENIS_PEMBAYARAN     varchar(10) not null,
   STATUS_KUNJUNGAN     varchar(20) not null,
   primary key (ID_KUNJUNGAN)
) engine=InnoDB default charset=utf8mb4;

alter table KUNJUNGAN comment 'Transaksi kunjungan pasien (Umum atau BPJS)';

/*==============================================================*/
/* Table: LOG_AKTIVITAS                                         */
/*==============================================================*/
create table LOG_AKTIVITAS
(
   ID_LOG               bigint not null auto_increment,
   NAMA_TABEL           varchar(50) not null,
   JENIS_AKTIVITAS      varchar(10) not null,
   WAKTU                datetime not null,
   USER_PELAKU          varchar(100) not null,
   primary key (ID_LOG)
) engine=InnoDB default charset=utf8mb4;

alter table LOG_AKTIVITAS comment 'Riwayat INSERT, UPDATE, DELETE';

/*==============================================================*/
/* Table: OBAT                                                  */
/*==============================================================*/
create table OBAT
(
   ID_OBAT              int not null auto_increment,
   ID_GOLONGAN          int not null,
   NAMA_OBAT            varchar(100) not null,
   SATUAN               varchar(20) not null,
   STOK                 int not null,
   HARGA                decimal(12,2) not null,
   primary key (ID_OBAT)
) engine=InnoDB default charset=utf8mb4;

alter table OBAT comment 'Data obat dan stok';

/*==============================================================*/
/* Table: PASIEN                                                */
/*==============================================================*/
create table PASIEN
(
   NO_RM                varchar(15) not null,
   NIK                  varchar(16) not null,
   NAMA_PASIEN          varchar(100) not null,
   JENIS_KELAMIN        char(1) not null,
   TANGGAL_LAHIR        date not null,
   GOLONGAN_DARAH       varchar(3),
   ALAMAT               varchar(255) not null,
   NO_BPJS              varchar(13),
   primary key (NO_RM),
   unique key AK_AK_NIK (NIK),
   unique key AK_AK_NO_BPJS (NO_BPJS)
) engine=InnoDB default charset=utf8mb4;

alter table PASIEN comment 'Data pasien dan nomor rekam medis';

/*==============================================================*/
/* Table: PEMBAYARAN                                            */
/*==============================================================*/
create table PEMBAYARAN
(
   ID_PEMBAYARAN        int not null auto_increment,
   ID_AKUN              int not null,
   ID_KUNJUNGAN         int,
   TANGGAL_BAYAR        date not null,
   BIAYA_PERIKSA        decimal(12,2) not null,
   BIAYA_OBAT           decimal(12,2) not null,
   TOTAL_BIAYA          decimal(12,2) not null,
   METODE_BAYAR         varchar(20) not null,
   STATUS_BAYAR         varchar(20) not null,
   primary key (ID_PEMBAYARAN)
) engine=InnoDB default charset=utf8mb4;

alter table PEMBAYARAN comment 'Pembayaran di kasir (Umum atau BPJS)';

/*==============================================================*/
/* Table: POLI                                                  */
/*==============================================================*/
create table POLI
(
   ID_POLI              int not null auto_increment,
   NAMA_POLI            varchar(50) not null,
   primary key (ID_POLI)
) engine=InnoDB default charset=utf8mb4;

alter table POLI comment 'Tiga poli klinik';

/*==============================================================*/
/* Table: RESEP                                                 */
/*==============================================================*/
create table RESEP
(
   ID_RESEP             int not null auto_increment,
   ID_KUNJUNGAN         int,
   TANGGAL_RESEP        date not null,
   STATUS_RESEP         varchar(20) not null,
   primary key (ID_RESEP)
) engine=InnoDB default charset=utf8mb4;

alter table RESEP comment 'Resep dari kunjungan';

/*==============================================================*/
/* Table: RESEP_DETAIL                                          */
/*==============================================================*/
create table RESEP_DETAIL
(
   ID_RESEP_DETAIL      int not null auto_increment,
   ID_RESEP             int not null,
   ID_OBAT              int not null,
   JUMLAH               int not null,
   ATURAN_PAKAI         varchar(100) not null,
   primary key (ID_RESEP_DETAIL)
) engine=InnoDB default charset=utf8mb4;

alter table RESEP_DETAIL comment 'Penghubung M:N resep dan obat';

/*==============================================================*/
/* Table: ROLE                                                  */
/*==============================================================*/
create table ROLE
(
   ID_ROLE              int not null auto_increment,
   NAMA_ROLE            varchar(50) not null,
   primary key (ID_ROLE)
) engine=InnoDB default charset=utf8mb4;

alter table ROLE comment 'Peran pengguna sistem';

/*==============================================================*/
/* Table: TELEPON_PASIEN                                        */
/*==============================================================*/
create table TELEPON_PASIEN
(
   ID_TELEPON           int not null auto_increment,
   NO_RM                varchar(15) not null,
   NO_TELEPON           varchar(15) not null,
   KETERANGAN           varchar(30),
   primary key (ID_TELEPON)
) engine=InnoDB default charset=utf8mb4;

alter table TELEPON_PASIEN comment 'Nomor telepon pasien (atribut multivalue)';

alter table AKUN add constraint FK_MEMILIKI_ROLE foreign key (ID_ROLE)
      references ROLE (ID_ROLE) on delete restrict on update cascade;

alter table ANTRIAN add constraint FK_MEMANGGIL_ANTRIAN foreign key (ID_AKUN)
      references AKUN (ID_AKUN) on delete restrict on update cascade;

alter table ANTRIAN add constraint FK_MENGAMBIL_ANTRIAN foreign key (NO_RM)
      references PASIEN (NO_RM) on delete restrict on update cascade;

alter table ANTRIAN add constraint FK_DITUJU_ANTRIAN foreign key (ID_POLI)
      references POLI (ID_POLI) on delete restrict on update cascade;

alter table DOKTER add constraint FK_MEMILIKI_DOKTER foreign key (ID_POLI)
      references POLI (ID_POLI) on delete restrict on update cascade;

alter table JADWAL_PRAKTIK add constraint FK_MEMILIKI_JADWAL foreign key (ID_DOKTER)
      references DOKTER (ID_DOKTER) on delete restrict on update cascade;

alter table KUNJUNGAN add constraint FK_MELAKUKAN_KUNJUNGAN foreign key (NO_RM)
      references PASIEN (NO_RM) on delete restrict on update cascade;

alter table KUNJUNGAN add constraint FK_MEMERIKSA_KUNJUNGAN foreign key (ID_DOKTER)
      references DOKTER (ID_DOKTER) on delete restrict on update cascade;

alter table KUNJUNGAN add constraint FK_MEMILIKI_ANTRIAN foreign key (ID_ANTRIAN)
      references ANTRIAN (ID_ANTRIAN) on delete restrict on update cascade;

alter table OBAT add constraint FK_MENGELOMPOKKAN_OBAT foreign key (ID_GOLONGAN)
      references GOLONGAN_OBAT (ID_GOLONGAN) on delete restrict on update cascade;

alter table PEMBAYARAN add constraint FK_MEMPROSES_PEMBAYARAN foreign key (ID_AKUN)
      references AKUN (ID_AKUN) on delete restrict on update cascade;

alter table PEMBAYARAN add constraint FK_MELUNASI_KUNJUNGAN foreign key (ID_KUNJUNGAN)
      references KUNJUNGAN (ID_KUNJUNGAN) on delete restrict on update cascade;

alter table RESEP add constraint FK_DIGUNAKAN_PADA_KUNJUNGAN foreign key (ID_KUNJUNGAN)
      references KUNJUNGAN (ID_KUNJUNGAN) on delete restrict on update cascade;

alter table RESEP_DETAIL add constraint FK_MEMILIKI_DETAIL_RESEP foreign key (ID_RESEP)
      references RESEP (ID_RESEP) on delete restrict on update cascade;

alter table RESEP_DETAIL add constraint FK_DIRESEPKAN_DALAM foreign key (ID_OBAT)
      references OBAT (ID_OBAT) on delete restrict on update cascade;

alter table TELEPON_PASIEN add constraint FK_MEMILIKI_TELEPON foreign key (NO_RM)
      references PASIEN (NO_RM) on delete restrict on update cascade;

SET FOREIGN_KEY_CHECKS=1;
